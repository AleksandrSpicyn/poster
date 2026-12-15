<?php

declare(strict_types=1);

namespace App\Classes\Story;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Files\Image;
use RuntimeException;

final class InspectionFrames
{
    /** @return array<int, Image> Images indexed by source time in milliseconds. */
    public static function sample(string $source, int $duration, string $workspace, int $count, ?int $plannedTime = null, int $referenceCount = 0): array
    {
        $limit = 10 - max(0, min(2, $referenceCount));
        $count = max(2, min($limit, $count));
        $times = [];

        for ($index = 0; $index < $count; $index++) {
            $times[] = (int) round(max(0, $duration - 100) * $index / ($count - 1));
        }

        $plannedFrame = null;

        if ($plannedTime !== null && $plannedTime > 0 && $plannedTime < $duration) {
            $plannedFrame = self::frameAt($source, $plannedTime);

            if (! in_array($plannedTime, $times, true)) {
                if (count($times) === $limit) {
                    $interior = array_slice($times, 1, -1, true);
                    $distances = array_map(static fn(int $time): int => abs($time - $plannedTime), $interior);
                    asort($distances);
                    unset($times[array_key_first($distances)]);
                }

                $times[] = $plannedTime;
                sort($times);
            }
        }

        $frames = [];

        foreach ($times as $index => $timeMs) {
            $usePlannedFrame = $plannedFrame !== null && $timeMs === $plannedTime;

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
                ...($usePlannedFrame ? [] : ['-ss', $time]),
                '-i',
                $source,
                '-map',
                '0:v:0',
                '-frames:v',
                '1',
                '-vf',
                $usePlannedFrame ? "select=eq(n\\,$plannedFrame),scale=384:-2" : 'scale=384:-2',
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

    private static function frameAt(string $source, int $timeMs): int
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

        $target = (int) round((float) $start * 1000000) + $timeMs * 1000;
        $selected = 0;

        foreach ($frames as $index => $frame) {
            $timestamp = data_get($frame, 'best_effort_timestamp_time');

            if (! is_numeric($timestamp)) {
                throw new RuntimeException('Missing frame timestamp in shot inspection.');
            }

            if ((int) round((float) $timestamp * 1000000) > $target) {
                break;
            }

            $selected = $index;
        }

        return $selected;
    }
}
