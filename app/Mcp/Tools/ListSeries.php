<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Series;
use App\Repositories\SeriesRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_list_series')]
#[Description('Сериалы проекта. Для поиска всех сериалов владельца передайте all_projects=true и project_id из настроек подключения. Используйте project_id из строки результата для чтения серий.')]
#[IsReadOnly]
final class ListSeries extends ScopedProjectTool
{
    public function __construct(private readonly SeriesRepository $series) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $after = $request->get('after_id', 0);

        $allProjects = $request->get('all_projects', false);

        if (! is_bool($allProjects) || ! is_int($after) || $after < 0) {
            return Response::error('invalid_arguments');
        }
        $items = $this->series->catalogForProject($project, $after, $allProjects);

        return Response::structured(['series' => $items->take(20)->map(static fn(Series $series): array => [
            'id' => $series->id, 'project_id' => $series->project_id, 'name' => $series->name, 'specification_version' => $series->specification_version,
            'continuity_version' => $series->continuity_version, 'episodes_count' => $series->episodes_count,
        ])->values()->all(), 'next_after_id' => $items->count() > 20 ? $items->get(19)?->id : null]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'all_projects' => $schema->boolean(), 'after_id' => $schema->integer()->min(0)];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['series' => $schema->array()->items($schema->object())->required(), 'next_after_id' => $schema->integer()->nullable()->required()];
    }
}
