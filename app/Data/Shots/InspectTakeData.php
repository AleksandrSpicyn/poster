<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Spatie\LaravelData\Data;

final class InspectTakeData extends Data
{
    public function __construct(public ?TakeIntervalData $inspection_window = null, public ?TakeTranscriptData $transcript = null, public bool $inspect_transitions = false) {}
}
