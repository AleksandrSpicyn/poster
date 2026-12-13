<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\Story\Snapshot;
use App\Data\Episodes\EpisodeScriptData;
use App\Data\Episodes\SceneData;
use App\Data\Episodes\ShotData;
use App\Data\Shots\PreparationCostReportData;
use App\Enums\RevisionStatus;
use App\Events\WorkspaceUpdated;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Models\Shot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @extends EloquentRepository<EpisodeRevision> */
readonly class EpisodeRevisionRepository extends EloquentRepository
{
    protected function model(): string
    {
        return EpisodeRevision::class;
    }

    public function qualityCohort(int $revisionId, int $series, int $project): ?EpisodeRevision
    {
        return EpisodeRevision::query()->whereRelation('episode', 'series_id', $series)
            ->whereRelation('episode.series', 'project_id', $project)
            ->with(['scenes.shots.prompts' => fn($query) => $query->where('project_id', $project)
                ->select('id', 'shot_id', 'take_number', 'generated', 'input_hash', 'input_snapshot', 'created_at')->with('humanReview', 'humanReviews:id,prompt_id,observations', 'receipts', 'generationOperations:id,prompt_id,stage,status,provider,model,external_id,started_at,result_snapshot'),
                'assemblies:id,episode_revision_id,manifest_hash,status', 'episode.acceptedAssembly'])->find($revisionId);
    }

    public function reconcilePreparationCosts(int $revisionId, int $series, int $project, PreparationCostReportData $report, ?string $previous): void
    {
        DB::transaction(function () use ($revisionId, $series, $project, $report, $previous): void {
            $locked = EpisodeRevision::query()->whereRelation('episode', 'series_id', $series)
                ->whereRelation('episode.series', 'project_id', $project)->lockForUpdate()->findOrFail($revisionId);
            $cohort = $this->qualityCohort($revisionId, $series, $project);

            if (! $cohort instanceof EpisodeRevision || PreparationCostReportData::cohortHash($cohort) !== $report->cohort_hash) {
                throw ValidationException::withMessages(['cohort_hash' => 'Состав редакции изменился. Сверьте расходы повторно.']);
            }
            $stored = $locked->preparation_cost_report;
            $snapshot = $report->snapshot();
            $storedHash = $stored === null ? null : Snapshot::hash($stored);

            if ($storedHash === Snapshot::hash($snapshot)) {
                return;
            }

            if ($previous !== $storedHash) {
                throw ValidationException::withMessages(['report' => 'Для замены укажите актуальный хеш предыдущей сверки.']);
            }
            $locked->preparation_cost_report = $snapshot;
            $locked->save();
        }, attempts: 5);
    }

    /** @param array<string, mixed> $context */
    public function createScript(Episode $episode, EpisodeScriptData $script, array $context, int $continuityVersion): EpisodeRevision
    {
        $maximumNumber = $episode->revisions()->max('number');
        $revision = $episode->revisions()->chaperone('episode')->create([
            'number' => (is_numeric($maximumNumber) ? (int) $maximumNumber : 0) + 1,
            'status' => RevisionStatus::DRAFT,
            'title' => $script->title,
            'objective' => $script->objective,
            'public_caption' => $script->public_caption,
            'context_snapshot' => $context,
            'context_hash' => Snapshot::hash($context),
            'source_assembly_id' => $context['source_assembly_id'] ?? null,
            'base_continuity_version' => $continuityVersion,
        ]);
        $revision->characterRevisions()->attach(array_values(array_unique($script->character_revision_ids)));

        $scenes = [];

        foreach ($script->scenes as $position => $scene) {
            $scenes[] = [
                'episode_revision_id' => $revision->id,
                'position' => $position + 1,
                'title' => $scene->title,
                'setting' => ['location' => $scene->location, 'time' => $scene->time],
                'objective' => $scene->objective,
                'initial_state' => ['description' => $scene->initial_state],
                'expected_final_state' => ['description' => $scene->expected_final_state],
                'is_closed' => $scene->is_closed,
            ];
        }

        Scene::query()->fillAndInsert($scenes);
        $savedScenes = $revision->scenes()->chaperone('episodeRevision')->get([
            'id',
            'position',
            'episode_revision_id',
        ])->keyBy('position');
        $shots = [];
        $previousIds = collect($script->scenes)->flatMap(fn(SceneData $scene): array => $scene->shots)
            ->map(fn(ShotData $shot): ?int => $shot->previous_shot_id)->filter()->values();
        $previousShots = $previousIds->isEmpty() ? [] : Shot::query()
            ->whereRelation('scene', 'episode_revision_id', $episode->current_revision_id)
            ->whereIntegerInRaw('id', $previousIds->all())->get(['id', 'origin_shot_id'])->keyBy('id')->all();

        if ($previousIds->count() !== count($previousShots)) {
            throw ValidationException::withMessages(['script.scenes' => 'Каждый исходный план должен принадлежать текущей редакции и встречаться только один раз.']);
        }

        foreach ($script->scenes as $position => $scene) {
            $saved = $savedScenes->get($position + 1) ?? throw new LogicException('Saved scene missing.');

            foreach ($scene->shots as $shotPosition => $shot) {
                $previous = $previousShots[$shot->previous_shot_id] ?? null;
                $shots[] = [
                    'scene_id' => $saved->id,
                    'origin_shot_id' => $previous->origin_shot_id ?? $previous?->id,
                    'position' => $shotPosition + 1,
                    'duration_ms' => $shot->duration_ms,
                    'title' => $shot->title,
                    'plan_type' => $shot->plan_type,
                    'action' => $shot->action,
                    'camera' => $shot->direction === null ? ['description' => $shot->camera] : ['description' => $shot->camera, 'direction' => $shot->direction->snapshot()],
                    'dialogue' => collect($shot->dialogue)->map(fn($line): array => array_filter($line->toArray(), static fn(mixed $value): bool => $value !== null))->all(),
                    'transition_mode' => $shot->transition_mode,
                    'source_prompt_id' => $shot->source_prompt_id,
                    'source_assembly_id' => $shot->source_assembly_id,
                    'source_anchor' => ['time_ms' => $shot->source_time_ms],
                ];
            }
        }

        foreach (array_chunk($shots, 50) as $batch) {
            Shot::query()->fillAndInsert($batch);
        }

        $savedScenes->load(['shots' => fn($query) => $query->chaperone('scene')->select('id', 'scene_id')]);

        foreach ($savedScenes as $saved) {
            WorkspaceUpdated::forResource($saved);

            foreach ($saved->shots as $savedShot) {
                WorkspaceUpdated::forResource($savedShot);
            }
        }

        return $revision;
    }

    public function forAssembly(EpisodeRevision $revision): EpisodeRevision
    {
        return $revision->loadMissing('episode.series')->load('scenes.shots');
    }

    public function forAssemblyRecord(EpisodeAssembly $assembly): EpisodeRevision
    {
        return $assembly->episodeRevision()->firstOrFail();
    }

    public function withScreenplay(EpisodeRevision $revision): EpisodeRevision
    {
        return $revision->loadMissing('scenes.shots');
    }
}
