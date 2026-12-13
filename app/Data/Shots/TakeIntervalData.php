<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

class TakeIntervalData extends Data
{
    public function __construct(#[Min(0)] public int $start_ms, #[Min(1)] public int $end_ms) {}
}
