<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\Scene;
use App\Models\Shot;
use App\Repositories\DraftReceiptRepository;
use App\Repositories\EpisodeRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_episode')]
#[Description('Читает эпизод по ID или номеру в сериале. Возвращает текущую редакцию, сцены, планы и версии монтажа с SHA-256 импортированных файлов.')]
#[IsReadOnly]
final class GetEpisode extends ScopedProjectTool
{
    public function __construct(private readonly EpisodeRepository $episodes, private readonly DraftReceiptRepository $drafts) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $id = $request->get('episode_id');
        $number = $request->get('episode_number');

        if (! is_int($series) || $series < 1 || ($id === null) === ($number === null)
            || ! is_int($id ?? $number) || ($id ?? $number) < 1) {
            return Response::error('invalid_arguments');
        }

        $episode = $this->episodes->screenplayForProject($project, $series, is_int($id) ? $id : null, is_int($number) ? $number : null);

        if (! $episode instanceof Episode) {
            return Response::error('episode_not_found');
        }

        $revision = $episode->currentRevision;

        return Response::structured([
            'episode_id' => $episode->id, 'number' => $episode->number, 'title' => $episode->title,
            'expected_version' => $episode->lock_version, 'revision_id' => $revision?->id,
            'revision_number' => $revision?->number, 'revision_status' => $revision?->status->value,
            'draft_script' => $this->drafts->latestScript($project, $episode->id),
            'assemblies' => $revision?->assemblies->map(static fn(EpisodeAssembly $assembly): array => [
                'id' => $assembly->id, 'number' => $assembly->number, 'status' => $assembly->status->value,
                'duration_ms' => $assembly->duration_ms, 'import_sha256' => $assembly->manifest['import_sha256'] ?? null,
            ])->values()->all() ?? [],
            'scenes' => $revision?->scenes->map(static fn(Scene $scene): array => [
                'id' => $scene->id, 'position' => $scene->position, 'title' => $scene->title, 'objective' => $scene->objective,
                'shots' => $scene->shots->map(static fn(Shot $shot): array => [
                    'id' => $shot->id, 'position' => $shot->position, 'duration_ms' => $shot->duration_ms, 'action' => $shot->action,
                ])->values()->all(),
            ])->values()->all() ?? [],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'series_id' => $schema->integer()->min(1)->required(),
            'episode_id' => $schema->integer()->min(1), 'episode_number' => $schema->integer()->min(1)];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['episode_id' => $schema->integer()->required(), 'number' => $schema->integer()->required(), 'title' => $schema->string()->required(),
            'expected_version' => $schema->integer()->required(), 'revision_id' => $schema->integer()->nullable(),
            'revision_number' => $schema->integer()->nullable(), 'revision_status' => $schema->string()->nullable(),
            'draft_script' => $schema->object()->nullable(),
            'assemblies' => $schema->array()->items($schema->object())->required(),
            'scenes' => $schema->array()->items($schema->object())->required()];
    }
}
