<?php

declare(strict_types=1);

namespace App\Enums;

use App\Classes\Generators\VideoGenerator\Seedance\Enums\Model as SeedanceModel;
use App\Classes\Generators\VideoGenerator\Seedance\Enums\Resolution;
use App\Traits\EnumTrait;

enum VideoModel: string
{
    use EnumTrait;

    case LOOPLING_SEEDANCE_2 = 'seedance-2.0';
    case LOOPLING_FLASH = 'seedance-2.5-flash';
    case LOOPLING_MAGI = 'magi-2';
    case V2_5_FLASH = SeedanceModel::V2_5_FLASH->value;
    case V2_5 = SeedanceModel::V2_5->value;
    case V2_0 = SeedanceModel::V2_0->value;
    case V2_0_FAST = SeedanceModel::V2_0_FAST->value;
    case V2_0_MINI = SeedanceModel::V2_0_MINI->value;

    /** Read the optional model from a stored series brief or screenplay snapshot. */
    public static function fromSpecification(mixed $specification): ?self
    {
        $model = is_array($specification) ? $specification['video_model'] ?? null : null;

        return is_string($model) ? self::from($model) : null;
    }

    public function provider(): VideoProvider
    {
        return match ($this) {
            self::LOOPLING_SEEDANCE_2, self::LOOPLING_FLASH, self::LOOPLING_MAGI => VideoProvider::LOOPLING,
            default => VideoProvider::SEEDANCE,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::LOOPLING_SEEDANCE_2 => 'Loopling · Seedance 2.0',
            self::LOOPLING_FLASH => 'Loopling · Seedance 2.5 Flash',
            self::LOOPLING_MAGI => 'Loopling · MAGI-2',
            default => SeedanceModel::from($this->value)->label(),
        };
    }

    public function supports(Resolution $resolution): bool
    {
        return match ($this) {
            self::LOOPLING_SEEDANCE_2 => in_array($resolution, [Resolution::SD, Resolution::HD, Resolution::FULL_HD], true),
            self::LOOPLING_MAGI => $resolution === Resolution::FULL_HD,
            self::LOOPLING_FLASH => in_array($resolution, [Resolution::SD, Resolution::HD], true),
            default => SeedanceModel::from($this->value)->supports($resolution),
        };
    }
}
