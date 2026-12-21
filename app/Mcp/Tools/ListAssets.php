<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\CharacterRevision;
use App\Repositories\MediaRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Name('poster_list_assets')]
#[Description('Приватные материалы сериала и версии референсов персонажей. Фильтры по персонажу, версии и виду материала.')]
#[IsReadOnly]
class ListAssets extends ScopedProjectTool
{
    public function __construct(protected readonly MediaRepository $media) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $after = $request->get('after_id', 0);
        $character = $request->get('character_id');
        $revision = $request->get('character_revision_id');
        $kind = $request->get('kind');

        if (! is_int($series) || $series < 1 || ! is_int($after) || $after < 0
            || ($character !== null && (! is_int($character) || $character < 1))
            || ($revision !== null && (! is_int($revision) || $revision < 1))
            || ($kind !== null && (! is_string($kind) || strlen($kind) > 80))) {
            return Response::error('invalid_arguments');
        }

        $page = $this->media->seriesCatalog($project, $series, $after, character: $character, revision: $revision, kind: $kind, includeRemote: true);

        return Response::structured(['assets' => $page->take(20)->map($this->metadata(...))->values()->all(),
            'next_after_id' => $page->count() > 20 ? $page->get(19)?->id : null]);
    }

    /** @return array<string, mixed> */
    protected function metadata(Media $media): array
    {
        $revision = $media->model instanceof CharacterRevision ? $media->model : null;

        return [
            'id' => $media->id, 'name' => $media->name, 'kind' => $media->getCustomProperty('kind') ?? $media->getCustomProperty('view'),
            'mime' => $media->mime_type, 'bytes' => $media->size, 'sha256' => $media->getCustomProperty('checksum'),
            'character_id' => $revision?->character_id, 'character_revision_id' => $revision?->id,
            'revision' => $revision?->number, 'revision_status' => $revision?->status->value,
            'version' => $media->getCustomProperty('version', 1), 'previous_asset_id' => $media->getCustomProperty('previous_asset_id'),
            'metadata' => array_intersect_key($media->custom_properties, array_flip(['pose','emotion','wardrobe','style','state','usage_note'])),
            'rights' => $media->getCustomProperty('rights', 'unknown'),
        ];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'series_id' => $schema->integer()->min(1)->required(),
            'after_id' => $schema->integer()->min(0), 'character_id' => $schema->integer()->min(1),
            'character_revision_id' => $schema->integer()->min(1), 'kind' => $schema->string()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['assets' => $schema->array()->items($schema->object())->required(), 'next_after_id' => $schema->integer()->nullable()->required()];
    }
}
