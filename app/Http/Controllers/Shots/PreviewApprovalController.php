<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\PreviewVideoApprovalAction;
use App\Data\Shots\ApproveOpeningFrameData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Http\JsonResponse;

final class PreviewApprovalController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, GenerationOperation $operation, ApproveOpeningFrameData $data, PreviewVideoApprovalAction $action): JsonResponse
    {
        return response()->json($action->run($series, $prompt, $operation, $data->asset_id));
    }
}
