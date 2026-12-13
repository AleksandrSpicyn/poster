<?php

declare(strict_types=1);

namespace App\Data\Series;

use App\Enums\AssetUsageRights;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

final class AssetMetadataData extends Data
{
    public function __construct(
        public AssetUsageRights $rights = AssetUsageRights::UNKNOWN,
        #[Max(500)] public ?string $usage_note = null,
        #[Max(120)] public ?string $wardrobe = null,
        #[Max(120)] public ?string $pose = null,
        #[Max(120)] public ?string $emotion = null,
        #[Max(120)] public ?string $style = null,
        #[Max(300)] public ?string $state = null,
    ) {}
}
