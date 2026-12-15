<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Data\Shots\TakeTranscriptData;
use App\Enums\DialogueTimingStatus;

final class CompareDialogueTiming
{
    private const int TOLERANCE_MS = 250;
    private const float MIN_WORD_PROBABILITY = 0.5;
    private const float MIN_REPEAT_PROBABILITY = 0.8;
    private const int MAX_REPEAT_GAP_MS = 2000;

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

    /**
     * @param array<array-key, mixed> $dialogue
     * @param list<array{line:int,observed_start_ms:?int,observed_end_ms:?int}> $timing
     * @return list<array{after_line:int,word:string,start_ms:int,end_ms:int,probability:float}>
     */
    public function trailingRepetitions(array $dialogue, ?TakeTranscriptData $transcript, array $timing, int $durationMs): array
    {
        if ($transcript === null || $timing === []) {
            return [];
        }

        $byEnd = [];

        foreach ($transcript->words as $index => $word) {
            $byEnd[$word->end_ms] = $index;
        }
        $timedLines = array_column($timing, null, 'line');
        $script = array_values($dialogue);
        $repeats = [];

        foreach ($timing as $line) {
            $end = $line['observed_end_ms'];

            if ($end === null || ! isset($byEnd[$end])) {
                continue;
            }
            $index = $byEnd[$end];
            $last = $transcript->words[$index];
            $expected = $this->tokens($last->text);

            if (count($expected) !== 1 || $last->probability < self::MIN_REPEAT_PROBABILITY) {
                continue;
            }

            while (isset($transcript->words[++$index])) {
                $candidate = $transcript->words[$index];

                if ($candidate->start_ms - $end > self::MAX_REPEAT_GAP_MS || $candidate->end_ms >= $durationMs
                    || $candidate->probability < self::MIN_REPEAT_PROBABILITY || $this->tokens($candidate->text) !== $expected
                    || $this->couldBelongToAnotherLine($line['line'], $expected[0], $candidate->start_ms, $script, $timedLines)) {
                    break;
                }

                $repeats[] = ['after_line' => $line['line'], 'word' => preg_replace('/\A[^\p{L}\p{N}]+|[^\p{L}\p{M}\p{N}]+\z/u', '', $candidate->text) ?? $candidate->text, 'start_ms' => $candidate->start_ms,
                    'end_ms' => $candidate->end_ms, 'probability' => $candidate->probability];
                $end = $candidate->end_ms;
            }
        }

        return $repeats;
    }

    /**
     * @param list<mixed> $script
     * @param array<int,array{line:int,observed_start_ms:?int,observed_end_ms:?int}> $timedLines
     */
    private function couldBelongToAnotherLine(int $afterLine, string $token, int $start, array $script, array $timedLines): bool
    {
        foreach ($script as $index => $line) {
            if ($index + 1 === $afterLine) {
                continue;
            }
            $observation = $timedLines[$index + 1] ?? null;

            if ($observation !== null && $observation['observed_start_ms'] !== null && $observation['observed_end_ms'] !== null) {
                if ($observation['observed_start_ms'] <= $start && $start < $observation['observed_end_ms']) {
                    return true;
                }
            } elseif (! is_array($line) || ! is_string($line['text'] ?? null) || in_array($token, $this->tokens($line['text']), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower(str_replace(['’', "'"], '', $text)), $matches);

        return $matches[0];
    }
}
