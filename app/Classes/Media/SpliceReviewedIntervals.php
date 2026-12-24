<?php

declare(strict_types=1);

namespace App\Classes\Media;

use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

final class SpliceReviewedIntervals
{
    /**
     * Decode the video once. Subtract every excluded gap from the source clock, without
     * buffering full-resolution copies of the video per interval.
     *
     * @param list<array{start_ms:int,end_ms:int}> $spans
     * @return array{duration_ms:int,has_audio:bool}
     */
    public function run(string $input, string $output, array $spans): array
    {
        $source = $this->probe($input);
        $audio = $source['audio_ms'] !== null;
        $count = count($spans);
        $previous = $duration = 0;
        $keep = $gaps = $split = $trims = $join = [];

        foreach ($spans as $index => $span) {
            $from = $span['start_ms'];
            $to = $span['end_ms'];

            if ($from < $previous || $to <= $from || $to > $source['duration_ms']) {
                throw ValidationException::withMessages(['fragment' => 'Интервалы должны идти по порядку в пределах видео.']);
            }

            $start = $from / 1000;
            $end = $to / 1000;
            $keep[] = "gte(t,$start)*lt(t,$end)";
            $gap = ($from - $previous) / 1000;
            $gaps[] = "$gap*gte(T,$start)";
            $duration += $to - $from;
            $previous = $to;
            $split[] = "[a$index]";
            $trims[] = "[a$index]atrim=start=$start:end=$end,asetpts=PTS-STARTPTS[s$index]";
            $join[] = "[s$index]";
        }

        $filters = ["[0:V:0]setpts=PTS-STARTPTS,select='" . implode('+', $keep)
            . "',metadata=mode=add:key=selected:value=1,metadata=mode=print:key=selected:file=-,setpts='if(eq(N,0),0,PTS-round(("
            . implode('+', $gaps) . ")/TB))'[video]"];

        if ($audio) {
            $filters[] = '[0:a:0]asetpts=PTS-(' . $source['origin'] . ')/TB,aresample=async=1:first_pts=0,apad=whole_dur='
                . ($previous / 1000) . ",asplit=$count" . implode('', $split);
            array_push($filters, ...$trims);
            $filters[] = implode('', $join) . "concat=n=$count:v=0:a=1[audio]";
        }

        $render = Process::timeout(120)->run(['ffmpeg', '-v', 'error', '-nostdin', '-xerror', '-copyts',
            '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-i', $input, '-filter_complex_threads', '1',
            '-filter_complex', implode(';', $filters), '-map', '[video]', ...($audio ? ['-map', '[audio]', '-c:a', 'aac'] : []),
            '-map_metadata', '-1', '-map_chapters', '-1', '-fps_mode', 'vfr', '-c:v', 'libx264', '-crf', '18', '-movflags', '+faststart', $output]);

        if (! $render->successful()) {
            throw ValidationException::withMessages(['fragment' => 'Не удалось собрать фрагмент из выбранных интервалов.']);
        }

        preg_match_all('/pts_time:([0-9.e+-]+)/', $render->output(), $matches);
        $times = array_map(fn(string $time): float => (float) $time * 1000, $matches[1]);

        foreach ($spans as $span) {
            if (! array_any($times, fn(float $ms): bool => $ms >= $span['start_ms'] && $ms < $span['end_ms'])) {
                throw ValidationException::withMessages(['fragment' => 'Один из интервалов не содержит ни одного кадра.']);
            }
        }

        $result = $this->probe($output);

        if (abs($result['origin']) > .001 || abs($duration - $result['duration_ms']) > 100 || $audio !== ($result['audio_ms'] !== null)
            || ($audio && abs($duration - (int) $result['audio_ms']) > 100)) {
            throw ValidationException::withMessages(['fragment' => 'Длительность или дорожки сборки не соответствуют исходным интервалам.']);
        }

        return ['duration_ms' => $result['duration_ms'], 'has_audio' => $audio];
    }

    /** @return array{duration_ms:int,origin:float,audio_ms:?int} */
    private function probe(string $path): array
    {
        $probe = Process::timeout(20)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov',
            '-show_entries', 'stream=codec_type,start_time,duration:stream_disposition=attached_pic', '-of', 'json', $path]);
        $streams = data_get(json_decode($probe->output(), true), 'streams');

        if (! $probe->successful() || ! is_array($streams)) {
            throw ValidationException::withMessages(['fragment' => 'Не удалось прочитать дорожки.']);
        }
        $video = collect($streams)->first(fn(mixed $stream): bool => data_get($stream, 'codec_type') === 'video' && ! data_get($stream, 'disposition.attached_pic'));
        $audio = collect($streams)->firstWhere('codec_type', 'audio');
        $length = data_get($video, 'duration');
        $origin = data_get($video, 'start_time');
        $sound = data_get($audio, 'duration');

        if (! is_numeric($length) || $length <= 0 || ! is_numeric($origin)) {
            throw ValidationException::withMessages(['fragment' => 'Не удалось проверить видеодорожку.']);
        }

        return ['duration_ms' => (int) round((float) $length * 1000), 'origin' => (float) $origin,
            'audio_ms' => $audio === null ? null : (is_numeric($sound) ? (int) round((float) $sound * 1000) : 0)];
    }
}
