<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Story\Snapshot;
use App\Data\Shots\TakeReviewData;
use App\Models\TakeReview;
use App\Models\User;
use App\Repositories\PromptRepository;
use App\Repositories\TakeReviewRepository;
use App\Tasks\Shots\InspectTakeMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class RecordTakeReviewAction
{
    public function __construct(private PromptRepository $prompts, private TakeReviewRepository $reviews, private InspectTakeMedia $inspect) {}

    public function run(int $project, int $shot, int $takeId, TakeReviewData $data, ?User $human): TakeReview
    {
        return DB::transaction(function () use ($project, $shot, $takeId, $data, $human): TakeReview {
            $take = $this->prompts->findLockedOrFail($takeId);

            if ($take->project_id !== $project || $take->shot_id !== $shot) {
                throw ValidationException::withMessages(['take' => 'take_not_found']);
            }

            $hash = Snapshot::hash(['review' => $data->toArray(), 'human' => $human?->id]);
            $existing = $this->reviews->forRequest($takeId, $data->request_id);

            if ($existing instanceof TakeReview) {
                if ($existing->request_hash !== $hash) {
                    throw ValidationException::withMessages(['request_id' => 'request_conflict']);
                }

                return $existing;
            }

            if (($this->reviews->latest($takeId)->version ?? 0) !== $data->expected_version) {
                throw ValidationException::withMessages(['expected_version' => 'version_conflict']);
            }

            $media = $this->inspect->run($take);
            $differences = $data->continuityDifferences(data_get($take->input_snapshot, 'planned_state.after'));
            $review = new TakeReview([
                ...$media, 'prompt_id' => $takeId, 'user_id' => $human?->id, 'version' => $data->expected_version + 1,
                'request_id' => $data->request_id, 'request_hash' => $hash, 'decision' => $data->decision,
                'usable_ms' => $data->usableDuration($media['duration_ms']),
                'observations' => [...$data->only('defects', 'usable_intervals', 'observed_state', 'review_seconds')->toArray(), 'continuity_differences' => $differences],
            ]);
            $this->reviews->save($review);

            return $review;
        });
    }
}
