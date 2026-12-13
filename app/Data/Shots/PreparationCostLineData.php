<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class PreparationCostLineData extends Data
{
    public function __construct(
        #[Max(180)] public string $receipt_line,
        #[Regex('/\A[A-Z]{3}\z/')] public string $currency,
        #[Between(0, 100_000_000_000_000)] public int $amount_e8,
    ) {}
}
