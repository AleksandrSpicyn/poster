<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum DialogueAcousticStatus: string
{
    use EnumTrait;

    case CANDIDATE = 'candidate';
    case INCONCLUSIVE = 'inconclusive';
    case AUDIO_UNAVAILABLE = 'audio_unavailable';
}
