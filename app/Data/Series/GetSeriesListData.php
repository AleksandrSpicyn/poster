<?php

declare(strict_types=1);

namespace App\Data\Series;

use App\Enums\SeriesEpisodeState;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

class GetSeriesListData extends Data
{
    public function __construct(
        #[Min(1)] public int $page = 1,
        public bool $active = false,
        #[In(SeriesEpisodeState::WORK->value, SeriesEpisodeState::READY->value)] public ?SeriesEpisodeState $state = null,
    ) {}
}
