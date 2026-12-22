<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\GenerationOperationStage;
use App\Models\GenerationOperation;
use App\Models\Shot;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\MediaRepository;
use App\Repositories\UserRepository;
use App\Support\Integrations\Payload;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class SubmitDevelopmentVideoAction
{
    public function __construct(
        private GenerationOperationRepository $operations,
        private MediaRepository $media,
        private UserRepository $users,
        private PreviewVideoApprovalAction $preview,
        private IssueVideoApprovalAction $issue,
        private ConsumeVideoApprovalAction $consume,
        #[Config('production.development_enabled')] private bool $enabled,
        #[Config('production.development_project_id')] private int $projectId,
        #[Config('production.development_series_id')] private int $seriesId,
        #[Config('production.development_owner_id')] private int $ownerId,
        #[Config('production.development_max_usd_cents')] private int $maximum,
        #[Config('production.development_budget_cents')] private int $budget,
    ) {}

    public function allows(int $project, int $series, int $owner): bool
    {
        return $this->enabled && min($project, $series, $owner, $this->maximum, $this->budget) > 0
            && $project === $this->projectId && $series === $this->seriesId && $owner === $this->ownerId;
    }

    public function run(Shot $shot, int $project, int $series, int $operationId, ?int $assetId = null, ?IssueVideoApprovalData $approval = null): GenerationOperation
    {
        if (($approval !== null && $approval->asset_id !== $assetId) || ! $this->allows($project, $series, $this->ownerId) || $this->operations->forShotProject($operationId, $shot->id, $project) === null) {
            throw ValidationException::withMessages(['approval' => 'development_approval_unavailable']);
        }

        return DB::transaction(function () use ($shot, $project, $series, $operationId, $assetId, $approval): GenerationOperation {
            $context = $this->operations->lockClaimContext($operationId, false);
            $operation = $context->operation;
            $snapshot = $operation->request_snapshot;

            if ($context->project?->id !== $project || $context->project->owner_id !== $this->ownerId || $context->series?->id !== $series
                || $context->series->project_id !== $project || $context->prompt->shot_id !== $shot->id
                || ($snapshot['series_id'] ?? null) !== $series || $operation->stage !== GenerationOperationStage::VIDEO || $operation->production_run_id !== null) {
                throw ValidationException::withMessages(['approval' => 'development_approval_unavailable']);
            }

            $receipt = $operation->result_snapshot ?? [];
            $grant = $receipt['submit_approval'] ?? null;

            if (is_array($grant) && isset($grant['consumed_at'])) {
                if (($grant['development'] ?? false) !== true || ($receipt['approved_frame_id'] ?? null) !== $assetId) {
                    throw ValidationException::withMessages(['approval' => 'approval_mismatch']);
                }

                return $this->consume->run($shot, $project, $series, $operationId, Payload::string($grant['id'] ?? null, 'id'), Payload::string($grant['hash'] ?? null, 'hash'));
            }

            $preview = $this->preview->run($context->series, $context->prompt, $operation, $assetId);
            $rights = $snapshot['asset_rights'] ?? null;

            if (! is_array($rights) || ! $this->media->pinnedRightsMatch($rights)) {
                throw ValidationException::withMessages(['approval' => 'development_rights_changed']);
            }
            $estimate = $preview['estimate']['estimated_cents'] ?? null;

            if ($estimate === null || $estimate > $this->maximum || $this->operations->reservedDevelopmentCents($project, $series) + $estimate > $this->budget) {
                throw ValidationException::withMessages(['approval' => 'development_budget_exceeded']);
            }

            $grant = $this->issue->run($context->series, $context->prompt, $operation, $this->users->findOrFail($this->ownerId), $approval ?? new IssueVideoApprovalData(
                $preview['input_hash'],
                $preview['frame_sha256'],
                $preview['payload_hash'],
                $this->maximum,
                $assetId,
                $preview['warnings_hash'],
            ), development: true);

            return $this->consume->run($shot, $project, $series, $operationId, Payload::string($grant['id'], 'id'), Payload::string($grant['hash'], 'hash'));
        }, attempts: 5);
    }
}
