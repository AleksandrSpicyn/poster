<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Data\Shots\ShotVideoSettingsData;
use App\Data\VideoGenerationRequestData;
use App\Enums\SeriesAudioMode;
use App\Enums\VideoInputMode;
use App\Enums\VideoModel;
use App\Enums\VideoProvider;
use App\Enums\VideoResolution;
use App\Models\Shot;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

readonly class PrepareShotVideoSettings
{
    public function __construct(private VideoGeneratorFactory $generators) {}

    public function run(Shot $shot): ShotVideoSettingsData
    {
        $scene = $shot->scene ?? throw new RuntimeException('Shot scene is missing.');
        $revision = $scene->episodeRevision ?? throw new RuntimeException('Shot screenplay is missing.');
        $episode = $revision->episode ?? throw new RuntimeException('Shot episode is missing.');
        $series = $episode->series ?? throw new RuntimeException('Shot series is missing.');
        $specification = $revision->effectiveSpecification($series->specification ?? []);
        $direction = $shot->direction();
        $model = $direction->video_model ?? VideoModel::fromSpecification($specification);
        $provider = $this->generators->primary($model);
        $capabilities = $this->generators->seriesCapabilities($model);
        $duration = intdiv($shot->duration_ms, 1000);

        if ($provider === VideoProvider::LOOPLING && $duration * 1000 !== $shot->duration_ms) {
            throw ValidationException::withMessages(['duration_ms' => 'Loopling поддерживает длительность в целых секундах.']);
        }

        $hasDialogue = $shot->dialogue !== [];
        $audioModeValue = $specification['audio_mode'] ?? SeriesAudioMode::NATIVE->value;
        $audioMode = is_string($audioModeValue) ? SeriesAudioMode::tryFrom($audioModeValue) : null;

        if ($audioMode === null) {
            throw ValidationException::withMessages(['audio_mode' => 'Select a supported sound mode in the series brief.']);
        }

        if ($audioMode === SeriesAudioMode::SILENT && $hasDialogue) {
            throw ValidationException::withMessages(['dialogue' => 'Silent series cannot contain dialogue.']);
        }

        $generateAudio = $audioMode === SeriesAudioMode::NATIVE && $capabilities->supportsAudioGeneration;

        if ($hasDialogue && ! $capabilities->supportsAudioGeneration && $direction?->dialogue_track_asset_id === null) {
            throw ValidationException::withMessages(['dialogue' => 'This video model cannot generate dialogue. Select a model with native audio.']);
        }

        $resolution = ($direction->video_resolution ?? VideoResolution::fromSpecification($specification))->value ?? $capabilities->defaultResolution;

        $usesFirstFrame = in_array(VideoInputMode::FIRST_FRAME, $capabilities->modes, true);

        try {
            $capabilities->assertSupports(new VideoGenerationRequestData(
                prompt: $shot->action,
                duration: $duration,
                model: $capabilities->model,
                mode: $usesFirstFrame ? VideoInputMode::FIRST_FRAME : VideoInputMode::REFERENCES,
                firstFrameUrl: $usesFirstFrame ? 'pending-private-frame' : null,
                referenceImageUrls: $usesFirstFrame ? [] : ['pending-private-frame'],
                resolution: $resolution,
                aspectRatio: $capabilities->defaultAspectRatio,
                returnLastFrame: $capabilities->supportsReturnLastFrame,
                generateAudio: $generateAudio,
            ));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['generation' => 'The configured video model does not support this shot duration, resolution or audio mode.']);
        }

        return new ShotVideoSettingsData($provider, $capabilities, $duration, $audioMode, $generateAudio, $resolution);
    }
}
