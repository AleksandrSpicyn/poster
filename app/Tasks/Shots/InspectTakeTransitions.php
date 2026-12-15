<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

final class InspectTakeTransitions
{
    private const int MAX_FRAMES = 4096;
    private const float SCENE_THRESHOLD = 10.0;

    /**
     * Adjacent frames with a sharp visual change, not proof of an edit. Times are relative to the first displayed frame.
     *
     * @return list<array{previous_frame_ms:int,frame_ms:int,score:float,possible_flash:bool}>|null
     */
    public function run(string $path, int $durationMs): ?array
    {
        if ($durationMs < 1) {
            return null;
        }

        try {
            $decoded = Process::timeout(30)->run(['ffmpeg', '-v', 'error', '-xerror', '-nostdin', '-copyts', '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-i', $path,
                '-map', '0:v:0', '-an', '-sn', '-dn', '-filter_threads', '1', '-vf', 'scale=160:160:flags=area,format=yuv420p,setpts=PTS-STARTPTS,scdet,signalstats,metadata=mode=print:file=-',
                '-frames:v', (string) (self::MAX_FRAMES + 1), '-fps_mode', 'passthrough', '-f', 'null', '-']);
        } catch (ProcessTimedOutException) {
            return null;
        }

        if (! $decoded->successful()) {
            return null;
        }

        $rows = preg_split('/^frame:/m', trim($decoded->output()), flags: PREG_SPLIT_NO_EMPTY);

        if ($rows === false || count($rows) < 2 || count($rows) > self::MAX_FRAMES) {
            return null;
        }

        $frames = [];
        $previousTime = -1;

        foreach ($rows as $index => $row) {
            if (preg_match('/^(\d+)\s+pts:\s*\d+\s+pts_time:(\S+)/', $row, $header) !== 1
                || (int) $header[1] !== $index || ! is_numeric($header[2])
                || preg_match('/^lavfi\.scd\.score=([\d.]+)$/m', $row, $score) !== 1
                || preg_match('/^lavfi\.signalstats\.YAVG=([\d.]+)$/m', $row, $luma) !== 1) {
                return null;
            }

            $time = (int) round((float) $header[2] * 1000);

            if ($time <= $previousTime || $time >= $durationMs || ($index === 0 && $time !== 0)) {
                return null;
            }

            $frames[] = ['time' => $time, 'score' => (float) $score[1], 'luma' => (float) $luma[1]];
            $previousTime = $time;
        }

        $candidates = [];

        foreach ($frames as $index => $frame) {
            if ($index === 0 || $frame['score'] < self::SCENE_THRESHOLD) {
                continue;
            }

            $previous = $frames[$index - 1];
            $next = $frames[$index + 1] ?? null;
            $change = abs($frame['luma'] - $previous['luma']);
            $candidates[] = ['previous_frame_ms' => $previous['time'], 'frame_ms' => $frame['time'], 'score' => $frame['score'],
                'possible_flash' => $next !== null && $change >= 20 && abs($next['luma'] - $previous['luma']) <= $change / 4];
        }

        return $candidates;
    }
}
