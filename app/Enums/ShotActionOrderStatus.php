<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum ShotActionOrderStatus: string
{
    use EnumTrait;

    case INSUFFICIENT_EVIDENCE = 'insufficient_evidence';
    case RESPONSE_BEFORE_PREREQUISITE = 'response_before_prerequisite';
    case OBSERVED_IN_ORDER = 'observed_in_order';
}
