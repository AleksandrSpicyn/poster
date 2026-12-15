<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Story\InspectionFrames;
use App\Data\Shots\TakeIntervalData;
use App\Data\Shots\TakeTranscriptData;
use App\Enums\SeriesAudioMode;
use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\GenerationOperationRepository;
use App\Tasks\Shots\AssessShotQuality;
use App\Tasks\Shots\CompareDialogueTiming;
use App\Tasks\Shots\CompileShotPreview;
use App\Tasks\Shots\InspectDialogueAcoustics;
use App\Tasks\Shots\InspectTakeMedia;
use App\Tasks\Shots\PrepareInspectionReference;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Files\Image;

final readonly class InspectTakeAction
{
    public function __construct(private InspectTakeMedia $inspect, private InspectDialogueAcoustics $acoustics, private CompareDialogueTiming $timing, private AssessShotQuality $assess, private PrepareInspectionReference $reference, private GenerationOperationRepository $operations, #[Config('production.frame_count')] private int $frameCount) {}

    /**
     * @param list<array<string,mixed>> $legacyDialogue
     * @return array<string, mixed>
     */
    public function run(Prompt $take, Series $series, ?TakeIntervalData $window = null, array $legacyDialogue = [], ?TakeTranscriptData $transcript = null): array
    {
        $evidence = $this->inspect->run($take);
        $source = $take->getFirstMedia(Prompt::SHOT_VIDEO) ?? throw ValidationException::withMessages(['media' => 'Видео недоступно.']);
        $path = Storage::disk('local')->path('shot-work/' . Str::uuid());
        File::makeDirectory($path, 0700, true);

        try {
            $snapshot = $take->input_snapshot ?? [];
            $dialogue = $snapshot['dialogue'] ?? $legacyDialogue;
            $nativeDialogue = ($snapshot['audio_mode'] ?? null) === SeriesAudioMode::NATIVE->value && ! isset($snapshot['dialogue_track']) && is_array($dialogue) ? $dialogue : [];
            $evidence['dialogue_acoustics'] = $this->acoustics->run($source->getPath(), $evidence['duration_ms'], $nativeDialogue);
            $transcriptKey = "take-transcript:{$series->project_id}:{$series->id}:{$take->id}:{$evidence['media_sha256']}";
            $cached = $transcript === null && $nativeDialogue !== [] ? Cache::get($transcriptKey) : null;
            $recognized = $transcript ?? (is_array($cached) ? TakeTranscriptData::from($cached) : null);
            $evidence['dialogue_timing'] = $this->timing->run($nativeDialogue, $recognized, $evidence['duration_ms'], $evidence['media_sha256']);
            $plannedTime = data_get($take->input_snapshot, 'direction.intermediate_frame.time_ms');
            $plannedTime = is_int($plannedTime) && $plannedTime > 0 ? $plannedTime : null;
            $reference = $plannedTime !== null && $plannedTime < $evidence['duration_ms'] ? $this->reference->run($take, $series, $path) : null;
            $receipt = $this->operations->videoOperationForPreview($take)->result_snapshot ?? [];
            $mode = CompileShotPreview::openingMode($receipt['submission_payload'] ?? null);
            $opening = $mode !== null ? $this->reference->opening($take, $series, $receipt, $path) : null;
            $frames = InspectionFrames::sample($source->getPath(), $evidence['duration_ms'], $path, $this->frameCount, $plannedTime, (int) ($reference instanceof Image) + (int) ($opening instanceof Image), exactTimes: true, window: $window);
            $intent = ['video_prompt' => $take->input_snapshot['video_prompt'] ?? null, 'planned_state' => $take->input_snapshot['planned_state'] ?? null];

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

            $visual = $this->assess->inspect($intent, $frames, $reference, $opening);

            if ($transcript !== null && $nativeDialogue !== []) {
                Cache::put($transcriptKey, $transcript->toArray(), now()->addDays(30));
            }

            return [...$evidence, 'frame_times_ms' => array_keys($frames), 'source' => 'recommendation', ...$visual];
        } finally {
            File::deleteDirectory($path);
        }
    }
}
