<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Data\Episodes\ShotStateFactData;
use Spatie\LaravelData\Data;

final class PlannedShotStateData extends Data
{
    /**
     * @param list<ShotStateFactData> $before
     * @param list<ShotStateFactData> $after
     */
    public function __construct(public array $before, public array $after) {}
}
