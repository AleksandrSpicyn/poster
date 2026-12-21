<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\AssetUsageRights;
use App\Models\CharacterRevision;
use App\Repositories\MediaRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\URL;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

#[Name('poster_get_asset')]
#[Description('Метаданные материала и путь просмотра в авторизованном кабинете Poster.')]
#[IsReadOnly]
final class GetAsset extends ListAssets
{
    public function __construct(MediaRepository $media, private readonly ReadableMediaFile $files)
    {
        parent::__construct($media);
    }

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $id = $request->get('asset_id');

        if (! is_int($series) || ! is_int($id) || min($series, $id) < 1) {
            return Response::error('invalid_arguments');
        }

        $asset = $this->media->seriesCatalog($project, $series, id: $id, includeRemote: true)->first();

        if ($asset === null) {
            return Response::error('asset_not_found');
        }

        $owner = $asset->model;
        $path = $owner instanceof CharacterRevision
            ? route('characters.references.show', ['revision' => $owner->id, 'media' => $asset->id], false)
            : route('episodes.media.preview', [$asset->id], false);

        $expected = $asset->getCustomProperty('checksum');
        $checksum = false;

        if ($asset->size <= 10 * 1024 * 1024 && ! AssetUsageRights::prohibitsUse($asset->getCustomProperty('rights'))) {
            try {
                $checksum = $this->files->withPath($asset, fn(string $path): string|false => hash_file('sha256', $path), 10 * 1024 * 1024);
            } catch (RuntimeException) {
                // Metadata is still available when the object cannot be read.
            }
        }
        $expires = now()->addMinutes(5);
        $download = is_string($checksum) && ($expected === null || $expected === $checksum)
            ? URL::temporarySignedRoute('mcp.asset', $expires, ['project' => $project, 'series' => $series, 'id' => $id, 'sha256' => $checksum]) : null;

        return Response::structured(['download_url' => $download, 'expires_at' => $download === null ? null : $expires->toISOString(), 'asset' => [...$this->metadata($asset), 'sha256' => $expected ?? ($checksum ?: null)], 'workspace_path' => $path]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['project_id' => $schema->integer()->min(1)->required(), 'series_id' => $schema->integer()->min(1)->required(), 'asset_id' => $schema->integer()->min(1)->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['download_url' => $schema->string()->nullable(), 'expires_at' => $schema->string()->nullable(), 'asset' => $schema->object()->required(), 'workspace_path' => $schema->string()->required()];
    }
}
