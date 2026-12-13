<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\PreviewTakeRequestAction;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Http\JsonResponse;

final class TakeRequestController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, PreviewTakeRequestAction $action): JsonResponse
    {
        return response()->json($action->run($prompt));
    }
}
