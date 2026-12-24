<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Data\Publications\PreparedPublicationData;
use App\Data\PublicationSubmissionData;
use App\Enums\PublicationStatus;
use App\Exceptions\FacebookRateLimitException;
use App\Exceptions\PublicationRejectedException;
use App\Exceptions\YoutubePublicationException;
use App\Jobs\FinishEpisodePublicationJob;
use App\Models\PublicationRequest;
use App\Repositories\PublicationRequestRepository;
use App\Tasks\Publications\ClaimPublication;
use App\Tasks\Publications\PrepareEpisodePublication;
use App\Tasks\Publications\StartPublication;
use App\Tasks\Publications\UpdatePublicationState;
use Throwable;

readonly class SubmitEpisodePublicationAction
{
    public function __construct(
        private ClaimPublication $claim,
        private PublicationRequestRepository $requests,
        private PrepareEpisodePublication $prepare,
        private StartPublication $send,
        private UpdatePublicationState $update,
    ) {}

    public function run(PublicationRequest $request): void
    {
        if (! $this->claim->run($request)) {
            return;
        }

        try {
            $result = $this->prepare->withPrepared($request, fn(PreparedPublicationData $context): PublicationSubmissionData => $this->send->run($context->channel, $context->video));

            if ($result->containerId !== null) {
                if ($this->update->run($request, PublicationStatus::SUBMITTING, PublicationStatus::PROCESSING, $result->containerId)) {
                    FinishEpisodePublicationJob::dispatch($request->id)->delay(now()->addMinutes(5))->afterCommit();
                }

                return;
            }

            if (! $result->accepted) {
                $this->update->run($request, PublicationStatus::SUBMITTING, PublicationStatus::SUBMISSION_UNKNOWN, error: 'The provider did not confirm publication. Verify its outcome before trying again.');
            }
        } catch (FacebookRateLimitException $exception) {
            $this->requests->deferFacebookRequest($request, PublicationStatus::SUBMITTING, $exception->retryAt);
        } catch (YoutubePublicationException $exception) {
            $status = $exception->definitiveQuotaRejection ? PublicationStatus::FAILED : PublicationStatus::SUBMISSION_UNKNOWN;
            $this->update->run($request, PublicationStatus::SUBMITTING, $status, error: $exception->getMessage());
        } catch (PublicationRejectedException $exception) {
            $this->update->run($request, PublicationStatus::SUBMITTING, PublicationStatus::FAILED, error: $exception->getMessage());
        } catch (Throwable $exception) {
            $this->update->run($request, PublicationStatus::SUBMITTING, PublicationStatus::SUBMISSION_UNKNOWN, error: 'The publication outcome is unknown. Inspect the provider receipt before any retry.');
            report($exception);
        }
    }
}
