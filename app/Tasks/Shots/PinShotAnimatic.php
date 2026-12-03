<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Enums\SeriesAssetKind;
use App\Models\Series;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

final class PinShotAnimatic
{
    /** @return array{media_id:int,sha256:string,duration_ms:int} */
    public function run(Series $series, int $mediaId): array
    {
        $asset = $series->getMedia(Series::ASSETS)->firstWhere('id', $mediaId);

        if ($asset === null || $asset->disk !== 'local' || $asset->mime_type !== 'video/mp4' || $asset->getCustomProperty('kind') !== SeriesAssetKind::INSERT->value) {
            throw ValidationException::withMessages(['animatic_id' => 'Выберите MP4 из материалов этого сериала.']);
        }

        $checksum = hash_file('sha256', $asset->getPath());

        if ($checksum === false || $checksum !== $asset->getCustomProperty('checksum')) {
            throw ValidationException::withMessages(['animatic_id' => 'Файл аниматика изменился.']);
        }

        $probe = Process::timeout(15)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-select_streams', 'V:0', '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', $asset->getPath()]);
        $info = json_decode($probe->output(), true);
        $seconds = data_get($info, 'format.duration');

        if (! $probe->successful() || data_get($info, 'streams.0.codec_type') !== 'video' || ! is_numeric($seconds) || (float) $seconds < 2 || (float) $seconds > 30) {
            throw ValidationException::withMessages(['animatic_id' => 'Нужен MP4 с видеодорожкой длительностью от 2 до 30 секунд.']);
        }

        return ['media_id' => $mediaId, 'sha256' => $checksum, 'duration_ms' => (int) ceil((float) $seconds * 1000)];
    }
}
