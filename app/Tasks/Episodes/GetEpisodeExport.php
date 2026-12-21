<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Classes\Media\ReadableMediaFile;
use App\Data\PrivateMediaFileData;
use App\Enums\AssemblyStatus;
use App\Enums\EpisodeValidity;
use App\Models\EpisodeAssembly;
use App\Repositories\EpisodeAssemblyRepository;
use App\Repositories\MediaRepository;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class GetEpisodeExport
{
    public function __construct(private readonly MediaRepository $media, private readonly EpisodeAssemblyRepository $assemblies, private readonly ReadableMediaFile $files) {}

    public function run(EpisodeAssembly $assembly, Media $media, ?string $checksum = null): PrivateMediaFileData
    {
        $this->assemblies->forExport($assembly);
        $episode = $assembly->episodeRevision?->episode;

        abort_unless($assembly->status === AssemblyStatus::ACCEPTED
            && $episode?->accepted_assembly_id === $assembly->id
            && $episode->validity === EpisodeValidity::CURRENT
            && $media->model_type === $assembly->getMorphClass()
            && $media->model_id === $assembly->id, 404);

        if ($media->disk === 's3') {
            abort_unless($checksum !== null && $this->media->episodeExport($assembly, $media->id, $checksum) instanceof Media, 404);

            try {
                $file = $this->files->forResponse($media, $checksum);
            } catch (RuntimeException) {
                abort(503, 'The remote media is temporarily unavailable.');
            }

            return $file ?? abort(404);
        }

        abort_unless($media->disk === 'local'
            && ($checksum === null ? $media->collection_name === EpisodeAssembly::VIDEO : $this->media->episodeExport($assembly, $media->id, $checksum) instanceof Media), 404);

        $path = $media->getPath();
        abort_unless(is_file($path), 404);

        return new PrivateMediaFileData($path, false);
    }
}
