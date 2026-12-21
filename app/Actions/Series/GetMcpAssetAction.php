<?php

declare(strict_types=1);

namespace App\Actions\Series;

use App\Classes\Media\ReadableMediaFile;
use App\Data\PrivateMediaFileData;
use App\Enums\AssetUsageRights;
use App\Repositories\MediaRepository;
use Illuminate\Container\Attributes\Config;
use RuntimeException;

final readonly class GetMcpAssetAction
{
    public function __construct(private MediaRepository $media, private ReadableMediaFile $files, #[Config('production.mcp_read_project_id')] private ?int $allowedProject) {}

    public function run(int $project, int $series, int $id, string $sha256): PrivateMediaFileData
    {
        abort_unless($project === $this->allowedProject, 404);
        $asset = $this->media->seriesCatalog($project, $series, id: $id, includeRemote: true)->first();
        abort_if($asset === null || $asset->size > 10 * 1024 * 1024 || AssetUsageRights::prohibitsUse($asset->getCustomProperty('rights')), 404);
        $expected = $asset->getCustomProperty('checksum');
        abort_if($expected !== null && $expected !== $sha256, 404);

        try {
            $file = $this->files->forResponse($asset, $sha256, 10 * 1024 * 1024);
        } catch (RuntimeException) {
            abort(503, 'The private asset is temporarily unavailable.');
        }

        return $file ?? abort(404);
    }
}
