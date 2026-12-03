<?php

declare(strict_types=1);

namespace App\Tasks;

use App\Models\Prompt;
use App\Settings\GeneralSettings;
use App\Support\Integrations\Payload;
use Closure;
use Illuminate\Container\Attributes\Storage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Support\Str;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

/**
 * Собирает ролик из видео- и аудиоисточников независимо от их провайдера.
 * Временный файл доступен получателю до завершения callback.
 */
readonly class BuildVideo
{
    public function __construct(
        private GeneralSettings $settings,
        #[Storage('local')] private FilesystemAdapter $disk,
    ) {}

    /** @param Closure(string): void $attach */
    public function run(Prompt $prompt, Closure $attach): void
    {
        $outputFile = 'final/short_' . Str::uuid() . '.mp4';

        $duration = data_get($prompt->input_snapshot, 'video_request.duration');
        $export = $this->openSource(Payload::string($prompt->video_url, 'video_url'))->export();
        $audio = $export->addInput($this->openSource(Payload::string($prompt->audio_url, 'audio_url')));

        try {
            $export->toDisk('local')
                ->map('0:v')
                ->map($audio . ':a')
                ->metadataFrom(0)
                ->chaptersFrom(0)
                ->video('libx264')
                ->audio('aac', bitrate: '128k')
                ->clip(0, duration: is_int($duration) && $duration > 0 ? $duration : $this->settings->duration)
                ->save($outputFile);
            $attach($this->disk->path($outputFile));
        } finally {
            $this->disk->delete($outputFile);
        }
    }

    private function openSource(string $source): Media
    {
        return str_starts_with($source, '/') ? FFMpeg::open(new File($source)) : FFMpeg::openUrl($source);
    }
}
