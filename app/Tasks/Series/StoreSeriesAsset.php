<?php

declare(strict_types=1);

namespace App\Tasks\Series;

use App\Classes\Generators\VoiceSample;
use App\Data\Series\SeriesAssetData;
use App\Enums\SeriesAssetKind;
use App\Models\Series;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class StoreSeriesAsset
{
    public function run(Series $series, SeriesAssetData $data): Media
    {
        if ($series->archived_at !== null) {
            throw ValidationException::withMessages(['file' => 'Сериал находится в архиве.']);
        }

        $bytes = $data->file->get();

        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['file' => 'Не удалось прочитать файл материала.']);
        }

        $properties = $data->metadata?->toArray() ?? [];

        if ($data->previous_asset_id !== null) {
            $previous = $series->getMedia(Series::ASSETS)->firstWhere('id', $data->previous_asset_id);

            if ($previous === null || $previous->getCustomProperty('kind') !== $data->kind->value) {
                throw ValidationException::withMessages(['previous_asset_id' => 'Выберите предыдущую версию материала этого вида в том же сериале.']);
            }

            $properties['previous_asset_id'] = $previous->id;
            $properties['version'] = is_int($version = $previous->getCustomProperty('version')) ? $version + 1 : 2;
        }

        if ($data->kind === SeriesAssetKind::SEASON) {
            $plan = json_decode($bytes, true);

            if (! is_array($plan) || ($plan['format'] ?? null) !== 'poster.season.v1' || ! is_array($plan['episodes'] ?? null)
                || ! array_is_list($plan['episodes']) || count($plan['episodes']) < 1 || count($plan['episodes']) > 100) {
                throw ValidationException::withMessages(['file' => 'Ожидается JSON сезона в формате poster.season.v1 с 1–100 эпизодами.']);
            }

            $extension = 'json';
        } elseif ($data->kind === SeriesAssetKind::SOUND) {
            $audio = VoiceSample::fromUpload($bytes, $data->file->getMimeType(), 10);
            $properties['duration_ms'] = $audio->durationMs;
            $bytes = $audio->wav;
            $extension = 'wav';
        } elseif ($data->kind === SeriesAssetKind::INSERT && in_array($mime = $data->file->getMimeType(), ['video/mp4', 'video/webm'], true)) {
            $extension = $mime === 'video/mp4' ? 'mp4' : 'webm';
            $stream = Process::timeout(15)->run([
                'ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-f', $extension === 'mp4' ? 'mov' : 'matroska',
                '-select_streams', 'V:0', '-show_entries', 'stream=width,height:format=duration', '-of', 'json', $data->file->getPathname(),
            ]);

            $info = json_decode($stream->output(), true);
            $duration = data_get($info, 'format.duration');

            if (is_numeric($duration)) {
                $properties['duration_ms'] = (int) ceil((float) $duration * 1000);
            }

            if (! $stream->successful() || ! is_int(data_get($info, 'streams.0.width')) || ! is_int(data_get($info, 'streams.0.height'))) {
                throw ValidationException::withMessages(['file' => 'Нужен читаемый файл MP4 или WebM с видеодорожкой.']);
            }
        } else {
            $info = @getimagesizefromstring($bytes);

            if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
                || min($info[0], $info[1]) < 64 || max($info[0], $info[1]) > 6000 || $info[0] * $info[1] > 20000000) {
                throw ValidationException::withMessages(['file' => 'Загрузите PNG, JPEG или WebP размером 64–6000 пикселей, до 20 Мп.']);
            }

            $extension = image_type_to_extension($info[2], false);
        }

        return $series->addMediaFromString($bytes)->usingName($data->label)->usingFileName(Str::uuid() . '.' . $extension)
            ->withCustomProperties([...$properties, 'kind' => $data->kind->value, 'checksum' => hash('sha256', $bytes)])->toMediaCollection(Series::ASSETS);
    }
}
