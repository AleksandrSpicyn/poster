<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Shot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** @extends EloquentRepository<Shot> */
readonly class ShotRepository extends EloquentRepository
{
    protected function model(): string
    {
        return Shot::class;
    }

    public function forSeriesProject(int $id, int $seriesId, int $projectId): ?Shot
    {
        return Shot::query()
            ->whereRelation('scene.episodeRevision.episode', 'series_id', $seriesId)
            ->whereRelation('scene.episodeRevision.episode.series', 'project_id', $projectId)
            ->find($id);
    }

    /** @return Collection<int, Shot> */
    public function revisionHistory(Shot $shot, int $project, int $series): Collection
    {
        $origin = $shot->origin_shot_id ?? $shot->id;
        $revision = $shot->loadMissing('scene.episodeRevision')->scene?->episodeRevision;

        if ($revision === null) {
            return new Collection();
        }

        return $this->lineageQuery([$origin], $revision, $project, $series)
            ->with('scene:id,episode_revision_id')
            ->withCount(['prompts' => fn(Builder $query) => $query->where('project_id', $project)])
            ->get();
    }

    /** @return Collection<int, Shot> */
    public function qualityHistory(EpisodeRevision $revision, int $project, int $series, ?Shot $only = null): Collection
    {
        $plans = $only instanceof Shot ? collect([$only]) : $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots);
        $origins = $plans
            ->map(fn(Shot $shot): int => $shot->origin_shot_id ?? $shot->id)->unique()->values()->all();

        return $this->lineageQuery($origins, $revision, $project, $series)
            ->with(['scene:id,episode_revision_id', 'scene.episodeRevision:id,number', 'prompts' => fn($query) => $query->where('project_id', $project)->select('id', 'shot_id', 'take_number', 'generated', 'input_snapshot')
                ->with('receipts', 'humanReview', 'generationOperations:id,prompt_id,stage,status,provider,model,external_id,started_at,result_snapshot')])->get();
    }

    /**
     * @param array<int, int> $origins
     * @return Builder<Shot>
     */
    private function lineageQuery(array $origins, EpisodeRevision $revision, int $project, int $series): Builder
    {
        return Shot::query()
            ->where(fn($query) => $query->whereIntegerInRaw('id', $origins)->orWhereIntegerInRaw('origin_shot_id', $origins))
            ->whereRelation('scene.episodeRevision', 'episode_id', $revision->episode_id)
            ->whereRelation('scene.episodeRevision', 'number', '<=', $revision->number)
            ->whereRelation('scene.episodeRevision.episode', 'series_id', $series)
            ->whereRelation('scene.episodeRevision.episode.series', 'project_id', $project)
            ->orderBy('id');
    }

    public function withLatestReviews(Shot $shot): Shot
    {
        return $shot->loadMissing('prompts.latestReview');
    }

    public function withSceneShots(Shot $shot): Shot
    {
        return $shot->loadMissing('scene.shots');
    }

    public function revisedShot(Shot $source, EpisodeRevision $revision): Shot
    {
        return Shot::query()->whereRelation('scene', 'episode_revision_id', $revision->id)
            ->where('origin_shot_id', $source->origin_shot_id ?? $source->id)->sole();
    }

    public function forDraft(Shot $shot): Shot
    {
        return $shot->load(['scene.shots', 'scene.episodeRevision.episode', 'scene.episodeRevision.scenes.shots', 'scene.episodeRevision.characterRevisions']);
    }

    public function forGeneration(int $id): Shot
    {
        return Shot::query()->with([
            'scene.shots',
            'scene.episodeRevision.episode.series.project',
            'scene.episodeRevision.characterRevisions.character',
            'scene.episodeRevision.characterRevisions.media',
        ])->findOrFail($id);
    }

    public function forPrompt(Prompt $prompt): ?Shot
    {
        return $prompt->shot()->first();
    }
}
