<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Models\Shot;
use App\Repositories\EpisodeRevisionRepository;
use App\Repositories\ShotRepository;
use App\Tasks\Shots\CompareReviewedTakes;
use App\Tasks\Shots\MeasureRevisionQuality;
use App\Tasks\Shots\ResolveAcceptedShotIntervals;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_metrics')]
#[Description('Метрики одной редакции по принятым монтажным интервалам и квитанциям видео. Неполные расходы отмечаются явно.')]
#[IsReadOnly]
final class GetMetrics extends ScopedProjectTool
{
    public function __construct(private readonly EpisodeRevisionRepository $revisions, private readonly MeasureRevisionQuality $metrics, private readonly CompareReviewedTakes $lab, private readonly ShotRepository $shots, private readonly ResolveAcceptedShotIntervals $accepted) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $revision = $request->get('revision_id');

        if (! is_int($series) || ! is_int($revision) || min($series, $revision) < 1) {
            return Response::error('invalid_arguments');
        }

        $cohort = $this->revisions->qualityCohort($revision, $series, $project);

        if (! $cohort instanceof EpisodeRevision) {
            return Response::error('revision_not_found');
        }

        $intervals = $this->accepted->run($cohort, $project, $series);

        $history = $this->shots->qualityHistory($cohort, $project, $series);
        $byOrigin = $history->groupBy(fn(Shot $shot): int => $shot->origin_shot_id ?? $shot->id);

        return Response::structured(['metrics' => $this->metrics->run($cohort, $intervals),
            'lineage_metrics' => $this->metrics->lineage($history, $intervals),
            'model_lab' => $cohort->scenes->flatMap(fn(Scene $scene) => $scene->shots)
                ->map(fn(Shot $shot): array => $this->lab->run($shot, $byOrigin->get($shot->origin_shot_id ?? $shot->id) ?? $history->take(0)))->values()->all()]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'series_id' => $schema->integer()->min(1)->required(), 'revision_id' => $schema->integer()->min(1)->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['metrics' => $schema->object()->required(), 'lineage_metrics' => $schema->object()->required(), 'model_lab' => $schema->array()->items($schema->object())->required()];
    }
}
