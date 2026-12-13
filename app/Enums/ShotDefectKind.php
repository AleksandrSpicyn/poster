<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum ShotDefectKind: string
{
    use EnumTrait;

    case IDENTITY = 'identity';
    case ANATOMY = 'anatomy';
    case MOTION = 'motion';
    case CONTINUITY = 'continuity';
    case ARTICULATION = 'articulation';
    case AUDIO = 'audio';
    case STAGING = 'staging';
    case OTHER = 'other';
}
