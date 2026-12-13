<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\UpdateShotDraftAction;
use App\Data\Shots\SaveShotDirectionData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Http\JsonResponse;

final class SaveDirectionController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, SaveShotDirectionData $data, UpdateShotDraftAction $action): JsonResponse
    {
        $saved = $action->run($shot, $data->expected_version, $data->only('action', 'camera')->toArray());

        return response()->json(['revision_id' => $saved->id]);
    }
}
