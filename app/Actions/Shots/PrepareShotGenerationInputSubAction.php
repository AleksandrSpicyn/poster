<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\VideoGenerator\Loopling\Loopling;
use App\Enums\VideoProvider;
use App\Models\Shot;
use App\Models\User;
use App\Support\Integrations\Payload;
use App\Tasks\Shots\PinShotAnimatic;
use App\Tasks\Shots\PrepareShotCharacters;
use App\Tasks\Shots\PrepareShotContinuation;
use App\Tasks\Shots\PrepareShotGenerationInput;
use App\Tasks\Shots\PrepareShotVideoSettings;
use App\Tasks\Shots\ResolvePlannedShotState;
use Illuminate\Validation\ValidationException;

readonly class PrepareShotGenerationInputSubAction
{
    public function __construct(
        private PrepareShotVideoSettings $video,
        private PinShotAnimatic $animatics,
        private ResolvePlannedShotState $continuity,
        private PrepareShotCharacters $characters,
        private PrepareShotContinuation $continuation,
        private PrepareShotGenerationInput $snapshot,
    ) {}

    /** @return array<string, mixed> */
    public function run(Shot $shot, ?User $actor, ?int $sourcePromptId, ?int $animaticId = null): array
    {
        $snapshot = $this->estimate($shot, $actor, $sourcePromptId, $animaticId);

        if (is_array($snapshot['preparation_errors'] ?? null)) {
            throw ValidationException::withMessages($snapshot['preparation_errors']);
        }

        return $snapshot;
    }

    /** @return array<string, mixed> */
    public function estimate(Shot $shot, ?User $actor, ?int $sourcePromptId, ?int $animaticId = null): array
    {
        $state = $this->continuity->run($shot);
        $video = $this->video->run($shot);
        $characters = $this->characters->run($shot);
        $source = $this->continuation->run($shot, $sourcePromptId);

        $snapshot = $this->snapshot->run($shot, $actor, $video, $characters, $source);

        if ($state->before !== [] || $state->after !== []) {
            $snapshot['planned_state'] = $state->toArray();
            $opening = json_encode($state->before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $ending = json_encode($state->after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $snapshot['image_prompt'] = Payload::string($snapshot['image_prompt'], 'image_prompt') . "\nOpening continuity: $opening";
            $snapshot['video_prompt'] = Payload::string($snapshot['video_prompt'], 'video_prompt') . "\nContinuity at start: $opening\nContinuity at end: $ending";
        }

        $inputMs = null;

        if ($animaticId !== null) {
            if (isset($snapshot['last_frame'])) {
                throw ValidationException::withMessages(['animatic_id' => 'Аниматик и режим первого и последнего кадров несовместимы.']);
            }

            if ($video->capabilities->maxReferenceVideoSeconds < 1) {
                throw ValidationException::withMessages(['animatic_id' => 'Выбранная модель не принимает видеоаниматик.']);
            }

            $series = $shot->scene?->episodeRevision?->episode->series ?? throw ValidationException::withMessages(['shot' => 'Сериал недоступен.']);
            $animatic = $this->animatics->run($series, $animaticId, $video->capabilities->maxReferenceVideoSeconds);
            $snapshot['animatic'] = $animatic;
            $pins = (array) ($snapshot['pinned_media_ids'] ?? []);

            if (! in_array($animaticId, $pins, true)) {
                $snapshot['pinned_media_ids'] = [...$pins, $animaticId];
            }
            $inputMs = $animatic['duration_ms'];
            $snapshot['video_prompt'] = Payload::string($snapshot['video_prompt'], 'video_prompt') . "\nUse Video 1 for motion, timing and camera blocking.";
        }

        if ($video->provider === VideoProvider::LOOPLING) {
            $snapshot['loopling_quote'] = LooplingQuote::forClip($video->capabilities->model, $video->resolution, $video->duration, $inputMs);

            $length = mb_strlen(Payload::string($snapshot['video_prompt'], 'video_prompt'));
            $limit = Loopling::promptLimit($video->capabilities->model);

            if ($length > $limit) {
                $snapshot['preparation_errors'] = ['video' => ["Текст для Loopling содержит $length символов при лимите $limit."]];
            }
        }

        return $snapshot;
    }
}
