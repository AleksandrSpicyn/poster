<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Seedance\Enums;

use App\Traits\EnumTrait;

enum Model: string
{
    use EnumTrait;

    case V2_5_FLASH = 'dreamina-seedance-2-5-flash-261115';
    case V2_5 = 'dreamina-seedance-2-5-260628';
    case V2_0 = 'dreamina-seedance-2-0-260128';
    case V2_0_FAST = 'dreamina-seedance-2-0-fast-260128';
    case V2_0_MINI = 'dreamina-seedance-2-0-mini-260615';

    /** Read the optional model from a stored series brief or screenplay snapshot. */
    public static function fromSpecification(mixed $specification): ?self
    {
        $model = is_array($specification) ? $specification['video_model'] ?? null : null;

        return is_string($model) ? self::from($model) : null;
    }

    public function label(): string
    {
        return match ($this) {
            self::V2_5 => 'Seedance 2.5',
            self::V2_5_FLASH => 'Seedance 2.5 Flash',
            self::V2_0 => 'Seedance 2.0',
            self::V2_0_FAST => 'Seedance 2.0 Fast',
            self::V2_0_MINI => 'Seedance 2.0 Mini',
        };
    }

    public function maxDuration(): int
    {
        return match ($this) {
            self::V2_5, self::V2_5_FLASH => 30,
            default => 15,
        };
    }

    public function supportsExtension(): bool
    {
        return in_array($this, [self::V2_5, self::V2_5_FLASH], true);
    }

    public function maxReferenceImages(): int
    {
        return match ($this) {
            self::V2_5 => 30,
            self::V2_5_FLASH => 10,
            default => 9,
        };
    }

    public function supports(Resolution $resolution): bool
    {
        return match ($resolution) {
            Resolution::SD, Resolution::HD => true,
            Resolution::FULL_HD => in_array($this, [self::V2_0, self::V2_5], true),
            Resolution::UHD => $this === self::V2_0,
        };
    }
}
