<?php

declare(strict_types=1);

namespace App\Classes\Story;

use RuntimeException;
use SplFileObject;

final class ArchivePerformance
{
    /**
     * Read local evidence only for the requested files and recheck the original references.
     *
     * @param array<string,string> $files Absolute video paths mapped to SHA-256 values
     * @return array<string,array<array-key,mixed>>
     */
    public static function read(string $source, array $files): array
    {
        $reports = [];
        $verified = [];
        $byHash = array_flip($files);

        if (count($files) !== count($byHash)) {
            throw new RuntimeException('Для одинаковых видео из разных каталогов выполните отдельные проверки.');
        }

        foreach (new SplFileObject($source) as $line) {
            if (! is_string($line) || trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($row) || ! is_string($hash = $row['media_sha256'] ?? null)) {
                throw new RuntimeException('Нет контрольной суммы локального анализа.');
            }

            if (! isset($byHash[$hash])) {
                continue;
            }

            $path = $byHash[$hash];
            $file = self::relative($row['file'] ?? null);
            $refs = $row['references'] ?? null;

            if (isset($reports[$hash]) || ! str_ends_with($path, '/' . $file) || ! is_array($refs) || $refs === []
                || ! is_array($row['characters'] ?? null) || ! is_array($row['samples'] ?? null) || $row['samples'] === []
                || ! is_array(data_get($row, 'delivery.segments'))) {
                throw new RuntimeException('Неполный или неоднозначный локальный анализ.');
            }

            $root = substr($path, 0, -strlen($file));

            foreach ($refs as $reference) {
                $image = $root . self::relative(data_get($reference, 'image'));

                if (realpath($image) !== $image || ! is_file($image) || ! is_string($expected = data_get($reference, 'sha256'))
                    || ($verified[$image] ??= hash_file('sha256', $image)) !== $expected) {
                    throw new RuntimeException('Изображение персонажа изменено или находится вне каталога сериала.');
                }
            }
            $reports[$hash] = $row;
        }

        if (count($reports) !== count($files)) {
            throw new RuntimeException('Не для каждого файла найден локальный анализ с совпадающим SHA-256.');
        }

        return $reports;
    }

    /**
     * Overlap with recognised speech is evidence of timing only. Never assign a speaker by proximity.
     *
     * @param array<array-key,mixed> $report
     * @param array<array-key,mixed> $performance
     * @return array<array-key,mixed>
     */
    public static function attach(array $report, array $performance): array
    {
        $duration = data_get($report, 'metrics.duration_ms');
        $timing = data_get($report, 'inspection.dialogue_timing');
        $status = data_get($performance, 'delivery.status');
        $segments = data_get($performance, 'delivery.segments');

        if (! is_array($segments) || ! array_is_list($segments)
            || ! in_array($status, ['no_audio', 'no_speech_detected', 'speech_candidate', 'unconfirmed_audio', 'words_detected'], true)
            || ($status === 'no_audio') !== (data_get($report, 'metrics.has_audio') === false)
            || ($segments === []) !== in_array($status, ['no_audio', 'no_speech_detected'], true)) {
            throw new RuntimeException('Статус измерения речи не соответствует дорожке.');
        }

        $summary = [];
        $previous = 0;

        foreach ($segments as $segment) {
            if (! is_array($segment) || ! is_int($start = $segment['start_ms'] ?? null) || ! is_int($end = $segment['end_ms'] ?? null)
                || ! is_int($duration) || $start < $previous || $start >= $end || $end > $duration + 100
                || ! in_array($segment['direction'] ?? null, ['rising', 'falling', 'level', null], true)) {
                throw new RuntimeException('Некорректный интервал интонации.');
            }
            $previous = $end;
            $overlap = [];

            foreach (is_array($timing) ? $timing : [] as $line) {
                if (is_array($line) && is_int($from = $line['observed_start_ms'] ?? null) && is_int($to = $line['observed_end_ms'] ?? null)
                    && $from < $end && $to > $start) {
                    $overlap[] = $line['line'] ?? null;
                }
            }
            $words = $segment['words'] ?? [];
            $confirmed = $status === 'words_detected' && is_array($words) && $words !== [];
            $summary[] = ['start_ms' => $start, 'end_ms' => $end, 'overlapping_lines' => $overlap,
                'word_count' => $confirmed ? count($words) : 0,
                'median_hz' => $confirmed ? $segment['median_hz'] ?? null : null,
                'span_st' => $confirmed ? $segment['span_st'] ?? null : null,
                'dynamics_db' => $confirmed ? $segment['dynamics_db'] ?? null : null,
                'end_delta_st' => $confirmed ? $segment['end_delta_st'] ?? null : null,
                'direction' => $confirmed ? $segment['direction'] ?? null : null];
        }

        $quality = $report['quality'] ?? null;

        if (! is_array($quality) || ! is_array($quality['characters'] ?? null) || ! is_array($quality['speech'] ?? null)) {
            throw new RuntimeException('Отсутствует сводка проверки.');
        }

        $quality['characters']['local_comparison'] = $performance['characters'];
        $quality['speech']['intonation'] = ['status' => $status, 'segments' => $summary];

        return [...$report, 'quality' => $quality, 'performance' => $performance];
    }

    private static function relative(mixed $path): string
    {
        if (! is_string($path) || str_contains($path, '\\') || array_intersect(explode('/', $path), ['', '.', '..']) !== []) {
            throw new RuntimeException('Нужен путь внутри каталога сериала.');
        }

        return $path;
    }
}
