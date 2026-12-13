<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\CharacterRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\URL;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_asset')]
#[Description('Метаданные материала и путь просмотра в авторизованном кабинете Poster.')]
#[IsReadOnly]
final class GetAsset extends ListAssets
{
    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $series = $request->get('series_id');
        $id = $request->get('asset_id');

        if (! is_int($series) || ! is_int($id) || min($series, $id) < 1) {
            return Response::error('invalid_arguments');
        }

        $asset = $this->media->seriesCatalog($project, $series, id: $id)->first();

        if ($asset === null) {
            return Response::error('asset_not_found');
        }

        $owner = $asset->model;
        $path = $owner instanceof CharacterRevision
            ? route('characters.references.show', ['revision' => $owner->id, 'media' => $asset->id], false)
            : route('episodes.media.preview', [$asset->id], false);

        $expected = $asset->getCustomProperty('checksum');
        $file = $asset->getPath();
        $checksum = $asset->size <= 10 * 1024 * 1024 && is_file($file) && is_readable($file) && filesize($file) <= 10 * 1024 * 1024
            ? hash_file('sha256', $file) : false;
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
