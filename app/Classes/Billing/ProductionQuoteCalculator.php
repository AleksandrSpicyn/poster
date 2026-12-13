<?php

declare(strict_types=1);

namespace App\Classes\Billing;

use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Data\Billing\ProductionQuoteData;
use App\Enums\SeriesAudioMode;
use App\Enums\VideoModel;
use App\Enums\VideoResolution;
use App\Models\EpisodeRevision;
use App\Models\Series;
use App\Repositories\ProductionBudgetRepository;
use App\Settings\GeneralSettings;
use App\Tasks\Shots\PrepareShotVideoSettings;
use Illuminate\Validation\ValidationException;

final readonly class ProductionQuoteCalculator
{
    public function __construct(private VideoGeneratorFactory $generators, private GeneralSettings $settings, private ProductionBudgetRepository $budgets, private PrepareShotVideoSettings $shotSettings) {}

    public function calculate(?Series $series, ?EpisodeRevision $revision): ProductionQuoteData
    {
        $specification = $revision?->effectiveSpecification($series->specification ?? []) ?? $series?->specification;
        $duration = $series instanceof Series ? $specification['shot_duration_seconds'] ?? 15 : ($this->settings->duration);
        $audio = $specification['audio_mode'] ?? SeriesAudioMode::NATIVE->value;
        $model = VideoModel::fromSpecification($specification);
        $provider = $this->generators->primary($model);
        $caps = $this->generators->seriesCapabilities($model);
        $video = [
            'provider' => $provider->value,
            'model' => $caps->model,
            'resolution' => VideoResolution::fromSpecification($specification)->value ?? $caps->defaultResolution,
            'aspect_ratio' => $caps->defaultAspectRatio,
            'generate_audio' => $audio === SeriesAudioMode::NATIVE->value && $caps->supportsAudioGeneration,
            'duration' => $duration,
        ];

        if (! $revision instanceof EpisodeRevision && PilotShotQuote::seconds($video) === null) {
            throw ValidationException::withMessages(['video' => 'Выберите поддерживаемую модель Seedance Mini или Loopling, вертикальный кадр и нативный звук.']);
        }

        $shots = [];
        $shotVideos = [];

        if ($revision instanceof EpisodeRevision) {
            foreach ($this->budgets->unproducedShots($revision) as $shot) {
                $shotVideo = $this->shotSettings->run($shot)->videoSnapshot();
                $seconds = PilotShotQuote::seconds($shotVideo);

                if ($seconds === null || $shot->duration_ms !== $seconds * 1000) {
                    throw ValidationException::withMessages(['video' => 'Параметры кадра не входят в оплачиваемый пресет.']);
                }

                $shots[$shot->id] = $seconds;
                $shotVideos[$shot->id] = $shotVideo;
            }
        }

        $seconds = $revision instanceof EpisodeRevision ? array_sum($shots) : ($series instanceof Series ? $specification['episode_duration_seconds'] ?? 15 : ($this->settings->duration));

        if (! is_int($seconds) || $seconds < 0) {
            throw ValidationException::withMessages(['balance' => 'Проверьте длительность эпизода.']);
        }

        return new ProductionQuoteData($seconds, $shots, $video, $revision?->id, $shotVideos);
    }
}
