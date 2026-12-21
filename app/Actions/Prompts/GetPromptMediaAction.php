<?php

declare(strict_types=1);

namespace App\Actions\Prompts;

use App\Classes\Media\ReadableMediaFile;
use App\Data\PrivateMediaFileData;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Repositories\MediaRepository;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class GetPromptMediaAction
{
    public function __construct(private MediaRepository $files, private ReadableMediaFile $reader) {}

    public function run(Prompt $prompt, Media $media, ?string $pinned = null): PrivateMediaFileData
    {
        abort_unless($prompt->generated && $prompt->shot_id === null
            && $media->model_type === $prompt->getMorphClass() && $media->model_id === $prompt->id
            && in_array($media->disk, ['local', 'public', 's3'], true), 404);

        if ($media->disk === 's3') {
            $checksum = $media->getCustomProperty('checksum');
            abort_unless(is_string($checksum) && ($pinned === null || $pinned === $checksum)
                && $this->files->episodeExport($prompt, $media->id, $checksum) instanceof Media, 404);

            try {
                $file = $this->reader->forResponse($media, $checksum);
            } catch (RuntimeException) {
                abort(503, 'The private video is temporarily unavailable.');
            }

            return $file ?? abort(404);
        }

        $path = $media->getPath();
        abort_unless(is_file($path) && ($pinned === null || hash_file('sha256', $path) === $pinned), 404);

        if ($media->collection_name !== 'default') {
            abort_unless($media->collection_name === EpisodeAssembly::UPSCALED, 404);
            $checksum = hash_file('sha256', $path);
            abort_unless($checksum !== false && $this->files->hasReadyUpscale($prompt, $media->id, $checksum), 404);
        }

        return new PrivateMediaFileData($path, false);
    }
}
