<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\MediaRepository;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Files\Image;

final readonly class PrepareInspectionReference
{
    public function __construct(private MediaRepository $media) {}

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
        $media = $this->media->seriesCatalog($take->project_id, $series->id, id: $id)->first();

        if (! is_string($hash) || $media === null || ! str_starts_with((string) $media->mime_type, 'image/')) {
            return null;
        }

        $rights = $media->getCustomProperty('rights', 'unknown');

        if ($rights === 'restricted' || $rights !== data_get($snapshot, 'asset_rights.' . $id)) {
            return null;
        }

        $source = $media->getPath();
        $copy = $workspace . '/intermediate-reference';

        if (! is_file($source) || ! is_readable($source) || ! copy($source, $copy) || hash_file('sha256', $copy) !== $hash) {
            return null;
        }

        $image = @getimagesize($copy);

        if ($image === false || ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }

        if (max($image[0], $image[1]) > 6000 || filesize($copy) > 20 * 1024 * 1024) {
            $preview = $workspace . '/intermediate-preview.jpg';
            $resize = Process::timeout(30)->run(['ffmpeg', '-v', 'error', '-nostdin', '-protocol_whitelist', 'file,pipe',
                '-i', $copy, '-frames:v', '1', '-vf', 'scale=1024:1024:force_original_aspect_ratio=decrease', '-threads', '1', $preview]);

            if (! $resize->successful() || ! is_file($preview)) {
                return null;
            }

            $copy = $preview;
        }

        return Image::fromPath($copy)->as('Planned intermediate composition');
    }
}
