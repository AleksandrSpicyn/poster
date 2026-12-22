<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Classes\Billing\LooplingQuote;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CreateShotGeneration;
use App\Tasks\Users\RefreshUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

readonly class RequestShotGenerationAction
{
    public function __construct(private AssertShotGenerationContext $context, private PrepareShotGenerationInputSubAction $prepare, private CreateShotGeneration $create, private RefreshUser $refreshUser, private SubmitDevelopmentVideoAction $development) {}

    public function run(Shot $shot, User $actor, ?int $sourcePromptId = null, ?string $requestKey = null, bool $newTake = false, ?int $animaticId = null, ?int $maxUsdCents = null, bool $launchVideo = false): Prompt
    {
        Gate::forUser($this->refreshUser->run($actor))->authorize('manageSeries', $shot);

        if ($requestKey !== null && (strlen($requestKey) > 100 || trim($requestKey) === '')) {
            throw ValidationException::withMessages(['generation' => 'A valid request key is required.']);
        }

        $shot = $this->context->run($shot);
        $snapshot = $this->prepare->run($shot, $actor, $sourcePromptId, $animaticId);

        $loopling = data_get($snapshot, 'video.provider') === VideoProvider::LOOPLING->value;

        if ($maxUsdCents !== null || ($launchVideo && $loopling)) {
            $quote = LooplingQuote::withinSnapshot($snapshot);

            if ($maxUsdCents === null || $quote === null || $quote['estimated_cents'] > $maxUsdCents) {
                throw ValidationException::withMessages(['max_usd_cents' => 'Стоимость изменилась. Обновите страницу перед запуском.']);
            }
        }

        $series = $shot->scene?->episodeRevision?->episode?->series;

        if ($series instanceof Series && $loopling
            && $this->development->allows($series->project_id, $series->id, $actor->id)) {
            $snapshot['development_video_requested'] = true;
            $direction = $snapshot['direction'] ?? [];
            $snapshot['direction'] = [...(is_array($direction) ? $direction : []), 'review_frame' => true];
        } elseif ($launchVideo && is_array($snapshot['direction'] ?? null)) {
            $snapshot['direction']['review_frame'] = false;
        }

        $prompt = $this->create->run($shot, $snapshot, $requestKey, $newTake);
        $operation = $prompt->generationOperations->first(fn($operation): bool => $operation->stage === GenerationOperationStage::IMAGE && $operation->status === GenerationOperationStatus::PLANNED);

        if ($operation !== null) {
            SubmitShotGenerationJob::dispatch($operation->id)->afterCommit();
        }

        return $prompt;
    }
}
