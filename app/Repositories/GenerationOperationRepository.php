<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\Shots\ShotOperationClaimData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Events\WorkspaceUpdated;
use App\Models\GenerationOperation;
use App\Models\GenerationProviderUsage;
use App\Models\ProductionRun;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\Series;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use UnexpectedValueException;

/** @extends EloquentRepository<GenerationOperation> */
readonly class GenerationOperationRepository extends EloquentRepository
{
    public function videoOperationForPreview(Prompt $take): ?GenerationOperation
    {
        return $take->generationOperations()
            ->where('stage', GenerationOperationStage::VIDEO)
            ->latest('id')
            ->first(['request_snapshot', 'result_snapshot']);
    }

    protected function model(): string
    {
        return GenerationOperation::class;
    }

    /** @return list<string> */
    public function rejectedImageHashes(int $seriesId, string $model): array
    {
        return array_values(GenerationOperation::query()->where('stage', GenerationOperationStage::VIDEO)
            ->where('request_snapshot->series_id', $seriesId)
            ->where('request_snapshot->video->model', $model)
            ->whereNotNull('result_snapshot->rejected_image_hashes')
            ->get(['result_snapshot'])->flatMap(static function (GenerationOperation $operation): array {
                $hashes = $operation->result_snapshot['rejected_image_hashes'] ?? [];

                return is_array($hashes) ? array_filter($hashes, is_string(...)) : [];
            })->unique()->all());
    }

    /** @return list<string> */
    public function successfulReferenceHashes(int $seriesId, string $model): array
    {
        $images = GenerationOperation::query()->where('stage', GenerationOperationStage::VIDEO)
            ->where('status', GenerationOperationStatus::SUCCEEDED)
            ->where('request_snapshot->series_id', $seriesId)->where('request_snapshot->video->model', $model)
            ->whereNotNull('request_snapshot->video_references')
            ->select('request_snapshot->video_references as images')->withCasts(['images' => 'array'])
            ->get()->pluck('images')->collapse()->pluck('sha256');

        return array_values(array_filter($images->unique()->all(), is_string(...)));
    }

    /** @return Collection<int, GenerationOperation> */
    public function forReconciliation(int $limit): Collection
    {
        return GenerationOperation::query()->with('prompt.media', 'prompt.project')
            ->where(function ($query): void {
                $query->whereIn('status', [
                    GenerationOperationStatus::PLANNED->value,
                    GenerationOperationStatus::SUBMITTED->value,
                    GenerationOperationStatus::RUNNING->value,
                ])
                    ->where(function ($query): void {
                        $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now());
                    });
            })
            ->orWhere(function ($query): void {
                $query->where('status', GenerationOperationStatus::SUBMISSION_UNKNOWN)->where('error_code', 'loopling_replay_pending')
                    ->whereRaw('coalesce(next_check_at, updated_at) <= ?', [now()])
                    ->where('updated_at', '<=', now()->subMinute());
            })
            ->orWhere(function ($query): void {
                $query->where('status', GenerationOperationStatus::SUBMITTING)->where('updated_at', '<', now()->subMinutes(10));
            })
            ->orderBy('id')->limit(max(1, min($limit, 100)))->get();
    }

    /** @return Collection<int, GenerationOperation> */
    public function lockForPrompt(Prompt $prompt): Collection
    {
        return $prompt->generationOperations()->with('prompt.project')->lockForUpdate()->get();
    }

    /**
     * @param iterable<GenerationOperation> $operations Locked operations with their workspace ownership loaded.
     * @return list<int> Takes stopped before submission.
     */
    public function cancelActive(iterable $operations): array
    {
        $changed = [];
        $planned = [];
        $stoppedTakes = [];
        $submitted = [];
        $now = now();

        foreach ($operations as $operation) {
            if ($operation->status === GenerationOperationStatus::FAILED && $operation->stage === GenerationOperationStage::DOWNLOAD) {
                $stoppedTakes[] = $operation->prompt_id;
            }

            if (! $operation->status->isActive()) {
                continue;
            }

            $operation->cancel_requested_at = $now;

            if (in_array($operation->status, [GenerationOperationStatus::PLANNED, GenerationOperationStatus::FRAME_REVIEW], true) && $operation->stage !== GenerationOperationStage::DOWNLOAD) {
                $operation->status = GenerationOperationStatus::CANCELLED;
                $planned[] = $operation->id;
                $stoppedTakes[] = $operation->prompt_id;
            } elseif ($operation->isDirty('cancel_requested_at')) {
                $submitted[] = $operation->id;
            } else {
                continue;
            }

            $changed[] = $operation;
        }

        if ($planned !== []) {
            GenerationOperation::query()->whereKey($planned)->update(['cancel_requested_at' => $now, 'status' => GenerationOperationStatus::CANCELLED]);
        }

        if ($submitted !== []) {
            GenerationOperation::query()->whereKey($submitted)->update(['cancel_requested_at' => $now]);
        }

        foreach ($changed as $operation) {
            WorkspaceUpdated::forResource($operation);
        }

        return $stoppedTakes;
    }

    public function forRequestKey(string $requestKey): ?GenerationOperation
    {
        return GenerationOperation::query()->where('request_key', $requestKey)->first();
    }

    public function hasUnresolvedForPrompt(Prompt $latest): bool
    {
        return $latest->generationOperations()->whereIn('status', array_column(GenerationOperationStatus::active(), 'value'))->exists();
    }

    /** Read current reservations after locking the project, including concurrent grants committed while waiting. */
    public function reservedDevelopmentCents(int $projectId, int $seriesId): int
    {
        $reservations = GenerationOperation::query()
            ->whereRelation('prompt', 'project_id', $projectId)
            ->where('request_snapshot->series_id', $seriesId)
            ->where('stage', GenerationOperationStage::VIDEO)
            ->where('result_snapshot->submit_approval->development', true)
            ->whereNotNull('result_snapshot->submit_approval->consumed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'result_snapshot->submit_approval->reserved_usd_cents as reserved_cents'])
            ->pluck('reserved_cents', 'id');

        $charges = GenerationProviderUsage::query()
            ->whereIn('operation_id', $reservations->keys())
            ->where('currency', 'USD')
            ->whereNotNull('charge_e8')
            ->get(['operation_id', 'charge_e8'])
            ->groupBy('operation_id');

        return $reservations->sum(static function (mixed $reserved, int $id) use ($charges): int {
            $receipts = $charges->get($id);

            if ($receipts !== null) {
                $charge = $receipts->sum(static fn(GenerationProviderUsage $row): int => $row->charge_e8 ?? 0);

                return intdiv($charge + 999_999, 1_000_000);
            }

            $cents = filter_var($reserved, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            return $cents !== false ? $cents : throw new UnexpectedValueException('Invalid development budget reservation.');
        });
    }

    public function videoByRequestKey(string $key): ?GenerationOperation
    {
        return GenerationOperation::query()->where('request_key', $key)->where('stage', GenerationOperationStage::VIDEO)->lockForUpdate()->first();
    }

    /** @param array<string, mixed> $snapshot */
    public function createVideoReview(Prompt $prompt, string $requestKey, array $snapshot): GenerationOperation
    {
        return $prompt->generationOperations()->chaperone('prompt')->create([
            'stage' => GenerationOperationStage::VIDEO,
            'status' => GenerationOperationStatus::FRAME_REVIEW,
            'request_key' => $requestKey,
            'idempotency_key' => (string) Str::uuid(),
            'request_snapshot' => $snapshot,
            'next_check_at' => null,
        ]);
    }

    /** @param array<string, mixed> $snapshot */
    public function createImageOperation(Prompt $prompt, ?ProductionRun $productionRun, string $requestKey, array $snapshot): GenerationOperation
    {
        return $prompt->generationOperations()->chaperone('prompt')->create([
            'production_run_id' => $productionRun?->id,
            'stage' => GenerationOperationStage::IMAGE,
            'status' => GenerationOperationStatus::PLANNED,
            'request_key' => $requestKey,
            'idempotency_key' => hash('sha256', $requestKey . ':image'),
            'request_snapshot' => $snapshot,
            'next_check_at' => now(),
        ]);
    }

    public function lockDownloadForPrompt(Prompt $prompt): GenerationOperation
    {
        return $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->lockForUpdate()->firstOrFail();
    }

    public function forShotProject(int $id, int $shotId, int $projectId): ?GenerationOperation
    {
        return GenerationOperation::query()->whereRelation('prompt', 'shot_id', $shotId)
            ->whereRelation('prompt', 'project_id', $projectId)->find($id);
    }

    public function receiptBelongsToAnother(int $operationId, VideoProvider $provider, string $externalId): bool
    {
        return GenerationOperation::query()->where('provider', $provider)->where('external_id', $externalId)->whereKeyNot($operationId)->exists();
    }

    public function forResolution(int $id): GenerationOperation
    {
        return GenerationOperation::query()->with('prompt.shot.scene.episodeRevision.episode.series')->findOrFail($id);
    }

    /** Перед платной отправкой порядок блокировок: Project → Run → Prompt → Operation. */
    public function lockClaimContext(int $operationId, bool $polling): ShotOperationClaimData
    {
        $operation = GenerationOperation::query()->findOrFail($operationId);
        $project = ! $polling && $operation->stage !== GenerationOperationStage::DOWNLOAD
            ? Project::query()->lockForUpdate()->find($operation->prompt()->firstOrFail()->project_id) : null;
        $series = null;

        if (! $polling && $operation->stage !== GenerationOperationStage::DOWNLOAD) {
            $source = $operation->prompt()->with('shot.scene.episodeRevision.episode.series')->firstOrFail();
            $seriesId = $source->shot?->scene?->episodeRevision?->episode?->series_id;
            $series = $seriesId === null ? null : Series::query()->lockForUpdate()->find($seriesId);
        }

        $productionRun = ! $polling && $operation->stage !== GenerationOperationStage::DOWNLOAD && $operation->production_run_id !== null
            ? ProductionRun::query()->lockForUpdate()->find($operation->production_run_id) : null;
        $prompt = Prompt::query()->lockForUpdate()->findOrFail($operation->prompt_id);
        $operation = GenerationOperation::query()->lockForUpdate()->findOrFail($operationId);
        $productionRun?->load('series');

        return new ShotOperationClaimData($operation, $project, $productionRun, $prompt, $series);
    }

    public function withPromptShot(GenerationOperation $operation): GenerationOperation
    {
        return $operation->load('prompt.shot');
    }

    public function createNextStage(Prompt $prompt, GenerationOperation $operation, GenerationOperationStage $nextStage): GenerationOperation
    {
        return $prompt->generationOperations()->firstOrCreate(['stage' => $nextStage], [
            'production_run_id' => $operation->production_run_id,
            'status' => $nextStage === GenerationOperationStage::VIDEO && data_get($operation->request_snapshot, 'direction.review_frame') === true
                ? GenerationOperationStatus::FRAME_REVIEW : GenerationOperationStatus::PLANNED,
            'request_key' => $operation->request_key,
            'idempotency_key' => $nextStage === GenerationOperationStage::VIDEO && data_get($operation->request_snapshot, 'video.provider') === VideoProvider::LOOPLING->value
                ? (string) Str::uuid() : hash('sha256', $operation->request_key . ':' . $nextStage->value),
            'provider' => $operation->provider,
            'model' => $operation->model,
            'request_snapshot' => $operation->request_snapshot,
            'result_snapshot' => $operation->result_snapshot,
            'cancel_requested_at' => $operation->cancel_requested_at,
            'next_check_at' => now(),
        ]);
    }

    public function lockForPromptOperation(Prompt $prompt, int $id): GenerationOperation
    {
        return $prompt->generationOperations()->lockForUpdate()->findOrFail($id);
    }
}
