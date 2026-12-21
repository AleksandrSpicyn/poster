<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Models\Prompt;
use App\Models\TakeReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final readonly class ExportReviewedFragment
{
    public function __construct(private Filesystem $files, private ReadableMediaFile $sourceFiles) {}

    public function run(Prompt $take, TakeReview $review, int $index): Media
    {
        $span = $review->observations['usable_intervals'][$index] ?? null;
        $source = $take->getFirstMedia(Prompt::SHOT_VIDEO);

        if ($span === null || ! $source instanceof Media || $source->id !== $review->media_id || ! in_array($source->disk, ['local', 's3'], true)) {
            throw ValidationException::withMessages(['fragment' => 'Исходное видео или отмеченный интервал недоступны.']);
        }

        $key = $review->id . '-' . $index;
        $existing = $take->getMedia(Prompt::SHOT_FRAGMENT)->first(fn(Media $file): bool => $file->getCustomProperty('fragment_key') === $key);

        if ($existing instanceof Media && ($existing->disk === 's3' || is_file($existing->getPath()))) {
            if ($existing->disk === 's3' && $this->sourceFiles->checksum($existing) !== $existing->getCustomProperty('checksum')) {
                throw ValidationException::withMessages(['fragment' => 'Сохранённый фрагмент изменился.']);
            }

            if ($this->sourceFiles->checksum($source) !== $review->media_sha256) {
                throw ValidationException::withMessages(['fragment' => 'Исходное видео изменилось.']);
            }

            return $existing;
        }

        $path = Storage::disk('local')->path('shot-work/' . Str::uuid() . '.mp4');
        File::ensureDirectoryExists(dirname($path), 0700);

        try {
            $this->sourceFiles->withPath($source, function (string $input) use ($review, $path, $span): void {
                if (hash_file('sha256', $input) !== $review->media_sha256) {
                    throw ValidationException::withMessages(['fragment' => 'Исходное видео изменилось.']);
                }

                Process::timeout(120)->run(['ffmpeg', '-nostdin', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov',
                    '-ss', (string) ($span['start_ms'] / 1000), '-i', $input, '-t', (string) (($span['end_ms'] - $span['start_ms']) / 1000),
                    '-map', '0:V:0', '-map', '0:a:0?', '-map_metadata', '-1', '-c:v', 'libx264', '-crf', '18', '-c:a', 'aac', '-movflags', '+faststart', $path])->throw();
            });
            $hash = hash_file('sha256', $path);

            if ($hash === false || filesize($path) === 0) {
                throw new RuntimeException('Не удалось сохранить фрагмент.');
            }

            $result = $take->addMedia($path)->usingFileName('fragment-' . $key . '.mp4')
                ->withCustomProperties([...$span, 'fragment_key' => $key, 'source_media_id' => $source->id,
                    'source_sha256' => $review->media_sha256, 'review_id' => $review->id, 'checksum' => $hash])
                ->toMediaCollection(Prompt::SHOT_FRAGMENT);
            DB::afterRollBack(fn() => $this->files->removeAllFiles($result));

            return $result;
        } finally {
            File::delete($path);
        }
    }
}
