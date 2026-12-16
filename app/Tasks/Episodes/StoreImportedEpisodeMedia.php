<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Models\EpisodeAssembly;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class StoreImportedEpisodeMedia
{
    public function run(EpisodeAssembly $assembly, string $path, string $hash): Media
    {
        $existing = $assembly->getMedia(EpisodeAssembly::VIDEO)->first(fn(Media $media): bool => $media->getCustomProperty('checksum') === $hash);

        if ($existing instanceof Media) {
            return $existing;
        }

        if (mime_content_type($path) !== 'video/mp4') {
            throw new RuntimeException('The input must be an MP4 video.');
        }

        $media = $assembly->addMedia($path)->preservingOriginal()->withCustomProperties(['checksum' => $hash])
            ->toMediaCollection(EpisodeAssembly::VIDEO, 'local');
        $assembly->unsetRelation('media');

        return $media;
    }
}
