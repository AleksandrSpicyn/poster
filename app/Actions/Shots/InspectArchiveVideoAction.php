<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Story\TakeQualityReport;
use App\Data\Shots\TakeTranscriptData;
use App\Tasks\Shots\CompareDialogueTiming;
use App\Tasks\Shots\InspectDialogueAcoustics;
use App\Tasks\Shots\InspectTakeTransitions;
use App\Tasks\Shots\MeasureArchiveVideo;
use RuntimeException;

final readonly class InspectArchiveVideoAction
{
    public function __construct(
        private MeasureArchiveVideo $measure,
        private InspectDialogueAcoustics $acoustics,
        private InspectTakeTransitions $transitions,
        private CompareDialogueTiming $timing,
    ) {}

    /**
     * @param array<array-key,mixed> $inspection
     * @param array<string,list<float>> $ranges
     * @param list<mixed> $plan
     * @return array<string,mixed>
     */
    public function run(string $path, string $hash, array $inspection, array $ranges, array $plan, ?TakeTranscriptData $transcript): array
    {
        $metrics = $this->measure->run($path);

        $changes = $metrics['changes_ms'];

        $duration = $metrics['video_duration_ms'];

        if ($plan !== []) {
            $timing = $this->timing->run($plan, $transcript, $duration, $hash);
            $inspection['media_sha256'] = $hash;
            $inspection['duration_ms'] = $duration;
            $inspection['dialogue_timing'] = $timing;
            $inspection['speech_evidence'] = ['transcript_available' => $transcript !== null, 'gaps_rechecked' => $transcript->gaps_rechecked ?? false];
            $inspection['dialogue_repetitions'] = $this->timing->trailingRepetitions($plan, $transcript, $timing, $duration);
        }

        if ($inspection !== []) {
            $lines = $inspection['dialogue_timing'] ?? [];

            if (! is_array($lines) || ! array_is_list($lines)) {
                throw new RuntimeException('Некорректные интервалы реплик.');
            }

            $dialogue = [];
            $indices = [];
            $previous = 0;

            foreach ($lines as $line) {
                if (! is_array($line) || ! is_int($line['line'] ?? null) || $line['line'] <= $previous) {
                    throw new RuntimeException('Некорректный номер реплики.');
                }

                $previous = $line['line'];
                $indices[] = $previous;
                $dialogue[] = ['start_ms' => $line['planned_start_ms'] ?? null, 'end_ms' => $line['planned_end_ms'] ?? null];
            }
            $signals = $this->acoustics->run($path, $duration, $dialogue);

            foreach ($signals as $index => $signal) {
                $signals[$index]['line'] = $indices[$signal['line'] - 1];
            }
            $inspection['dialogue_acoustics'] = $signals;
            $candidates = $this->transitions->run($path, $duration);
            $changes = TakeQualityReport::changes($candidates);
        }

        $comparison = [];

        foreach ($ranges as $key => $values) {
            $value = $metrics[$key] ?? null;
            $comparison[$key] = $value === null ? null : round(100 * count(array_filter($values, fn(float $ref): bool => $ref <= $value)) / count($values), 1);
        }

        if (hash_file('sha256', $path) !== $hash) {
            throw new RuntimeException('Файл изменился во время проверки.');
        }

        return ['metrics' => $metrics, 'reference_percentiles' => $comparison,
            'quality' => TakeQualityReport::summarize($inspection, $changes, $metrics['still_intervals']), 'inspection' => $inspection ?: null];
    }
}
