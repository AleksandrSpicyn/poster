<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Billing\PilotShotQuote;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Generators\VoiceSample;
use App\Data\AudioReferenceData;
use App\Data\Shots\PreparedShotVideoRequestData;
use App\Data\VideoCapabilitiesData;
use App\Data\VideoGenerationRequestData;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class BuildShotVideoRequest
{
    public function __construct(private readonly PromptRepository $prompts, private readonly GenerationReservationRepository $usage, private readonly MediaRepository $media, private readonly GenerationOperationRepository $operations) {}

    public function run(GenerationOperation $operation, VideoCapabilitiesData $capabilities): PreparedShotVideoRequestData
    {
        $prompt = $this->prompts->forOperation($operation);
        $image = $prompt->getFirstMedia(Prompt::SHOT_IMAGE) ?? throw new RuntimeException('The private opening frame is missing.');
        $replacement = $operation->result_snapshot['approved_frame_id'] ?? null;

        if (is_int($replacement)) {
            $image = $this->media->findOrFail($replacement);

            if ($image->model_type !== new Series()->getMorphClass() || (int) $image->model_id !== ($operation->request_snapshot['series_id'] ?? null)
                || $image->disk !== 'local' || $image->collection_name !== Series::ASSETS || ! str_starts_with($image->mime_type ?? '', 'image/')) {
                throw new RuntimeException('The approved opening frame changed.');
            }
        }

        if ($image->getCustomProperty('rights') === 'restricted') {
            throw new RuntimeException('Использование стартового кадра ограничено.');
        }

        $rights = $operation->request_snapshot['asset_rights'] ?? [];

        if (is_array($rights) && $rights !== []) {
            $materials = $this->media->byIds(array_map(intval(...), array_keys($rights)));

            foreach ($rights as $id => $pinned) {
                $material = $materials->get((int) $id);

                if ($material === null || $material->getCustomProperty('rights', 'unknown') !== $pinned || $pinned === 'restricted') {
                    throw new RuntimeException('Права на закреплённый материал изменились. Подготовьте новый запрос.');
                }
            }
        }

        $size = File::size($image->getPath());

        if ($size < 1 || $size >= 5 * 1024 * 1024) {
            throw new RuntimeException('The private opening frame must be smaller than 5 MB for the configured adapters.');
        }

        $configuration = $operation->request_snapshot['video'] ?? null;

        if (! is_array($configuration) || ! is_int($configuration['duration'] ?? null)) {
            throw new RuntimeException('The pinned video configuration is invalid.');
        }

        $frame = File::get($image->getPath());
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

        $loopling = ($configuration['provider'] ?? null) === VideoProvider::LOOPLING->value;

        if (! $loopling && $this->usage->quotedSeconds($prompt->id) !== null) {
            PilotShotQuote::assertVerticalFrame($frame);
        }

        [$audio, $audioInputs] = $this->audioReferences($operation, $capabilities, $loopling);
        $mime = ($configuration['provider'] ?? null) === VideoProvider::SEEDANCE->value
            ? ReferenceImage::mime($image->getPath()) : ($image->mime_type ?? 'image/png');
        $imageUrl = $loopling ? $this->signedUrl($operation, $image) : 'data:' . $mime . ';base64,' . base64_encode($frame);

        $images = $this->visualReferences($operation, $loopling);
        $videos = [];
        $pin = $operation->request_snapshot['animatic'] ?? null;

        if ($pin !== null) {
            if (! $loopling || ! is_array($pin) || ! is_int($pin['media_id'] ?? null)) {
                throw new RuntimeException('Некорректная ссылка на аниматик.');
            }

            $duration = $pin['duration_ms'] ?? null;

            if (! is_int($duration) || $duration < 2000 || $duration > $capabilities->maxReferenceVideoSeconds * 1000) {
                throw new RuntimeException('Длительность закреплённого аниматика не подходит выбранной модели.');
            }

            $media = $this->media->findOrFail($pin['media_id']);

            if ($media->model_type !== new Series()->getMorphClass() || (int) $media->model_id !== $seriesId
                || $media->disk !== 'local' || $media->getCustomProperty('rights') === 'restricted' || $media->collection_name !== Series::ASSETS || $media->mime_type !== 'video/mp4'
                || hash_file('sha256', $media->getPath()) !== ($pin['sha256'] ?? null)) {
                throw new RuntimeException('Закреплённый аниматик изменился.');
            }

            $videos[] = $this->signedUrl($operation, $media);
        }

        $lastUrl = null;
        $last = $operation->request_snapshot['last_frame'] ?? null;

        if ($last !== null) {
            $media = is_array($last) && is_int($last['media_id'] ?? null) ? $this->media->findOrFail($last['media_id']) : null;

            if (! $media instanceof Model || $media->model_type !== new Series()->getMorphClass() || (int) $media->model_id !== $seriesId
                || $media->collection_name !== Series::ASSETS || $media->disk !== 'local' || $media->getCustomProperty('rights') === 'restricted') {
                throw new RuntimeException('Закреплённый конечный кадр недоступен.');
            }
            $bytes = File::get($media->getPath());

            if (strlen($bytes) >= 5 * 1024 * 1024 || hash('sha256', $bytes) !== ($last['sha256'] ?? null)) {
                throw new RuntimeException('Закреплённый конечный кадр изменился.');
            }
            $lastUrl = $loopling ? $this->signedUrl($operation, $media) : 'data:' . ReferenceImage::mime($media->getPath()) . ';base64,' . base64_encode($bytes);
        }

        $request = VideoGenerationRequestData::forShot($operation->request_snapshot, $imageUrl, $images, $audio, $videos, $loopling ? $operation->idempotency_key : null, $lastUrl);

        return new PreparedShotVideoRequestData($request, $frameHash, $audioInputs);
    }

    private function signedUrl(GenerationOperation $operation, Media $media, ?string $path = null): string
    {
        $expires = ($operation->started_at ?? now())->copy()->addHours(6);

        if ($expires->isPast()) {
            throw new RuntimeException('Истёк срок выдачи материалов для первоначальной попытки Loopling.');
        }

        return Storage::disk('loopling-inputs')->temporaryUrl($path ?? $media->getPathRelativeToRoot(), $expires);
    }

    /** @return list<string> */
    private function visualReferences(GenerationOperation $operation, bool $loopling): array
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

            if ($record === null || $record->disk !== 'local' || $record->getCustomProperty('rights') === 'restricted' || (int) $record->model_id !== $owner
                || $record->model_type !== ($character ? new CharacterRevision()->getMorphClass() : new Series()->getMorphClass())
                || $record->collection_name !== ($character ? CharacterRevision::REFERENCES : Series::ASSETS)) {
                throw new RuntimeException('The pinned video reference is unavailable.');
            }

            $path = $record->getPath();

            $mime = ReferenceImage::mime($path);
            $bytes = File::get($path);

            if (hash('sha256', $bytes) !== $pin['sha256']) {
                throw new RuntimeException('The pinned video reference changed.');
            }

            $images[] = $loopling ? $this->signedUrl($operation, $record) : 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }

        return $images;
    }

    /** @return array{list<AudioReferenceData>,list<array{media_id:int,sha256:string,duration_ms:int}>} */
    private function audioReferences(GenerationOperation $operation, VideoCapabilitiesData $capabilities, bool $loopling): array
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

            if ($record->disk !== 'local' || $record->getCustomProperty('rights') === 'restricted' || ! in_array($record->collection_name, [CharacterRevision::VOICE_SAMPLE, CharacterRevision::PREVIOUS_VOICE_SAMPLES], true)
                || $record->model_type !== new CharacterRevision()->getMorphClass() || (int) $record->model_id !== $character['id']) {
                throw new RuntimeException('The pinned voice sample is unavailable.');
            }

            $bytes = File::get($record->getPath());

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

            if ($duration < $durations[$index]) {
                $excerpt = VoiceSample::excerpt($bytes, $duration);
                $bytes = $excerpt->wav;
                $duration = $excerpt->durationMs;
                $hash = hash('sha256', $bytes);

                if ($loopling) {
                    $relativePath = dirname($relativePath) . '/excerpt-' . $hash . '.wav';

                    if (! Storage::disk('local')->put($relativePath, $bytes)) {
                        throw new RuntimeException('Не удалось подготовить образец голоса.');
                    }
                }
            }

            $url = $loopling ? $this->signedUrl($operation, $record, $relativePath) : 'data:audio/wav;base64,' . base64_encode($bytes);
            $references[] = new AudioReferenceData($url, $duration);
            $inputs[] = ['media_id' => $record->id, 'sha256' => $hash, 'duration_ms' => $duration];
        }

        return [$references, $inputs];
    }
}
