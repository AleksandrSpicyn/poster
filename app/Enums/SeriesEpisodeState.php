<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Episode;
use App\Traits\EnumTrait;

enum SeriesEpisodeState: string
{
    use EnumTrait;

    case READY = 'ready';
    case WORK = 'work';
    case FAILED = 'failed';
    case CHECK = 'check';
    case PLAN = 'plan';

    public static function of(Episode $episode): self
    {
        return match (true) {
            $episode->validity !== EpisodeValidity::CURRENT => self::CHECK,
            $episode->accepted_assembly_id !== null => self::READY,
            $episode->script_generation_status === ScriptGenerationStatus::FAILED => self::FAILED,
            $episode->script_generation_status === ScriptGenerationStatus::OUTCOME_UNKNOWN => self::CHECK,
            $episode->current_revision_id !== null || $episode->script_generation_status !== null => self::WORK,
            default => self::PLAN,
        };
    }
}
