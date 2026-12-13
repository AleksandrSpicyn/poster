<?php

declare(strict_types=1);

namespace App\Data\Shots;

final readonly class AcceptedShotIntervalsData
{
    /** @param list<array{shot_id:int,prompt_id:int,trim_start_ms:int,trim_end_ms:int}> $clips */
    public function __construct(public array $clips = [], public bool $complete = true, public bool $usesEarlierRevision = false) {}
}
