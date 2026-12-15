<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Data\Shots\TakeTranscriptData;
use App\Enums\DialogueTimingStatus;

final class CompareDialogueTiming
{
    private const int TOLERANCE_MS = 250;
    private const float MIN_WORD_PROBABILITY = 0.5;

    /**
     * @param array<array-key, mixed> $dialogue
     * @return list<array{line:int,planned_start_ms:int,planned_end_ms:int,observed_start_ms:?int,observed_end_ms:?int,start_delta_ms:?int,end_delta_ms:?int,status:string}>
     */
    public function run(array $dialogue, ?TakeTranscriptData $transcript, int $durationMs, string $mediaSha256): array
    {
        $transcript?->assertMatches($mediaSha256, $durationMs);
        $spoken = [];
        $words = [];

        foreach ($transcript->words ?? [] as $word) {
            foreach ($this->tokens($word->text) as $token) {
                $spoken[] = $token;
                $words[] = $word;
            }
        }

        $matches = $coverageChanges = $planned = [];

        foreach (array_values($dialogue) as $index => $line) {
            if (! is_array($line) || ! is_int($start = $line['start_ms'] ?? null) || ! is_int($end = $line['end_ms'] ?? null) || $start < 0 || $end <= $start) {
                continue;
            }
            $planned[$index] = [$start, $end];
            $phrase = $this->tokens(is_string($line['text'] ?? null) ? $line['text'] : '');

            if ($phrase === []) {
                continue;
            }

            foreach (array_keys($spoken, $phrase[0], true) as $first) {
                if (array_slice($spoken, $first, count($phrase)) === $phrase) {
                    $after = $first + count($phrase);
                    $matches[$index] = array_key_exists($index, $matches) ? null : [$first, $after - 1];
                    $coverageChanges[$first] = ($coverageChanges[$first] ?? 0) + 1;
                    $coverageChanges[$after] = ($coverageChanges[$after] ?? 0) - 1;
                }
            }
        }

        // A recognized word claimed by multiple possible lines cannot establish which line was spoken.
        $claims = [];
        $active = 0;

        foreach (array_keys($spoken) as $position) {
            $active += $coverageChanges[$position] ?? 0;
            $claims[$position] = $active;
        }

        $result = [];

        foreach ($planned as $index => [$start, $end]) {
            $observedStart = $observedEnd = null;
            $status = $transcript === null ? DialogueTimingStatus::TRANSCRIPT_UNAVAILABLE : DialogueTimingStatus::INCONCLUSIVE;
            $match = $matches[$index] ?? null;

            if ($match !== null) {
                [$begin, $finish] = $match;
                $first = $words[$begin];
                $last = $words[$finish];
                $reliable = $first->start_ms > 0 && $last->end_ms < $durationMs;

                for ($position = $begin; $position <= $finish; $position++) {
                    $reliable = $reliable && $claims[$position] === 1 && $words[$position]->probability >= self::MIN_WORD_PROBABILITY;
                }

                if ($reliable) {
                    $observedStart = $first->start_ms;
                    $observedEnd = $last->end_ms;
                    $status = max(abs($observedStart - $start), abs($observedEnd - $end)) > self::TOLERANCE_MS
                        ? DialogueTimingStatus::OUTSIDE_WINDOW : DialogueTimingStatus::WITHIN_TOLERANCE;
                }
            }
            $result[] = ['line' => $index + 1, 'planned_start_ms' => $start, 'planned_end_ms' => $end, 'observed_start_ms' => $observedStart,
                'observed_end_ms' => $observedEnd, 'start_delta_ms' => $observedStart === null ? null : $observedStart - $start,
                'end_delta_ms' => $observedEnd === null ? null : $observedEnd - $end, 'status' => $status->value];
        }

        return $result;
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower(str_replace(['’', "'"], '', $text)), $matches);

        return $matches[0];
    }
}
