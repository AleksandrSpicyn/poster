<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum TakeRepairMethod: string
{
    use EnumTrait;

    case USE_ORIGINAL = 'use_original';
    case TRIM = 'trim';
    case TRIM_AND_SPLICE = 'trim_and_splice';
    case REPLACE_AUDIO = 'replace_audio';
    case LIP_SYNC = 'lip_sync';
    case MASKED_INPAINT = 'masked_inpaint';
    case REVIEW_LOCAL_REPAIR = 'review_local_repair';
    case RETIME_DIALOGUE = 'retime_dialogue';
    case CHECK_TRANSITION = 'check_transition';

    public static function forDefect(ShotDefectKind $kind): self
    {
        return match ($kind) {
            ShotDefectKind::AUDIO => self::REPLACE_AUDIO,
            ShotDefectKind::ARTICULATION => self::LIP_SYNC,
            ShotDefectKind::ANATOMY, ShotDefectKind::IDENTITY => self::MASKED_INPAINT,
            default => self::REVIEW_LOCAL_REPAIR,
        };
    }
}
