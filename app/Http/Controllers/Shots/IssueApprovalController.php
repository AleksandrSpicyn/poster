<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\IssueVideoApprovalAction;
use App\Data\Shots\IssueVideoApprovalData;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class IssueApprovalController
{
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, GenerationOperation $operation, IssueVideoApprovalData $data, #[CurrentUser] User $owner, IssueVideoApprovalAction $action): JsonResponse
    {
        return response()->json($action->run($series, $prompt, $operation, $owner, $data));
    }
}
