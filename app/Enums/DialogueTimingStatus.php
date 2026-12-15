<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum DialogueTimingStatus: string
{
    use EnumTrait;

    case TRANSCRIPT_UNAVAILABLE = 'transcript_unavailable';
    case INCONCLUSIVE = 'inconclusive';
    case WITHIN_TOLERANCE = 'within_tolerance';
    case OUTSIDE_WINDOW = 'outside_window';
}
