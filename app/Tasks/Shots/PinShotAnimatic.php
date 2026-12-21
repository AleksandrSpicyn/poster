<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\AssetUsageRights;
use App\Enums\SeriesAssetKind;
use App\Models\Series;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PinShotAnimatic
{
    public function __construct(private readonly ReadableMediaFile $files) {}

    /** @return array{media_id:int,sha256:string,duration_ms:int,rights:string} */
    public function run(Series $series, int $mediaId, int $maxSeconds): array
    {
        $asset = $series->getMedia(Series::ASSETS)->firstWhere('id', $mediaId);

        if ($asset === null || ! in_array($asset->disk, ['local', 's3'], true) || $asset->mime_type !== 'video/mp4' || $asset->getCustomProperty('kind') !== SeriesAssetKind::INSERT->value) {
            throw ValidationException::withMessages(['animatic_id' => 'Выберите MP4 из материалов этого сериала.']);
        }

        $rights = $asset->getCustomProperty('rights', 'unknown');

        if (! is_string($rights) || AssetUsageRights::prohibitsUse($rights)) {
            throw ValidationException::withMessages(['rights' => 'Использование аниматика ограничено.']);
        }

        $checksum = $asset->getCustomProperty('checksum');

        if (! is_string($checksum)) {
            throw ValidationException::withMessages(['animatic_id' => 'Файл аниматика изменился или недоступен.']);
        }

        try {
            $probe = $this->files->withPath($asset, function (string $path) use ($checksum) {
                if (hash_file('sha256', $path) !== $checksum) {
                    throw new RuntimeException('The animatic checksum changed.');
                }

                return Process::timeout(15)->run(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-select_streams', 'V:0', '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', $path]);
            });
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['animatic_id' => 'Файл аниматика изменился или недоступен.']);
        }
        $info = json_decode($probe->output(), true);
        $seconds = data_get($info, 'format.duration');

        if (! $probe->successful() || data_get($info, 'streams.0.codec_type') !== 'video' || ! is_numeric($seconds) || (float) $seconds < 2 || (float) $seconds > $maxSeconds) {
            throw ValidationException::withMessages(['animatic_id' => "Нужен MP4 с видеодорожкой длительностью от 2 до $maxSeconds секунд."]);
        }

        return ['media_id' => $mediaId, 'rights' => $rights, 'sha256' => $checksum, 'duration_ms' => (int) ceil((float) $seconds * 1000)];
    }
}
