<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\VideoProvider;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use App\Repositories\GenerationOperationRepository;
use App\Support\Integrations\Payload;
use App\Tasks\Shots\ApproveOpeningFrame;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

readonly class ApproveOpeningFrameAction
{
    public function __construct(
        private ApproveOpeningFrame $approve,
        private SubmitDevelopmentVideoAction $development,
        private GenerationOperationRepository $operations,
        private IssueVideoApprovalAction $issue,
        private ConsumeVideoApprovalAction $consume,
    ) {}

    public function run(Series $series, Shot $shot, Prompt $take, GenerationOperation $operation, User $owner, ?int $assetId, ?IssueVideoApprovalData $approval = null): void
    {
        $loopling = data_get($operation->request_snapshot, 'video.provider') === VideoProvider::LOOPLING->value;

        if ($approval !== null) {
            if (! $loopling || $approval->asset_id !== $assetId) {
                throw ValidationException::withMessages(['approval' => 'Обновите параметры выбранного кадра.']);
            }

            $this->launch($series, $shot, $take, $operation->id, $owner, $approval);

            return;
        }

        if ($loopling) {
            if (! $this->development->allows($series->project_id, $series->id, $owner->id)) {
                throw ValidationException::withMessages(['approval' => 'Для этой операции требуется согласование бюджета.']);
            }

            $this->development->run($shot, $series->project_id, $series->id, $operation->id, $assetId);

            return;
        }

        DB::transaction(function () use ($series, $take, $operation, $assetId): void {
            $next = $this->approve->run($series, $take, $operation->id, $assetId);

            if ($next instanceof GenerationOperation) {
                SubmitShotGenerationJob::dispatch($next->id)->afterCommit();
            }
        });
    }

    private function launch(Series $series, Shot $shot, Prompt $take, int $operationId, User $owner, IssueVideoApprovalData $approval): void
    {
        DB::transaction(function () use ($series, $shot, $take, $operationId, $owner, $approval): void {
            $context = $this->operations->lockClaimContext($operationId, false);
            $operation = $context->operation;

            if ($context->project?->owner_id !== $owner->id || $context->series?->id !== $series->id
                || $context->prompt->id !== $take->id || $context->prompt->shot_id !== $shot->id || $operation->production_run_id !== null) {
                throw ValidationException::withMessages(['approval' => 'Этот дубль недоступен для ручного запуска.']);
            }

            $receipt = $operation->result_snapshot ?? [];
            $grant = $receipt['submit_approval'] ?? null;

            if (is_array($grant) && isset($grant['consumed_at'])) {
                if (($receipt['approved_frame_id'] ?? null) !== $approval->asset_id
                    || ($receipt['approved_input_hash'] ?? null) !== $approval->input_hash
                    || ($receipt['approved_frame_sha256'] ?? null) !== $approval->frame_sha256
                    || ($grant['payload_hash'] ?? null) !== $approval->payload_hash
                    || ($grant['max_usd_cents'] ?? null) !== $approval->max_usd_cents
                    || ($grant['warnings_hash'] ?? null) !== $approval->acknowledged_warnings_hash) {
                    throw ValidationException::withMessages(['approval' => 'Этот дубль уже запущен с другими параметрами.']);
                }

                return;
            }

            if ($this->development->allows($series->project_id, $series->id, $owner->id)) {
                $this->development->run($shot, $series->project_id, $series->id, $operationId, $approval->asset_id, $approval);

                return;
            }

            $grant = $this->issue->run($context->series, $context->prompt, $operation, $owner, $approval);
            $this->consume->run($shot, $series->project_id, $series->id, $operationId, Payload::string($grant['id'], 'id'), Payload::string($grant['hash'], 'hash'));
        }, attempts: 5);
    }
}
