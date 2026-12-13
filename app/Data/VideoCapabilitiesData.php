<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\VideoInputMode;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

class VideoCapabilitiesData extends Data
{
    /**
     * @param list<VideoInputMode> $modes
     * @param list<string> $resolutions
     * @param list<string> $aspectRatios
     * @param list<array{resolution:string,maxSeconds:int}> $durationLimits
     * @param list<string> $lastFrameResolutions
     * @param list<int> $durations
     */
    public function __construct(
        public string $model,
        public array $modes,
        public int $minDuration,
        public int $maxDuration,
        public array $resolutions,
        public string $defaultResolution,
        public string $defaultAspectRatio = 'adaptive',
        public array $aspectRatios = ['adaptive'],
        public int $maxReferenceImages = 0,
        public bool $supportsLastFrame = false,
        public bool $supportsReturnLastFrame = false,
        public bool $supportsAudioGeneration = false,
        public array $durations = [],
        public int $maxAudioReferences = 0,
        public int $maxReferenceAudioMs = 0,
        public int $maxReferenceVideos = 0,
        public bool $requiresAudio = false,
        public array $lastFrameResolutions = [],
        public array $durationLimits = [],
        public int $maxReferenceVideoSeconds = 0,
    ) {}

    public function allowsLastFrame(string $resolution): bool
    {
        return $this->supportsLastFrame && ($this->lastFrameResolutions === [] || in_array($resolution, $this->lastFrameResolutions, true));
    }

    public function assertSupports(VideoGenerationRequestData $request): void
    {
        $request->assertValid();
        $this->assertAudioDurations(array_map(static fn(AudioReferenceData $audio): int => $audio->durationMs, $request->audioReferences));

        $resolutionLimit = array_column($this->durationLimits, 'maxSeconds', 'resolution')[$request->resolution] ?? $this->maxDuration;

        if ($request->model !== $this->model || ! in_array($request->mode, $this->modes, true)
            || $request->duration < $this->minDuration || $request->duration > $resolutionLimit
            || ($this->durations !== [] && ! in_array($request->duration, $this->durations, true))
            || ! in_array($request->resolution, $this->resolutions, true)
            || ! in_array($request->aspectRatio, $this->aspectRatios, true)
            || count($request->referenceVideoUrls) > $this->maxReferenceVideos
            || ($this->requiresAudio && ! $request->generateAudio)
            || count($request->referenceImageUrls) > $this->maxReferenceImages
            || ($request->lastFrameUrl !== null && ! $this->allowsLastFrame($request->resolution))
            || ($request->returnLastFrame && ! $this->supportsReturnLastFrame)
            || ($request->generateAudio && ! $this->supportsAudioGeneration)) {
            throw new InvalidArgumentException('The video model does not support the requested generation parameters.');
        }
    }

    /**
     * @param list<int> $durationsMs
     * @return list<int>
     */
    public function audioExcerptDurations(array $durationsMs): array
    {
        $sorted = $durationsMs;
        asort($sorted);
        $budget = $this->maxReferenceAudioMs;
        $remaining = count($sorted);
        $excerpts = $durationsMs;

        // Allocate short samples first so unused time stays available to longer voices.
        foreach ($sorted as $index => $duration) {
            $excerpts[$index] = min($duration, 15000, intdiv($budget, $remaining));
            $budget -= $excerpts[$index];
            $remaining--;
        }

        $excerpts = array_values($excerpts);
        $this->assertAudioDurations($excerpts);

        return $excerpts;
    }

    /** @param list<int> $durationsMs */
    public function assertAudioDurations(array $durationsMs): void
    {
        if (count($durationsMs) > $this->maxAudioReferences || array_sum($durationsMs) > $this->maxReferenceAudioMs
            || ($durationsMs !== [] && min($durationsMs) < 2000)) {
            throw new InvalidArgumentException('Образцы голосов превышают возможности выбранной модели. Допустимо записей: ' . $this->maxAudioReferences . ', суммарно секунд: ' . ($this->maxReferenceAudioMs / 1000) . '.');
        }
    }
}
