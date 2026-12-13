<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\RecordTakeReviewAction;
use App\Data\Shots\TakeReviewData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class RecordReviewController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, TakeReviewData $data, #[CurrentUser] User $owner, RecordTakeReviewAction $action): JsonResponse
    {
        $review = $action->run($series->project_id, $shot->id, $prompt->id, $data, $owner);

        return response()->json(['id' => $review->id, 'version' => $review->version, 'usable_ms' => $review->usable_ms, 'continuity_differences' => $review->observations['continuity_differences'] ?? []]);
    }
}
