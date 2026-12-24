<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use Illuminate\Support\Facades\Process;
use RuntimeException;

final class MeasureArchiveVideo
{
    /**
     * @return array{duration_ms:int,video_duration_ms:int,changes_ms:list<int>,candidates_per_min:float,first_s:?float,median_gap_s:float,integrated_lufs:?float,lra_lu:?float,has_audio:bool,still_intervals:list<array{start_ms:int,end_ms:int}>}
     */
    public function run(string $path): array
    {
        $source = ['-protocol_whitelist', 'file,pipe', '-f', 'mov', '-i', $path];
        $probe = Process::timeout(20)->run(['ffprobe', '-v', 'error', ...$source, '-show_entries', 'stream=codec_type,duration:format=duration', '-of', 'json']);
        $data = json_decode($probe->output(), true);
        $duration = data_get($data, 'format.duration');
        $streams = data_get($data, 'streams');

        if (! $probe->successful() || ! is_numeric($duration) || $duration <= 0 || $duration > 600 || ! is_array($streams)
            || ! in_array('video', array_column($streams, 'codec_type'), true)) {
            throw new RuntimeException('Требуется видео MP4 до десяти минут.');
        }

        $video = collect($streams)->firstWhere('codec_type', 'video');
        $length = data_get($video, 'duration');
        $videoMs = is_numeric($length) && $length > 0 ? (int) round((float) $length * 1000) : (int) round((float) $duration * 1000);
        $audio = in_array('audio', array_column($streams, 'codec_type'), true);
        $seconds = (float) $duration;
        $durationMs = (int) round($seconds * 1000);
        $decode = Process::timeout(180)->run(['ffmpeg', '-hide_banner', '-nostats', '-nostdin', '-xerror', ...$source, '-map', '0:v:0',
            '-filter_threads', '1', '-vf', 'scale=160:160:flags=area,format=yuv420p,setpts=PTS-STARTPTS,scdet=threshold=10,freezedetect=n=-50dB:d=1,metadata=mode=print:file=-',
            ...($audio ? ['-map', '0:a:0', '-af', 'ebur128=framelog=verbose:peak=sample'] : []), '-f', 'null', '-']);

        if (! $decode->successful()) {
            throw new RuntimeException('Не удалось декодировать видео или звук.');
        }

        $metadata = $decode->output();

        if (! str_contains($metadata, 'lavfi.scd.score=')) {
            throw new RuntimeException('Нет измерений видеоряда.');
        }
        $log = $decode->errorOutput();
        preg_match_all('/^lavfi\.scd\.time=([0-9.]+)/m', $metadata, $events);
        $times = array_map(fn(string $time): int => (int) round((float) $time * 1000), $events[1]);
        $previous = 0;
        $gaps = [];

        foreach ([...$times, $durationMs] as $time) {
            $gaps[] = $time - $previous;
            $previous = $time;
        }

        preg_match_all('/^lavfi\.freezedetect\.freeze_(start|end)=([0-9.]+)/m', $metadata, $matches, PREG_SET_ORDER);
        $still = [];
        $start = null;

        foreach ($matches as $match) {
            $ms = (int) round((float) $match[2] * 1000);

            if ($match[1] === 'start') {
                $start = $ms;
            } elseif ($start !== null) {
                $still[] = ['start_ms' => $start, 'end_ms' => $ms];
                $start = null;
            }
        }

        if ($start !== null) {
            $still[] = ['start_ms' => $start, 'end_ms' => $videoMs];
        }

        $loudness = $audio && preg_match('/Integrated loudness:\s+I:\s+(-?[\d.]+) LUFS.*?LRA:\s+([\d.]+) LU/s', $log, $meter) === 1;

        return ['duration_ms' => $durationMs, 'video_duration_ms' => $videoMs, 'changes_ms' => $times, 'candidates_per_min' => round(count($times) * 60 / $seconds, 3),
            'first_s' => isset($times[0]) ? $times[0] / 1000 : null, 'median_gap_s' => collect($gaps)->median() / 1000,
            'integrated_lufs' => $loudness ? (float) $meter[1] : null, 'lra_lu' => $loudness ? (float) $meter[2] : null,
            'has_audio' => $audio, 'still_intervals' => $still];
    }
}
