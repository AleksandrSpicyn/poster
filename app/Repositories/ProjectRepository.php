<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\GenerationOperationStatus;
use App\Enums\ProductionStatus;
use App\Enums\PublicationStatus;
use App\Enums\ScriptGenerationStatus;
use App\Enums\UpscaleOperationStatus;
use App\Events\WorkspaceUpdated;
use App\Models\Episode;
use App\Models\GenerationOperation;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\User;
use App\Models\VideoUpscaleOperation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/** @extends EloquentRepository<Project> */
readonly class ProjectRepository extends EloquentRepository
{
    /** @return array<string, int>|null */
    public function unknownOutcomes(int $project): ?array
    {
        $generations = GenerationOperation::query()->selectRaw('count(*)')
            ->where('status', GenerationOperationStatus::SUBMISSION_UNKNOWN)
            ->whereRelation('prompt', 'project_id', $project);

        $counts = Project::query()->whereKey($project)->whereNotNull('owner_id')
            ->selectSub(PublicationRequest::query()->selectRaw('count(*)')
                ->where('status', PublicationStatus::SUBMISSION_UNKNOWN)
                ->whereColumn('created_by', 'projects.owner_id')
                ->whereHas('channel', fn($channel) => $channel->whereColumn('channels.owner_id', 'projects.owner_id'))
                ->where(fn($source) => $source->whereRelation('prompt', 'project_id', $project)
                    ->orWhereRelation('assembly.episodeRevision.episode.series', 'project_id', $project)
                    ->orWhereRelation('seriesAssembly.series', 'project_id', $project)), 'publications')
            ->selectSub($generations, 'generations')
            ->selectSub((clone $generations)->where('error_code', 'loopling_replay_pending'), 'loopling_replay_pending')
            ->selectSub(VideoUpscaleOperation::query()->selectRaw('count(*)')
                ->where('status', UpscaleOperationStatus::SUBMISSION_UNKNOWN)
                ->whereColumn('initiator_id', 'projects.owner_id')
                ->where(fn($source) => $source->whereRelation('prompt', 'project_id', $project)
                    ->orWhereRelation('episodeAssembly.episodeRevision.episode.series', 'project_id', $project)
                    ->orWhereRelation('seriesAssembly.series', 'project_id', $project)), 'upscales')
            ->selectSub(Episode::query()->selectRaw('count(*)')
                ->where('script_generation_status', ScriptGenerationStatus::OUTCOME_UNKNOWN)
                ->whereRelation('series', 'project_id', $project), 'scripts')
            ->toBase()->first();

        if ($counts === null) {
            return null;
        }

        /** @var array<string, int|numeric-string> $values */
        $values = (array) $counts;

        return array_map('intval', $values);
    }

    public function lockForProduction(int $id): Project
    {
        return Project::query()->addSelect(['generation_accounting_mode' => DB::table('billing_accounts')->select('accounting_mode')->whereColumn('owner_id', 'projects.owner_id')])
            ->lockForUpdate()->findOrFail($id);
    }

    protected function model(): string
    {
        return Project::class;
    }

    public function setArchived(Project $project, bool $archived): void
    {
        $changed = Project::query()->whereKey($project->id)->whereNull('archived_at', not: ! $archived)
            ->update(['archived_at' => $archived ? now() : null]);

        if ($changed > 0) {
            WorkspaceUpdated::forResource($project);
        }
    }

    /** @return list<array{id: int, name: string}> */
    public function analyticsOptions(User $owner): array
    {
        return array_values(Project::query()->where('owner_id', $owner->id)->whereNull('opus_source_id')
            ->orderBy('name')->get(['id', 'name'])->map(static fn(Project $project): array => ['id' => $project->id, 'name' => $project->name])->all());
    }

    public function forWorkspace(Project $project): Project
    {
        if (! $project->isClippingProject()) {
            return $project->load('seriesDefinition:id,project_id');
        }

        $project->load('media', 'coverFrame');
        $project->loadCount([
            'prompts' => static fn(Builder $query) => $query->whereNull('shot_id'),
            'readyPrompts' => static fn(Builder $query) => $query->whereNull('shot_id'),
            'channels' => static fn(Builder $query) => $query->where('channels.owner_id', $project->owner_id),
            'series',
            'productionRuns as blocking_runs_count' => static fn(Builder $query) => $query->whereIn('status', ProductionStatus::blockingValues()),
        ]);
        $project->setRelation('channels', $project
            ->channels()
            ->where('channels.owner_id', $project->owner_id)
            ->select('channels.id', 'name', 'type', 'is_active', 'credentials')
            ->withCount(['posts' => static fn(Builder $query) => $query
                ->where(fn(Builder $query) => $query->whereHas('prompt', fn(Builder $query) => $query->where('project_id', $project->id))
                    ->orWhereHas('episodeAssembly.episodeRevision.episode.series', fn(Builder $query) => $query->where('project_id', $project->id))
                    ->orWhereHas('seriesAssembly.series', fn(Builder $query) => $query->where('project_id', $project->id)))])
            ->orderBy('name')
            ->orderBy('id')
            ->get());

        return $project;
    }

    public function forSettings(Project $project): Project
    {
        return $project->load([
            'seriesDefinition' => fn($query) => $query->withMax('episodes', 'number'),
            'seriesDefinition.characters' => fn($query) => $query->whereNull('archived_at')
                ->whereNotNull('current_revision_id')->with('currentRevision.media')->orderBy('name'),
            'media',
            'coverFrame',
        ])->loadCount([
            'prompts',
            'channels',
            'series',
            'productionRuns as blocking_runs_count' => static fn(Builder $query) => $query->whereIn('status', ProductionStatus::blockingValues()),
        ]);
    }

    public function hasSeries(Project $project): bool
    {
        return $project->series()->exists();
    }

    public function hasDependencies(Project $project): bool
    {
        return $project->isClippingProject() || $project->prompts()->exists() || $project->channels()->exists() || $project->series()->exists()
            || $project->productionRuns()->whereIn('status', ProductionStatus::blockingValues())->exists();
    }

    public function withBlockingProductionRuns(Project $project): Project
    {
        return $project->load([
            'productionRuns' => fn($query) => $query->whereIn('status', ProductionStatus::blockingValues())->orderBy('id'),
        ]);
    }

    /** @return LazyCollection<int, Project> */
    public function activeForProduction(?string $projectId, ?bool $projectClock = null): LazyCollection
    {
        return Project::query()->with('owner', 'automatedSeries.automationUser')->where('is_active', true)
            ->when($projectClock === true, fn($query) => $query->where('schedule_enabled', true))
            ->when($projectClock === false, fn($query) => $query->whereNull('schedule_enabled'))
            ->when($projectId !== null, fn($query) => $query->whereKey($projectId))->lazyById();
    }

    public function forPromptPublication(Prompt $prompt): ?Project
    {
        $prompt->loadMissing('media');

        return $prompt->project()->with('channels')->first();
    }
}
