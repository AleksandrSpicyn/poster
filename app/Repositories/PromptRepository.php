<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\Episodes\AssemblyManifestData;
use App\Data\Episodes\AssemblyShotData;
use App\Data\GetPromptsListData;
use App\Enums\ProjectContentMode;
use App\Enums\PromptSource;
use App\Enums\SortDirection;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\ProductionRun;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\Shot;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;

/** @extends EloquentRepository<Prompt> */
readonly class PromptRepository extends EloquentRepository
{
    protected function model(): string
    {
        return Prompt::class;
    }

    /**
     * @param list<int> $ids
     * @return EloquentCollection<int, Prompt>
     */
    public function acceptedSources(EpisodeRevision $revision, int $series, int $project, array $ids): EloquentCollection
    {
        return Prompt::query()->whereIntegerInRaw('id', $ids)->where('project_id', $project)
            ->whereRelation('shot.scene.episodeRevision', 'episode_id', $revision->episode_id)
            ->whereRelation('shot.scene.episodeRevision', 'number', '<=', $revision->number)
            ->whereRelation('shot.scene.episodeRevision.episode', 'series_id', $series)
            ->get(['id', 'shot_id'])->keyBy('id');
    }

    public function archiveCount(User $owner): int
    {
        return $this->archive($owner)->count();
    }

    /** @return Builder<Prompt> */
    private function archive(User $owner): Builder
    {
        return Prompt::query()->whereNull('shot_id')->whereHas('project', static fn(Builder $project) => $project
            ->where('owner_id', $owner->id)->where('content_mode', ProjectContentMode::SHORT)
            ->whereNull(['opus_source_id', 'clipping_connection_id', 'clipping_workspace'])->doesntHave('series'));
    }

    /** @return LengthAwarePaginator<int, Prompt> */
    public function archivePage(User $owner, int $page): LengthAwarePaginator
    {
        return $this->archive($owner)->with('project:id,name', 'media')->latest()->latest('id')->paginate(24, page: $page);
    }

    /** @return LengthAwarePaginator<int, Prompt> */
    public function paginate(User $owner, GetPromptsListData $dto, ?Project $project = null): LengthAwarePaginator
    {
        $direction = $dto->sort instanceof SortDirection ? $dto->sort : SortDirection::DESC;

        $query = $project?->prompts()->chaperone('project') ?? Prompt::query()->with('project');

        if (! $project instanceof Project && is_int($dto->project)) {
            $query->where('project_id', $dto->project);
        }

        if ($project instanceof Project || $dto->source === PromptSource::STANDALONE) {
            $query->whereNull('shot_id');
        } elseif (Gate::forUser($owner)->allows('manageSeries')) {
            $query->where(function (Builder $items) use ($dto): void {
                if ($dto->source !== PromptSource::SERIES) {
                    $items->whereNull('shot_id');
                }
                $items->orWhereHas('shot.scene.episodeRevision.episode.series', static fn(Builder $series) => $series->whereColumn('series.project_id', 'prompts.project_id'));
            })->with('shot.scene.episodeRevision.episode.series', 'generationOperations:id,prompt_id,stage,status');
        } else {
            abort_if($dto->source === PromptSource::SERIES, 403);
            $query->whereNull('shot_id');
        }

        return $query->whereRelation('project', 'owner_id', $owner->id)->with('media')
            ->orderBy('created_at', $direction->value)
            ->orderBy('id', $direction->value)
            ->paginate($dto->perPage ?? 10, page: $dto->page ?? 1)
            ->withQueryString();
    }

    public function createForProject(Project $project, string $idea): Prompt
    {
        /** @var Prompt $prompt */
        $prompt = $project->prompts()->create(['prompt' => $idea]);

        return $prompt;
    }

    /** @return Collection<int, string> */
    public function recentIdeas(Project $project): Collection
    {
        return $project->prompts()->whereNull('shot_id')->latest()->limit(50)->get(['prompt'])->map(fn(Prompt $prompt): string => $prompt->prompt);
    }

    /** @return array{total: int, ready: int} */
    public function dashboardCounts(User $owner): array
    {
        /** @var object{total: int|string, ready: int|string} $counts */
        $counts = Prompt::query()->whereRelation('project', 'owner_id', $owner->id)->whereNull('shot_id')
            ->toBase()->selectRaw('count(*) as total, count(case when prompts.generated then 1 end) as ready')->first();

        return ['total' => (int) $counts->total, 'ready' => (int) $counts->ready];
    }

    /** @return EloquentCollection<int, Prompt> */
    public function recentForDashboard(User $owner): EloquentCollection
    {
        return Prompt::query()->whereRelation('project', 'owner_id', $owner->id)->whereNull('shot_id')->with('project', 'media')->latest()->latest('id')->limit(6)->get();
    }

    public function lockPendingVideoAttempt(Prompt $polled): ?Prompt
    {
        return Prompt::query()->whereKey($polled->id)
            ->whereNull('shot_id')->where('video_url', $polled->video_url)
            ->where('video_id', $polled->video_id)->where('video_provider', $polled->video_provider)
            ->lockForUpdate()->first();
    }

    public function lockForAudioTask(string $taskId): ?Prompt
    {
        return Prompt::query()->lockForUpdate()->firstWhere('audio_id', $taskId);
    }

    /**
     * @param list<int> $sourceIds
     * @return EloquentCollection<int, Prompt>
     */
    public function readySources(Episode $episode, array $sourceIds): EloquentCollection
    {
        return Prompt::query()->whereIn('id', $sourceIds)->where('generated', true)
            ->whereHas('shot.scene.episodeRevision', fn($query) => $query->where('episode_id', $episode->id))
            ->with('shot.scene')->get()->keyBy('id');
    }

    /** @return EloquentCollection<int, Prompt> */
    public function assemblySelection(AssemblyManifestData $data): EloquentCollection
    {
        return Prompt::query()->with('media')->whereIn('id', array_map(fn(AssemblyShotData $shot): int => $shot->prompt_id, $data->shots))->get()->keyBy('id');
    }

    public function cycleTakeCount(int $seriesId): int
    {
        return Prompt::query()->whereHas('shot.scene.episodeRevision.episode', fn($query) => $query->where('series_id', $seriesId))->count();
    }

    /** @return EloquentCollection<int, Prompt> */
    public function lockEpisodeTakes(ProductionRun $run): EloquentCollection
    {
        return Prompt::query()->where(fn($query) => $query
            ->whereHas('generationOperations', fn($operations) => $operations->where('production_run_id', $run->id))
            ->orWhereHas('shot.scene.episodeRevision', fn($revisions) => $revisions->where('episode_id', $run->episode_id)))
            ->with(['project', 'generationOperations' => fn($query) => $query->chaperone('prompt')->orderBy('id')->lockForUpdate()])
            ->orderBy('id')->lockForUpdate()->get();
    }

    public function forOperation(GenerationOperation $operation): Prompt
    {
        return $operation->prompt()->with('media')->firstOrFail();
    }

    public function forPublication(PublicationRequest $request): Prompt
    {
        return $request->prompt()->with('media')->firstOrFail();
    }

    public function withGenerationOperations(Prompt $prompt): Prompt
    {
        return $prompt->load('generationOperations');
    }

    /** @return EloquentCollection<int, Prompt> */
    public function takeHistory(Shot $shot, int $projectId, int $after): EloquentCollection
    {
        return $shot->prompts()->where('project_id', $projectId)->where('id', '>', $after)
            ->orderBy('id')->limit(21)->with('generationOperations:id,prompt_id,stage,status', 'latestReview', 'humanReview', 'receipts')
            ->get(['id', 'take_number', 'generated', 'input_hash', 'input_snapshot']);
    }

    public function latestForShot(Shot $shot): ?Prompt
    {
        return $shot->prompts()->latest('take_number')->first();
    }

    /** @return EloquentCollection<int, Prompt> */
    public function readyContinuationTakes(Shot $shot, int $projectId): EloquentCollection
    {
        return $shot->prompts()->where('project_id', $projectId)->where('generated', true)
            ->whereHas('media', fn($query) => $query->where('collection_name', Prompt::SHOT_VIDEO))
            ->with('humanReview')->get(['id']);
    }

    public function forContinuation(int $sourcePromptId, int $projectId, int $episodeId): ?Prompt
    {
        return Prompt::query()
            ->where('project_id', $projectId)
            ->whereRelation('shot.scene.episodeRevision', 'episode_id', $episodeId)
            ->with('shot.scene.episodeRevision', 'media')
            ->find($sourcePromptId);
    }

    public function isShotTake(int|string $id): bool
    {
        return Prompt::query()->whereNotNull('shot_id')->whereKey($id)->exists();
    }

    /** @return LazyCollection<int, Prompt> */
    public function unfinished(): LazyCollection
    {
        return Prompt::query()->where('generated', false)->whereNull('shot_id')->whereNotNull('video_url')->whereNotNull('audio_url')->lazyById();
    }

    public function refreshForAssembly(Prompt $prompt): Prompt
    {
        return $prompt->refresh()->load('project', 'media');
    }

    public function loadMedia(Prompt $prompt): Prompt
    {
        return $prompt->loadMissing('media');
    }

    /** Обновляет кэш связи после записи файла перед передачей Prompt в событие. */
    public function reloadMedia(Prompt $prompt): Prompt
    {
        return $prompt->load('media');
    }
}
