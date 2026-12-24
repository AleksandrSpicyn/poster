<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Models\Prompt;
use App\Models\TakeReview;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class InspectTakeMedia
{
    public function __construct(private readonly ReadableMediaFile $files) {}

    public function matchesReview(Prompt $take, TakeReview $review): bool
    {
        $media = $take->getFirstMedia(Prompt::SHOT_VIDEO);

        if ($media === null || $review->prompt_id !== $take->id || $media->id !== $review->media_id) {
            return false;
        }

        // Continuation and assembly verify the actual bytes against this checksum before use.
        try {
            return $review->media_sha256 === ($media->getCustomProperty('checksum') ?? $this->files->checksum($media));
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return array{media_id:int,media_sha256:string,duration_ms:int} */
    public function run(Prompt $take): array
    {
        $media = $take->getFirstMedia(Prompt::SHOT_VIDEO);

        if (! $media instanceof Media || ! in_array($media->disk, ['local', 's3'], true)) {
            throw ValidationException::withMessages(['media' => 'Исходный файл дубля недоступен.']);
        }

        try {
            return $this->files->withPath($media, fn(string $path): array => $this->probe($media, $path));
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['media' => 'Исходный файл дубля недоступен.']);
        }
    }

    /** @return array{media_id:int,media_sha256:string,duration_ms:int} */
    public function probe(Media $media, string $path): array
    {
        $probe = Process::timeout(20)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov',
            '-select_streams', 'v:0', '-show_entries', 'stream=duration', '-of', 'csv=p=0', $path]);
        $seconds = trim($probe->output());
        $hash = hash_file('sha256', $path);

        if (! $probe->successful() || ! is_numeric($seconds) || (float) $seconds <= 0 || $hash === false) {
            throw ValidationException::withMessages(['media' => 'Не удалось проверить длительность и содержимое видеодорожки.']);
        }

        $expected = $media->getCustomProperty('checksum');

        if ($expected !== null && $expected !== $hash) {
            throw ValidationException::withMessages(['media' => 'Содержимое сохранённого дубля изменилось.']);
        }

        return ['media_id' => $media->id, 'media_sha256' => $hash, 'duration_ms' => (int) round((float) $seconds * 1000)];
    }
}
