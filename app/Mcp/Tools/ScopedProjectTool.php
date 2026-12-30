<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Repositories\SeriesRepository;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class ScopedProjectTool extends Tool
{
    final public function handle(Request $request, SeriesRepository $catalog, #[Config('production.mcp_read_project_id')] ?int $allowedProject): Response|ResponseFactory
    {
        $project = $request->get('project_id');

        if (! is_int($project) || $project < 1) {
            return Response::error('invalid_arguments');
        }

        if ($project !== $allowedProject && ($allowedProject === null
            || ! in_array(static::class, [ListSeries::class, ListEpisodes::class, ListAssets::class, GetAsset::class, GetEpisode::class, GetMetrics::class, GetDashboard::class], true)
            || ! $catalog->sharesSeriesOwner($allowedProject, $project))) {
            return Response::error('project_access_denied');
        }

        return $this->forProject($request, $project);
    }

    abstract protected function forProject(Request $request, int $project): Response|ResponseFactory;

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['project_id' => $schema->integer()->min(1)->required()];
    }
}
