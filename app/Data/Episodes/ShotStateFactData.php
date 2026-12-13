<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use App\Enums\ContinuityAspect;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class ShotStateFactData extends Data
{
    public function __construct(
        public ContinuityAspect $aspect,
        #[Min(1), Max(120)] public string $subject,
        #[Min(1), Max(300)] public string $value,
    ) {}

    public function key(): string
    {
        return $this->aspect->value . '/' . $this->subject;
    }
}
