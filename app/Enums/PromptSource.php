<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum PromptSource: string
{
    use EnumTrait;

    case STANDALONE = 'standalone';
    case SERIES = 'series';
}
