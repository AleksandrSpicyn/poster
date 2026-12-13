<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Enums\ShotDefectKind;
use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;

final class TakeDefectData extends TakeIntervalData
{
    public function __construct(
        #[Min(0)] int $start_ms,
        #[Min(1)] int $end_ms,
        public ShotDefectKind $kind,
        #[Min(1), Max(1000)] public string $evidence,
        #[Between(0, 1)] public float $confidence,
    ) {
        parent::__construct($start_ms, $end_ms);
    }
}
