<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Classes\Story\Snapshot;
use App\Models\SeriesAssembly;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Changes only pointers to already identical objects. Originals and rollback journal are retained.
 */
final class CutoverMediaToS3 extends Command
{
    protected $signature = 'media:s3-cutover {batch : Private journal name} {--id=* : Exact Media Library IDs} {--max-bytes=134217728 : Maximum S3 bytes for the batch} {--apply : Rebind verified records} {--rollback : Restore records from the named journal}';

    protected $description = 'Verify an exact media batch before switching its storage pointers, or restore the original pointers';

    public function handle(): int
    {
        $batch = (string) $this->argument('batch');

        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/D', $batch) || ($this->option('apply') && $this->option('rollback'))) {
            $this->error('Invalid batch or conflicting options.');

            return self::FAILURE;
        }

        $journal = Storage::disk('local')->path('media-s3-journal/' . $batch . '.json');

        try {
            if ($this->option('rollback')) {
                if ($this->option('id') !== []) {
                    throw new RuntimeException('Rollback takes the exact IDs from the journal.');
                }

                $rows = json_decode(File::get($journal), true, flags: JSON_THROW_ON_ERROR);

                if (! is_array($rows) || ($rows['batch'] ?? null) !== $batch || ! is_array($rows['changes'] ?? null)) {
                    throw new RuntimeException('Invalid rollback journal.');
                }

                $changes = $rows['changes'];
                $this->verifyRollback($changes);
                $this->rebind($changes, reverse: true);
                $this->info('Restored media rows: ' . count($changes) . '. No files deleted.');

                return self::SUCCESS;
            }

            $rawIds = $this->option('id');
            $ids = [];

            foreach ($rawIds as $id) {
                $value = is_scalar($id) ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

                if ($value === false || isset($ids[$value])) {
                    throw new RuntimeException('Media IDs must be distinct positive integers.');
                }

                $ids[$value] = true;
            }

            if ($ids === [] || count($ids) > 100 || ($this->option('apply') && is_file($journal))) {
                throw new RuntimeException('Supply 1–100 media IDs and a new journal name before switching.');
            }

            $limit = filter_var($this->option('max-bytes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500_000_000]]);

            if ($limit === false) {
                throw new RuntimeException('Invalid S3 read limit.');
            }

            $changes = [];

            foreach (array_keys($ids) as $id) {
                $changes[$id] = $this->verifyLocal(Media::query()->findOrFail($id));
            }

            $this->verifyRemote($changes, $limit);

            if ($this->option('apply')) {
                $this->writeJournal($journal, ['batch' => $batch, 'changes' => $changes]);
                $this->rebind($changes);
            }

            $this->info(($this->option('apply') ? 'Rebound' : 'Verified (dry run)') . ' media rows: ' . count($changes) . '. No files deleted.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Cutover refused: check the read limit, media bytes, storage access, and journal or media state. No files were deleted.');

            return self::FAILURE;
        }
    }

    /** @return array{before:array<string,mixed>,after:array<string,mixed>,files:array<string,array{size:int,sha256:string}>} */
    private function verifyLocal(Media $media): array
    {
        $local = Storage::disk('local');
        $path = $media->getPathRelativeToRoot();
        $directory = (string) $media->id;

        if ($media->disk !== 'local' || ! in_array($media->conversions_disk, ['local', '', null], true)
            || $path !== $directory . '/' . $media->file_name || basename($media->file_name) !== $media->file_name) {
            throw new RuntimeException('Unsupported media layout.');
        }

        $keys = [$path, ...$local->allFiles($directory . '/conversions'), ...$local->allFiles($directory . '/responsive-images')];

        if (count($keys) > 1000 || count(array_unique($keys)) !== count($keys)) {
            throw new RuntimeException('Unsupported derived media layout.');
        }

        $files = [];

        foreach ($keys as $key) {
            if (! $this->isDirectLocalFile($local, $key)) {
                throw new RuntimeException('Refusing to migrate a filesystem link.');
            }

            $files[$key] = $this->fingerprint($local, $key);
        }

        $original = $files[$path] ?? throw new RuntimeException('Original is absent.');
        $before = $this->state($media);
        $properties = $media->custom_properties;
        $storedChecksum = $properties['checksum'] ?? null;

        if ($original['size'] !== $media->size || ($storedChecksum !== null && $storedChecksum !== $original['sha256'])) {
            throw new RuntimeException('Original no longer matches its media record.');
        }

        $properties['checksum'] = $original['sha256'];

        if ($media->model_type === new SeriesAssembly()->getMorphClass() && $media->collection_name === SeriesAssembly::VIDEO) {
            $probe = Process::timeout(30)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe',
                '-f', 'mov', '-select_streams', 'v:0', '-show_entries', 'stream=duration', '-of', 'csv=p=0', $local->path($path)]);
            $seconds = trim($probe->output());

            if (! $probe->successful() || ! is_numeric($seconds) || (float) $seconds <= 0) {
                throw new RuntimeException('Cannot measure the final video duration.');
            }

            $properties['video_duration_ms'] = (int) round((float) $seconds * 1000);
        }

        return ['before' => $before, 'after' => array_replace($before, ['disk' => 's3', 'conversions_disk' => 's3', 'custom_properties' => $properties]), 'files' => $files];
    }

    /** @param array<int,array{before:array<string,mixed>,after:array<string,mixed>,files:array<string,array{size:int,sha256:string}>}> $changes */
    private function verifyRemote(array $changes, int $budget): void
    {
        foreach ($changes as $entry) {
            foreach ($entry['files'] as $bytes) {
                $budget -= $bytes['size'];

                if ($budget < 0) {
                    throw new RuntimeException('Batch exceeds its S3 read limit.');
                }
            }
        }

        $s3 = Storage::disk('s3');

        foreach ($changes as $entry) {
            foreach ($entry['files'] as $key => $bytes) {
                if ($this->fingerprint($s3, $key, $bytes['size']) !== $bytes) {
                    throw new RuntimeException('Remote bytes differ.');
                }
            }
        }
    }

    private function isDirectLocalFile(FilesystemAdapter $disk, string $key): bool
    {
        $root = realpath($disk->path(''));
        $path = $disk->path($key);

        return is_string($root) && is_file($path) && realpath($path) === $root . DIRECTORY_SEPARATOR . $key;
    }

    /** @return array{size:int,sha256:string} */
    private function fingerprint(FilesystemAdapter $disk, string $path, ?int $expectedSize = null): array
    {
        $size = $disk->size($path);

        if ($size < 1 || $size > 500_000_000 || ($expectedSize !== null && $size !== $expectedSize)) {
            throw new RuntimeException('Unequal media length.');
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Media stream unavailable.');
        }

        try {
            $hash = hash_init('sha256');

            if (hash_update_stream($hash, $stream, $size + 1) !== $size) {
                throw new RuntimeException('Unequal media length.');
            }

            return ['size' => $size, 'sha256' => hash_final($hash)];
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string,mixed> */
    private function state(Media $media): array
    {
        return $media->only(['uuid', 'model_type', 'model_id', 'collection_name', 'file_name', 'size',
            'disk', 'conversions_disk', 'custom_properties', 'generated_conversions', 'responsive_images']);
    }

    /** @param array<array-key,mixed> $data */
    private function writeJournal(string $path, array $data): void
    {
        File::ensureDirectoryExists(dirname($path), 0700);
        $previous = umask(0077);

        try {
            $file = fopen($path, 'xb');
        } finally {
            umask($previous);
        }

        if ($file === false) {
            throw new RuntimeException('Cannot create a fresh rollback journal.');
        }

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);

            if (fwrite($file, $json) !== strlen($json) || ! fflush($file) || ! fsync($file)) {
                throw new RuntimeException('Cannot persist the rollback journal.');
            }
        } finally {
            fclose($file);
        }
    }

    /** @param array<array-key,mixed> $changes */
    private function verifyRollback(array $changes): void
    {
        $local = Storage::disk('local');

        if ($changes === [] || count($changes) > 100) {
            throw new RuntimeException('Invalid rollback batch.');
        }

        foreach ($changes as $id => $entry) {
            if (! is_int($id) || $id < 1 || ! is_array($entry) || ! is_array($entry['files'] ?? null) || $entry['files'] === []) {
                throw new RuntimeException('Invalid media row in rollback journal.');
            }

            foreach ($entry['files'] as $key => $bytes) {
                if (! is_string($key) || ! str_starts_with($key, $id . '/') || ! $this->isDirectLocalFile($local, $key)
                    || $this->fingerprint($local, $key) !== $bytes) {
                    throw new RuntimeException('Original bytes unavailable for rollback.');
                }
            }
        }
    }

    /** @param array<array-key,mixed> $changes */
    private function rebind(array $changes, bool $reverse = false): void
    {
        ksort($changes);
        DB::transaction(function () use ($changes, $reverse): void {
            foreach ($changes as $id => $entry) {
                if (! is_array($entry)) {
                    throw new RuntimeException('Invalid media row in journal.');
                }

                $media = Media::query()->lockForUpdate()->findOrFail($id);
                $from = $entry[$reverse ? 'after' : 'before'] ?? null;
                $to = $entry[$reverse ? 'before' : 'after'] ?? null;

                if (! is_array($from) || Snapshot::hash($this->state($media)) !== Snapshot::hash($from) || ! is_array($to) || ! is_array($to['custom_properties'] ?? null)
                    || ($to['disk'] ?? null) !== ($reverse ? 'local' : 's3')
                    || ! array_key_exists('conversions_disk', $to)) {
                    throw new RuntimeException('The media record changed during verification.');
                }

                $media->forceFill(['disk' => $to['disk'], 'conversions_disk' => $to['conversions_disk'],
                    'custom_properties' => $to['custom_properties']])->saveQuietly();
            }
        });
    }
}
