<?php

declare(strict_types=1);

namespace App\Classes\Story;

use App\Data\Shots\TakeIntervalData;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Files\LocalImage;
use RuntimeException;

final class InspectionFrames
{
    /** @return array<int, LocalImage> Images indexed by source time in milliseconds. */
    public static function sample(string $source, int $duration, string $workspace, int $count, ?int $plannedTime = null, int $referenceCount = 0, bool $exactTimes = false, ?TakeIntervalData $window = null, ?int $transitionMs = null): array
    {
        $limit = 10 - max(0, min(2, $referenceCount));
        $count = max(2, min($limit, $count));
        $times = [];

        for ($index = 0; $index < $count; $index++) {
            $times[] = (int) round(max(0, $duration - 100) * $index / ($count - 1));
        }

        if ($plannedTime !== null && $plannedTime > 0 && $plannedTime < $duration && ! in_array($plannedTime, $times, true)) {
            if (count($times) === $limit) {
                $interior = array_slice($times, 1, -1, true);
                $distances = array_map(static fn(int $time): int => abs($time - $plannedTime), $interior);
                asort($distances);
                unset($times[array_key_first($distances)]);
            }

            $times[] = $plannedTime;
            sort($times);
        }

        if ($window !== null) {
            if ($window->start_ms < 0 || $window->start_ms >= $window->end_ms || $window->end_ms > $duration) {
                throw ValidationException::withMessages(['inspection_window' => 'Интервал проверки должен находиться в пределах видео.']);
            }

            $times = [0, $duration - 1];

            if ($plannedTime !== null && $plannedTime > 0 && $plannedTime < $duration) {
                $times[] = $plannedTime;
            }

            $available = $limit - count($times);
            $end = min($window->end_ms, $duration - 1);

            for ($index = 0; $index < $available; $index++) {
                $times[] = $window->start_ms + (int) round(($end - $window->start_ms) * $index / ($available - 1));
            }

            $times = array_unique($times);
            sort($times);
        }

        if ($window === null && $transitionMs !== null && $transitionMs > 0 && $transitionMs + 1 < $duration) {
            // Detector times are rounded to milliseconds. Bracket the cut without sacrificing the opening, planned pose or ending.
            $pair = [$transitionMs - 1, $transitionMs + 1];
            $missing = array_diff($pair, $times);
            $replaceable = array_diff(array_slice($times, 1, -1), $pair, [$plannedTime]);

            if (count($replaceable) >= count($missing)) {
                usort($replaceable, static fn(int $a, int $b): int => abs($a - $transitionMs) <=> abs($b - $transitionMs));
                $times = [...array_diff($times, array_slice($replaceable, 0, count($missing))), ...$missing];
                sort($times);
            }
        }

        $frameIndices = $exactTimes || $plannedTime !== null || $window !== null ? self::framesAt($source, $times) : [];
        $frames = [];

        foreach ($times as $index => $timeMs) {
            $frameIndex = $frameIndices[$timeMs] ?? null;

            $time = number_format($timeMs / 1000, 3, '.', '');
            $path = $workspace . '/frame-' . $index . '.jpg';
            $result = Process::timeout(30)->run([
                'ffmpeg',
                '-v',
                'error',
                '-nostdin',
                '-y',
                '-protocol_whitelist',
                'file,pipe',
                ...($frameIndex !== null ? [] : ['-ss', $time]),
                '-i',
                $source,
                '-map',
                '0:v:0',
                '-frames:v',
                '1',
                '-vf',
                $frameIndex !== null ? "select=eq(n\\,$frameIndex),scale=384:-2" : 'scale=384:-2',
                '-threads',
                '1',
                '-q:v',
                '3',
                $path,
            ]);

            if (! $result->successful() || ! File::isFile($path) || @getimagesize($path) === false) {
                throw new RuntimeException('A montage frame could not be prepared for story inspection.');
            }

            $frames[$timeMs] = Image::fromPath($path)->as('Frame ' . ($index + 1) . ' at ' . $time . ' seconds');
        }

        return $frames;
    }

    /**
     * @param array<int, int> $times Sorted playback positions in milliseconds
     * @return array<int, int> Decoded frame index at each playback position
     */
    private static function framesAt(string $source, array $times): array
    {
        $probe = Process::timeout(30)->run([
            'ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-select_streams', 'v:0',
            '-show_entries', 'frame=best_effort_timestamp_time', '-of', 'json', $source,
        ]);
        $frames = data_get(json_decode($probe->output(), true), 'frames');
        $start = data_get($frames, '0.best_effort_timestamp_time');

        if (! $probe->successful() || ! is_array($frames) || ! array_is_list($frames) || ! is_numeric($start)) {
            throw new RuntimeException('Could not read presentation timestamps for shot inspection.');
        }

        $origin = (int) round((float) $start * 1000000);
        $positions = array_values($times);
        $cursor = 0;
        $indices = [];

        foreach ($frames as $index => $frame) {
            $timestamp = data_get($frame, 'best_effort_timestamp_time');

            if (! is_numeric($timestamp)) {
                throw new RuntimeException('Missing frame timestamp in shot inspection.');
            }

            $elapsed = (int) round((float) $timestamp * 1000000) - $origin;

            while (isset($positions[$cursor]) && $positions[$cursor] * 1000 < $elapsed) {
                $indices[$positions[$cursor]] = max(0, $index - 1);
                $cursor++;
            }
        }

        foreach (array_slice($positions, $cursor) as $position) {
            $indices[$position] = count($frames) - 1;
        }

        return $indices;
    }
}
