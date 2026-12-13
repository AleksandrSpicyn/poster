<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum VideoResolution: string
{
    use EnumTrait;

    case SD = '480p';
    case HD = '720p';
    case FULL_HD = '1080p';
    case UHD = '4k';
    case HAILUO_512 = '512P';
    case HAILUO_768 = '768P';
    case HAILUO_1080 = '1080P';

    /** @param array<array-key, mixed>|null $specification */
    public static function fromSpecification(?array $specification): ?self
    {
        $value = $specification['video_resolution'] ?? null;

        return is_string($value) ? self::from($value) : null;
    }
}
