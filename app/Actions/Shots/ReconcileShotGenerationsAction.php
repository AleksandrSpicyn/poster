<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\CheckShotGenerationJob;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Tasks\Shots\GetGenerationOperationsForReconciliation;
use App\Tasks\Shots\UpdateGenerationOperation;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class ReconcileShotGenerationsAction
{
    public function __construct(private GetGenerationOperationsForReconciliation $operations, private UpdateGenerationOperation $update, private ReadableMediaFile $files) {}

    public function run(int $limit = 50): int
    {
        $operations = $this->operations->run($limit);

        foreach ($operations as $operation) {
            if ($operation->status === GenerationOperationStatus::SUBMITTING) {
                $image = $operation->prompt?->getFirstMedia(Prompt::SHOT_IMAGE);

                if ($operation->stage === GenerationOperationStage::IMAGE && $image !== null
                    && $this->imageIsReadable($image)) {
                    $next = $this->update->run(
                        $operation,
                        GenerationOperationStatus::SUCCEEDED,
                        ['result_snapshot' => ['image_media_id' => $image->id], 'error_code' => 'recovered_local_image_receipt'],
                    );

                    if ($next instanceof GenerationOperation) {
                        SubmitShotGenerationJob::dispatch($next->id)->afterCommit();
                    }

                    continue;
                }

                $this->update->run(
                    $operation,
                    $operation->stage === GenerationOperationStage::DOWNLOAD
                    ? GenerationOperationStatus::PLANNED : GenerationOperationStatus::SUBMISSION_UNKNOWN,
                    ['error_code' => $operation->stage === GenerationOperationStage::VIDEO
                        && isset($operation->result_snapshot['loopling_binding']) && ($operation->result_snapshot['loopling_attempt'] ?? 3) < 3
                        ? 'loopling_replay_pending' : 'worker_interrupted_after_claim'],
                    GenerationOperationStatus::SUBMITTING,
                );
            } elseif ($operation->status === GenerationOperationStatus::PLANNED || $operation->status === GenerationOperationStatus::SUBMISSION_UNKNOWN) {
                SubmitShotGenerationJob::dispatch($operation->id)->afterCommit();
            } else {
                CheckShotGenerationJob::dispatch($operation->id)->afterCommit();
            }
        }

        return $operations->count();
    }

    private function imageIsReadable(Media $media): bool
    {
        try {
            return $this->files->withPath($media, static function (string $path) use ($media): bool {
                $checksum = $media->getCustomProperty('checksum');

                return @getimagesize($path) !== false
                    && ($media->disk !== 's3' || (is_string($checksum) && hash_file('sha256', $path) === $checksum));
            }, 30_000_000);
        } catch (RuntimeException) {
            return false;
        }
    }
}
