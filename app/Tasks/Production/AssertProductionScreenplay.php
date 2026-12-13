<?php

declare(strict_types=1);

namespace App\Tasks\Production;

use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Enums\VideoModel;
use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Repositories\EpisodeRevisionRepository;
use Illuminate\Validation\ValidationException;

readonly class AssertProductionScreenplay
{
    public function __construct(
        private VideoGeneratorFactory $generators,
        private EpisodeRevisionRepository $revisions,
    ) {}

    public function run(EpisodeRevision $revision): void
    {
        $this->revisions->withScreenplay($revision);
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots);
        $individual = $revision->context_snapshot['target_duration_seconds'] ?? null;
        $duration = $individual ?? data_get($revision->context_snapshot, 'specification.episode_duration_seconds');
        $specification = $revision->effectiveSpecification($revision->loadMissing('episode.series')->episode?->series->specification ?? []);
        $model = VideoModel::fromSpecification($specification);
        $capabilities = $this->generators->seriesCapabilities($model);

        if (! is_int($duration) || $shots->isEmpty() || $shots->sum('duration_ms') !== $duration * 1000) {
            throw ValidationException::withMessages(['screenplay' => 'The automatic screenplay must match the configured episode duration exactly. Review the draft.']);
        }

        $target = data_get($revision->context_snapshot, 'specification.shot_duration_seconds');

        if ($individual === null && is_int($target) && $target > 0 && $duration % $target === 0 && $target >= $capabilities->minDuration && $target <= $capabilities->maxDuration
            && ($capabilities->durations === [] || in_array($target, $capabilities->durations, true))
            && $shots->contains(fn($shot): bool => $shot->duration_ms !== $target * 1000)) {
            throw ValidationException::withMessages(['screenplay' => 'Use the configured generation length for each shot of this episode.']);
        }

        foreach ($shots as $shot) {
            $direction = $shot->direction();
            $capabilities = $this->generators->seriesCapabilities($direction->video_model ?? $model);
            $seconds = intdiv($shot->duration_ms, 1000);

            if ($shot->duration_ms % 1000 !== 0 || $seconds < $capabilities->minDuration || $seconds > $capabilities->maxDuration
                || ($capabilities->durations !== [] && ! in_array($seconds, $capabilities->durations, true))
                || ($shot->dialogue !== [] && ! $capabilities->supportsAudioGeneration && $direction?->dialogue_track_asset_id === null)) {
                throw ValidationException::withMessages(['screenplay' => 'A screenplay shot is incompatible with the video model. Review the draft before generating media.']);
            }
        }
    }
}
