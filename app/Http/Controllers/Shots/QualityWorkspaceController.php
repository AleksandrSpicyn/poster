<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\ShowShotQualityWorkspaceAction;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Http\JsonResponse;

final class QualityWorkspaceController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, ShowShotQualityWorkspaceAction $action): JsonResponse
    {
        return response()->json($action->run($shot, $revision, $series));
    }
}
