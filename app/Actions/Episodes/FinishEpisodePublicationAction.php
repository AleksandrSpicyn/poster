<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Data\Publications\PreparedPublicationData;
use App\Enums\PublicationStatus;
use App\Exceptions\FacebookRateLimitException;
use App\Exceptions\PublicationProcessingException;
use App\Exceptions\PublicationRejectedException;
use App\Models\PublicationRequest;
use App\Repositories\PublicationRequestRepository;
use App\Tasks\Publications\ClaimPublication;
use App\Tasks\Publications\FinishPublication;
use App\Tasks\Publications\PrepareEpisodePublication;
use App\Tasks\Publications\UpdatePublicationState;
use Throwable;

readonly class FinishEpisodePublicationAction
{
    public function __construct(
        private ClaimPublication $claim,
        private PublicationRequestRepository $requests,
        private PrepareEpisodePublication $prepare,
        private FinishPublication $publish,
        private UpdatePublicationState $update,
    ) {}

    public function run(PublicationRequest $request): void
    {
        if (! $this->claim->run($request, container: true)) {
            return;
        }

        try {
            $this->prepare->withPrepared($request, function (PreparedPublicationData $context): void {
                $this->publish->run($context->channel, $context->video, $context->request->container_id ?? '');
            });
        } catch (PublicationProcessingException $exception) {
            $this->update->run($request, PublicationStatus::PUBLISHING_CONTAINER, $exception->inbox ? PublicationStatus::INBOX : PublicationStatus::PROCESSING, error: $exception->getMessage());
        } catch (FacebookRateLimitException $exception) {
            $this->requests->deferFacebookRequest($request, PublicationStatus::PUBLISHING_CONTAINER, $exception->retryAt);
        } catch (PublicationRejectedException $exception) {
            $this->update->run($request, PublicationStatus::PUBLISHING_CONTAINER, PublicationStatus::FAILED, error: $exception->getMessage());
        } catch (Throwable $exception) {
            $this->update->run($request, PublicationStatus::PUBLISHING_CONTAINER, PublicationStatus::SUBMISSION_UNKNOWN, error: 'Publishing the prepared container was not confirmed. Verify its outcome before retrying.');
            report($exception);
        }
    }
}
