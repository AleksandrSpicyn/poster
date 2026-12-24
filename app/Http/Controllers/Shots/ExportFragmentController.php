<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Actions\Shots\ExportReviewedFragmentAction;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

final class ExportFragmentController
{
    /**
     * Сохранить выбранный интервал или склеить все пригодные интервалы одной оценки.
     *
     * @urlParam interval string required Индекс от нуля или all для всех интервалов. Example: all
     */
    public function __invoke(Series $series, Episode $episode, EpisodeRevision $revision, Scene $scene, Shot $shot, Prompt $prompt, int $version, string $interval, #[CurrentUser] User $owner, ExportReviewedFragmentAction $action): JsonResponse
    {
        $media = $action->run($prompt, $version, $interval === 'all' ? null : (int) $interval, $owner);

        return response()->json(['media_id' => $media->id, 'preview' => route('episodes.media.preview', $media)]);
    }
}
