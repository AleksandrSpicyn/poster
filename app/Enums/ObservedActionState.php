<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum ObservedActionState: string
{
    use EnumTrait;

    case PENDING = 'pending';
    case ESTABLISHED = 'established';
    case UNCLEAR = 'unclear';
}
