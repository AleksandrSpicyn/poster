<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class IntermediateFrameData extends Data
{
    public function __construct(#[Min(1)] public int $media_id, #[Min(1)] public int $time_ms) {}
}
