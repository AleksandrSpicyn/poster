<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Classes\Publishers\Facebook\FacebookReelFile;
use App\Data\Episodes\AcceptEpisodeData;
use App\Data\Episodes\ImportedEpisodeData;
use App\Enums\AssemblyStatus;
use App\Enums\ChannelType;
use App\Enums\SeriesOutputMode;
use App\Models\User;
use App\Repositories\ChannelRepository;
use App\Repositories\ImportedReleaseRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SeriesRepository;
use App\Tasks\Episodes\AcceptEpisode;
use App\Tasks\Episodes\StoreImportedEpisodeMedia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

final readonly class ImportEpisodeReleaseAction
{
    public function __construct(private ProjectRepository $projects, private SeriesRepository $series, private ChannelRepository $channels, private ImportedReleaseRepository $imports, private StoreImportedEpisodeMedia $files, private AcceptEpisode $accept) {}

    public function run(int $projectId, int $seriesId, int $channelId, ChannelType $platform, ImportedEpisodeData $data, string $directory, Carbon $slot): void
    {
        $paths = [];

        foreach (array_unique([$data->source, ...$data->parts]) as $name) {
            $path = realpath($directory . DIRECTORY_SEPARATOR . $name);

            if ($path === false || ! str_starts_with($path, $directory . DIRECTORY_SEPARATOR) || ! is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'mp4') {
                throw new RuntimeException('The release file is missing or outside the import directory.');
            }
            $hash = hash_file('sha256', $path);

            if ($hash === false) {
                throw new RuntimeException('Cannot read release file.');
            }

            $paths[$name] = [$path, $hash];
        }

        if ($platform === ChannelType::FACEBOOK) {
            foreach ($data->parts as $name) {
                $error = FacebookReelFile::error($paths[$name][0]);

                if ($error !== null) {
                    throw new RuntimeException($error);
                }
            }
        }

        DB::transaction(function () use ($projectId, $seriesId, $channelId, $platform, $data, $paths, $slot): void {
            $project = $this->projects->findLockedOrFail($projectId);
            $series = $this->series->findLockedOrFail($seriesId);
            $owner = $project->owner;
            $channel = $this->channels->findLockedOrFail($channelId);

            if (! $owner instanceof User || ! $owner->hasVerifiedEmail() || ! $project->is_active || $series->project_id !== $project->id
                || $series->archived_at !== null || $series->cycle_paused_at !== null || $series->automation_enabled || $series->output_mode !== SeriesOutputMode::EPISODES
                || ($series->episode_limit !== null && $data->number > $series->episode_limit) || $channel->type !== $platform
                || ! in_array($platform, [ChannelType::YOUTUBE, ChannelType::INSTAGRAM, ChannelType::FACEBOOK], true)
                || ! $this->channels->readyForProject($channelId, $projectId, manualEpisode: true)) {
                throw new RuntimeException('Release scope or channel connection is invalid.');
            }
            Gate::forUser($owner)->authorize('manageSeries', $series);

            $assembly = $this->imports->assembly($series, $owner, $data->number, $data->title, $data->caption, $data->duration_ms, $paths[$data->source][1]);
            $created = [];

            try {
                $stored = [];

                foreach ($paths as $name => [$path, $hash]) {
                    $media = $this->files->run($assembly, $path, $hash);

                    if ($media->wasRecentlyCreated) {
                        $created[] = $media;
                    }
                    $stored[$name] = $media;
                }

                if ($assembly->status !== AssemblyStatus::ACCEPTED) {
                    $this->accept->run($assembly, new AcceptEpisodeData($assembly->lock_version, $data->title, 'Imported episode.', '', true), $owner);
                }

                foreach ($data->parts as $index => $name) {
                    $part = $index + 1;
                    $suffix = count($data->parts) > 1 ? sprintf(' · %d/%d', $part, count($data->parts)) : '';
                    $this->imports->schedule(
                        $assembly,
                        $channelId,
                        $owner->id,
                        $part,
                        $seriesId,
                        $data->number,
                        $data->title . $suffix,
                        $data->caption . ($suffix === '' ? '' : "\nЧасть " . $part . ' из ' . count($data->parts)),
                        $data->tags,
                        $stored[$name]->id,
                        $paths[$name][1],
                        $slot->copy()->addMinutes($index * 5),
                    );
                }
            } catch (Throwable $exception) {
                foreach ($created as $media) {
                    $media->delete();
                }

                throw $exception;
            }
        });
    }
}
