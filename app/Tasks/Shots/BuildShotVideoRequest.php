<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Billing\PilotShotQuote;
use App\Classes\Generators\VideoGenerator\Loopling\LooplingInputLinks;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Generators\VoiceSample;
use App\Classes\Media\ReadableMediaFile;
use App\Data\AudioReferenceData;
use App\Data\Shots\PreparedShotVideoRequestData;
use App\Data\VideoCapabilitiesData;
use App\Data\VideoGenerationRequestData;
use App\Enums\AssetUsageRights;
use App\Enums\VideoProvider;
use App\Models\CharacterRevision;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\GenerationReservationRepository;
use App\Repositories\MediaRepository;
use App\Repositories\PromptRepository;
use App\Support\Integrations\Payload;
use DomainException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class BuildShotVideoRequest
{
    public function __construct(private readonly PromptRepository $prompts, private readonly GenerationReservationRepository $usage, private readonly MediaRepository $media, private readonly GenerationOperationRepository $operations, private readonly ReadableMediaFile $files) {}

    public function run(GenerationOperation $operation, VideoCapabilitiesData $capabilities): PreparedShotVideoRequestData
    {
        $prompt = $this->prompts->forOperation($operation);
        $image = $prompt->getFirstMedia(Prompt::SHOT_IMAGE) ?? throw new RuntimeException('The private opening frame is missing.');
        $replacement = $operation->result_snapshot['approved_frame_id'] ?? null;

        if (is_int($replacement)) {
            $image = $this->media->findOrFail($replacement);

            if ($image->model_type !== new Series()->getMorphClass() || (int) $image->model_id !== ($operation->request_snapshot['series_id'] ?? null)
                || ! in_array($image->disk, ['local', 's3'], true) || $image->collection_name !== Series::ASSETS || ! str_starts_with($image->mime_type ?? '', 'image/')) {
                throw new RuntimeException('The approved opening frame changed.');
            }
        }

        if (AssetUsageRights::prohibitsUse($image->getCustomProperty('rights'))) {
            throw new RuntimeException('Использование стартового кадра ограничено.');
        }

        $rights = $operation->request_snapshot['asset_rights'] ?? [];

        if (is_array($rights) && $rights !== [] && ! $this->media->pinnedRightsMatch($rights)) {
            throw new RuntimeException('Права на закреплённый материал изменились. Подготовьте новый запрос.');
        }

        $configuration = $operation->request_snapshot['video'] ?? null;

        if (! is_array($configuration) || ! is_int($configuration['duration'] ?? null)) {
            throw new RuntimeException('The pinned video configuration is invalid.');
        }

        $loopling = ($configuration['provider'] ?? null) === VideoProvider::LOOPLING->value;
        $seedance = ($configuration['provider'] ?? null) === VideoProvider::SEEDANCE->value;
        $links = $loopling ? new LooplingInputLinks($operation) : null;
        $this->assertInputDisk($image);
        [$frame, $mime] = $this->image($image, $seedance, 5 * 1024 * 1024 - 1);
        $frameHash = hash('sha256', $frame);
        $seriesId = $operation->request_snapshot['series_id'] ?? null;
        $rejected = is_int($seriesId) ? $this->operations->rejectedImageHashes($seriesId, Payload::string($configuration['model'] ?? null, 'model')) : [];
        $pins = $operation->request_snapshot['video_references'] ?? [];
        $hashes = array_filter(array_column(is_array($pins) ? $pins : [], 'sha256'), is_string(...));

        if (array_intersect($rejected, [$frameHash, ...$hashes]) !== []) {
            throw new DomainException(ReferenceImage::REJECTED);
        }

        if (isset($operation->result_snapshot['frame_approved_at']) && $frameHash !== ($operation->result_snapshot['approved_frame_sha256'] ?? null)) {
            throw new RuntimeException('The approved opening frame changed.');
        }

        if (! $loopling && $this->usage->quotedSeconds($prompt->id) !== null) {
            PilotShotQuote::assertVerticalFrame($frame);
        }

        [$audio, $audioInputs] = $this->audioReferences($operation, $capabilities, $links);
        $imageUrl = $links !== null ? $links->url($image, $frameHash) : 'data:' . $mime . ';base64,' . base64_encode($frame);

        $images = $this->visualReferences($operation, $links);
        $videos = [];
        $pin = $operation->request_snapshot['animatic'] ?? null;

        if ($pin !== null) {
            if ($links === null || ! is_array($pin) || ! is_int($pin['media_id'] ?? null) || ! is_string($pin['sha256'] ?? null)) {
                throw new RuntimeException('Некорректная ссылка на аниматик.');
            }

            $duration = $pin['duration_ms'] ?? null;

            if (! is_int($duration) || $duration < 2000 || $duration > $capabilities->maxReferenceVideoSeconds * 1000) {
                throw new RuntimeException('Длительность закреплённого аниматика не подходит выбранной модели.');
            }

            $media = $this->media->findOrFail($pin['media_id']);

            if ($media->model_type !== new Series()->getMorphClass() || (int) $media->model_id !== $seriesId
                || ! in_array($media->disk, ['local', 's3'], true) || AssetUsageRights::prohibitsUse($media->getCustomProperty('rights'))
                || $media->collection_name !== Series::ASSETS || $media->mime_type !== 'video/mp4'
                || ! $this->files->withPath($media, fn(string $path): bool => hash_file('sha256', $path) === $pin['sha256'])) {
                throw new RuntimeException('Закреплённый аниматик изменился.');
            }

            $videos[] = $links->url($media, $pin['sha256']);
        }

        $lastUrl = null;
        $last = $operation->request_snapshot['last_frame'] ?? null;

        if ($last !== null) {
            $media = is_array($last) && is_int($last['media_id'] ?? null) ? $this->media->findOrFail($last['media_id']) : null;

            if (! $media instanceof Media || $media->model_type !== new Series()->getMorphClass() || (int) $media->model_id !== $seriesId
                || $media->collection_name !== Series::ASSETS || AssetUsageRights::prohibitsUse($media->getCustomProperty('rights'))) {
                throw new RuntimeException('Закреплённый конечный кадр недоступен.');
            }
            $this->assertInputDisk($media);
            [$bytes, $lastMime] = $this->image($media, ! $loopling, 5 * 1024 * 1024 - 1);

            if (hash('sha256', $bytes) !== ($last['sha256'] ?? null)) {
                throw new RuntimeException('Закреплённый конечный кадр изменился.');
            }
            $lastUrl = $links !== null ? $links->url($media, hash('sha256', $bytes)) : 'data:' . $lastMime . ';base64,' . base64_encode($bytes);
        }

        $request = VideoGenerationRequestData::forShot($operation->request_snapshot, $imageUrl, $images, $audio, $videos, $loopling ? $operation->idempotency_key : null, $lastUrl);

        return new PreparedShotVideoRequestData($request, $frameHash, $audioInputs, $links?->pins() ?? []);
    }

    private function assertInputDisk(Media $media): void
    {
        if (! in_array($media->disk, ['local', 's3'], true)) {
            throw new RuntimeException('The pinned input is unavailable on a disk supported by this provider.');
        }
    }

    /** @return array{string, string} */
    private function image(Media $media, bool $detectMime, int $maxBytes): array
    {
        return $this->files->withPath($media, function (string $path) use ($media, $detectMime): array {
            $bytes = File::get($path);

            if ($bytes === '') {
                throw new RuntimeException('The pinned image is empty.');
            }

            return [$bytes, $detectMime ? ReferenceImage::mime($path) : ($media->mime_type ?? 'image/png')];
        }, $maxBytes);
    }

    /** @return list<string> */
    private function visualReferences(GenerationOperation $operation, ?LooplingInputLinks $links): array
    {
        $pins = $operation->request_snapshot['video_references'] ?? [];

        if (! is_array($pins) || ! array_is_list($pins)) {
            throw new RuntimeException('Invalid pinned video references.');
        }

        if ($pins === []) {
            return [];
        }

        $pins = array_map(static function (mixed $pin): array {
            if (! is_array($pin) || ! is_int($pin['media_id'] ?? null) || ! is_string($pin['sha256'] ?? null)
                || (array_key_exists('revision_id', $pin) && ! is_int($pin['revision_id']))) {
                throw new RuntimeException('Invalid pinned video reference.');
            }

            return ['media_id' => $pin['media_id'], 'sha256' => $pin['sha256'], 'revision_id' => $pin['revision_id'] ?? null];
        }, $pins);
        $records = $this->media->byIds(array_column($pins, 'media_id'));
        $images = [];

        foreach ($pins as $pin) {
            $record = $records->get($pin['media_id']);
            $character = isset($pin['revision_id']);
            $owner = $character ? $pin['revision_id'] : $operation->request_snapshot['series_id'];

            if ($record === null || AssetUsageRights::prohibitsUse($record->getCustomProperty('rights')) || (int) $record->model_id !== $owner
                || $record->model_type !== ($character ? new CharacterRevision()->getMorphClass() : new Series()->getMorphClass())
                || $record->collection_name !== ($character ? CharacterRevision::REFERENCES : Series::ASSETS)) {
                throw new RuntimeException('The pinned video reference is unavailable.');
            }

            $this->assertInputDisk($record);
            [$bytes, $mime] = $this->image($record, true, 29_999_999);

            if (hash('sha256', $bytes) !== $pin['sha256']) {
                throw new RuntimeException('The pinned video reference changed.');
            }

            $images[] = $links !== null ? $links->url($record, $pin['sha256']) : 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }

        return $images;
    }

    /** @return array{list<AudioReferenceData>,list<array{media_id:int,sha256:string,duration_ms:int}>} */
    private function audioReferences(GenerationOperation $operation, VideoCapabilitiesData $capabilities, ?LooplingInputLinks $links): array
    {
        $characters = $operation->request_snapshot['characters'] ?? [];

        if (! is_array($characters)) {
            throw new RuntimeException('The pinned cast is invalid.');
        }

        $samples = [];
        $durations = [];

        foreach ($characters as $character) {
            if (! is_array($character)) {
                throw new RuntimeException('The pinned character is invalid.');
            }

            $sample = $character['voice_sample'] ?? null;

            if ($sample === null) {
                continue;
            }

            if (! is_array($sample) || ! is_int($sample['media_id'] ?? null) || ! is_string($sample['sha256'] ?? null)
                || ! is_int($sample['duration_ms'] ?? null) || ! is_int($character['id'] ?? null)) {
                throw new RuntimeException('The pinned voice sample is invalid.');
            }

            $record = $this->media->findOrFail($sample['media_id']);

            if (AssetUsageRights::prohibitsUse($record->getCustomProperty('rights')) || ! in_array($record->collection_name, [CharacterRevision::VOICE_SAMPLE, CharacterRevision::PREVIOUS_VOICE_SAMPLES], true)
                || $record->model_type !== new CharacterRevision()->getMorphClass() || (int) $record->model_id !== $character['id']) {
                throw new RuntimeException('The pinned voice sample is unavailable.');
            }

            $this->assertInputDisk($record);
            $bytes = $this->files->withPath($record, File::get(...), VoiceSample::MAX_PCM_BYTES + 44);

            $hash = hash('sha256', $bytes);

            if ($hash !== $sample['sha256']) {
                throw new RuntimeException('The pinned voice sample changed.');
            }

            $samples[] = [$bytes, $record, $hash];
            $durations[] = $sample['duration_ms'];
        }

        $references = [];
        $inputs = [];

        foreach ($capabilities->audioExcerptDurations($durations) as $index => $duration) {
            [$bytes, $record, $hash] = $samples[$index];
            $relativePath = $record->getPathRelativeToRoot();
            $sourceHash = $hash;
            $excerptMs = null;

            if ($duration < $durations[$index]) {
                $excerptMs = $duration;
                $excerpt = VoiceSample::excerpt($bytes, $duration);
                $bytes = $excerpt->wav;
                $duration = $excerpt->durationMs;
                $hash = hash('sha256', $bytes);

                if ($links !== null && $record->disk === 'local') {
                    $relativePath = dirname($relativePath) . '/excerpt-' . $hash . '.wav';

                    if (! Storage::disk('local')->put($relativePath, $bytes)) {
                        throw new RuntimeException('Не удалось подготовить образец голоса.');
                    }
                }
            }

            $url = $links !== null ? $links->url($record, $sourceHash, $relativePath, $excerptMs, $excerptMs === null ? null : $hash) : 'data:audio/wav;base64,' . base64_encode($bytes);
            $references[] = new AudioReferenceData($url, $duration);
            $inputs[] = ['media_id' => $record->id, 'sha256' => $hash, 'duration_ms' => $duration];
        }

        return [$references, $inputs];
    }
}
