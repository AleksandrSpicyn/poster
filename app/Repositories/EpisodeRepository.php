<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\Episodes\EpisodeScriptClaimData;
use App\Data\Episodes\EpisodeWorkspaceData;
use App\Enums\AssemblyStatus;
use App\Enums\EpisodeValidity;
use App\Enums\ScriptGenerationStatus;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @extends EloquentRepository<Episode> */
readonly class EpisodeRepository extends EloquentRepository
{
    protected function model(): string
    {
        return Episode::class;
    }

    public function workspace(Episode $episode, ?EpisodeRevision $revision = null): EpisodeWorkspaceData
    {
        $episode->loadMissing('series:id,project_id', 'series.project:id,owner_id');
        $series = $episode->series ?? throw new LogicException('Missing episode series.');
        $revision ??= $episode->currentRevision;
        abort_if($revision !== null && $revision->episode_id !== $episode->id, 404);
        $episode->setRelation('currentRevision', $revision);
        $revision?->load([
            'scenes.shots.prompts' => static fn(HasMany $query) => $query
                ->where('project_id', $series->project_id)->with('media', 'generationOperations')->orderByDesc('take_number'),
        ]);
        $assemblies = EpisodeAssembly::query()
            ->whereHas('episodeRevision', fn($query) => $query->where('episode_id', $episode->id))
            ->with('media')
            ->orderByDesc('id')
            ->get();
        $project = $series->project ?? throw new LogicException('Missing series project.');
        $publications = PublicationRequest::query()->whereIn('episode_assembly_id', $assemblies->modelKeys())
            ->where('created_by', $project->owner_id)->with('channel', 'post')
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        return new EpisodeWorkspaceData($episode, $assemblies, $publications);
    }

    /** @return Paginator<int, Prompt> */
    public function previousTakes(Episode $episode, int $projectId): Paginator
    {
        return Prompt::query()
            ->where('project_id', $projectId)
            ->where('generated', true)
            ->whereRelation('shot.scene.episodeRevision', 'episode_id', $episode->id)
            ->whereRelation('shot.scene', 'episode_revision_id', '!=', $episode->current_revision_id)
            ->whereHas('media', fn($media) => $media->where('collection_name', Prompt::SHOT_VIDEO)->whereIn('disk', ['local', 's3']))
            ->with(['shot.scene.episodeRevision', 'media' => fn($media) => $media->where('collection_name', Prompt::SHOT_VIDEO)->whereIn('disk', ['local', 's3'])])
            ->latest('id')->simplePaginate(20, ['id', 'shot_id', 'take_number'], 'takes_page');
    }

    /** @return Collection<int, Episode> */
    public function expireScriptClaims(int $limit): Collection
    {
        $expiredIds = Episode::query()->where('script_generation_status', ScriptGenerationStatus::RUNNING)
            ->where('script_started_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit($limit)->pluck('id');

        Episode::query()->whereKey($expiredIds)
            ->where('script_generation_status', ScriptGenerationStatus::RUNNING)
            ->where('script_started_at', '<', now()->subMinutes(10))
            ->update(['script_generation_status' => ScriptGenerationStatus::OUTCOME_UNKNOWN, 'script_generation_error' => 'The worker stopped before confirming a result. Review before requesting another draft.']);

        return Episode::query()->whereKey($expiredIds)->with('series.project')->get();
    }

    /** @return Collection<int, Episode> */
    public function pendingScripts(int $limit): Collection
    {
        return Episode::query()->where('script_generation_status', ScriptGenerationStatus::QUEUED)
            ->orderBy('id')->limit($limit)->get();
    }

    public function deferScriptRequest(Episode $episode, string $requestKey): int
    {
        return Episode::query()->whereKey($episode->id)->where('script_request_key', $requestKey)
            ->where('script_generation_status', ScriptGenerationStatus::RUNNING)
            ->update([
                'script_generation_status' => ScriptGenerationStatus::QUEUED,
                'script_started_at' => null,
                'script_generation_error' => null,
            ]);
    }

    public function completeScriptRequest(Episode $episode, string $requestKey, ?string $error): int
    {
        return Episode::query()->whereKey($episode->id)->where('script_request_key', $requestKey)
            ->where('script_generation_status', ScriptGenerationStatus::RUNNING)
            ->update([
                'script_generation_status' => $error === null ? ScriptGenerationStatus::COMPLETED : ScriptGenerationStatus::FAILED,
                'script_generation_error' => $error,
            ]);
    }

    /** @return array{previous: ?array{id:int,title:string}, next: ?array{id:int,title:string}, position:int, total:int} */
    public function navigation(Episode $episode): array
    {
        $items = Episode::query()->where('series_id', $episode->series_id)->orderBy('number')->get(['id', 'title']);
        $index = $items->search(fn(Episode $item): bool => $item->is($episode));
        abort_if($index === false, 404);

        $link = static fn(?Episode $item): ?array => $item === null ? null : ['id' => $item->id, 'title' => $item->title];

        return [
            'previous' => $link($items->get($index - 1)),
            'next' => $link($items->get($index + 1)),
            'position' => $index + 1,
            'total' => $items->count(),
        ];
    }

    public function forRevision(EpisodeRevision $revision): Episode
    {
        return $revision->episode()->firstOrFail();
    }

    /** @return Collection<int, Episode> */
    public function catalogForSeries(int $projectId, int $seriesId, int $afterNumber): Collection
    {
        return Episode::query()->where('series_id', $seriesId)->whereRelation('series', 'project_id', $projectId)
            ->where('number', '>', $afterNumber)->orderBy('number')->limit(21)
            ->get(['id', 'number', 'title', 'current_revision_id', 'accepted_assembly_id']);
    }

    public function screenplayForProject(int $projectId, int $seriesId, ?int $id, ?int $number): ?Episode
    {
        return Episode::query()->where('series_id', $seriesId)->whereRelation('series', 'project_id', $projectId)
            ->where($id === null ? 'number' : 'id', $id ?? $number)
            ->with([
                'currentRevision.scenes.shots',
                'currentRevision.assemblies' => fn($query) => $query
                    ->select(['id', 'episode_revision_id', 'number', 'status', 'duration_ms', 'manifest'])
                    ->orderByDesc('number'),
            ])->first();
    }

    public function forSeries(int $seriesId, int $id): Episode
    {
        return Episode::query()->where('series_id', $seriesId)->findOrFail($id);
    }

    public function invalidateLater(Episode $episode, int $seriesId): int
    {
        return Episode::query()->where('series_id', $seriesId)->where('number', '>', $episode->number)
            ->update(['validity' => EpisodeValidity::REQUIRES_REVIEW->value, 'lock_version' => DB::raw('lock_version + 1')]);
    }

    /** @return Collection<int, Episode> */
    public function acceptedHistory(Episode $episode, int $seriesId): Collection
    {
        return Episode::query()->where('series_id', $seriesId)
            ->where('number', '<', $episode->number)
            ->where('validity', EpisodeValidity::CURRENT)
            ->whereHas('acceptedAssembly', fn($query) => $query->where('status', AssemblyStatus::ACCEPTED))
            ->with('acceptedAssembly.episodeRevision')
            ->orderByDesc('number')->limit(50)->get()->reverse()->values();
    }

    public function otherCycleShotCount(Episode $episode): int
    {
        return Shot::query()->whereHas('scene.episodeRevision', fn($query) => $query->whereHas('episode', fn($episodes) => $episodes->where('series_id', $episode->series_id)->whereKeyNot($episode->id)->whereColumn('episodes.current_revision_id', 'episode_revisions.id')))->count();
    }

    public function latestForSeries(Series $series): ?Episode
    {
        return $series->episodes()->orderByDesc('number')->first();
    }

    public function createNext(Series $series, ?Episode $previous, string $title, ?string $objective = null): Episode
    {
        return $series->episodes()->create([
            'title' => $title,
            'objective' => $objective,
            'number' => ($previous->number ?? 0) + 1,
            'predecessor_episode_id' => $previous?->id,
        ])->refresh();
    }

    /** Project → Series → Episode: тот же порядок, что при изменении настроек проекта. */
    public function lockScriptClaim(Episode $episode): EpisodeScriptClaimData
    {
        $series = Series::query()->findOrFail($episode->series_id);
        $project = Project::query()->lockForUpdate()->findOrFail($series->project_id);
        $series = Series::query()->lockForUpdate()->findOrFail($episode->series_id);
        $episode = Episode::query()->lockForUpdate()->findOrFail($episode->id);

        return new EpisodeScriptClaimData($project, $series, $episode);
    }
}
