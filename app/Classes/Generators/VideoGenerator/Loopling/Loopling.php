<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Loopling;

use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\VideoGenerator\AsyncVideoGenerator;
use App\Data\AudioReferenceData;
use App\Data\VideoCapabilitiesData;
use App\Data\VideoGenerationRequestData;
use App\Data\VideoResultData;
use App\Data\VideoUsageData;
use App\Enums\VideoAudioSource;
use App\Enums\VideoInputMode;
use App\Enums\VideoModel;
use App\Enums\VideoReceiptStatus;
use App\Exceptions\MalformedVideoResultException;
use App\Exceptions\VideoGeneratingException;
use App\Support\Integrations\Payload;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

final readonly class Loopling extends AsyncVideoGenerator
{
    public function __construct(#[Config('services.loopling.api_key')] private string $apiKey) {}

    public function capabilities(?string $model = null): VideoCapabilitiesData
    {
        $model = VideoModel::from($model ?? VideoModel::LOOPLING_FLASH->value);

        if (! isset(LooplingQuote::RATES[$model->value])) {
            throw new InvalidArgumentException('Модель недоступна через Loopling.');
        }

        if ($model === VideoModel::LOOPLING_HAPPYWAN) {
            return new VideoCapabilitiesData(
                model: $model->value,
                modes: [VideoInputMode::FIRST_FRAME, VideoInputMode::REFERENCES],
                minDuration: 2,
                maxDuration: 45,
                resolutions: array_keys(LooplingQuote::RATES[$model->value]),
                defaultResolution: '480p',
                defaultAspectRatio: '9:16',
                aspectRatios: ['9:16', '16:9', '1:1', '4:3', '3:4', '21:9', 'adaptive'],
                maxReferenceImages: 50,
                supportsLastFrame: true,
                supportsAudioGeneration: true,
                maxAudioReferences: 10,
                maxReferenceAudioMs: 45000,
                maxReferenceVideos: 10,
                maxReferenceVideoSeconds: 45,
            );
        }

        $seedance = $model !== VideoModel::LOOPLING_MAGI;
        $standard = $model === VideoModel::LOOPLING_SEEDANCE_2;

        return new VideoCapabilitiesData(
            model: $model->value,
            modes: $seedance ? [VideoInputMode::FIRST_FRAME, VideoInputMode::REFERENCES] : [VideoInputMode::REFERENCES],
            minDuration: 4,
            maxDuration: $standard ? 15 : 30,
            resolutions: array_keys(LooplingQuote::RATES[$model->value]),
            defaultResolution: $seedance ? '480p' : '1080p',
            defaultAspectRatio: '9:16',
            aspectRatios: $standard ? ['9:16', '16:9', '1:1', '4:3', '3:4', '21:9', 'adaptive'] : ['9:16', '16:9', '1:1', '4:3', '3:4', '21:9'],
            maxReferenceImages: $standard ? 9 : 10,
            supportsLastFrame: $seedance,
            supportsAudioGeneration: true,
            maxAudioReferences: $standard ? 3 : 5,
            maxReferenceAudioMs: $standard ? 15000 : 30000,
            maxReferenceVideos: match ($model) {
                VideoModel::LOOPLING_SEEDANCE_2 => 3,
                VideoModel::LOOPLING_FLASH => 5,
                default => 0,
            },
            requiresAudio: ! $seedance,
            maxReferenceVideoSeconds: $seedance ? ($standard ? 15 : 30) : 0,
        );
    }

    public static function promptLimit(string $model): int
    {
        return match ($model) {
            VideoModel::LOOPLING_HAPPYWAN->value => 25000,
            VideoModel::LOOPLING_MAGI->value => 15000,
            default => 4000,
        };
    }

    public function verifyRate(VideoGenerationRequestData $request, int $maximumRate): void
    {
        $catalog = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(10)
            ->get('https://loopling.ai/v1/models/' . rawurlencode($request->model))->throw();

        if ($catalog->json('available') !== true || $catalog->json('id') !== $request->model) {
            throw new RuntimeException('Модель Loopling временно недоступна.');
        }

        $field = $request->referenceVideoUrls === [] ? 'usd_payg_per_second' : 'usd_payg_per_second_with_video';
        $rate = $catalog->json('pricing.' . $field . '.' . $request->resolution);

        if ($catalog->json('availability.resolutions.' . $request->resolution) !== true || ! is_numeric($rate)
            || (float) $rate < 0 || (float) $rate > $maximumRate / 10000) {
            throw new RuntimeException('Изменились доступность или тариф Loopling. Пересчитайте стоимость дубля.');
        }
    }

    public function credentialFingerprint(): string
    {
        return hash('sha256', $this->apiKey);
    }

    public function generate(VideoGenerationRequestData $request): string
    {
        $payload = $this->payload($request);
        $key = $request->submissionKey ?? throw new InvalidArgumentException('Для Loopling требуется ключ попытки генерации.');

        return $this->submit(fn(): Response => $this->client()->withHeaders(['Idempotency-Key' => $key])->post('video/generations', $payload)->throw(), 'id');
    }

    /** @return array<string, mixed> */
    public function payload(VideoGenerationRequestData $request): array
    {
        $this->capabilities($request->model)->assertSupports($request);
        $magi = $request->model === VideoModel::LOOPLING_MAGI->value;

        if (mb_strlen($request->prompt) > self::promptLimit($request->model)) {
            throw new InvalidArgumentException('Текст кадра превышает лимит модели Loopling.');
        }

        if ($request->model === VideoModel::LOOPLING_SEEDANCE_2->value
            && count($request->referenceImageUrls) + count($request->referenceVideoUrls) + count($request->audioReferences) > 12) {
            throw new InvalidArgumentException('Seedance 2.0 поддерживает суммарно до 12 референсов.');
        }

        $payload = [
            'model' => $request->model,
            'prompt' => $request->prompt,
            'duration' => $request->duration,
            'aspect_ratio' => $request->aspectRatio,
            'resolution' => $request->resolution,
        ];

        if (! $magi) {
            $payload['generate_audio'] = $request->generateAudio;
        }

        $inputs = [
            'first_frame_url' => $request->firstFrameUrl,
            'last_frame_url' => $request->lastFrameUrl,
            'reference_image_urls' => $request->referenceImageUrls,
            'reference_video_urls' => $request->referenceVideoUrls,
            'reference_audio_urls' => array_map(static fn(AudioReferenceData $audio): string => $audio->url, $request->audioReferences),
        ];

        foreach ($inputs as $field => $value) {
            if ($value === null || $value === []) {
                continue;
            }

            foreach ((array) $value as $url) {
                if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                    throw new InvalidArgumentException('Для Loopling нужна доступная извне HTTPS-ссылка на материал.');
                }
            }

            $payload[$field] = $value;
        }

        return $payload;
    }

    protected function poll(string $id): ?VideoResultData
    {
        $receipt = $this->client()->get('video/generations/' . rawurlencode($id))->throw();
        $status = Payload::string($receipt->json('status'), 'status');

        if (in_array($status, ['queued', 'running'], true)) {
            return null;
        }

        $status = VideoReceiptStatus::from($status);
        $model = Payload::string($receipt->json('model'), 'model');
        $seconds = $receipt->json('video.duration_seconds');
        $usage = new VideoUsageData(
            $status,
            resolution: is_string($resolution = $receipt->json('video.resolution')) ? $resolution : null,
            model: $model,
            duration: is_numeric($seconds) ? (int) round((float) $seconds) : null,
            chargedCents: is_int($charged = $receipt->json('ink_charged')) ? $charged : null,
            reservedCents: is_int($reserved = $receipt->json('ink_reserved')) ? $reserved : null,
            deliveredMs: is_numeric($seconds) ? (int) round((float) $seconds * 1000) : null,
        );

        if ($status !== VideoReceiptStatus::SUCCEEDED) {
            $failure = VideoGeneratingException::withUsage('Loopling: ' . $status->value, $usage);
            $failure->providerError = is_string($code = $receipt->json('error.code')) ? $code : $status->value;

            throw $failure;
        }

        try {
            $url = Payload::string($receipt->json('video.url'), 'video.url');

            if ($receipt->json('result_expired') === true || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                throw new UnexpectedValueException('Ссылка на результат Loopling недоступна.');
            }
        } catch (UnexpectedValueException $exception) {
            throw new MalformedVideoResultException($exception, $usage);
        }

        return new VideoResultData($url, $receipt->json('request.generate_audio') === false ? null : $url, duration: $usage->duration, model: $model, usage: $usage);
    }

    public function audioSource(): VideoAudioSource
    {
        return VideoAudioSource::EMBEDDED;
    }

    public function pollingAttempts(): int
    {
        return 120;
    }

    private function client(): PendingRequest
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Не задан ключ Loopling.');
        }

        return Http::baseUrl('https://loopling.ai/v1/')->withToken($this->apiKey)->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(45);
    }
}
