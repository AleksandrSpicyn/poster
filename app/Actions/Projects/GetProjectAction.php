<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Data\GetPromptsListData;
use App\Data\OpusClip\GamingTrendReport;
use App\Models\OpusClip;
use App\Models\Project;
use App\Tasks\OpusClip\GetOpusClips;
use App\Tasks\Projects\GetProject;
use Illuminate\Pagination\LengthAwarePaginator;

readonly class GetProjectAction
{
    public function __construct(private GetProject $getProject, private GetOpusClips $getClips) {}

    public function run(Project $project): Project
    {
        return $this->getProject->run($project);
    }

    /** @return LengthAwarePaginator<int, OpusClip> */
    public function clips(Project $project, GetPromptsListData $filters): LengthAwarePaginator
    {
        return $this->getClips->run($project, $filters);
    }

    /** @return list<GamingTrendReport> */
    public function trends(Project $project): array
    {
        return $this->getClips->trends($project);
    }
}
