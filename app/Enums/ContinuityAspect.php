<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum ContinuityAspect: string
{
    use EnumTrait;

    case CHARACTER = 'character';
    case WARDROBE = 'wardrobe';
    case PROP = 'prop';
    case LOCATION = 'location';
    case GEOMETRY = 'geometry';
    case SCREEN_DIRECTION = 'screen_direction';
}
