<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Prompt;
use App\Models\TakeReview;

/** @extends EloquentRepository<TakeReview> */
final readonly class TakeReviewRepository extends EloquentRepository
{
    protected function model(): string
    {
        return TakeReview::class;
    }

    public function forRequest(int $take, string $id): ?TakeReview
    {
        return TakeReview::query()->where('prompt_id', $take)->where('request_id', $id)->first();
    }

    public function humanVersion(int $take, int $version, int $owner): ?TakeReview
    {
        return TakeReview::query()->where('prompt_id', $take)->where('version', $version)->where('user_id', $owner)->first();
    }

    public function preferredForRepair(int $project, int $shot, int $take): ?TakeReview
    {
        return TakeReview::query()->where('prompt_id', $take)
            ->whereIn('prompt_id', Prompt::query()->select('id')->where('project_id', $project)->where('shot_id', $shot))
            ->orderByRaw('CASE WHEN user_id IS NULL THEN 1 ELSE 0 END')->latest('version')->first();
    }

    public function latest(int $take): ?TakeReview
    {
        return TakeReview::query()->where('prompt_id', $take)->latest('version')->first();
    }
}
