<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\TakeReviewDecision;
use App\Models\GenerationOperation;
use App\Models\GenerationProviderUsage;
use App\Models\Prompt;
use App\Models\Shot;
use Illuminate\Support\Collection;

final class CompareReviewedTakes
{
    /**
     * @param Collection<int, Shot> $versions
     * @return array<string, mixed>
     */
    public function run(Shot $shot, Collection $versions): array
    {
        $current = $versions->firstWhere('id', $shot->id) ?? $shot;
        $result = $this->forVersion($current);

        foreach ($versions as $previous) {
            if ($previous->id !== $shot->id) {
                array_push($result['variants'], ...$this->forVersion($previous)['variants']);
            }
        }

        return $result;
    }

    /** @return array{shot_id:int,position:int,duration_ms:int,reused_copies:int,imported_videos:int,plan_type:?string,dialogue_lines:int,variants:list<array<string,mixed>>} */
    private function forVersion(Shot $shot): array
    {
        $copies = $shot->prompts->filter(fn(Prompt $take): bool => $take->reusedFromId() !== null);
        $imports = $shot->prompts->filter(fn(Prompt $take): bool => $take->isImportedVideo());
        $originals = $shot->prompts->diff($copies)->diff($imports)->sortBy('id');
        $variants = $originals->groupBy(function (Prompt $take): string {
            $input = $take->input_snapshot ?? [];
            unset($input['actor_id'], $input['request_key'], $input['loopling_quote']);

            $operation = $take->generationOperations->firstWhere('stage', GenerationOperationStage::VIDEO);
            $frame = $this->openingHash($take);
            $target = $this->videoTarget($input, $operation);

            return Snapshot::hash([
                ...($target === $this->videoTarget($input, null) ? [] : ['video_target' => $target]),
                'snapshot' => $input,
                'incomplete_snapshot_take_id' => $this->hasPreparation($input, $frame, $target['model']) ? null : $take->id,
                'opening_sha256' => $frame,
                'submission_payload' => $operation?->result_snapshot['submission_payload'] ?? null,
                'submission_audio_inputs' => $operation?->result_snapshot['submission_audio_inputs'] ?? null,
                'result_models' => $take->receipts->pluck('result_model')->filter()->unique()->sort()->values()->all(),
            ]);
        })->map(function (Collection $takes, string $hash) use ($shot): array {
            /** @var Prompt $sample */
            $sample = $takes->first();
            $input = $sample->input_snapshot ?? [];
            $attempts = $takes->filter($this->videoAttempt(...));
            $reviews = $takes->map(fn(Prompt $take) => $take->humanReview)->filter();
            $receipts = $takes->flatMap(fn(Prompt $take) => $take->receipts);
            $known = $receipts->whereNotNull('charge_e8')->whereNotNull('currency');

            $frame = $this->openingHash($sample);
            $operation = $sample->generationOperations->firstWhere('stage', GenerationOperationStage::VIDEO);
            $payload = $operation?->result_snapshot['submission_payload'] ?? null;
            $target = $this->videoTarget($input, $operation);

            return [
                'source_shot_id' => $shot->id, 'revision_id' => $shot->scene?->episode_revision_id, 'revision_number' => $shot->scene?->episodeRevision?->number,
                'plan_type' => $shot->plan_type, 'dialogue_lines' => count(is_array($input['dialogue'] ?? null) ? $input['dialogue'] : ($shot->dialogue ?? [])),
                'preparation_hash' => $hash, 'preparation_known' => $this->hasPreparation($input, $frame, $target['model']), 'opening_sha256' => $frame, ...$target,
                'result_models' => $receipts->pluck('result_model')->filter()->unique()->sort()->values()->all(),
                'resolution' => data_get($payload, 'resolution') ?? data_get($input, 'video.resolution'), 'duration' => data_get($payload, 'duration') ?? data_get($input, 'video.duration'),
                'reference_count' => count((array) ($input['video_references'] ?? [])), 'animatic' => isset($input['animatic']),
                'take_ids' => $takes->pluck('id')->values()->all(), 'repetitions' => $attempts->count(), 'unconfirmed_attempts' => $takes->count() - $attempts->count(), 'reviewed' => $reviews->count(),
                'accepted' => $reviews->where('decision', TakeReviewDecision::ACCEPTED)->count(),
                'rejected' => $reviews->where('decision', TakeReviewDecision::REJECTED)->count(),
                'partial' => $reviews->where('decision', TakeReviewDecision::PARTIAL)->count(),
                'usable_ms' => $reviews->sum('usable_ms'), 'observed_ms' => $reviews->sum('duration_ms'),
                'insufficient_repeats' => $reviews->count() < 2, 'takes_without_receipt' => $attempts->filter(fn(Prompt $take): bool => $take->receipts->isEmpty())->count(),
                'receipts_without_amount' => $receipts->count() - $known->count(),
                'charges' => $known->groupBy('currency')->map(fn($rows, $currency): array => ['currency' => $currency, 'amount_e8' => $rows->sum(fn(GenerationProviderUsage $row): int => $row->charge_e8 ?? 0)])->values()->all(),
            ];
        })->values();

        return ['shot_id' => $shot->id, 'position' => $shot->position, 'duration_ms' => $shot->duration_ms,
            'reused_copies' => $copies->count(), 'imported_videos' => $imports->count(), 'plan_type' => $shot->plan_type, 'dialogue_lines' => count($shot->dialogue ?? []), 'variants' => array_values($variants->all())];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{provider:?string,model:?string}
     */
    private function videoTarget(array $input, ?GenerationOperation $operation): array
    {
        $provider = $operation?->provider->value ?? data_get($input, 'video.provider');
        $model = data_get($operation?->result_snapshot, 'submission_payload.model') ?? $operation->model ?? data_get($input, 'video.model');

        return ['provider' => is_string($provider) ? $provider : null, 'model' => is_string($model) ? $model : null];
    }

    /** @param array<string, mixed> $input */
    private function hasPreparation(array $input, ?string $frame, ?string $model): bool
    {
        $prompt = $input['video_prompt'] ?? null;

        return $frame !== null && is_string($model) && trim($model) !== '' && is_string($prompt) && trim($prompt) !== '';
    }

    private function videoAttempt(Prompt $take): bool
    {
        if ($take->generated || $take->humanReview !== null || $take->receipts->isNotEmpty()) {
            return true;
        }
        $operation = $take->generationOperations->firstWhere('stage', GenerationOperationStage::VIDEO);

        return $operation !== null && ($operation->external_id !== null || in_array($operation->status, [
            GenerationOperationStatus::SUBMITTED, GenerationOperationStatus::RUNNING, GenerationOperationStatus::SUCCEEDED,
        ], true));
    }

    private function openingHash(Prompt $take): ?string
    {
        $op = $take->generationOperations->firstWhere('stage', GenerationOperationStage::VIDEO);
        $hash = $op?->result_snapshot['opening_frame_sha256'] ?? $op?->result_snapshot['approved_frame_sha256'] ?? null;

        return is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1 ? $hash : null;
    }
}
