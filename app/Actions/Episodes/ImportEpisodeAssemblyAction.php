<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Enums\AssemblyStatus;
use App\Enums\SeriesOutputMode;
use App\Models\EpisodeAssembly;
use App\Models\User;
use App\Repositories\EpisodeAssemblyRepository;
use App\Repositories\EpisodeRepository;
use App\Repositories\EpisodeRevisionRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SeriesRepository;
use App\Tasks\Episodes\CompleteEpisodeAssembly;
use App\Tasks\Episodes\ExtractContinuationMedia;
use App\Tasks\Episodes\PrepareImportedAssembly;
use App\Tasks\Episodes\StartEpisodeAssembly;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final readonly class ImportEpisodeAssemblyAction
{
    public function __construct(
        private ProjectRepository $projects,
        private SeriesRepository $series,
        private EpisodeRepository $episodes,
        private EpisodeRevisionRepository $revisions,
        private EpisodeAssemblyRepository $assemblies,
        private PrepareImportedAssembly $prepare,
        private ExtractContinuationMedia $extract,
        private StartEpisodeAssembly $start,
        private CompleteEpisodeAssembly $complete,
    ) {}

    public function run(int $projectId, int $seriesId, int $episodeId, int $version, string $path, string $hash): EpisodeAssembly
    {
        $video = $this->prepare->run($path, $hash);

        try {
            $continuation = $this->extract->run($video);

            return DB::transaction(function () use ($projectId, $seriesId, $episodeId, $version, $hash, $video, $continuation): EpisodeAssembly {
                $project = $this->projects->findLockedOrFail($projectId);
                $series = $this->series->findLockedOrFail($seriesId);
                $episode = $this->episodes->findLockedOrFail($episodeId);
                $owner = $project->owner;

                if (! $owner instanceof User || ! $project->is_active || $series->project_id !== $projectId
                    || $series->output_mode !== SeriesOutputMode::EPISODES || $series->archived_at !== null
                    || $series->automation_enabled || $series->cycle_paused_at !== null
                    || $episode->series_id !== $seriesId || $episode->current_revision_id === null) {
                    throw new RuntimeException('Expected a manual episode in the specified active project and series.');
                }

                Gate::forUser($owner)->authorize('manageSeries', $series);
                $revision = $this->revisions->findLockedOrFail($episode->current_revision_id);

                if ($revision->episode_id !== $episodeId || $revision->number !== $version) {
                    throw new RuntimeException('The current screenplay version differs from the requested version.');
                }

                $existing = $this->assemblies->matchingManifest($revision, $hash);

                if ($existing !== null && ($existing->manifest['import_sha256'] ?? null) === $hash
                    && in_array($existing->status, [AssemblyStatus::READY, AssemblyStatus::ACCEPTED], true)) {
                    return $existing;
                }

                if ($episode->accepted_assembly_id !== null || $this->assemblies->latestUsableId($revision) !== 0) {
                    throw new RuntimeException('An assembly already exists for this episode.');
                }

                $manifest = ['import_sha256' => $hash, 'requires_audio_review' => true];
                $assembly = $this->assemblies->queueManifest($revision, $manifest, $hash);
                $active = $this->start->run($assembly) ?? throw new RuntimeException('Could not start the import.');
                $this->complete->run($active, $video, $continuation);

                return $this->assemblies->refresh($active);
            });
        } finally {
            File::deleteDirectory($video->workspace);
        }
    }
}
