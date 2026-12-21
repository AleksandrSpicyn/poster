<?php

declare(strict_types=1);

namespace App\Tasks\Series;

use App\Classes\Media\ReadableMediaFile;
use App\Classes\Media\RenderVideoTimeline;
use App\Data\Episodes\BuiltEpisodeVideoData;
use App\Data\Episodes\TimelineClipData;
use App\Data\Series\SeriesAssemblyManifestData;
use App\Enums\SeriesAudioMode;
use App\Models\EpisodeAssembly;
use App\Models\SeriesAssembly;
use App\Repositories\MediaRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

readonly class BuildSeriesAssembly
{
    public function __construct(private MediaRepository $media, private RenderVideoTimeline $render, private ReadableMediaFile $files) {}

    public function run(SeriesAssembly $assembly): BuiltEpisodeVideoData
    {
        $clips = [];

        $parts = SeriesAssemblyManifestData::fromSnapshot($assembly->manifest)->parts;
        $sources = $this->media->byIds(array_column($parts, 'media_id'));

        $workspace = null;

        try {
            foreach ($parts as $part) {
                $media = $sources->get($part['media_id']);

                if ($media === null || $media->model_type !== new EpisodeAssembly()->getMorphClass() || $media->model_id !== $part['assembly_id']
                    || $media->collection_name !== EpisodeAssembly::VIDEO || ! in_array($media->disk, ['local', 's3'], true)) {
                    throw new RuntimeException('An accepted part is unavailable or its checksum changed.');
                }

                if ($media->disk === 's3') {
                    if ($workspace === null) {
                        $workspace = Storage::disk('local')->path('media-work/' . Str::uuid());
                        File::makeDirectory($workspace, 0700, true);
                    }

                    $path = $this->files->copyTo($media, $workspace);
                } else {
                    $path = $media->getPath();
                }

                if (! is_file($path) || filesize($path) > 500000000 || hash_file('sha256', $path) !== $part['checksum']) {
                    throw new RuntimeException('An accepted part is unavailable or its checksum changed.');
                }

                $clips[] = new TimelineClipData($path, 0, $part['duration_ms'], ($assembly->series->specification['audio_mode'] ?? null) === SeriesAudioMode::SILENT->value);
            }

            return $this->render->run($clips);
        } finally {
            if ($workspace !== null) {
                File::deleteDirectory($workspace);
            }
        }
    }
}
