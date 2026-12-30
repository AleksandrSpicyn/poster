<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Data\Episodes\DialogueLineData;
use App\Models\Shot;
use App\Repositories\SeriesRepository;
use App\Repositories\ShotRepository;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

abstract class ScopedShotTool extends Tool
{
    final public function handle(Request $request, ShotRepository $shots, SeriesRepository $catalog, #[Config('production.mcp_read_project_id')] ?int $allowedProject): Response|ResponseFactory
    {
        $project = $request->get('project_id');
        $series = $request->get('series_id');
        $id = $request->get('shot_id');

        if (! is_int($project) || ! is_int($series) || ! is_int($id) || min($project, $series, $id) < 1) {
            return Response::error('invalid_arguments');
        }

        if ($project !== $allowedProject && ($allowedProject === null
            || (static::class === PreflightShot::class && $request->get('semantic_review', false))
            || ! in_array(static::class, [GetShot::class, ListTakes::class, ResolveReferences::class, CompileRequest::class, PreflightShot::class, EstimateCost::class, StudioTake::class], true)
            || ! $catalog->sharesSeriesOwner($allowedProject, $project))) {
            return Response::error('project_access_denied');
        }

        $shot = $shots->forSeriesProject($id, $series, $project);

        if (! $shot instanceof Shot) {
            return Response::error('shot_not_found');
        }

        return $this->read($request, $shot, $project, $series);
    }

    abstract protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory;

    protected function dialogueSchema(JsonSchema $schema): Type
    {
        return $schema->array()->max(20)->items($schema->object([
            'character_id' => $schema->integer()->min(1)->required(),
            'text' => $schema->string()->max(2000)->required(),
            'start_ms' => $schema->integer()->min(0)->nullable(),
            'end_ms' => $schema->integer()->min(1)->nullable(),
            'delivery' => $schema->string()->max(DialogueLineData::MAX_DELIVERY_LENGTH)->nullable()->description('Режиссёрская ремарка об исполнении этой реплики.'),
        ]));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->min(1)->required(),
            'series_id' => $schema->integer()->min(1)->required(),
            'shot_id' => $schema->integer()->min(1)->required(),
        ];
    }
}
