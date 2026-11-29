<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Dashboard\CollectPublicationMetricsAction;
use App\Enums\ChannelType;
use App\Enums\MetricCollectionStatus;
use App\Models\User;
use App\Repositories\PublicationObservationRepository;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;

class CollectPublicationMetrics extends Command
{
    protected $signature = 'publications:metrics';

    protected $description = 'Record daily metrics for published Poster videos using their own channel authorizations';

    public function handle(PublicationObservationRepository $observations, CollectPublicationMetricsAction $action): int
    {
        $status = self::SUCCESS;

        foreach ($observations->channels() as $channel) {
            $owner = $channel->owner;

            if (! $owner instanceof User) {
                continue;
            }

            try {
                $count = $action->run($owner, $channel);
                $this->info("Channel {$channel->id}: $count observations.");
            } catch (ConnectionException|RequestException|RuntimeException $exception) {
                $providerStatus = $exception instanceof RequestException ? $exception->response->status() : null;
                $graphCode = $channel->type === ChannelType::FACEBOOK && $exception instanceof RequestException
                    ? $exception->response->json('error.code') : null;
                $observations->mark($channel, match (true) {
                    in_array($graphCode, [4, 17, 32, 613, 80001], true), $providerStatus === 429 => MetricCollectionStatus::RATE_LIMITED,
                    in_array($graphCode, [10, 190, 200, 283], true), in_array($providerStatus, [401, 403], true) => MetricCollectionStatus::NO_PERMISSION,
                    default => MetricCollectionStatus::TEMPORARY_ERROR,
                });
                $status = self::FAILURE;
                $this->error("Channel {$channel->id}: could not collect metrics. Check authorization and provider availability.");
            }
        }

        return $status;
    }
}
