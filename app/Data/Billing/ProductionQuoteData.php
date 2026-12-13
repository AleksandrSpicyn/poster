<?php

declare(strict_types=1);

namespace App\Data\Billing;

final readonly class ProductionQuoteData
{
    /**
     * @param array<int, int> $shots
     * @param array<int, array<string, mixed>> $shotVideos
     * @param array<string, mixed> $video
     */
    public function __construct(public int $seconds, public array $shots, public array $video, public ?int $revisionId, public array $shotVideos = []) {}

    /** @return array{seconds: int, shots: array<int, int>, video: array<string, mixed>, shot_videos?: array<int, array<string, mixed>>} */
    public function reservationSnapshot(): array
    {
        return [
            'seconds' => $this->seconds,
            'shots' => $this->shots,
            'video' => $this->video,
            ...($this->shotVideos === [] ? [] : ['shot_videos' => $this->shotVideos]),
        ];
    }
}
