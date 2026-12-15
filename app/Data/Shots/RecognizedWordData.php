<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class RecognizedWordData extends Data
{
    public function __construct(
        #[Max(128)] public string $text,
        #[Min(0)] public int $start_ms,
        #[Min(1)] public int $end_ms,
        #[Between(0, 1)] public float $probability,
    ) {}
}
