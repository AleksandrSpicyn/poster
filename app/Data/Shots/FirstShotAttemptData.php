<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Models\Prompt;

final readonly class FirstShotAttemptData
{
    public function __construct(public ?Prompt $take = null, public bool $missingHistory = false) {}
}
