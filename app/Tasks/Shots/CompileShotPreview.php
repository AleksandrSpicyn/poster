<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Data\AudioReferenceData;
use App\Data\VideoGenerationRequestData;
use App\Enums\VideoInputMode;
use App\Enums\VideoProvider;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class CompileShotPreview
{
    private const string OPENING_URL = 'https://media.invalid/opening-frame';

    /** Identify the opening input in the stored, sanitized adapter payload. */
    public static function openingMode(mixed $payload): ?VideoInputMode
    {
        if (! is_array($payload)) {
            return null;
        }

        foreach (['first_frame_url', 'first_frame_image', 'promptImage'] as $field) {
            if (($payload[$field] ?? null) === self::OPENING_URL) {
                return VideoInputMode::FIRST_FRAME;
            }
        }

        if (data_get($payload, 'reference_image_urls.0') === self::OPENING_URL) {
            return VideoInputMode::REFERENCES;
        }

        foreach ((array) ($payload['content'] ?? []) as $part) {
            if (data_get($part, 'image_url.url') === self::OPENING_URL) {
                return match (data_get($part, 'role')) {
                    'first_frame' => VideoInputMode::FIRST_FRAME,
                    'reference_image' => VideoInputMode::REFERENCES,
                    default => null,
                };
            }
        }

        return null;
    }

    public function __construct(private VideoGeneratorFactory $generators) {}

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function run(array $snapshot, ?VideoGenerationRequestData $submission = null): array
    {
        $video = $snapshot['video'] ?? null;
        $provider = is_array($video) && is_string($video['provider'] ?? null) ? VideoProvider::tryFrom($video['provider']) : null;

        if ($provider === null || ! is_string($video['model'] ?? null)) {
            throw ValidationException::withMessages(['video' => 'В снимке отсутствует модель или провайдер видео.']);
        }
        $driver = $this->generators->make($provider);
        $root = 'https://media.invalid';

        try {
            $images = [];

            foreach ($this->rows($snapshot['video_references'] ?? []) as $pin) {
                $images[] = $this->mediaUrl('images', $pin);
            }
            $lengths = [];
            $voiceUrls = [];

            foreach ($this->rows($snapshot['characters'] ?? []) as $character) {
                $voice = $character['voice_sample'] ?? null;

                if ($voice === null) {
                    continue;
                }
                $voiceUrls[] = $this->mediaUrl('audio', $voice);

                if (! is_array($voice) || ! is_int($voice['duration_ms'] ?? null)) {
                    throw new InvalidArgumentException('В снимке отсутствует длительность образца голоса.');
                }
                $lengths[] = $voice['duration_ms'];
            }
            $videos = isset($snapshot['animatic']) ? [$this->mediaUrl('video', $snapshot['animatic'])] : [];
            $durations = $submission instanceof VideoGenerationRequestData ? array_map(static fn(AudioReferenceData $reference): int => $reference->durationMs, $submission->audioReferences)
                : $driver->capabilities($video['model'])->audioExcerptDurations($lengths);

            if (count($durations) !== count($voiceUrls)) {
                throw new InvalidArgumentException('Набор образцов голоса изменился.');
            }
            $audio = [];

            foreach ($durations as $index => $duration) {
                $audio[] = new AudioReferenceData($voiceUrls[$index] . '/' . $duration, $duration);
            }

            $lastUrl = isset($snapshot['last_frame']) ? $this->mediaUrl('images', $snapshot['last_frame']) : null;
            $request = VideoGenerationRequestData::forShot($snapshot, self::OPENING_URL, $images, $audio, $videos, lastFrameUrl: $lastUrl);

            if ($submission instanceof VideoGenerationRequestData) {
                $actual = clone $submission;
                $actual->firstFrameUrl = $request->firstFrameUrl;
                $actual->lastFrameUrl = $lastUrl;
                $actual->referenceImageUrls = $request->referenceImageUrls;
                $actual->referenceVideoUrls = $videos;
                $actual->audioReferences = $audio;
                $request = $actual;
            }

            return $driver->payload($request);
        } catch (InvalidArgumentException|UnexpectedValueException $exception) {
            throw ValidationException::withMessages(['video' => $exception->getMessage()]);
        }
    }

    /** @return list<array<array-key, mixed>> */
    private function rows(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Некорректный список материалов в снимке дубля.');
        }

        $rows = [];

        foreach ($value as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Некорректная запись материала в снимке дубля.');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function mediaUrl(string $type, mixed $pin): string
    {
        if (! is_array($pin) || ! is_int($pin['media_id'] ?? null) || ! is_string($pin['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $pin['sha256']) !== 1) {
            throw new InvalidArgumentException('В снимке отсутствует идентификатор или SHA-256 материала.');
        }

        return "https://media.invalid/$type/{$pin['media_id']}/{$pin['sha256']}";
    }
}
