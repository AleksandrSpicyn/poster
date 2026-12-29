<?php

declare(strict_types=1);

namespace App\Actions\Series;

use App\Data\Series\GetSeriesListData;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\User;
use App\Repositories\PromptRepository;
use App\Tasks\Series\GetSeriesList;
use Illuminate\Pagination\LengthAwarePaginator;

readonly class GetSeriesListAction
{
    public function __construct(private GetSeriesList $getSeries, private PromptRepository $prompts) {}

    public function archiveCount(User $owner): int
    {
        return $this->prompts->archiveCount($owner);
    }

    /** @return LengthAwarePaginator<int, Prompt> */
    public function archivePage(User $owner, int $page): LengthAwarePaginator
    {
        return $this->prompts->archivePage($owner, $page);
    }

    /** @return LengthAwarePaginator<int, Series> */
    public function run(User $owner, GetSeriesListData $data): LengthAwarePaginator
    {
        return $this->getSeries->run($owner, $data);
    }
}
