<?php

declare(strict_types=1);

namespace App\Tasks\Series;

use App\Data\Episodes\BuiltEpisodeVideoData;
use App\Enums\AssemblyStatus;
use App\Models\SeriesAssembly;
use App\Repositories\SeriesAssemblyRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

readonly class CompleteSeriesAssembly
{
    public function __construct(private SeriesAssemblyRepository $assemblies) {}

    public function run(SeriesAssembly $assembly, BuiltEpisodeVideoData $video): void
    {
        $media = null;

        try {
            $streamDuration = null;

            if (config()->string('media-library.disk_name') === 's3') {
                $probe = Process::timeout(30)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe',
                    '-f', 'mov', '-select_streams', 'v:0', '-show_entries', 'stream=duration', '-of', 'csv=p=0', $video->path]);
                $seconds = trim($probe->output());

                if (! $probe->successful() || ! is_numeric($seconds) || (float) $seconds <= 0) {
                    throw new RuntimeException('Could not verify the final assembly video duration.');
                }

                $streamDuration = (int) round((float) $seconds * 1000);
            }

            DB::transaction(function () use ($assembly, $video, $streamDuration, &$media): void {
                $current = $this->assemblies->findLockedOrFail($assembly->id);

                if ($current->status !== AssemblyStatus::BUILDING || $current->lock_version !== $assembly->lock_version) {
                    throw new RuntimeException('The final assembly changed during rendering.');
                }

                $checksum = hash_file('sha256', $video->path);

                if ($checksum === false) {
                    throw new RuntimeException('The final assembly file is missing.');
                }

                $media = $current->addMedia($video->path)->withCustomProperties([
                    'checksum' => $checksum,
                    ...($streamDuration === null ? [] : ['video_duration_ms' => $streamDuration]),
                ])
                    ->toMediaCollection(SeriesAssembly::VIDEO);
                $this->assemblies->update($current, [
                    'status' => AssemblyStatus::READY,
                    'duration_ms' => $video->durationMs,
                    'completed_at' => now(),
                    'lock_version' => $current->lock_version + 1,
                ]);
            });
        } catch (Throwable $exception) {
            $media?->delete();

            throw $exception;
        } finally {
            File::deleteDirectory($video->workspace);
        }
    }
}
