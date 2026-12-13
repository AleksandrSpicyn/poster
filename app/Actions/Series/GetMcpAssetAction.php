<?php

declare(strict_types=1);

namespace App\Actions\Series;

use App\Repositories\MediaRepository;
use Illuminate\Container\Attributes\Config;

final readonly class GetMcpAssetAction
{
    public function __construct(private MediaRepository $media, #[Config('production.mcp_read_project_id')] private ?int $allowedProject) {}

    public function run(int $project, int $series, int $id, string $sha256): string
    {
        abort_unless($project === $this->allowedProject, 404);
        $asset = $this->media->seriesCatalog($project, $series, id: $id)->first();
        abort_if($asset === null || $asset->size > 10 * 1024 * 1024, 404);
        $path = $asset->getPath();
        abort_unless(is_file($path) && filesize($path) <= 10 * 1024 * 1024 && hash_file('sha256', $path) === $sha256, 404);

        return $path;
    }
}
