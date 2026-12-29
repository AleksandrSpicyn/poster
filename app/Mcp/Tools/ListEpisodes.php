<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Episode;
use App\Repositories\EpisodeRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_list_episodes')]
#[Description('Номера, названия и ID эпизодов сериала без сценариев. Для следующей страницы передайте next_after_number в after_number. Для деталей используйте poster_get_episode.')]
#[IsReadOnly]
final class ListEpisodes extends ScopedProjectTool
{
    public function __construct(private readonly EpisodeRepository $episodes) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $after = $request->get('after_number', 0);

        if (! is_int($series) || $series < 1 || ! is_int($after) || $after < 0) {
            return Response::error('invalid_arguments');
        }
        $items = $this->episodes->catalogForSeries($project, $series, $after);

        return Response::structured(['episodes' => $items->take(20)->map(static fn(Episode $episode): array => [
            'episode_id' => $episode->id, 'number' => $episode->number, 'title' => $episode->title,
            'revision_id' => $episode->current_revision_id, 'accepted_assembly_id' => $episode->accepted_assembly_id,
        ])->values()->all(), 'next_after_number' => $items->count() > 20 ? $items->get(19)?->number : null]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'series_id' => $schema->integer()->min(1)->required(), 'after_number' => $schema->integer()->min(0)];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['episodes' => $schema->array()->items($schema->object())->required(), 'next_after_number' => $schema->integer()->nullable()->required()];
    }
}
