<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Data\Episodes\EpisodeWorkspaceData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Repositories\EpisodeRepository;
use App\Tasks\Episodes\GetEpisode;
use Illuminate\Pagination\Paginator;

readonly class GetEpisodeAction
{
    public function __construct(private GetEpisode $getEpisode, private EpisodeRepository $episodes) {}

    /** @return Paginator<int, Prompt> */
    public function previousTakes(Episode $episode, int $projectId): Paginator
    {
        return $this->episodes->previousTakes($episode, $projectId);
    }

    public function run(Episode $episode, ?EpisodeRevision $revision = null): EpisodeWorkspaceData
    {
        return $this->getEpisode->run($episode, $revision);
    }
}
