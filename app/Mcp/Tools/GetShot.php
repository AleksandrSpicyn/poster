<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Shot;
use App\Repositories\ShotRepository;
use App\Tasks\Shots\ResolvePlannedShotState;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_shot')]
#[Description('Читает постановку плана указанного сериала в разрешённом проекте.')]
#[IsReadOnly]
final class GetShot extends ScopedShotTool
{
    public function __construct(private readonly ShotRepository $shots, private readonly ResolvePlannedShotState $continuity) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): ResponseFactory
    {
        $errors = [];

        try {
            $state = $this->continuity->run($this->shots->withSceneShots($shot))->toArray();
        } catch (ValidationException $exception) {
            $state = null;
            $errors = $exception->errors()['continuity'] ?? [];
        }

        return Response::structured([
            'planned_state' => $state, 'continuity_errors' => $errors,
            'project_id' => $project,
            'series_id' => $series,
            'shot_id' => $shot->id,
            'origin_shot_id' => $shot->origin_shot_id ?? $shot->id,
            'revision_history' => $this->shots->revisionHistory($shot, $project, $series)->map(fn(Shot $entry): array => [
                'shot_id' => $entry->id, 'revision_id' => $entry->scene?->episode_revision_id, 'takes' => $entry->prompts_count,
            ])->values()->all(),
            'scene_id' => $shot->scene_id,
            'position' => $shot->position,
            'title' => $shot->title,
            'plan_type' => $shot->plan_type,
            'source_time_ms' => $shot->source_anchor['time_ms'] ?? 0,
            'action' => $shot->action,
            'camera' => (object) ($shot->camera ?? []),
            'dialogue' => $shot->dialogue ?? [],
            'source_prompt_id' => $shot->source_prompt_id,
            'source_assembly_id' => $shot->source_assembly_id,
            'duration_ms' => $shot->duration_ms,
            'transition_mode' => $shot->transition_mode->value,
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            ...$this->schema($schema),
            'origin_shot_id' => $schema->integer()->required(),
            'revision_history' => $schema->array()->items($schema->object())->required(),
            'planned_state' => $schema->object()->nullable()->required(),
            'continuity_errors' => $schema->array()->items($schema->string())->required(),
            'scene_id' => $schema->integer()->required(),
            'position' => $schema->integer()->required(),
            'title' => $schema->string()->nullable()->required(),
            'plan_type' => $schema->string()->nullable()->required(),
            'source_time_ms' => $schema->integer()->min(0)->required(),
            'action' => $schema->string()->required(),
            'camera' => $schema->object(),
            'dialogue' => $schema->array()->items($schema->object()),
            'source_prompt_id' => $schema->integer()->nullable(),
            'source_assembly_id' => $schema->integer()->nullable(),
            'duration_ms' => $schema->integer()->required(),
            'transition_mode' => $schema->string()->required(),
        ];
    }
}
