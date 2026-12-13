<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Models\Shot;
use App\Repositories\GenerationOperationRepository;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ConsumeVideoApprovalAction
{
    public function __construct(private GenerationOperationRepository $operations, private CompileShotPreview $compiler) {}

    public function run(Shot $shot, int $project, int $series, int $operationId, string $approval, string $hash): GenerationOperation
    {
        return DB::transaction(function () use ($shot, $project, $series, $operationId, $approval, $hash): GenerationOperation {
            if (! $this->operations->forShotProject($operationId, $shot->id, $project) instanceof GenerationOperation) {
                throw ValidationException::withMessages(['approval' => 'approval_unavailable']);
            }

            $context = $this->operations->lockClaimContext($operationId, false);
            $operation = $context->operation;
            $receipt = $operation->result_snapshot ?? [];
            $grant = $receipt['submit_approval'] ?? null;

            if ($context->prompt->shot_id !== $shot->id || $context->project?->id !== $project || $context->series?->id !== $series
                || $operation->stage !== GenerationOperationStage::VIDEO || ! is_array($grant)
                || ($grant['id'] ?? null) !== $approval || ($grant['hash'] ?? null) !== $hash
                || $context->project->owner_id !== ($grant['approved_by'] ?? null)) {
                throw ValidationException::withMessages(['approval' => 'approval_unavailable']);
            }

            if (isset($grant['consumed_at'])) {
                return $operation;
            }

            if ($operation->status !== GenerationOperationStatus::FRAME_REVIEW || $operation->cancel_requested_at !== null
                || ! $context->project->is_active || $context->series->archived_at !== null || $context->series->cycle_paused_at !== null
                || ($grant['expires_at'] ?? 0) <= now()->timestamp) {
                throw ValidationException::withMessages(['approval' => 'approval_inactive']);
            }

            $snapshot = $operation->request_snapshot;
            $inputHash = Snapshot::hash($snapshot);
            $bound = Snapshot::hash(['operation' => $operationId, 'input' => $inputHash, 'frame' => $receipt['approved_frame_sha256'] ?? null, 'asset' => $receipt['approved_frame_id'] ?? null, 'payload' => Snapshot::hash($this->compiler->run($snapshot))]);
            $cost = data_get($snapshot, 'loopling_quote.estimated_cents');

            if ($bound !== $hash || $context->prompt->input_hash !== $inputHash || ! is_int($cost)
                || $cost !== ($grant['estimated_usd_cents'] ?? null) || $cost > ($grant['max_usd_cents'] ?? 0)) {
                throw ValidationException::withMessages(['approval' => 'approval_mismatch']);
            }

            $grant['consumed_at'] = now()->timestamp;
            $grant['reserved_usd_cents'] = $cost;
            $this->operations->update($operation, ['status' => GenerationOperationStatus::PLANNED,
                'next_check_at' => now(), 'result_snapshot' => [...$receipt, 'submit_approval' => $grant]]);
            SubmitShotGenerationJob::dispatch($operationId)->afterCommit();

            return $operation;
        }, attempts: 5);
    }
}
