<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Data\Episodes\EpisodeWorkspaceData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Repositories\EpisodeRepository;

class GetEpisode
{
    public function __construct(private readonly EpisodeRepository $episodes) {}

    public function run(Episode $episode, ?EpisodeRevision $revision = null): EpisodeWorkspaceData
    {
        return $this->episodes->workspace($episode, $revision);
    }
}
