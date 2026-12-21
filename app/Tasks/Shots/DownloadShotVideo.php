<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Billing\MeteredVideo;
use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Classes\Media\ReadableMediaFile;
use App\Enums\VideoProvider;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Repositories\GenerationReservationRepository;
use App\Repositories\PromptRepository;
use App\Support\Integrations\Payload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class DownloadShotVideo
{
    public function __construct(private readonly PromptRepository $prompts, private readonly GenerationReservationRepository $usage, private readonly VideoGeneratorFactory $generators, private readonly ReadableMediaFile $files) {}

    public function run(GenerationOperation $operation): Media
    {
        $prompt = $this->prompts->forOperation($operation);
        $existing = $prompt->getFirstMedia(Prompt::SHOT_VIDEO);

        if ($existing instanceof Media) {
            $this->files->withPath($existing, function (string $path) use ($existing, $prompt): void {
                $checksum = $existing->getCustomProperty('checksum');

                if ($checksum !== null && hash_file('sha256', $path) !== $checksum) {
                    throw new RuntimeException('The saved generated video no longer matches its checksum.');
                }

                MeteredVideo::assertMatchesQuote($path, $this->usage->quotedSeconds($prompt->id), Payload::string(data_get($prompt->input_snapshot, 'video.resolution') ?? '720p', 'resolution'));
            }, 200_000_000);

            return $existing;
        }

        $url = Payload::string($operation->result_snapshot['video_url'] ?? null, 'video_url');

        if ($operation->provider === VideoProvider::LOOPLING && is_string($id = $operation->result_snapshot['loopling_id'] ?? null)) {
            $url = $this->generators->make(VideoProvider::LOOPLING)->check($id)->videoUrl ?? throw new RuntimeException('Результат Loopling пока недоступен.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || parse_url($url, PHP_URL_USER) !== null
            || $host === 'localhost' || str_ends_with($host, '.localhost')
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)) {
            throw new RuntimeException('The provider returned an unsafe download URL.');
        }

        $path = Storage::disk('local')->path('shot-work/' . Str::uuid() . '.mp4');
        File::ensureDirectoryExists(dirname($path), 0700);
        $free = disk_free_space(dirname($path));
        $budget = is_float($free) ? min(200_000_000, (int) $free - 64 * 1024 * 1024) : 0;

        if ($budget < 1) {
            throw new RuntimeException('There is not enough scratch space for the generated video.');
        }

        try {
            Http::connectTimeout(10)->timeout(180)->withoutRedirecting()->withOptions([
                'progress' => static function (int|float $total, int|float $downloaded) use ($budget): void {
                    if ($total > $budget || $downloaded > $budget) {
                        throw new RuntimeException('The generated video exceeds the available download budget.');
                    }
                },
            ])->sink($path)->get($url)->throw();

            if (! File::isFile($path) || File::size($path) < 1 || File::size($path) > $budget) {
                throw new RuntimeException('The generated video is empty or exceeds the available download budget.');
            }

            $probe = Process::timeout(30)->run([
                'ffprobe',
                '-v',
                'error',
                '-protocol_whitelist',
                'file,pipe',
                '-f',
                'mov',
                '-i',
                $path,
                '-select_streams',
                'v:0',
                '-show_entries',
                'stream=codec_type',
                '-of',
                'csv=p=0',
            ]);
            $probe->throw();

            if (trim($probe->output()) !== 'video') {
                throw new RuntimeException('The generated file has no readable video stream.');
            }

            MeteredVideo::assertMatchesQuote($path, $this->usage->quotedSeconds($prompt->id), Payload::string(data_get($prompt->input_snapshot, 'video.resolution') ?? '720p', 'resolution'));

            $checksum = hash_file('sha256', $path);

            if ($checksum === false) {
                throw new RuntimeException('Could not read the generated video checksum.');
            }

            try {
                $this->saveLastFrame($prompt, $operation->result_snapshot['last_frame_url'] ?? null, $host);

                return $prompt->addMedia($path)
                    ->withCustomProperties(['checksum' => $checksum])->toMediaCollection(Prompt::SHOT_VIDEO);
            } catch (Throwable) {
                throw new RuntimeException('Could not store the generated shot media.');
            }
        } finally {
            if (File::isFile($path)) {
                File::delete($path);
            }
        }
    }

    private function saveLastFrame(Prompt $prompt, mixed $url, string $videoHost): void
    {
        $existing = $prompt->getFirstMedia(Prompt::SHOT_LAST_FRAME);

        if ($existing instanceof Media) {
            $checksum = $existing->getCustomProperty('checksum');

            if (! is_string($checksum) || $this->files->checksum($existing) !== $checksum) {
                throw new RuntimeException('The saved native last frame no longer matches its checksum.');
            }

            return;
        }

        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== $videoHost || parse_url($url, PHP_URL_USER) !== null
            || ! in_array(parse_url($url, PHP_URL_PORT), [443, null], true)) {
            return;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->withOptions([
                'progress' => static function (int|float $total, int|float $received): void {
                    if (max($total, $received) >= 5 * 1024 * 1024) {
                        throw new RuntimeException('Last frame exceeds the supported size.');
                    }
                },
            ])->get($url);
        } catch (ConnectionException|RuntimeException) {
            return;
        }

        $bytes = $response->body();

        if (! $response->successful() || $bytes === '' || strlen($bytes) >= 5 * 1024 * 1024) {
            return;
        }

        $mime = (@getimagesizefromstring($bytes))['mime'] ?? null;
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => null,
        };

        if ($extension !== null) {
            $prompt->addMediaFromString($bytes)->usingFileName('last-frame.' . $extension)
                ->withCustomProperties(['checksum' => hash('sha256', $bytes)])
                ->toMediaCollection(Prompt::SHOT_LAST_FRAME);
        }
    }
}
