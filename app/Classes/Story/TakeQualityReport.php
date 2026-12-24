<?php

declare(strict_types=1);

namespace App\Classes\Story;

use App\Enums\DialogueTimingStatus;
use App\Enums\ShotActionOrderStatus;
use App\Enums\ShotDefectKind;
use App\Enums\TakeRepairMethod;

final class TakeQualityReport
{
    /**
     * @param array<array-key,mixed>|null $candidates
     * @return list<int>|null
     */
    public static function changes(?array $candidates): ?array
    {
        if ($candidates === null) {
            return null;
        }

        $times = [];

        foreach ($candidates as $row) {
            if (! is_array($row) || ! is_bool($row['possible_flash'] ?? null) || ! is_int($row['frame_ms'] ?? null)) {
                return null;
            }

            if (! $row['possible_flash']) {
                $times[] = $row['frame_ms'];
            }
        }

        return $times;
    }

    /**
     * Keep the original observations as evidence. A signal is a reason to review, never a verdict.
     *
     * @param array<array-key,mixed> $inspection
     * @param list<int>|null $changes
     * @param list<array{start_ms:int,end_ms:int}>|null $stills
     * @return array<string,mixed>
     */
    public static function summarize(array $inspection, ?array $changes, ?array $stills = null): array
    {
        $groups = ['staging' => [], 'characters' => [], 'speech' => [], 'other' => []];

        $repairs = [];

        foreach (self::rows($inspection, 'findings') as $index => $finding) {
            $kind = is_string($value = $finding['kind'] ?? null) ? ShotDefectKind::tryFrom($value) : null;
            $group = match ($kind) {
                ShotDefectKind::IDENTITY, ShotDefectKind::ANATOMY => 'characters',
                ShotDefectKind::STAGING, ShotDefectKind::CONTINUITY, ShotDefectKind::MOTION => 'staging',
                ShotDefectKind::ARTICULATION, ShotDefectKind::AUDIO => 'speech',
                default => 'other',
            };
            $groups[$group][] = $index;

            if ($kind !== null && is_int($frame = $finding['frame_ms'] ?? null)) {
                $repairs[] = ['method' => TakeRepairMethod::forDefect($kind)->value, 'reason' => $kind->value, 'frame_ms' => $frame, 'finding_index' => $index];
            }
        }

        $lines = self::rows($inspection, 'dialogue_timing');
        $outside = [];
        $unresolved = [];
        $interruptions = [];
        $holds = [];

        foreach ($lines as $line) {
            $status = $line['status'] ?? null;

            if ($status === DialogueTimingStatus::OUTSIDE_WINDOW->value) {
                $outside[] = $line['line'] ?? null;
            } elseif ($status !== DialogueTimingStatus::WITHIN_TOLERANCE->value) {
                $unresolved[] = $line['line'] ?? null;

                continue;
            }

            $start = $line['observed_start_ms'] ?? null;
            $end = $line['observed_end_ms'] ?? null;

            if ($status === DialogueTimingStatus::OUTSIDE_WINDOW->value && is_int($start) && is_int($end)
                && is_int($target = $line['planned_start_ms'] ?? null) && is_int($targetEnd = $line['planned_end_ms'] ?? null)) {
                $repairs[] = ['method' => TakeRepairMethod::RETIME_DIALOGUE->value, 'reason' => $status, 'line' => $line['line'] ?? null,
                    'start_ms' => $start, 'end_ms' => $end, 'target_start_ms' => $target, 'target_end_ms' => $targetEnd];
            }

            foreach ($stills ?? [] as $still) {
                if (is_int($start) && is_int($end) && $start < $still['end_ms'] && $end > $still['start_ms']) {
                    $holds[] = ['line' => $line['line'] ?? null, 'start_ms' => max($start, $still['start_ms']), 'end_ms' => min($end, $still['end_ms'])];
                }
            }

            foreach ($changes ?? [] as $time) {
                if (is_int($start) && is_int($end) && $start < $time && $time < $end) {
                    $interruptions[] = ['line' => $line['line'] ?? null, 'frame_ms' => $time];
                }
            }
        }

        $order = data_get($inspection, 'action_order.status');
        $portraits = $inspection['identity_reference_ids'] ?? null;
        $coverage = [];

        foreach (self::rows($inspection, 'portrait_observations') as $observation) {
            $frames = $observation['readable_frames_ms'] ?? null;
            $id = $observation['media_id'] ?? null;

            if (is_int($id) && is_array($portraits) && in_array($id, $portraits, true) && is_array($frames)) {
                $coverage[] = ['media_id' => $id, 'readable_frames' => count($frames)];
            }
        }
        $silent = array_filter(self::rows($inspection, 'dialogue_acoustics'), fn(array $row): bool => ($row['near_silent'] ?? null) === true);

        foreach (self::rows($inspection, 'dialogue_repetitions') as $index => $repeat) {
            if (is_int($start = $repeat['start_ms'] ?? null) && is_int($end = $repeat['end_ms'] ?? null) && $start >= 0 && $end > $start) {
                $repairs[] = ['method' => TakeRepairMethod::REPLACE_AUDIO->value, 'reason' => 'repeated_word',
                    'start_ms' => $start, 'end_ms' => $end, 'repetition_index' => $index];
            }
        }

        $continuous = data_get($inspection, 'shot_transitions.continuous_take') === true;

        foreach ($changes ?? [] as $time) {
            $inside = in_array($time, array_column($interruptions, 'frame_ms'), true);

            if ($continuous || $inside) {
                $repairs[] = ['method' => TakeRepairMethod::CHECK_TRANSITION->value,
                    'reason' => $continuous ? 'continuous_take' : 'during_speech', 'frame_ms' => $time];
            }
        }

        return [
            'repair_suggestions' => $repairs,
            'staging' => ['still_during_speech' => $stills === null || count($lines) === count($unresolved) ? null : $holds, 'finding_indexes' => $groups['staging'], 'action_order' => is_string($order) ? ShotActionOrderStatus::tryFrom($order)?->value : null],
            'characters' => ['finding_indexes' => $groups['characters'], 'portrait_count' => is_array($portraits) ? count($portraits) : null, 'coverage' => $coverage],
            'speech' => ['finding_indexes' => $groups['speech'], 'timed_lines' => count($lines) - count($unresolved),
                'outside_window' => $outside, 'unresolved' => $unresolved, 'near_silent' => array_column($silent, 'line'),
                'repetitions' => isset($inspection['dialogue_repetitions']) && data_get($inspection, 'speech_evidence.transcript_available') !== false ? count(self::rows($inspection, 'dialogue_repetitions')) : null],
            'editing' => ['changes_ms' => $changes, 'during_speech' => $changes === null || count($lines) === count($unresolved) ? null : $interruptions,
                'continuous_take_conflict' => $changes !== null && $continuous ? $changes !== [] : null],
            'other_finding_indexes' => $groups['other'],
        ];
    }

    /**
     * @param array<array-key,mixed> $inspection
     * @return array<int,array<array-key,mixed>>
     */
    private static function rows(array $inspection, string $key): array
    {
        $rows = $inspection[$key] ?? null;

        return is_array($rows) && array_is_list($rows) ? array_filter($rows, is_array(...)) : [];
    }
}
