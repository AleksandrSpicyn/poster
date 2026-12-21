<?php

declare(strict_types=1);

namespace App\Tasks\Prompts;

use App\Classes\Billing\MeteredVideo;
use App\Classes\Media\ReadableMediaFile;
use App\Models\Prompt;
use App\Repositories\GenerationReservationRepository;
use App\Support\Integrations\Payload;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class SaveGeneratedVideo
{
    public function __construct(private GenerationReservationRepository $usage, private ReadableMediaFile $files) {}

    /**
     * @throws FileDoesNotExist
     * @throws FileIsTooBig
     */
    public function run(Prompt $prompt, string $path): void
    {
        $this->verify($prompt, $path);
        $this->usage->assertDeliverable($prompt->id);
        $checksum = hash_file('sha256', $path);

        if ($checksum === false) {
            throw new RuntimeException('Не удалось проверить сохранённый ролик.');
        }

        $prompt->addMedia($path)->withCustomProperties(['checksum' => $checksum])
            ->toMediaCollection('default');
    }

    public function verifyAttachment(Prompt $prompt, Media $existing): void
    {
        $this->files->withPath($existing, function (string $path) use ($prompt, $existing): void {
            $this->verify($prompt, $path, $existing->size);
            $checksum = $existing->getCustomProperty('checksum');

            if ($checksum !== null && hash_file('sha256', $path) !== $checksum) {
                throw new RuntimeException('Содержимое сохранённого ролика изменилось.');
            }
        });
    }

    private function verify(Prompt $prompt, string $path, ?int $expectedSize = null): void
    {
        $size = is_file($path) ? filesize($path) : false;

        if ($size === false || $size === 0 || ($expectedSize !== null && $expectedSize !== $size)) {
            throw new RuntimeException('Файл собранного ролика отсутствует или записан не полностью.');
        }

        MeteredVideo::assertMatchesQuote($path, $this->usage->quotedSeconds($prompt->id), Payload::string(data_get($prompt->input_snapshot, 'video_request.resolution') ?? '720p', 'resolution'));
    }
}
