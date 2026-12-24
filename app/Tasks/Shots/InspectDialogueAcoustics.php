<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Enums\DialogueAcousticStatus;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

final class InspectDialogueAcoustics
{
    private const int BIN_MS = 20;
    private const int SEARCH_AFTER_MS = 1000;
    private const int QUIET_MS = 140;
    private const int MIN_SIGNAL_WINDOW_MS = 200;
    private const int NEAR_SILENCE_DBFS = -65;
    private const int MAX_ANALYSIS_MS = 31000;

    /**
     * @param array<array-key, mixed> $dialogue Saved line order and playback times
     * @return list<array{line:int,planned_end_ms:int,candidate_end_ms:?int,delta_ms:?int,status:string,near_silent:?bool}>
     */
    public function run(string $path, int $durationMs, array $dialogue): array
    {
        $lines = [];

        foreach (array_values($dialogue) as $index => $line) {
            if (is_array($line) && is_int($start = $line['start_ms'] ?? null) && is_int($end = $line['end_ms'] ?? null) && $start >= 0 && $end > $start) {
                $lines[$index] = ['start' => $start, 'end' => $end];
            }
        }

        if ($lines === []) {
            return [];
        }

        $analysisMs = min($durationMs, max(array_column($lines, 'end')) + self::SEARCH_AFTER_MS, self::MAX_ANALYSIS_MS);
        $levels = $this->levels($path, $analysisMs);
        $results = [];

        foreach ($lines as $index => $line) {
            $end = $line['end'];
            $limit = min($durationMs, $end + self::SEARCH_AFTER_MS);
            $isolated = count($lines) === count($dialogue) && $end <= $analysisMs;

            foreach ($lines as $otherIndex => $other) {
                if ($otherIndex !== $index && $other['end'] > $line['start']) {
                    $limit = min($limit, $other['start']);
                }
            }

            $candidate = $isolated && $levels !== null ? $this->boundary($levels, $line['start'], $end, $limit) : null;
            $status = match (true) {
                $levels === null => DialogueAcousticStatus::AUDIO_UNAVAILABLE,
                $candidate === null => DialogueAcousticStatus::INCONCLUSIVE,
                default => DialogueAcousticStatus::CANDIDATE,
            };
            $firstBin = intdiv($line['start'], self::BIN_MS);
            $endBin = (int) ceil($end / self::BIN_MS);
            $complete = $levels !== null && $endBin <= count($levels) && $end - $line['start'] >= self::MIN_SIGNAL_WINDOW_MS;
            $window = $complete ? array_slice($levels, $firstBin, $endBin - $firstBin) : [];
            $quiet = $window === [] ? null : max($window) < self::NEAR_SILENCE_DBFS;

            $results[] = ['near_silent' => $quiet, 'line' => $index + 1, 'planned_end_ms' => $end, 'candidate_end_ms' => $candidate,
                'delta_ms' => $candidate === null ? null : $candidate - $end, 'status' => $status->value];
        }

        return $results;
    }

    /** @return list<float>|null RMS level in dBFS for each 20 ms of the video timeline. */
    private function levels(string $path, int $durationMs): ?array
    {
        try {
            $origin = Process::timeout(15)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-select_streams', 'v:0',
                '-show_entries', 'stream=start_time', '-of', 'csv=p=0', $path]);
            $start = trim($origin->output());

            if (! $origin->successful() || ! is_numeric($start) || $durationMs < 1) {
                return null;
            }

            $filter = 'asetpts=PTS-(' . number_format((float) $start, 6, '.', '') . ')/TB,aresample=16000:async=1:first_pts=0,highpass=f=100';
            $decoded = Process::timeout(30)->run(['ffmpeg', '-v', 'error', '-nostdin', '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-copyts',
                '-i', $path, '-map', '0:a:0', '-vn', '-t', number_format($durationMs / 1000, 3, '.', ''), '-af', $filter, '-ac', '1', '-f', 's16le', 'pipe:1']);
        } catch (ProcessTimedOutException) {
            return null;
        }

        if (! $decoded->successful() || $decoded->output() === '') {
            return null;
        }

        $levels = [];

        foreach (str_split($decoded->output(), 640) as $bytes) {
            if (strlen($bytes) < 640) {
                break;
            }

            $energy = 0.0;

            /** @var array<int, int> $samples Unsigned little-endian 16-bit amplitudes. */
            $samples = unpack('v*', $bytes) ?: [];

            foreach ($samples as $raw) {
                $sample = $raw > 32767 ? $raw - 65536 : $raw;
                $energy += $sample * $sample;
            }

            $levels[] = 10 * log10(max(1, $energy / 320)) - 20 * log10(32768);
        }

        return $levels;
    }

    /** @param list<float> $levels */
    private function boundary(array $levels, int $start, int $end, int $limit): ?int
    {
        $first = (int) ceil($start / self::BIN_MS);
        $last = min(count($levels), intdiv($limit, self::BIN_MS));
        $window = array_slice($levels, $first, max(0, $last - $first));

        if ($limit < $end + self::QUIET_MS || count($window) < 12) {
            return null;
        }

        $sorted = $window;
        sort($sorted);
        $floor = $sorted[intdiv(count($sorted), 5)];
        $peak = max($window);

        if ($peak < -55 || $peak - $floor < 18) {
            return null;
        }

        // Relative to both the room tone and the line peak so a weak consonant can extend the boundary.
        $threshold = max($floor + 10, $peak - 28);
        $anchor = null;

        for ($i = max($first, intdiv($end - 400, self::BIN_MS)); $i < min($last, (int) ceil($end / self::BIN_MS)); $i++) {
            if ($levels[$i] >= $threshold) {
                $anchor = $i;
            }
        }

        if ($anchor === null) {
            return null;
        }

        $activeBins = 1;

        // A short final consonant can follow a gap shorter than the required silence.
        $next = $anchor;
        $consecutive = 1;

        for ($i = $anchor - 1; $i >= $first && $activeBins < 3; $i--) {
            if ($levels[$i] >= $threshold) {
                $consecutive = $next === $i + 1 ? $consecutive + 1 : 1;
                $activeBins = max($activeBins, $consecutive);
                $next = $i;
            } elseif (($next - $i) * self::BIN_MS >= self::QUIET_MS) {
                break;
            }
        }

        for ($i = $anchor + 1; $i < $last; $i++) {
            if ($levels[$i] >= $threshold) {
                $anchor = $i;
                $activeBins++;
            } elseif (($i - $anchor) * self::BIN_MS >= self::QUIET_MS) {
                return $activeBins >= 3 ? ($anchor + 1) * self::BIN_MS : null;
            }
        }

        return null;
    }
}
