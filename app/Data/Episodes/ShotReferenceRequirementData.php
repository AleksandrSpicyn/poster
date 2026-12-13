<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use App\Enums\ReferenceView;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class ShotReferenceRequirementData extends Data
{
    public function __construct(
        #[Min(1)] public int $character_id,
        public ?ReferenceView $view = null,
        #[Max(120)] public ?string $wardrobe = null,
        #[Max(120)] public ?string $pose = null,
        #[Max(120)] public ?string $emotion = null,
        #[Max(120)] public ?string $style = null,
    ) {}

    /** @return array<string, string> */
    public function criteria(): array
    {
        return array_filter(
            ['view' => $this->view?->value, 'wardrobe' => $this->wardrobe, 'pose' => $this->pose, 'emotion' => $this->emotion, 'style' => $this->style],
            static fn(?string $value): bool => $value !== null && $value !== '',
        );
    }
}
