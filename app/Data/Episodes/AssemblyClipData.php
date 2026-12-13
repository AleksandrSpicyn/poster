<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use RuntimeException;
use Spatie\LaravelData\Data;

class AssemblyClipData extends Data
{
    /**
     * @param list<ShotCueData> $cues
     * @param array<array-key, mixed> $assets
     */
    public function __construct(
        public readonly int $mediaId,
        public readonly int $promptId,
        public readonly string $checksum,
        public readonly int $trimStartMs,
        public readonly int $trimEndMs,
        public readonly int $durationMs,
        public readonly bool $muteAudio,
        public readonly array $cues = [],
        public readonly array $assets = [],
        public readonly ?int $seriesId = null,
        public readonly bool $requiresDialogue = false,
        public readonly bool $replaceSourceAudio = false,
    ) {}

    public static function fromSnapshot(mixed $shot): self
    {
        if (! is_array($shot) || ! is_int($shot['media_id'] ?? null) || ! is_int($shot['prompt_id'] ?? null)
            || ! is_string($shot['checksum'] ?? null) || ! is_int($shot['trim_start_ms'] ?? null)
            || ! is_int($shot['trim_end_ms'] ?? null) || ! is_int($shot['duration_ms'] ?? null)
            || (array_key_exists('mute_audio', $shot) && ! is_bool($shot['mute_audio']))
            || $shot['trim_start_ms'] < 0 || $shot['duration_ms'] < 1
            || $shot['trim_end_ms'] - $shot['trim_start_ms'] !== $shot['duration_ms']) {
            throw new RuntimeException('The assembly manifest contains an invalid trim or media reference.');
        }

        return new self(
            $shot['media_id'],
            $shot['prompt_id'],
            $shot['checksum'],
            $shot['trim_start_ms'],
            $shot['trim_end_ms'],
            $shot['duration_ms'],
            $shot['mute_audio'] ?? false,
            array_values(array_map(ShotCueData::from(...), is_array($shot['cues'] ?? null) ? $shot['cues'] : [])),
            is_array($shot['assets'] ?? null) ? $shot['assets'] : [],
            is_int($shot['series_id'] ?? null) ? $shot['series_id'] : null,
            ($shot['requires_dialogue'] ?? false) === true,
            ($shot['replace_source_audio'] ?? false) === true,
        );
    }
}
