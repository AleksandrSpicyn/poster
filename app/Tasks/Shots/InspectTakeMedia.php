<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Models\Prompt;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class InspectTakeMedia
{
    /** @return array{media_id:int,media_sha256:string,duration_ms:int} */
    public function run(Prompt $take): array
    {
        $media = $take->getFirstMedia(Prompt::SHOT_VIDEO);

        if (! $media instanceof Media || $media->disk !== 'local' || ! is_file($path = $media->getPath()) || ! is_readable($path)) {
            throw ValidationException::withMessages(['media' => 'Исходный файл дубля недоступен.']);
        }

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
