<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\VideoInputMode;
use App\Enums\VideoModel;
use App\Support\Integrations\Payload;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

/** Параметры фиксируются до внешней отправки и сохраняются вместе с дублем. */
class VideoGenerationRequestData extends Data
{
    /**
     * @param list<string> $referenceImageUrls
     * @param list<string> $referenceVideoUrls
     * @param list<AudioReferenceData> $audioReferences
     */
    public function __construct(
        public string $prompt,
        public int $duration,
        public string $model,
        public VideoInputMode $mode = VideoInputMode::FIRST_FRAME,
        public ?string $firstFrameUrl = null,
        public ?string $lastFrameUrl = null,
        public array $referenceImageUrls = [],
        public ?string $sourceVideoUrl = null,
        public string $resolution = '480p',
        public string $aspectRatio = 'adaptive',
        public bool $returnLastFrame = true,
        public bool $generateAudio = true,
        public array $audioReferences = [],
        public array $referenceVideoUrls = [],
        public ?string $submissionKey = null,
    ) {}

    /**
     * @param array<string, mixed> $snapshot
     * @param list<string> $images
     * @param list<AudioReferenceData> $audio
     * @param list<string> $videos
     */
    public static function forShot(array $snapshot, string $imageUrl, array $images, array $audio, array $videos, ?string $submissionKey = null, ?string $lastFrameUrl = null): self
    {
        $configuration = $snapshot['video'] ?? null;

        if (! is_array($configuration) || ! is_int($configuration['duration'] ?? null)) {
            throw new InvalidArgumentException('The pinned video configuration is invalid.');
        }

        $hasReferences = $images !== [] || $audio !== [] || $videos !== [] || ($configuration['model'] ?? null) === VideoModel::LOOPLING_MAGI->value;

        return new self(
            prompt: Payload::string($snapshot['video_prompt'] ?? null, 'video_prompt'),
            duration: $configuration['duration'],
            model: Payload::string($configuration['model'] ?? null, 'model'),
            mode: $hasReferences ? VideoInputMode::REFERENCES : VideoInputMode::FIRST_FRAME,
            firstFrameUrl: $hasReferences ? null : $imageUrl,
            lastFrameUrl: $lastFrameUrl,
            referenceImageUrls: $hasReferences ? [$imageUrl, ...$images] : [],
            resolution: Payload::string($configuration['resolution'] ?? null, 'resolution'),
            aspectRatio: Payload::string($configuration['aspect_ratio'] ?? null, 'aspect_ratio'),
            returnLastFrame: ($configuration['return_last_frame'] ?? null) === true,
            generateAudio: ($configuration['generate_audio'] ?? null) === true,
            audioReferences: $audio,
            referenceVideoUrls: $videos,
            submissionKey: $submissionKey,
        );
    }

    public function assertValid(): void
    {
        if (trim($this->prompt) === '' || trim($this->model) === '' || $this->duration < 1) {
            throw new InvalidArgumentException('Video prompt, model and positive duration are required.');
        }

        $hasFirstFrame = $this->firstFrameUrl !== null && trim($this->firstFrameUrl) !== '';
        $hasSourceVideo = $this->sourceVideoUrl !== null && trim($this->sourceVideoUrl) !== '';

        $valid = match ($this->mode) {
            VideoInputMode::FIRST_FRAME => $hasFirstFrame && $this->referenceImageUrls === [] && $this->sourceVideoUrl === null,
            VideoInputMode::REFERENCES => $this->firstFrameUrl === null && $this->lastFrameUrl === null
                && ($this->referenceImageUrls !== [] || $this->referenceVideoUrls !== []) && $this->sourceVideoUrl === null,
            VideoInputMode::EXTEND => $hasSourceVideo && $this->firstFrameUrl === null && $this->lastFrameUrl === null,
        };

        if (($this->referenceVideoUrls !== [] && $this->mode !== VideoInputMode::REFERENCES) || ($this->audioReferences !== [] && ($this->mode !== VideoInputMode::REFERENCES || ! $this->generateAudio)) || ! $valid || ($this->lastFrameUrl !== null && trim($this->lastFrameUrl) === '')
            || collect($this->audioReferences)->contains(static fn(AudioReferenceData $audio): bool => trim($audio->url) === '')
            || collect($this->referenceImageUrls)->contains(fn(string $url): bool => trim($url) === '')) {
            throw new InvalidArgumentException('Video inputs do not match the selected generation mode.');
        }
    }
}
