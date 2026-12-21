<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Episodes\FinishEpisodePublicationAction;
use App\Tasks\Publications\LoadPublicationRequest;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FinishEpisodePublicationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    // Recover from a lost job or a manual queue clear without relying on a worker to unlock it.
    public int $uniqueFor = 86400;

    public function __construct(public readonly int $requestId) {}

    public function uniqueId(): string
    {
        return (string) $this->requestId;
    }

    public function handle(FinishEpisodePublicationAction $action, LoadPublicationRequest $load): void
    {
        $action->run($load->run($this->requestId));
    }
}
