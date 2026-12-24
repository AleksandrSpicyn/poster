<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Classes\Story\ContinuousTakeIntent;
use App\Classes\Story\InspectionFrames;
use App\Classes\Story\TakeQualityReport;
use App\Data\Shots\TakeIntervalData;
use App\Data\Shots\TakeTranscriptData;
use App\Enums\SeriesAudioMode;
use App\Enums\ShotDefectKind;
use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\GenerationOperationRepository;
use App\Tasks\Shots\AssessShotQuality;
use App\Tasks\Shots\CompareDialogueTiming;
use App\Tasks\Shots\CompileShotPreview;
use App\Tasks\Shots\InspectDialogueAcoustics;
use App\Tasks\Shots\InspectTakeMedia;
use App\Tasks\Shots\InspectTakeTransitions;
use App\Tasks\Shots\PrepareInspectionReference;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Files\Image;
use RuntimeException;

final readonly class InspectTakeAction
{
    public function __construct(private InspectTakeMedia $inspect, private ReadableMediaFile $files, private InspectTakeTransitions $transitions, private InspectDialogueAcoustics $acoustics, private CompareDialogueTiming $timing, private AssessShotQuality $assess, private PrepareInspectionReference $reference, private GenerationOperationRepository $operations, #[Config('production.frame_count')] private int $frameCount) {}

    /**
     * @param list<array<string,mixed>> $legacyDialogue
     * @return array<string, mixed>
     */
    public function run(Prompt $take, Series $series, ?TakeIntervalData $window = null, array $legacyDialogue = [], ?TakeTranscriptData $transcript = null, bool $inspectTransitions = false): array
    {
        $source = $take->getFirstMedia(Prompt::SHOT_VIDEO) ?? throw ValidationException::withMessages(['media' => 'Видео недоступно.']);
        $path = Storage::disk('local')->path('shot-work/' . Str::uuid());
        File::makeDirectory($path, 0700, true);

        try {
            $sourcePath = $source->getPath();

            if ($source->disk === 's3') {
                try {
                    $sourcePath = $this->files->copyTo($source, $path);
                } catch (RuntimeException) {
                    throw ValidationException::withMessages(['media' => 'Исходный файл дубля недоступен.']);
                }
            } elseif ($source->disk !== 'local' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
                throw ValidationException::withMessages(['media' => 'Исходный файл дубля недоступен.']);
            }

            $evidence = $this->inspect->probe($source, $sourcePath);
            $snapshot = $take->input_snapshot ?? [];
            $dialogue = $snapshot['dialogue'] ?? $legacyDialogue;
            $nativeDialogue = ($snapshot['audio_mode'] ?? null) === SeriesAudioMode::NATIVE->value && ! isset($snapshot['dialogue_track']) && is_array($dialogue) ? $dialogue : [];
            $evidence['dialogue_acoustics'] = $this->acoustics->run($sourcePath, $evidence['duration_ms'], $nativeDialogue);
            $transcriptKey = "take-transcript:{$series->project_id}:{$series->id}:{$take->id}:{$evidence['media_sha256']}";
            $cached = $transcript === null && $nativeDialogue !== [] ? Cache::get($transcriptKey) : null;
            $recognized = $transcript ?? (is_array($cached) ? TakeTranscriptData::from($cached) : null);
            $evidence['speech_evidence'] = $nativeDialogue === [] ? null : ['transcript_available' => $recognized !== null, 'gaps_rechecked' => $recognized->gaps_rechecked ?? false];
            $evidence['dialogue_timing'] = $this->timing->run($nativeDialogue, $recognized, $evidence['duration_ms'], $evidence['media_sha256']);
            $evidence['dialogue_repetitions'] = $this->timing->trailingRepetitions($nativeDialogue, $recognized, $evidence['dialogue_timing'], $evidence['duration_ms']);
            $continuous = ContinuousTakeIntent::fromSnapshot($snapshot);
            $transitionKey = "take-transitions:v1:{$series->project_id}:{$series->id}:{$take->id}:{$evidence['media_sha256']}";
            $candidates = Cache::get($transitionKey);
            $check = $inspectTransitions || $continuous === true;

            if (! is_array($candidates)) {
                $candidates = $check ? $this->transitions->run($sourcePath, $evidence['duration_ms']) : null;

                if ($candidates !== null) {
                    Cache::put($transitionKey, $candidates, now()->addDays(30));
                }
            }
            $evidence['shot_transitions'] = ['continuous_take' => $continuous, 'checked' => $check || $candidates !== null, 'candidates' => $candidates];
            $plannedTime = data_get($take->input_snapshot, 'direction.intermediate_frame.time_ms');
            $plannedTime = is_int($plannedTime) && $plannedTime > 0 ? $plannedTime : null;
            $reference = $plannedTime !== null && $plannedTime < $evidence['duration_ms'] ? $this->reference->run($take, $series, $path) : null;
            $receipt = $this->operations->videoOperationForPreview($take)->result_snapshot ?? [];
            $mode = CompileShotPreview::openingMode($receipt['submission_payload'] ?? null);
            $opening = $mode !== null ? $this->reference->opening($take, $series, $receipt, $path) : null;
            $transition = is_array($candidates) ? collect($candidates)->whereStrict('possible_flash', false)->sortByDesc('score')->first() : null;
            $transitionMs = data_get($transition, 'frame_ms');
            $frames = InspectionFrames::sample($sourcePath, $evidence['duration_ms'], $path, $this->frameCount, $plannedTime, (int) ($reference instanceof Image) + (int) ($opening instanceof Image), exactTimes: true, window: $window, transitionMs: is_int($transitionMs) ? $transitionMs : null);
            $slots = 10 - count($frames) - (int) ($reference instanceof Image) - (int) ($opening instanceof Image);
            $portraits = $this->reference->portraits($take, $series, $path, $slots);
            $evidence['identity_reference_ids'] = array_keys($portraits);
            $intent = ['video_prompt' => $take->input_snapshot['video_prompt'] ?? null, 'planned_state' => $take->input_snapshot['planned_state'] ?? null];

            $intent['continuous_take'] = $continuous;
            $intent['reflection'] = data_get($snapshot, 'direction.reflection');
            $intent['constraints'] = data_get($take->input_snapshot, 'direction.constraints');
            $intent['opening_direction'] = data_get($take->input_snapshot, 'direction.opening_frame');

            if ($mode !== null) {
                $intent['opening_input_mode'] = $mode->value;
                $evidence['opening_frame'] = ['input_mode' => $mode->value, 'time_ms' => 0, 'reference_attached' => $opening instanceof Image];
            }

            if ($plannedTime !== null) {
                $intent['intermediate_frame_time_ms'] = $plannedTime;
                $sampled = isset($frames[$plannedTime]);
                $evidence['intermediate_frame'] = ['time_ms' => $plannedTime, 'sampled' => $sampled, 'reference_attached' => $reference instanceof Image];
            }

            $visual = $this->assess->inspect($intent, $frames, $reference, $opening, $portraits);

            foreach ($evidence['dialogue_acoustics'] as $line) {
                if ($line['near_silent'] === true) {
                    $visual['findings'][] = ['kind' => ShotDefectKind::AUDIO->value, 'frame_ms' => null, 'confidence' => 1.0,
                        'evidence' => 'Реплика ' . $line['line'] . '. В запланированном интервале моносигнал почти неслышен. Проверьте звук и время начала речи.'];
                }
            }

            if ($transcript !== null && $nativeDialogue !== []) {
                Cache::put($transcriptKey, $transcript->toArray(), now()->addDays(30));
            }

            $report = [...$evidence, 'frame_times_ms' => array_keys($frames), 'source' => 'recommendation', ...$visual];
            $changes = TakeQualityReport::changes(is_array($candidates) ? $candidates : null);

            return [...$report, 'quality' => TakeQualityReport::summarize($report, $changes)];
        } finally {
            File::deleteDirectory($path);
        }
    }
}
