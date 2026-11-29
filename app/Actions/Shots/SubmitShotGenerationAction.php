<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Generators\VideoGenerator\Seedance\InputRejection;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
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
use App\Tasks\Shots\DownloadShotVideo;
use App\Tasks\Shots\RenderShotImage;
use App\Tasks\Shots\UpdateGenerationOperation;
use DomainException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

readonly class SubmitShotGenerationAction
{
    public function __construct(
        private ClaimGenerationOperation $claim,
        private AssertShotGenerationContext $context,
        private RenderShotImage $image,
        private BuildShotVideoRequest $request,
        private VideoGeneratorFactory $generators,
        private DownloadShotVideo $download,
        private UpdateGenerationOperation $update,
    ) {}

    public function run(int $operationId): void
    {
        Cache::lock('shot-operation:' . $operationId, 510)->get(function () use ($operationId): void {
            $operation = $this->claim->run($operationId);

            if (! $operation instanceof GenerationOperation) {
                return;
            }

            $request = null;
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
                    $request = $this->request->run($operation, $capabilities);
                    $capabilities->assertSupports($request);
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

                if ($next instanceof GenerationOperation && $next->status === GenerationOperationStatus::PLANNED) {
                    SubmitShotGenerationJob::dispatch($next->id)->afterCommit();
                }
            } catch (CodexBusyException) {
                $this->update->run($operation, GenerationOperationStatus::PLANNED, ['started_at' => null, 'error_code' => null]);
                SubmitShotGenerationJob::dispatch($operation->id)->delay(now()->addMinute())->afterCommit();
            } catch (VideoGenerationUncertainException $exception) {
                $this->update->run($operation, GenerationOperationStatus::SUBMISSION_UNKNOWN, ['error_code' => $exception::class]);
            } catch (Throwable $exception) {
                if ($submittedId !== null) {
                    $this->update->run($operation, GenerationOperationStatus::SUBMITTED, [
                        'external_id' => $submittedId,
                        'provider' => $submittedProvider,
                        'model' => $submittedModel,
                        'error_code' => 'post_submission_delivery_interrupted',
                    ]);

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
                    $summary = InputRejection::providerError($exception->response);
                    $code = rtrim('HTTP ' . $exception->response->status() . ' ' . $summary);

                    if (isset($provider) && $provider === VideoProvider::SEEDANCE && $request instanceof VideoGenerationRequestData
                        && str_starts_with($summary, 'InputImageSensitiveContentDetected')) {
                        $rejected = ReferenceImage::rejectedHashes($request, InputRejection::indexes($summary));

                        if ($rejected !== []) {
                            $attributes['result_snapshot'] = [...($operation->result_snapshot ?? []), 'rejected_image_hashes' => $rejected];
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
}
