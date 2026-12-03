<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Enums\VideoModel;
use App\Enums\VideoProvider;
use App\Models\Shot;
use App\Models\User;
use App\Support\Integrations\Payload;
use App\Tasks\Shots\PinShotAnimatic;
use App\Tasks\Shots\PrepareShotCharacters;
use App\Tasks\Shots\PrepareShotContinuation;
use App\Tasks\Shots\PrepareShotGenerationInput;
use App\Tasks\Shots\PrepareShotVideoSettings;
use Illuminate\Validation\ValidationException;

readonly class PrepareShotGenerationInputSubAction
{
    public function __construct(
        private PrepareShotVideoSettings $video,
        private PinShotAnimatic $animatics,
        private PrepareShotCharacters $characters,
        private PrepareShotContinuation $continuation,
        private PrepareShotGenerationInput $snapshot,
    ) {}

    /** @return array<string, mixed> */
    public function run(Shot $shot, User $actor, ?int $sourcePromptId, ?int $animaticId = null): array
    {
        $video = $this->video->run($shot);
        $characters = $this->characters->run($shot);
        $source = $this->continuation->run($shot, $sourcePromptId);

        $snapshot = $this->snapshot->run($shot, $actor, $video, $characters, $source);
        $inputMs = null;

        if ($animaticId !== null) {
            if ($video->capabilities->model !== VideoModel::LOOPLING_FLASH->value) {
                throw ValidationException::withMessages(['animatic_id' => 'Аниматик доступен для Loopling · Seedance 2.5 Flash.']);
            }

            $series = $shot->scene?->episodeRevision?->episode->series ?? throw ValidationException::withMessages(['shot' => 'Сериал недоступен.']);
            $animatic = $this->animatics->run($series, $animaticId);
            $snapshot['animatic'] = $animatic;
            $inputMs = $animatic['duration_ms'];
            $snapshot['video_prompt'] = Payload::string($snapshot['video_prompt'], 'video_prompt') . "\nUse Video 1 for motion, timing and camera blocking.";
        }

        if ($video->provider === VideoProvider::LOOPLING) {
            $snapshot['loopling_quote'] = LooplingQuote::forClip($video->capabilities->model, $video->resolution, $video->duration, $inputMs);

            if (mb_strlen(Payload::string($snapshot['video_prompt'], 'video_prompt')) > ($video->capabilities->model === VideoModel::LOOPLING_MAGI->value ? 15000 : 4000)) {
                throw ValidationException::withMessages(['video' => 'Сократите текст кадра до лимита видеомодели Loopling.']);
            }
        }

        return $snapshot;
    }
}
