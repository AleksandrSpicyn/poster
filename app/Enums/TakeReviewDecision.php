<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum TakeReviewDecision: string
{
    use EnumTrait;

    case ACCEPTED = 'accepted';
    case REJECTED = 'rejected';
    case PARTIAL = 'partial';
}
