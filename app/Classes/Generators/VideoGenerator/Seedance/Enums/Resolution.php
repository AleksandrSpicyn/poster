<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Seedance\Enums;

use App\Traits\EnumTrait;

enum Resolution: string
{
    use EnumTrait;

    case SD = '480p';
    case HD = '720p';
    case FULL_HD = '1080p';
    case UHD = '4k';

    /** @param array<array-key, mixed>|null $specification */
    public static function fromSpecification(?array $specification): ?self
    {
        $value = $specification['video_resolution'] ?? null;

        return is_string($value) ? self::from($value) : null;
    }
}
