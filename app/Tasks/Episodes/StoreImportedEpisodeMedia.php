<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Models\EpisodeAssembly;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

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

        $file = $assembly->addMedia($path)->preservingOriginal()->withCustomProperties(['checksum' => $hash]);

        try {
            $media = $file->toMediaCollection(EpisodeAssembly::VIDEO);
        } catch (Throwable) {
            throw new RuntimeException('Could not store the imported episode media.');
        }
        $assembly->unsetRelation('media');

        return $media;
    }
}
