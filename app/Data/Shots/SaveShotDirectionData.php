<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class SaveShotDirectionData extends Data
{
    public function __construct(#[Min(0)] public int $expected_version, #[Min(1), Max(5000)] public string $action, #[Max(2000)] public string $camera) {}
}
