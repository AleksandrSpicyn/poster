<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Repositories\ArchivedCastPurgeRepository;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

final class PurgeArchivedCast extends Command
{
    protected $signature = 'series:purge-archived-cast {project} {series} {--apply= : Apply the reviewed snapshot, or resume its file cleanup}';

    protected $description = 'Preview or permanently remove the archived cast of one series';

    public function handle(ArchivedCastPurgeRepository $repository): int
    {
        $project = (int) $this->argument('project');
        $series = (int) $this->argument('series');
        $apply = $this->option('apply');

        if ($apply !== null && ! preg_match('/^[0-9a-f]{64}$/D', $apply)) {
            $this->error('Supply the SHA-256 snapshot from the preview.');

            return self::FAILURE;
        }

        try {
            $manifest = $repository->prepare($project, $series, $apply);
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->line(json_encode($manifest, JSON_THROW_ON_ERROR));

        if ($apply !== null) {
            foreach ($repository->pendingFiles($project, $series, $apply) as $media) {
                $directory = dirname($media->getPathRelativeToRoot());

                if ($media->disk !== 'local' || basename($directory) !== (string) $media->id) {
                    $this->error('Unexpected media directory for ' . $media->id);

                    return self::FAILURE;
                }
                Storage::disk($media->disk)->deleteDirectory($directory);

                if (Storage::disk($media->disk)->directoryExists($directory)) {
                    $this->error('File cleanup incomplete for media ' . $media->id . '. Retry the same snapshot.');

                    return self::FAILURE;
                }
                $media->delete();
            }
        }

        return self::SUCCESS;
    }
}
