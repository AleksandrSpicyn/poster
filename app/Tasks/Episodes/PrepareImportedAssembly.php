<?php

declare(strict_types=1);

namespace App\Tasks\Episodes;

use App\Data\Episodes\BuiltEpisodeVideoData;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class PrepareImportedAssembly
{
    public function run(string $path, string $hash): BuiltEpisodeVideoData
    {
        $source = realpath($path);

        if ($source === false || ! is_file($source) || ! is_readable($source)
            || filesize($source) > config()->integer('media-library.max_file_size')
            || mime_content_type($source) !== 'video/mp4') {
            throw new RuntimeException('Expected a readable MP4 within the media size limit.');
        }

        $workspace = storage_path('app/private/assembly-import/' . Str::uuid());
        File::makeDirectory($workspace, 0700, true);
        $copy = $workspace . '/episode.mp4';

        try {
            if (! File::copy($source, $copy) || hash_file('sha256', $copy) !== $hash) {
                throw new RuntimeException('The MP4 checksum differs from the approved file.');
            }

            $probe = Process::timeout(30)->run([
                'ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-f', 'mov',
                '-select_streams', 'V:0', '-show_entries', 'stream=width,height,duration', '-of', 'json', $copy,
            ])->throw();
            $stream = data_get(json_decode($probe->output(), true, flags: JSON_THROW_ON_ERROR), 'streams.0');
            $duration = data_get($stream, 'duration');

            if (! is_numeric($duration) || (float) $duration <= 0 || ! data_get($stream, 'width') || ! data_get($stream, 'height')) {
                throw new RuntimeException('Expected a playable video track with a known duration.');
            }

            return new BuiltEpisodeVideoData($copy, (int) round((float) $duration * 1000), $workspace);
        } catch (Throwable $exception) {
            File::deleteDirectory($workspace);

            throw $exception;
        }
    }
}
