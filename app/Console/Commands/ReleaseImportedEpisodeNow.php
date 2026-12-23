<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Episodes\ReleaseImportedEpisodeNowAction;
use App\Repositories\UserRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

final class ReleaseImportedEpisodeNow extends Command
{
    protected $signature = 'publications:release-import-now {request} {series} {channel} {media} {sha256} {expected_slot : ISO 8601 with timezone} {owner}';

    protected $description = 'Make one exact, unsubmitted imported YouTube episode due now without replaying an external submission';

    public function handle(ReleaseImportedEpisodeNowAction $action, UserRepository $users): int
    {
        $slot = Carbon::parse((string) $this->argument('expected_slot'))->setTimezone(config()->string('app.timezone'));
        $now = $action->run(
            (int) $this->argument('request'),
            (int) $this->argument('series'),
            (int) $this->argument('channel'),
            (int) $this->argument('media'),
            (string) $this->argument('sha256'),
            $slot,
            $users->findOrFail((int) $this->argument('owner')),
        );
        $this->info('Release is due at ' . $now->toIso8601String() . '; existing scheduler will claim it.');

        return self::SUCCESS;
    }
}
