<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Generators\VoiceSample;
use App\Classes\Media\ReadableMediaFile;
use App\Classes\Story\Snapshot;
use App\Enums\AssetUsageRights;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Models\GenerationOperation;
use App\Models\User;
use App\Repositories\MediaRepository;
use App\Support\WorkspaceOwner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final readonly class ReadLooplingInput
{
    public function __construct(private MediaRepository $media, private ReadableMediaFile $files) {}

    public function run(GenerationOperation $operation, string $binding): string
    {
        $pins = $operation->result_snapshot['loopling_media_inputs'] ?? null;
        $pin = is_array($pins) ? ($pins[$binding] ?? null) : null;
        $project = $operation->prompt?->project;
        $owner = $project?->owner;
        $series = $operation->prompt?->shot?->scene?->episodeRevision?->episode?->series;

        abort_unless($operation->stage === GenerationOperationStage::VIDEO && $operation->provider === VideoProvider::LOOPLING
            && in_array($operation->status, [GenerationOperationStatus::SUBMITTING, GenerationOperationStatus::SUBMITTED,
                GenerationOperationStatus::RUNNING, GenerationOperationStatus::SUBMISSION_UNKNOWN], true)
            && $operation->cancel_requested_at === null && $project?->is_active === true && $series?->id === ($operation->request_snapshot['series_id'] ?? null)
            && $series !== null && $series->project_id === $project->id && $series->archived_at === null && $series->cycle_paused_at === null
            && $owner instanceof User && $owner->hasVerifiedEmail() && $owner->id === ($operation->request_snapshot['actor_id'] ?? null) && Gate::forUser($owner)->allows('manageSeries')
            && is_array($pin) && is_int($pin['media_id'] ?? null) && is_string($pin['sha256'] ?? null)
            && Snapshot::hash($pin) === $binding, 404);

        $media = $this->media->findOrFail($pin['media_id']);
        $rights = $media->getCustomProperty('rights', 'unknown');
        abort_unless($media->disk === 's3' && $media->model_type === ($pin['model_type'] ?? null)
            && (int) $media->model_id === ($pin['model_id'] ?? null)
            && WorkspaceOwner::id($media) === $owner->id
            && ! AssetUsageRights::prohibitsUse($rights) && $rights === ($pin['rights'] ?? null), 404);

        $workspace = Storage::disk('local')->path('media-http-exports');
        File::ensureDirectoryExists($workspace, 0700);

        try {
            $path = $this->files->copyTo($media, $workspace);
        } catch (RuntimeException) {
            abort(503, 'The private generation input is temporarily unavailable.');
        }

        try {
            abort_unless(hash_file('sha256', $path) === $pin['sha256'], 404);
            $duration = $pin['excerpt_ms'] ?? null;

            if (is_int($duration)) {
                $wav = VoiceSample::excerpt(File::get($path), $duration)->wav;
                abort_unless(hash('sha256', $wav) === ($pin['result_sha256'] ?? null), 404);
                abort_unless(File::put($path, $wav) === strlen($wav), 503);
                clearstatcache(true, $path);
            }

            return $path;
        } catch (Throwable $exception) {
            File::delete($path);

            throw $exception;
        }
    }
}
