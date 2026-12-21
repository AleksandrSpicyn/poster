<?php

declare(strict_types=1);

namespace App\Actions\Publications;

use App\Classes\Media\ReadableMediaFile;
use App\Data\PrivateMediaFileData;
use App\Models\Channel;
use App\Repositories\MediaRepository;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class GetTiktokPreviewAction
{
    public function __construct(private MediaRepository $media, private ReadableMediaFile $files) {}

    public function run(Channel $channel, Media $media): PrivateMediaFileData
    {
        $source = $this->media->publishingVideo($channel, $media->id);

        if ($source->disk === 's3') {
            $checksum = $source->getCustomProperty('checksum');
            abort_unless(is_string($checksum), 404);

            try {
                $file = $this->files->forResponse($source, $checksum);
            } catch (RuntimeException) {
                abort(503, 'The private video is temporarily unavailable.');
            }

            return $file ?? abort(404);
        }

        $path = $source->getPath();
        abort_unless(is_file($path), 404);

        return new PrivateMediaFileData($path, false);
    }
}
