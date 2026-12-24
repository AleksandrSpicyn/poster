<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\AssetUsageRights;
use App\Models\CharacterRevision;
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

    /** @return array<int, Image> Indexed by the source media ID, in attachment order. */
    public function portraits(Prompt $take, Series $series, string $workspace, int $slots): array
    {
        $snapshot = $take->input_snapshot;
        $characters = $snapshot['characters'] ?? null;

        if ($slots < 1 || $series->project_id !== $take->project_id || ($snapshot['series_id'] ?? null) !== $series->id || ! is_array($characters)) {
            return [];
        }

        $ids = [...array_column((array) ($snapshot['video_references'] ?? []), 'media_id'), ...(array) ($snapshot['reference_media_ids'] ?? [])];
        $ids = array_values(array_unique(array_filter($ids, is_int(...))));

        if ($ids === []) {
            return [];
        }

        $records = $this->media->inspectionPortraits($take->project_id, $series->id, $ids);
        $images = [];

        foreach ($characters as $person) {
            if (! is_array($person) || ! is_array($person['references'] ?? null)) {
                continue;
            }

            foreach ($ids as $id) {
                $media = $records->get($id);
                $revision = $media?->model;

                if ($media === null || ! $revision instanceof CharacterRevision || $revision->id !== ($person['id'] ?? null)
                    || $revision->character_id !== ($person['character_id'] ?? null)) {
                    continue;
                }

                $rights = $media->getCustomProperty('rights', 'unknown');
                $pin = collect($person['references'])->first(static fn(mixed $pin): bool => data_get($pin, 'media_id') === $id);
                $hash = data_get($pin, 'sha256');

                if (! is_string($hash) || AssetUsageRights::prohibitsUse($rights) || $rights !== data_get($snapshot, 'asset_rights.' . $id)) {
                    continue;
                }

                $image = $this->image($media, $hash, $workspace . '/portrait-' . $id, 'Appearance of ' . (is_string($person['name'] ?? null) ? $person['name'] : 'character ' . $revision->character_id));

                if ($image !== null) {
                    $images[$id] = $image;

                    if (count($images) >= $slots) {
                        return $images;
                    }

                    break;
                }
            }
        }

        return $images;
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
