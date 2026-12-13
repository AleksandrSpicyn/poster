<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Data\Shots\AcceptedShotIntervalsData;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Repositories\MediaRepository;
use App\Repositories\PromptRepository;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final readonly class ResolveAcceptedShotIntervals
{
    public function __construct(private PromptRepository $prompts, private MediaRepository $media) {}

    public function run(EpisodeRevision $revision, int $project, int $series): AcceptedShotIntervalsData
    {
        $assembly = $revision->episode?->acceptedAssembly;

        if ($assembly === null || $assembly->episode_revision_id !== $revision->id) {
            return new AcceptedShotIntervalsData();
        }
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots)->keyBy('id');
        $manifest = $assembly->manifest;
        $editorial = ! isset($manifest['shots']);
        $rows = $editorial ? ($manifest['editorial_sources'] ?? []) : $assembly->selection();

        if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || count($rows) > 100 || (! $editorial && count($rows) !== count((array) $manifest['shots']))) {
            return new AcceptedShotIntervalsData(complete: false);
        }
        $promptIds = array_values(array_filter(array_column($rows, $editorial ? 'source_take' : 'prompt_id'), is_int(...)));
        $takes = $this->prompts->acceptedSources($revision, $series, $project, $promptIds);
        $media = $this->media->byIds(array_values(array_filter(array_column($rows, 'media_id'), is_int(...))));
        $clips = [];
        $earlier = false;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                return new AcceptedShotIntervalsData(complete: false);
            }
            $id = $row[$editorial ? 'source_take' : 'prompt_id'] ?? null;
            $take = is_int($id) ? $takes->get($id) : null;
            $target = $editorial ? $take?->shot_id : ($row['shot_id'] ?? null);
            $start = $row['trim_start_ms'] ?? 0;
            $end = $row['trim_end_ms'] ?? null;

            if ($take === null || $take->shot_id === null || ! is_int($target) || ! $shots->has($target) || ! is_int($start) || ! is_int($end) || $start < 0 || $end <= $start) {
                return new AcceptedShotIntervalsData(complete: false);
            }

            if ($editorial) {
                $file = is_int($row['media_id'] ?? null) ? $media->get($row['media_id']) : null;
                $hash = $row['checksum'] ?? null;

                if ($file === null || ! is_string($hash) || ! $this->matchesEditorialSource($file, $take, $series, $hash)) {
                    return new AcceptedShotIntervalsData(complete: false);
                }
            }

            if ($take->shot_id !== $target && $shots->has($take->shot_id)) {
                return new AcceptedShotIntervalsData(complete: false);
            }
            $earlier = $earlier || $take->shot_id !== $target;
            $clips[] = ['shot_id' => $target, 'prompt_id' => $take->id, 'trim_start_ms' => $start, 'trim_end_ms' => $end];
        }
        $duration = $manifest['duration_ms'] ?? null;

        if ($duration !== null && $duration !== array_sum(array_column($clips, 'trim_end_ms')) - array_sum(array_column($clips, 'trim_start_ms'))) {
            return new AcceptedShotIntervalsData(complete: false);
        }

        return new AcceptedShotIntervalsData($clips, usesEarlierRevision: $earlier);
    }

    private function matchesEditorialSource(Media $file, Prompt $take, int $series, string $hash): bool
    {
        $takeVideo = $file->model_type === new Prompt()->getMorphClass() && (int) $file->model_id === $take->id && $file->collection_name === Prompt::SHOT_VIDEO;
        $editedVideo = $file->model_type === new Series()->getMorphClass() && (int) $file->model_id === $series && $file->collection_name === Series::ASSETS;

        if ((! $takeVideo && ! $editedVideo) || ! str_starts_with($file->mime_type ?? '', 'video/') || preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            return false;
        }
        $pinned = $file->getCustomProperty('checksum');

        if ($pinned !== null) {
            return $pinned === $hash;
        }

        if (! in_array($file->disk, ['public', 'local'], true)) {
            return false;
        }
        $path = $file->getPath();

        return is_file($path) && is_readable($path) && hash_file('sha256', $path) === $hash;
    }
}
