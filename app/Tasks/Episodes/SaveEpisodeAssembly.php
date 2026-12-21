<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Classes\Media\ReadableMediaFile;
use App\Data\Episodes\AssemblyManifestData;
use App\Enums\AssemblyStatus;
use App\Enums\RevisionStatus;
use App\Enums\SeriesAudioMode;
use App\Enums\ShotCueKind;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Repositories\EpisodeAssemblyRepository;
use App\Repositories\EpisodeRepository;
use App\Repositories\EpisodeRevisionRepository;
use App\Repositories\MediaRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\PromptRepository;
use App\Repositories\SeriesRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

class SaveEpisodeAssembly
{
    public function __construct(
        private readonly EpisodeRepository $episodes,
        private readonly EpisodeRevisionRepository $episodeRevisions,
        private readonly MediaRepository $media,
        private readonly ProjectRepository $projects,
        private readonly SeriesRepository $series,
        private readonly PromptRepository $prompts,
        private readonly EpisodeAssemblyRepository $assemblies,
        private readonly ReadableMediaFile $files,
    ) {}

    public function run(EpisodeRevision $revision, AssemblyManifestData $data): EpisodeAssembly
    {
        $this->episodeRevisions->forAssembly($revision);
        $episode = $revision->episode ?? throw new LogicException('Missing episode.');
        $series = $episode->series ?? throw new LogicException('Missing series.');
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots)->values();

        if ($shots->isEmpty() || $shots->count() !== count($data->shots) || count($data->shots) > 100) {
            throw ValidationException::withMessages(['shots' => 'Select exactly one ready take for every screenplay shot.']);
        }

        $prompts = $this->prompts->assemblySelection($data);
        $manifestShots = [];
        $selectedMedia = [];
        $requiresAudioReview = false;

        foreach ($data->shots as $position => $selection) {
            $shot = $shots->get($position);

            if ($shot === null) {
                throw ValidationException::withMessages(['shots' => 'Supply selected takes as an ordered list.']);
            }

            $prompt = $prompts->get($selection->prompt_id);
            $media = $prompt?->getFirstMedia(Prompt::SHOT_VIDEO);
            $end = $selection->trim_end_ms ?? $shot->duration_ms;

            if ($prompt === null || ! $prompt->generated || $prompt->shot_id !== $shot->id
                || $prompt->project_id !== $series->project_id || $media === null
                || ! in_array($media->disk, ['local', 'public', 's3'], true)
                || $selection->trim_start_ms < 0
                || $end > $shot->duration_ms || $end - $selection->trim_start_ms < 1
                || data_get($prompt->input_snapshot, 'context_hash') !== $revision->context_hash
                || data_get($prompt->input_snapshot, 'specification_version') !== data_get($revision->context_snapshot, 'specification_version')
                || data_get($prompt->input_snapshot, 'continuity_version') !== $revision->base_continuity_version) {
                throw ValidationException::withMessages(['shots.' . $position => 'Select a ready, current take in screenplay order and a valid trim of at least 1 ms.']);
            }

            try {
                $checksum = $this->files->checksum($media);
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['shots.' . $position => 'A selected take is unavailable.']);
            }

            $recorded = $media->getCustomProperty('checksum');

            if ($recorded !== null && $recorded !== $checksum) {
                throw ValidationException::withMessages(['shots.' . $position => 'A selected take has changed.']);
            }

            $pinnedDirection = $prompt->input_snapshot['direction'] ?? null;
            $direction = is_array($pinnedDirection) ? $pinnedDirection : $shot->direction()?->snapshot();
            $cues = data_get($prompt->input_snapshot, 'direction.cues', []);
            $directionCues = $direction['cues'] ?? [];
            $characters = $prompt->input_snapshot['characters'] ?? [];
            $hasVoiceSample = collect(is_array($characters) ? $characters : [])->contains(fn(mixed $character): bool => data_get($character, 'voice_sample.media_id') !== null);
            $hasTimedDialogue = collect($shot->dialogue)->contains(fn(array $line): bool => isset($line['start_ms']));
            $requiresAudioReview = $requiresAudioReview || $hasVoiceSample || $hasTimedDialogue || ($direction !== null && ($shot->dialogue !== [] || collect(is_array($directionCues) ? $directionCues : [])->contains('kind', ShotCueKind::SOUND->value)));

            $requiresDialogue = collect($shot->dialogue)->contains(fn(array $line): bool => ($line['start_ms'] ?? 0) >= $selection->trim_start_ms
                && ($line['end_ms'] ?? $shot->duration_ms) <= $end);
            $track = $prompt->input_snapshot['dialogue_track'] ?? null;

            $offset = $selection->dialogue_offset_ms;
            $hasTrack = is_array($track) && is_int($track['media_id'] ?? null) && is_int($track['duration_ms'] ?? null);

            if ($offset !== 0 && (! $hasTrack || $offset >= $end || $offset + $track['duration_ms'] <= $selection->trim_start_ms)) {
                throw ValidationException::withMessages(['shots.' . $position . '.dialogue_offset_ms' => 'Укажите сдвиг, при котором закреплённая реплика попадает в выбранный интервал.']);
            }

            if ($hasTrack) {
                $cues = [...(is_array($cues) ? $cues : []), ['kind' => ShotCueKind::SOUND->value, 'start_ms' => $offset, 'end_ms' => $offset + $track['duration_ms'],
                    'asset_id' => $track['media_id'], 'text' => 'Approved dialogue track']];
                $requiresDialogue = false;
                $requiresAudioReview = true;
            }
            $selectedMedia[] = $media->id;
            $manifestShots[] = [
                'shot_id' => $shot->id,
                'prompt_id' => $prompt->id,
                'media_id' => $media->id,
                'checksum' => $checksum,
                'trim_start_ms' => $selection->trim_start_ms,
                ...($offset === 0 ? [] : ['dialogue_offset_ms' => $offset]),
                'trim_end_ms' => $end,
                'duration_ms' => $end - $selection->trim_start_ms,
                ...($direction === null && ! $hasTrack ? [] : [
                    'cues' => $cues,
                    ...($hasTrack ? ['replace_source_audio' => true] : []),
                    'assets' => $prompt->input_snapshot['series_assets'] ?? [],
                    'series_id' => $series->id,
                ]),
                ...($requiresDialogue ? ['requires_dialogue' => true] : []),
                'mute_audio' => data_get($prompt->input_snapshot, 'audio_mode') === SeriesAudioMode::SILENT->value,
            ];
        }

        $sourceIds = $prompts->pluck('input_snapshot.source_media_id')->filter(static fn(mixed $id): bool => is_int($id))->values()->all();
        $sources = $this->media->byIds($sourceIds);

        foreach ($data->shots as $position => $selection) {
            $prompt = $prompts->get($selection->prompt_id);
            $sourceId = data_get($prompt?->input_snapshot, 'source_media_id');
            $source = is_int($sourceId) ? $sources->get($sourceId) : null;

            if ($source?->model_type === new Prompt()->getMorphClass() && ! in_array($source->id, $selectedMedia, true)) {
                throw ValidationException::withMessages(['shots.' . $position => 'This take continues a different take. Select a compatible continuation or regenerate it.']);
            }
        }

        $manifest = [
            'schema_version' => 1,
            'shots' => $manifestShots,
            ...($requiresAudioReview ? ['requires_audio_review' => true] : []),
            'duration_ms' => array_sum(array_column($manifestShots, 'duration_ms')),
        ];
        $hash = hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($revision, $episode, $series, $manifest, $hash, $data): EpisodeAssembly {
            $project = $this->projects->findLockedOrFail($series->project_id);

            if (! $project->is_active) {
                throw ValidationException::withMessages(['project' => 'Enable this project before building a montage.']);
            }

            $series = $this->series->findLockedOrFail($series->id);
            $episode = $this->episodes->findLockedOrFail($episode->id);
            $revision = $this->episodeRevisions->findOrFail($revision->id);

            $existing = $this->assemblies->matchingManifest($revision, $hash);

            if ($existing?->status === AssemblyStatus::ACCEPTED && $episode->accepted_assembly_id === $existing->id) {
                return $existing;
            }

            if ($series->archived_at !== null || $episode->current_revision_id !== $revision->id
                || $revision->status !== RevisionStatus::APPROVED
                || $revision->base_continuity_version !== $series->continuity_version
                || data_get($revision->context_snapshot, 'specification_version') !== $series->specification_version) {
                throw ValidationException::withMessages(['revision' => 'Assemble the current approved screenplay with an up-to-date story context.']);
            }

            if ($existing instanceof EpisodeAssembly) {
                return $existing;
            }

            if ($data->base_assembly_id !== null && $data->base_assembly_id !== $this->assemblies->latestUsableId($revision)) {
                throw ValidationException::withMessages(['base_assembly_id' => 'В другой вкладке сохранён новый монтаж. Сверьте изменения перед сборкой.']);
            }

            $series->setRelation('project', $project);
            $episode->setRelation('series', $series);
            $revision->setRelation('episode', $episode);

            return $this->assemblies->queueManifest($revision, $manifest, $hash);
        });
    }
}
