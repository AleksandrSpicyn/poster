<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Actions\Episodes\ApproveEpisodeScriptAction;
use App\Classes\Story\Snapshot;
use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\RevisionStatus;
use App\Enums\VideoProvider;
use App\Models\GenerationOperation;
use App\Models\User;
use App\Repositories\EpisodeRepository;
use App\Repositories\EpisodeRevisionRepository;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SeriesRepository;
use App\Repositories\ShotRepository;
use App\Support\Integrations\Payload;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CreateShotGeneration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class SubmitTakePreviewAction
{
    public function __construct(
        private ProjectRepository $projects,
        private SeriesRepository $series,
        private EpisodeRepository $episodes,
        private EpisodeRevisionRepository $revisions,
        private ShotRepository $shots,
        private GenerationOperationRepository $operations,
        private InspectTakePreviewAction $inspect,
        private ApproveEpisodeScriptAction $approve,
        private AssertShotGenerationContext $guard,
        private CreateShotGeneration $create,
        private IssueVideoApprovalAction $issue,
        private ConsumeVideoApprovalAction $consume,
    ) {}

    public function run(User $owner, int $project, int $series, int $episode, int $revision, int $shot, int $version, IssueVideoApprovalData $approval): GenerationOperation
    {
        return DB::transaction(function () use ($owner, $project, $series, $episode, $revision, $shot, $version, $approval): GenerationOperation {
            $workspace = $this->projects->findLockedOrFail($project);
            $actor = $workspace->owner;

            if ($actor === null || $owner->id !== $actor->id) {
                throw new AuthorizationException();
            }
            Gate::forUser($actor)->authorize('manageSeries');

            $existing = $this->find($project, $series, $episode, $revision, $shot, $version, $approval);

            if ($existing !== null) {
                return $existing;
            }
            $key = $this->key($project, $series, $episode, $revision, $shot, $version);
            $catalog = $this->series->lockedForProject($project, $series);
            $episodeRow = $this->episodes->findLockedOrFail($episode);
            $script = $this->revisions->findLockedOrFail($revision);
            $plan = $this->shots->findLockedOrFail($shot);

            if ($episodeRow->series_id !== $series || $episodeRow->current_revision_id !== $revision || $episodeRow->lock_version !== $version
                || $script->episode_id !== $episode || $plan->scene?->episode_revision_id !== $revision || $approval->asset_id === null) {
                throw ValidationException::withMessages(['expected_version' => 'version_conflict']);
            }

            $details = $this->inspect->run($plan, $project, $series, $approval->asset_id);
            $snapshot = $details['snapshot'];
            $preview = $details['preview'];

            if (data_get($snapshot, 'video.provider') !== VideoProvider::LOOPLING->value
                || data_get($preview, 'estimate.estimated_cents') !== $approval->max_usd_cents || $approval->max_usd_cents <= 0
                || $preview['input_hash'] !== $approval->input_hash || $preview['payload_hash'] !== $approval->payload_hash
                || $preview['frame_sha256'] !== $approval->frame_sha256 || $preview['warnings_hash'] !== $approval->acknowledged_warnings_hash) {
                throw ValidationException::withMessages(['approval' => 'approval_mismatch']);
            }

            if ($script->status === RevisionStatus::DRAFT) {
                $this->approve->run($script, $actor);
            }

            $plan = $this->guard->run($plan);
            $take = $this->create->run($plan, $snapshot, $key, newTake: true, videoReview: true);
            $operation = $take->generationOperations->sole();
            $grant = $this->issue->run($catalog, $take, $operation, $actor, $approval);

            $consumed = $this->consume->run(
                $plan,
                $project,
                $series,
                $operation->id,
                Payload::string($grant['id'], 'id'),
                Payload::string($grant['hash'], 'hash'),
            );
            // An expired approval is cleared by the worker. Its lookup must still return the existing take.
            $this->operations->update($consumed, ['result_snapshot' => [
                ...($consumed->result_snapshot ?? []),
                'studio_preview_hash' => Snapshot::hash([$actor->id, $approval->toArray()]),
            ]]);

            return $consumed;
        }, attempts: 3);
    }

    public function find(int $project, int $series, int $episode, int $revision, int $shot, int $version, IssueVideoApprovalData $approval): ?GenerationOperation
    {
        $existing = $this->operations->videoByRequestKey($this->key($project, $series, $episode, $revision, $shot, $version));

        if ($existing !== null && ($existing->result_snapshot['studio_preview_hash'] ?? null) !==
            Snapshot::hash([$this->projects->findOrFail($project)->owner_id, $approval->toArray()])) {
            throw ValidationException::withMessages(['approval' => 'approval_mismatch']);
        }

        return $existing;
    }

    private function key(int $project, int $series, int $episode, int $revision, int $shot, int $version): string
    {
        // One take per immutable reviewed plan, independent of transport request IDs.
        return 'take-preview:' . Snapshot::hash([$project, $series, $episode, $revision, $shot, $version]);
    }
}
