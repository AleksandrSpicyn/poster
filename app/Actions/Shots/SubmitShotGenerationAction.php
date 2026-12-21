<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Generators\VideoGenerator\Loopling\Loopling;
use App\Classes\Generators\VideoGenerator\Seedance\InputRejection;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Classes\Story\Snapshot;
use App\Data\VideoGenerationRequestData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Exceptions\CodexBusyException;
use App\Exceptions\VideoGenerationUncertainException;
use App\Jobs\CheckShotGenerationJob;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Support\Integrations\Payload;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\BuildShotVideoRequest;
use App\Tasks\Shots\ClaimGenerationOperation;
use App\Tasks\Shots\CompileShotPreview;
use App\Tasks\Shots\DownloadShotVideo;
use App\Tasks\Shots\RenderShotImage;
use App\Tasks\Shots\UpdateGenerationOperation;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

readonly class SubmitShotGenerationAction
{
    public function __construct(
        private ClaimGenerationOperation $claim,
        private CompileShotPreview $compiler,
        private AssertShotGenerationContext $context,
        private RenderShotImage $image,
        private BuildShotVideoRequest $request,
        private VideoGeneratorFactory $generators,
        private DownloadShotVideo $download,
        private UpdateGenerationOperation $update,
        private SubmitDevelopmentVideoAction $development,
    ) {}

    public function run(int $operationId): void
    {
        Cache::lock('shot-operation:' . $operationId, 510)->get(function () use ($operationId): void {
            $operation = $this->claim->run($operationId);

            if (! $operation instanceof GenerationOperation) {
                return;
            }

            $request = null;
            $attempt = 0;
            $isReplay = isset($operation->result_snapshot['loopling_attempt']);
            $submittedId = null;
            $submittedProvider = null;
            $submittedModel = null;

            try {
                $prompt = $operation->prompt ?? throw new RuntimeException('The generation attempt no longer exists.');

                if ($operation->stage !== GenerationOperationStage::DOWNLOAD) {
                    $this->context->run($prompt->shot ?? throw new RuntimeException('The shot no longer exists.'));
                }

                if ($operation->stage === GenerationOperationStage::IMAGE) {
                    $media = $this->image->run($operation);
                    $next = $this->update->run($operation, GenerationOperationStatus::SUCCEEDED, ['result_snapshot' => ['image_media_id' => $media->id]]);
                } elseif ($operation->stage === GenerationOperationStage::VIDEO) {
                    $configuration = $operation->request_snapshot['video'] ?? null;
                    $provider = VideoProvider::from(Payload::string(is_array($configuration) ? ($configuration['provider'] ?? null) : null, 'provider'));
                    $generator = $this->generators->make($provider);
                    $model = Payload::string(is_array($configuration) ? ($configuration['model'] ?? null) : null, 'model');
                    $capabilities = $generator->capabilities($model);
                    $prepared = $this->request->run($operation, $capabilities);
                    $request = $prepared->request;
                    $capabilities->assertSupports($request);

                    $payload = $this->compiler->run($operation->request_snapshot, $request);
                    $receipt = $operation->result_snapshot ?? [];

                    if ($generator instanceof Loopling) {
                        $grant = $receipt['submit_approval'] ?? null;

                        if (is_array($grant) && (($grant['expires_at'] ?? 0) <= now()->timestamp
                            || ($grant['payload_hash'] ?? null) !== Snapshot::hash($payload))) {
                            if ($isReplay) {
                                throw new VideoGenerationUncertainException('Согласование истекло или запрос изменился. Сверьте результат первоначальной отправки.');
                            }

                            unset($receipt['submit_approval'], $receipt['frame_approved_at']);
                            $this->update->run($operation, GenerationOperationStatus::FRAME_REVIEW, ['result_snapshot' => $receipt, 'error_code' => 'frame_approval_stale']);

                            return;
                        }

                        if (! $isReplay) {
                            $rateLimit = $this->maximumLooplingRate($operation, is_array($grant) ? $grant : null);
                            $generator->verifyRate($request, $rateLimit);
                        }

                        $binding = Snapshot::hash([
                            'input' => $prompt->input_hash,
                            'frame' => $receipt['approved_frame_sha256'] ?? $receipt['image_media_id'] ?? null,
                            'scope' => $generator->credentialFingerprint(),
                            'request' => $request->toArray(),
                        ]);

                        if ($isReplay && (($receipt['loopling_binding'] ?? null) !== $binding
                            || (isset($receipt['submission_audio_inputs']) && (! is_array($receipt['submission_audio_inputs']) || Snapshot::hash($receipt['submission_audio_inputs']) !== Snapshot::hash($prepared->audioInputs)))
                            || (isset($receipt['opening_frame_sha256']) && $receipt['opening_frame_sha256'] !== $prepared->openingSha256)
                            || (isset($receipt['submission_payload']) && (! is_array($receipt['submission_payload']) || Snapshot::hash($receipt['submission_payload']) !== Snapshot::hash($payload))))) {
                            throw new VideoGenerationUncertainException('Изменились данные первоначальной отправки Loopling.');
                        }

                        $attempt = is_int($previous = $receipt['loopling_attempt'] ?? null) ? $previous + 1 : 1;
                        $receipt = [...$receipt, 'loopling_binding' => $binding, 'loopling_attempt' => $attempt, 'input_mode' => $request->mode->value,
                            ...($prepared->looplingInputs === [] ? [] : ['loopling_media_inputs' => $prepared->looplingInputs])];
                    }

                    $receipt['opening_frame_sha256'] = $prepared->openingSha256;
                    $receipt['submission_payload'] = $payload;
                    $receipt['submission_audio_inputs'] = $prepared->audioInputs;
                    $this->update->run($operation, GenerationOperationStatus::SUBMITTING, [
                        'provider' => $provider, 'model' => $model, 'result_snapshot' => $receipt,
                    ]);
                    $submittedId = $generator->generate($request);
                    $submittedProvider = $provider;
                    $submittedModel = $request->model;
                    $this->update->run($operation, GenerationOperationStatus::SUBMITTED, [
                        'external_id' => $submittedId,
                        'provider' => $provider,
                        'model' => $request->model,
                    ]);
                    CheckShotGenerationJob::dispatch($operation->id)->delay(now()->addMinute())->afterCommit();

                    return;
                } else {
                    $media = $this->download->run($operation);
                    $next = $this->update->run($operation, GenerationOperationStatus::SUCCEEDED, ['result_snapshot' => [...($operation->result_snapshot ?? []), 'video_media_id' => $media->id]]);
                }

                if ($next instanceof GenerationOperation && $next->status === GenerationOperationStatus::FRAME_REVIEW
                    && $operation->production_run_id === null && ($operation->request_snapshot['development_video_requested'] ?? false) === true) {
                    try {
                        $shot = $prompt->shot ?? throw new RuntimeException('The shot no longer exists.');
                        $series = $operation->request_snapshot['series_id'] ?? null;

                        if (! is_int($series)) {
                            throw new RuntimeException('The series identity is missing.');
                        }

                        $this->development->run($shot, $prompt->project_id, $series, $next->id);
                    } catch (ValidationException $exception) {
                        $this->update->run($next, GenerationOperationStatus::FRAME_REVIEW, [
                            'error_code' => mb_substr($exception->getMessage(), 0, 255),
                        ], expectedStatus: GenerationOperationStatus::FRAME_REVIEW);
                    }

                    return;
                }

                if ($next instanceof GenerationOperation && $next->status === GenerationOperationStatus::PLANNED) {
                    SubmitShotGenerationJob::dispatch($next->id)->afterCommit();
                }
            } catch (CodexBusyException) {
                $this->update->run($operation, GenerationOperationStatus::PLANNED, ['started_at' => null, 'error_code' => null]);
                SubmitShotGenerationJob::dispatch($operation->id)->delay(now()->addMinute())->afterCommit();
            } catch (VideoGenerationUncertainException $exception) {
                $retry = $attempt > 0 && $attempt < 3;
                $cause = $exception->getPrevious();
                $delay = $cause instanceof RequestException ? max(60, (int) $cause->response->header('Retry-After')) : 60;
                $this->update->run($operation, GenerationOperationStatus::SUBMISSION_UNKNOWN, [
                    'error_code' => $retry ? 'loopling_replay_pending' : $exception::class,
                    'next_check_at' => $retry ? now()->addSeconds($delay) : null,
                ]);

                if ($retry) {
                    SubmitShotGenerationJob::dispatch($operation->id)->delay(now()->addSeconds($delay))->afterCommit();
                }
            } catch (Throwable $exception) {
                if ($submittedId !== null && $exception instanceof UniqueConstraintViolationException) {
                    $this->update->run($operation, GenerationOperationStatus::SUBMISSION_UNKNOWN, ['error_code' => 'provider_receipt_conflict', 'next_check_at' => null]);

                    return;
                }

                if ($submittedId !== null) {
                    $this->update->run($operation, GenerationOperationStatus::SUBMITTED, [
                        'external_id' => $submittedId,
                        'provider' => $submittedProvider,
                        'model' => $submittedModel,
                        'error_code' => 'post_submission_delivery_interrupted',
                    ]);

                    return;
                }

                if ($attempt > 0 && $attempt < 3 && $exception instanceof RequestException && $exception->response->status() === 429) {
                    $nextCheck = now()->addSeconds(max(15, (int) $exception->response->header('Retry-After')));
                    $this->update->run($operation, GenerationOperationStatus::SUBMISSION_UNKNOWN, ['error_code' => 'loopling_replay_pending', 'next_check_at' => $nextCheck]);
                    SubmitShotGenerationJob::dispatch($operation->id)->delay($nextCheck)->afterCommit();

                    return;
                }

                if ($isReplay && $operation->stage === GenerationOperationStage::VIDEO) {
                    $this->update->run($operation, GenerationOperationStatus::SUBMISSION_UNKNOWN, ['error_code' => 'loopling_replay_unresolved']);

                    return;
                }

                $extendedLimit = $operation->result_snapshot['retry_limit'] ?? null;
                $limit = is_int($extendedLimit) ? max(3, $extendedLimit) : 3;
                $retryDownload = $operation->stage === GenerationOperationStage::DOWNLOAD && $operation->check_count < $limit;
                $attributes = [];
                $code = $exception instanceof DomainException && $exception->getMessage() === ReferenceImage::REJECTED
                    ? ReferenceImage::REJECTED
                    : $exception::class;

                if ($operation->stage === GenerationOperationStage::VIDEO && $exception instanceof RequestException) {
                    $summary = isset($provider) && $provider === VideoProvider::LOOPLING
                        ? (is_string($code = $exception->response->json('error.code')) ? $code : 'loopling_request_failed')
                        : InputRejection::providerError($exception->response);
                    $code = rtrim('HTTP ' . $exception->response->status() . ' ' . $summary);

                    if (isset($provider) && $provider === VideoProvider::SEEDANCE && $request instanceof VideoGenerationRequestData
                        && str_starts_with($summary, 'InputImageSensitiveContentDetected')) {
                        $rejected = ReferenceImage::rejectedHashes($request, InputRejection::indexes($summary));

                        if ($rejected !== []) {
                            $attributes['result_snapshot'] = [...($receipt ?? $operation->result_snapshot ?? []), 'rejected_image_hashes' => $rejected];
                        }
                    }
                }

                $this->update->run($operation, $retryDownload ? GenerationOperationStatus::PLANNED : GenerationOperationStatus::FAILED, [...$attributes, 'error_code' => $code]);

                if ($retryDownload) {
                    SubmitShotGenerationJob::dispatch($operation->id)->delay(now()->addMinute())->afterCommit();
                }
            }
        });
    }

    /** @param array<array-key, mixed>|null $grant */
    private function maximumLooplingRate(GenerationOperation $operation, ?array $grant): int
    {
        $rate = data_get($operation->request_snapshot, 'loopling_quote.rate_e4');

        if (! is_int($rate) || $rate < 0) {
            throw new RuntimeException('Отсутствует сохранённый тариф Loopling.');
        }

        if ($grant === null) {
            return $rate;
        }

        $seconds = data_get($operation->request_snapshot, 'loopling_quote.billable_seconds');
        $reserved = $grant['reserved_usd_cents'] ?? null;
        $limit = $grant['max_usd_cents'] ?? null;
        $reservedRate = $grant['reserved_rate_e4'] ?? $rate;

        if (! is_int($seconds) || $seconds < 1 || ! is_int($reserved) || $reserved < 0
            || ! is_int($limit) || $limit < 0 || ! is_int($reservedRate) || $reservedRate < 0) {
            throw new RuntimeException('Отсутствует согласованный бюджет Loopling.');
        }

        return min($rate, $reservedRate, intdiv(min($reserved, $limit) * 100, $seconds));
    }
}
