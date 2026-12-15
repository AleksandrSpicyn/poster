<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Data\Episodes\ShotStateFactData;
use App\Enums\TakeReviewDecision;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Uuid;
use Spatie\LaravelData\Data;

final class TakeReviewData extends Data
{
    /**
     * @param list<TakeDefectData> $defects
     * @param list<TakeIntervalData> $usable_intervals
     * @param list<ShotStateFactData> $observed_state
     */
    public function __construct(
        #[Uuid] public string $request_id,
        #[Min(0)] public int $expected_version,
        public TakeReviewDecision $decision,
        #[DataCollectionOf(TakeDefectData::class), Max(40)] public array $defects = [],
        #[DataCollectionOf(TakeIntervalData::class), Max(40)] public array $usable_intervals = [],
        #[DataCollectionOf(ShotStateFactData::class), Max(40)] public array $observed_state = [],
        #[Min(1), Max(86400)] public ?int $review_seconds = null,
    ) {}

    /**
     * @return list<array{aspect:string,subject:string,planned:string,observed:string}>
     */
    public function continuityDifferences(mixed $plannedEnding): array
    {
        $observed = collect($this->observed_state)->keyBy(static fn(ShotStateFactData $fact): string => $fact->key());

        if ($observed->count() !== count($this->observed_state)) {
            throw ValidationException::withMessages(['observed_state' => 'Укажите одно итоговое значение для каждой пары «аспект и объект».']);
        }

        $differences = [];

        foreach (is_array($plannedEnding) ? $plannedEnding : [] as $planned) {
            if (! is_array($planned) || ! is_string($planned['aspect'] ?? null)
                || ! is_string($planned['subject'] ?? null) || ! is_string($planned['value'] ?? null)) {
                continue;
            }

            $fact = $observed->get($planned['aspect'] . '/' . $planned['subject']);

            if ($fact !== null && $fact->value !== $planned['value']) {
                $differences[] = ['aspect' => $fact->aspect->value, 'subject' => $fact->subject,
                    'planned' => $planned['value'], 'observed' => $fact->value];
            }
        }

        return $differences;
    }

    public function usableDuration(int $duration): int
    {
        if (($this->decision !== TakeReviewDecision::ACCEPTED && $this->defects === [])
            || ($this->decision === TakeReviewDecision::PARTIAL) !== ($this->usable_intervals !== [])) {
            throw ValidationException::withMessages(['decision' => 'Для брака нужна причина, для частичного использования — пригодные интервалы.']);
        }

        foreach ([...$this->defects, ...$this->usable_intervals] as $span) {
            if ($span->end_ms <= $span->start_ms || $span->end_ms > $duration) {
                throw ValidationException::withMessages(['interval' => 'Интервал выходит за границы видео или пуст.']);
            }
        }

        $end = 0;
        $usable = 0;

        foreach ($this->usable_intervals as $span) {
            if ($span->start_ms < $end) {
                throw ValidationException::withMessages(['usable_intervals' => 'Укажите непересекающиеся интервалы по порядку.']);
            }

            $end = $span->end_ms;
            $usable += $end - $span->start_ms;
        }

        return $this->decision === TakeReviewDecision::ACCEPTED ? $duration : $usable;
    }
}
