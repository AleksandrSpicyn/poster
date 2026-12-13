<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum AssetUsageRights: string
{
    use EnumTrait;

    case UNKNOWN = 'unknown';
    case OWNED = 'owned';
    case LICENSED = 'licensed';
    case RESTRICTED = 'restricted';
}
