<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\AssetUsageRights;
use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\MediaRepository;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Files\Image;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final readonly class PrepareInspectionReference
{
    public function __construct(private MediaRepository $media, private ReadableMediaFile $files) {}

    public function run(Prompt $take, Series $series, string $workspace): ?Image
    {
        $snapshot = $take->input_snapshot;
        $id = data_get($snapshot, 'direction.intermediate_frame.media_id');
        $pins = $snapshot['video_references'] ?? null;

        if (! is_int($id) || ! is_array($pins) || $series->project_id !== $take->project_id) {
            return null;
        }

        $pin = collect($pins)->first(static fn(mixed $pin): bool => data_get($pin, 'media_id') === $id);
        $hash = data_get($pin, 'sha256');
        $media = $this->media->seriesCatalog($take->project_id, $series->id, id: $id, includeRemote: true)->first();

        if (! is_string($hash) || $media === null || ! str_starts_with((string) $media->mime_type, 'image/')) {
            return null;
        }

        $rights = $media->getCustomProperty('rights', 'unknown');

        if (AssetUsageRights::prohibitsUse($rights) || $rights !== data_get($snapshot, 'asset_rights.' . $id)) {
            return null;
        }

        return $this->image($media, $hash, $workspace . '/intermediate-reference', 'Planned intermediate composition');
    }

    /** @param array<string, mixed> $receipt */
    public function opening(Prompt $take, Series $series, array $receipt, string $workspace): ?Image
    {
        $hash = $receipt['opening_frame_sha256'] ?? null;

        if (! is_string($hash) || $take->project_id !== $series->project_id || ($take->input_snapshot['series_id'] ?? null) !== $series->id) {
            return null;
        }

        $asset = $receipt['approved_frame_id'] ?? null;
        $media = $asset === null ? $take->getFirstMedia(Prompt::SHOT_IMAGE) : $series->getMedia(Series::ASSETS)->firstWhere('id', $asset);

        if ($media === null || ! in_array($media->disk, ['local', 's3'], true) || AssetUsageRights::prohibitsUse($media->getCustomProperty('rights'))) {
            return null;
        }

        return $this->image($media, $hash, $workspace . '/opening-reference', 'Submitted opening composition');
    }

    private function image(Media $media, string $hash, string $copy, string $label): ?Image
    {
        if ($media->disk === 's3') {
            try {
                $copy = $this->files->copyTo($media, dirname($copy), 30_000_000);
            } catch (RuntimeException) {
                return null;
            }
        } else {
            $source = $media->getPath();

            if (! is_file($source) || ! is_readable($source) || ! copy($source, $copy)) {
                return null;
            }
        }

        if (hash_file('sha256', $copy) !== $hash) {
            return null;
        }

        $image = @getimagesize($copy);

        if ($image === false || ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }

        if (max($image[0], $image[1]) > 6000 || filesize($copy) > 20 * 1024 * 1024) {
            $preview = $copy . '.jpg';
            $resize = Process::timeout(30)->run(['ffmpeg', '-v', 'error', '-nostdin', '-protocol_whitelist', 'file,pipe',
                '-i', $copy, '-frames:v', '1', '-vf', 'scale=1024:1024:force_original_aspect_ratio=decrease', '-threads', '1', $preview]);

            if (! $resize->successful() || ! is_file($preview)) {
                return null;
            }

            $copy = $preview;
        }

        return Image::fromPath($copy)->as($label);
    }
}
