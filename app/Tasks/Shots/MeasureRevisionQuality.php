<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Story\Snapshot;
use App\Data\Shots\AcceptedShotIntervalsData;
use App\Data\Shots\FirstShotAttemptData;
use App\Data\Shots\PreparationCostReportData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\TakeReviewDecision;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\GenerationProviderUsage;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\TakeReview;
use Illuminate\Support\Collection;

final class MeasureRevisionQuality
{
    /**
     * @param Collection<int, Shot> $history
     * @return array<string, mixed>
     */
    public function lineage(Collection $history, AcceptedShotIntervalsData $intervals): array
    {
        $selected = collect($intervals->clips)->mapWithKeys(static fn(array $clip): array => [$clip['prompt_id'] => $clip['prompt_id']]);
        $groups = $history->groupBy(fn(Shot $shot): int => $shot->origin_shot_id ?? $shot->id);
        $plans = $groups->map(function (Collection $versions, int $origin) use ($selected): array {
            $takes = $versions->flatMap(fn(Shot $shot) => $shot->prompts)->sortBy('id');
            $copies = $takes->filter(fn(Prompt $take): bool => $take->reusedFromId() !== null);
            $selected = $this->selectedTakeIds($takes, $selected);
            $attempt = $this->firstAttempt($takes);
            $first = $attempt->take;
            $complete = $first instanceof Prompt && $this->finishedFirst($first, $selected->has($first->id));
            $decision = null;

            if ($complete) {
                if ($selected->has($first->id) || $first->humanReview?->decision === TakeReviewDecision::ACCEPTED) {
                    $decision = true;
                } elseif ($first->humanReview !== null || $selected->isNotEmpty() || $this->failedVideo($first)) {
                    $decision = false;
                }
            }
            $receipts = $takes->flatMap(fn(Prompt $take) => $take->receipts);

            return ['origin_shot_id' => $origin, 'shot_ids' => $versions->pluck('id')->values()->all(), 'takes' => $takes->count(),
                'reused_copies' => $copies->count(), 'imported_videos' => $takes->filter(fn(Prompt $take): bool => $take->isImportedVideo())->count(), 'missing_first_history' => $attempt->missingHistory, 'completed_first' => $complete, 'accepted_first' => $decision, 'confirmed_paid_attempts' => $receipts->filter(fn(GenerationProviderUsage $row): bool => $row->charge_e8 !== null && $row->charge_e8 > 0 && $row->currency !== null)->count()];
        })->values();
        $completed = $plans->where('completed_first', true);
        $missingHistory = $plans->whereStrict('missing_first_history', true)->count();
        $waiting = $completed->whereNull('accepted_first')->count();

        return ['plans' => $plans->all(), 'completed_first_attempts' => $completed->count(), 'awaiting_decision' => $waiting, 'missing_first_histories' => $missingHistory,
            'first_pass_yield' => $completed->isEmpty() || $waiting !== 0 || $missingHistory !== 0 ? null : $completed->whereStrict('accepted_first', true)->count() / $completed->count()];
    }

    /**
     * @param Collection<int, Prompt> $takes One shot or its known revision lineage.
     * @param Collection<int, int> $selected Index of take IDs in the accepted assembly.
     * @return Collection<int, int>
     */
    private function selectedTakeIds(Collection $takes, Collection $selected): Collection
    {
        $byId = $takes->keyBy('id');
        $chosen = $selected->intersectByKeys($byId);

        // Copy links always point to a smaller ID, so one reverse pass also resolves copies of copies.
        foreach ($byId->sortKeysDesc() as $take) {
            $source = $take->reusedFromId();

            if ($source !== null && $chosen->has($take->id) && $byId->has($source)) {
                $chosen->put($source, $source);
            }
        }

        return $chosen;
    }

    /** @param Collection<int, Prompt> $takes */
    private function firstAttempt(Collection $takes): FirstShotAttemptData
    {
        foreach ($takes->sortBy('id')->groupBy('shot_id') as $version) {
            $expected = 1;

            foreach ($version->sortBy('take_number') as $take) {
                if ($take->take_number !== $expected++) {
                    return new FirstShotAttemptData(missingHistory: true);
                }

                if ($take->reusedFromId() === null && ! $take->isImportedVideo() && ! $this->stoppedBeforeVideo($take)) {
                    return new FirstShotAttemptData($take);
                }
            }
        }

        return new FirstShotAttemptData();
    }

    private function stoppedBeforeVideo(Prompt $take): bool
    {
        if ($take->generated || $take->receipts->isNotEmpty() || $take->generationOperations->isEmpty()) {
            return false;
        }
        $video = $take->generationOperations->firstWhere('stage', GenerationOperationStage::VIDEO);

        if ($video !== null) {
            return $video->status === GenerationOperationStatus::CANCELLED && $video->started_at === null && $video->external_id === null;
        }

        return $take->generationOperations->every(fn(GenerationOperation $op): bool => $op->stage === GenerationOperationStage::IMAGE
            && in_array($op->status, [GenerationOperationStatus::CANCELLED, GenerationOperationStatus::FAILED, GenerationOperationStatus::ABANDONED], true));
    }

    private function finishedFirst(Prompt $take, bool $selected): bool
    {
        return $take->generated || $selected || $take->humanReview !== null || $take->generationOperations->contains(fn(GenerationOperation $op): bool => $op->stage === GenerationOperationStage::VIDEO && in_array($op->status, [GenerationOperationStatus::FAILED, GenerationOperationStatus::SUCCEEDED], true));
    }

    private function failedVideo(Prompt $take): bool
    {
        return $take->generationOperations->contains(fn(GenerationOperation $op): bool => $op->stage === GenerationOperationStage::VIDEO && $op->status === GenerationOperationStatus::FAILED);
    }

    /** @return array<string, mixed> */
    public function run(EpisodeRevision $revision, AcceptedShotIntervalsData $intervals): array
    {
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots);
        $takes = $shots->flatMap(fn(Shot $shot) => $shot->prompts);
        $receipts = $takes->flatMap(fn(Prompt $take) => $take->receipts);
        $known = $receipts->filter(fn(GenerationProviderUsage $row): bool => $row->charge_e8 !== null && $row->currency !== null);
        $assembly = $revision->episode?->acceptedAssembly;
        $clips = collect($intervals->clips);
        $seconds = $clips->sum(fn(array $clip): int => $clip['trim_end_ms'] - $clip['trim_start_ms']) / 1000;
        $selectedTakeIds = $clips->mapWithKeys(static fn(array $clip): array => [$clip['prompt_id'] => $clip['prompt_id']]);
        $chosen = $shots->flatMap(fn(Shot $shot) => $this->selectedTakeIds($shot->prompts, $selectedTakeIds)->keys())->flip();
        $attempts = $shots->map(fn(Shot $shot): FirstShotAttemptData => $this->firstAttempt($shot->prompts));
        $missingHistory = $attempts->filter(fn(FirstShotAttemptData $attempt): bool => $attempt->missingHistory)->count();
        $firstNumbers = $attempts->map(fn(FirstShotAttemptData $attempt): ?Prompt => $attempt->take)->filter();
        $first = $firstNumbers->filter(fn(Prompt $take): bool => $this->finishedFirst($take, $chosen->has($take->id)));
        $accepted = $first->filter(fn(Prompt $take): bool => $chosen->has($take->id)
            || $take->humanReview?->decision === TakeReviewDecision::ACCEPTED)->count();
        $undecided = $first->filter(fn(Prompt $take): bool => $take->humanReview === null && ! $clips->contains('shot_id', $take->shot_id)
            && ! $this->failedVideo($take))->count();
        $unpriced = $receipts->count() - $known->count();
        $withoutReceipt = $takes->filter(fn(Prompt $take): bool => $take->receipts->isEmpty());
        $missing = $withoutReceipt->count();
        // A restored copy points to an older take. Carry the receipt forward only within the same shot.
        $receiptShots = $takes->filter(fn(Prompt $take): bool => $take->receipts->isNotEmpty())->pluck('shot_id', 'id')->all();

        foreach ($withoutReceipt->sortBy('id') as $take) {
            $sourceId = $take->reusedFromId();

            if ($sourceId !== null && $take->generationOperations->isEmpty() && ($receiptShots[$sourceId] ?? null) === $take->shot_id) {
                $receiptShots[$take->id] = $take->shot_id;
            }
        }

        $receiptGaps = $withoutReceipt->filter(function (Prompt $take) use ($selectedTakeIds, $receiptShots): bool {
            if ($this->stoppedBeforeVideo($take)) {
                return false;
            }

            $sourceId = $take->reusedFromId();

            if ($sourceId !== null && $take->generationOperations->isEmpty()) {
                return $selectedTakeIds->has($take->id) && ! isset($receiptShots[$take->id]);
            }

            return ! $take->isImportedVideo() || $selectedTakeIds->has($take->id);
        })->count();
        $paid = $known->filter(fn(GenerationProviderUsage $row): bool => $row->charge_e8 > 0)->count();
        $approvedShots = $clips->pluck('shot_id')->unique()->count();

        $cohortHash = PreparationCostReportData::cohortHash($revision);
        $preparation = $revision->preparation_cost_report;
        $currentPreparation = $preparation !== null && $cohortHash === $preparation['cohort_hash'];
        $videoAmounts = $known->groupBy('currency')->map(fn($rows): int => $rows->sum(fn(GenerationProviderUsage $row): int => $row->charge_e8 ?? 0));
        $preparationAmounts = collect($currentPreparation ? $preparation['lines'] : [])->groupBy('currency')->map(fn($rows): int => $rows->sum(fn(array $line): int => $line['amount_e8']));
        $unmatched = $takes->sum(fn(Prompt $take): int => $take->generationOperations->filter(fn(GenerationOperation $op): bool => $op->stage === GenerationOperationStage::VIDEO
            && ! $take->receipts->contains(fn(GenerationProviderUsage $receipt): bool => $receipt->operation_id === $op->id
                || ($op->external_id !== null && $receipt->external_id === $op->external_id && $receipt->provider === $op->provider?->value))
            && ! in_array($op->status, [GenerationOperationStatus::CANCELLED, GenerationOperationStatus::PLANNED, GenerationOperationStatus::FRAME_REVIEW], true))->count());
        $neverSubmitted = $takes->filter(fn(Prompt $take): bool => $this->stoppedBeforeVideo($take))->count();
        $completeVideo = $intervals->complete && ! $intervals->usesEarlierRevision && $unpriced === 0 && $receiptGaps === 0 && $unmatched === 0;
        $allCosts = $currentPreparation && $completeVideo && $seconds > 0
            ? $videoAmounts->keys()->merge($preparationAmounts->keys())->unique()->map(function ($currency) use ($videoAmounts, $preparationAmounts, $seconds): array {
                $video = $videoAmounts->get($currency, 0);
                $other = $preparationAmounts->get($currency, 0);

                return ['currency' => $currency, 'video_e8' => $video, 'preparation_e8' => $other,
                    'total_e8' => $video + $other, 'per_approved_second_e8' => ($video + $other) / $seconds];
            })->values()->all() : null;

        $assessments = $takes->map(fn(Prompt $take) => $take->humanReview)->filter();
        $reviewHistory = $takes->flatMap(fn(Prompt $take) => $take->humanReviews);
        $timed = $reviewHistory->filter(fn(TakeReview $review): bool => isset($review->observations['review_seconds']));
        $withDefect = $assessments->filter(fn(TakeReview $review): bool => array_intersect(['identity', 'continuity'], array_column($review->observations['defects'], 'kind')) !== []);
        $originalVideos = $takes->filter(fn(Prompt $take): bool => $take->reusedFromId() === null && ! $take->isImportedVideo()
            && ($take->generated || $take->humanReview !== null || $selectedTakeIds->has($take->id)))->keyBy('id');
        $reviewedOriginals = $originalVideos->filter(fn(Prompt $take): bool => $take->humanReview !== null)->count();
        $defectiveOriginals = $withDefect->filter(fn(TakeReview $review): bool => $originalVideos->has($review->prompt_id))->count();

        $firstTake = $takes->sortBy('created_at')->first()?->created_at;
        $approvedAt = $assembly?->episode_revision_id === $revision->id ? $assembly->accepted_at : null;

        return [
            'identity_or_continuity_defect_rate' => $assessments->isEmpty() ? null : $withDefect->count() / $assessments->count(),
            'original_video_defects' => [
                'videos' => $originalVideos->count(), 'reviewed' => $reviewedOriginals, 'with_identity_or_continuity_defect' => $defectiveOriginals,
                'rate' => $reviewedOriginals > 0 && $reviewedOriginals === $originalVideos->count() ? $defectiveOriginals / $reviewedOriginals : null,
            ],
            'human_review_entries' => $reviewHistory->count(), 'untimed_reviews' => $reviewHistory->count() - $timed->count(),
            'timed_reviews' => $timed->count(), 'recorded_review_seconds' => $timed->isEmpty() ? null : $timed->sum(fn(TakeReview $review): int => $review->observations['review_seconds'] ?? 0),
            'seconds_to_assembly_acceptance' => $firstTake !== null && $approvedAt !== null && $approvedAt >= $firstTake ? $firstTake->diffInSeconds($approvedAt) : null,
            'revision_id' => $revision->id, 'planned_shots' => $shots->count(), 'takes' => $takes->count(),
            'imported_videos' => $takes->filter(fn(Prompt $take): bool => $take->isImportedVideo())->count(),
            'completed_first_attempts' => $first->count(), 'accepted_first_takes' => $accepted,
            'missing_first_histories' => $missingHistory, 'first_attempts_awaiting_decision' => $undecided, 'unfinished_first_attempts' => $firstNumbers->count() - $first->count(), 'reused_copies' => $takes->filter(fn(Prompt $take): bool => $take->reusedFromId() !== null)->count(),
            'first_pass_yield' => $missingHistory === 0 && $undecided === 0 && $first->isNotEmpty() ? $accepted / $first->count() : null,
            'accepted_assembly_seconds' => $assembly?->episode_revision_id === $revision->id && is_int($delivery = $assembly->duration_ms ?? $assembly->manifest['duration_ms'] ?? null) && $delivery > 0 ? $delivery / 1000 : null,
            'approved_shots' => $intervals->complete ? $approvedShots : null, 'approved_seconds' => $intervals->complete ? $seconds : null, 'accepted_intervals_complete' => $intervals->complete, 'uses_earlier_revision' => $intervals->usesEarlierRevision, 'confirmed_paid_attempts' => $paid,
            'preparation_cohort_hash' => $cohortHash, 'preparation_report_current' => $currentPreparation,
            'preparation_report_hash' => $preparation === null ? null : Snapshot::hash($preparation),
            'preparation_report_reference' => $preparation['report_reference'] ?? null, 'attributable_cost_per_approved_second' => $allCosts,
            'video_operations_without_receipt' => $unmatched, 'takes_stopped_before_video' => $neverSubmitted,
            'average_paid_attempts' => $approvedShots > 0 && $completeVideo ? $paid / $approvedShots : null,
            'takes_without_receipt' => $missing, 'takes_with_unresolved_video_cost' => $receiptGaps, 'receipts_without_amount' => $unpriced, 'human_reviews' => $assessments->count(),
            'recorded_video_charges' => $known->groupBy('currency')->map(fn($rows, $currency): array => ['currency' => $currency, 'amount_e8' => $rows->sum(fn(GenerationProviderUsage $row): int => $row->charge_e8 ?? 0),
                'per_approved_second_e8' => $completeVideo && $seconds > 0 ? $rows->sum(fn(GenerationProviderUsage $row): int => $row->charge_e8 ?? 0) / $seconds : null])->values()->all(),
        ];
    }
}
