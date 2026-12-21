<?php

declare(strict_types=1);

namespace App\Classes\Media;

use App\Data\PrivateMediaFileData;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

final class ReadableMediaFile
{
    private const int MAX_BYTES = 500_000_000;

    private const int FREE_SPACE_RESERVE = 64 * 1024 * 1024;

    /** @template T
     * @param callable(string): T $read
     * @return T
     */
    public function withPath(Media $media, callable $read, int $maxBytes = self::MAX_BYTES): mixed
    {
        if (in_array($media->disk, ['local', 'public'], true)) {
            $path = $media->getPath();

            if (! is_file($path) || ! is_readable($path) || filesize($path) > $maxBytes) {
                throw new RuntimeException('The media file is unavailable.');
            }

            return $read($path);
        }

        $workspace = Storage::disk('local')->path('media-work/' . Str::uuid());
        File::makeDirectory($workspace, 0700, true);

        try {
            return $read($this->copyTo($media, $workspace, $maxBytes));
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function checksum(Media $media): string
    {
        if ($media->disk === 's3') {
            $bytes = (int) $media->size;
            $stream = null;

            try {
                if ($bytes < 1 || $bytes > self::MAX_BYTES) {
                    throw new RuntimeException('Invalid remote media size.');
                }

                $stream = Storage::disk('s3')->readStream($media->getPathRelativeToRoot());
                $context = hash_init('sha256');

                if (! is_resource($stream) || hash_update_stream($context, $stream, $bytes + 1) !== $bytes) {
                    throw new RuntimeException('The remote media size does not match the saved record.');
                }

                return hash_final($context);
            } catch (Throwable) {
                throw new RuntimeException('Could not verify the complete remote media.');
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        return $this->withPath($media, static function (string $path): string {
            $checksum = hash_file('sha256', $path);

            if ($checksum === false) {
                throw new RuntimeException('Could not read the media checksum.');
            }

            return $checksum;
        });
    }

    public function forResponse(Media $media, string $checksum, int $maxBytes = self::MAX_BYTES): ?PrivateMediaFileData
    {
        $temporary = $media->disk === 's3';

        if ($temporary) {
            $workspace = Storage::disk('local')->path('media-http-exports');
            File::ensureDirectoryExists($workspace, 0700);
            $path = $this->copyTo($media, $workspace, $maxBytes);
        } else {
            $path = $media->getPath();
        }

        if (! is_file($path) || filesize($path) > $maxBytes || hash_file('sha256', $path) !== $checksum) {
            if ($temporary) {
                File::delete($path);
            }

            return null;
        }

        return new PrivateMediaFileData($path, $temporary);
    }

    public function copyTo(Media $media, string $workspace, int $maxBytes = self::MAX_BYTES): string
    {
        $bytes = (int) $media->size;
        $free = disk_free_space($workspace);

        if ($media->disk !== 's3' || $bytes < 1 || $bytes > min($maxBytes, self::MAX_BYTES)
            || $free === false || $free < $bytes + self::FREE_SPACE_RESERVE) {
            throw new RuntimeException('The remote media size or available scratch space is invalid.');
        }

        $extension = $media->extension;
        $suffix = preg_match('/^[a-z0-9]{1,8}$/iD', $extension) ? '.' . $extension : '';
        $target = $workspace . '/source-' . Str::uuid() . $suffix;
        $output = fopen($target, 'xb');

        if ($output === false) {
            throw new RuntimeException('Could not create a private media scratch file.');
        }

        $source = null;
        $complete = false;

        try {
            $source = Storage::disk('s3')->readStream($media->getPathRelativeToRoot());

            if (! is_resource($source) || stream_copy_to_stream($source, $output, $bytes + 1) !== $bytes || ! fflush($output)) {
                throw new RuntimeException('The remote media size does not match the saved record.');
            }

            $complete = true;

            return $target;
        } catch (Throwable) {
            // Storage clients can include a signed request and credentials in their exceptions.
            throw new RuntimeException('Could not read the complete remote media file.');
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            fclose($output);

            if (! $complete) {
                File::delete($target);
            }
        }
    }
}
