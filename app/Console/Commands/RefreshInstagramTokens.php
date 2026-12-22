<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Classes\Channels\InstagramOAuth;
use App\Repositories\ChannelRepository;
use App\Support\Integrations\Payload;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

final class RefreshInstagramTokens extends Command
{
    protected $signature = 'instagram:refresh-tokens';

    protected $description = 'Renew active Instagram Login tokens during the last 30 days of their lifetime';

    public function handle(ChannelRepository $channels, InstagramOAuth $instagram): int
    {
        $status = self::SUCCESS;
        $now = CarbonImmutable::now();

        foreach ($channels->connectedInstagramChannels() as $channel) {
            try {
                $expiry = CarbonImmutable::parse(Payload::string($channel->credentials['expires_at'] ?? null, 'expires_at'));

                if ($expiry->isAfter($now->addDays(30))) {
                    continue;
                }

                if ($expiry->lessThanOrEqualTo($now)) {
                    $this->error("Instagram channel {$channel->id}: expired, reconnect required.");
                    Log::warning('Instagram token expired, reconnect required.', ['channel' => $channel->id]);
                    $status = self::FAILURE;

                    continue;
                }

                $renewed = $instagram->refresh($channel);

                if (! CarbonImmutable::parse($renewed['expires_at'])->isAfter($expiry)) {
                    throw new RuntimeException('Instagram token lifetime was not extended.');
                }

                if ($channels->saveInstagramToken($channel, $renewed)) {
                    $this->info("Instagram channel {$channel->id}: token renewed.");
                }
            } catch (ConnectionException|InvalidArgumentException|RuntimeException $error) {
                Log::warning('Instagram token renewal failed.', ['channel' => $channel->id, 'exception' => $error::class]);
                $this->error("Instagram channel {$channel->id}: token renewal failed.");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
