<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Data\Episodes\EpisodeScriptData;
use App\Data\Episodes\EpisodeWorkspaceData;
use App\Models\Episode;
use App\Repositories\EpisodeRepository;

class GetEpisode
{
    public function __construct(private readonly EpisodeRepository $episodes) {}

    public function run(Episode $episode): EpisodeWorkspaceData
    {
        $workspace = $this->episodes->workspace($episode);
        $revision = $episode->currentRevision;
        $workspace->script = $revision === null ? null : EpisodeScriptData::fromRevision($revision);

        return $workspace;
    }
}
