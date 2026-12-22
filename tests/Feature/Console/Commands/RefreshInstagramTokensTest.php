<?php

declare(strict_types=1);

use App\Enums\ChannelType;
use App\Models\Channel;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Tests\Support\consoleCommand;

function instagramRenewalChannel(int $days, string $token = 'old', bool $active = true, ChannelType $type = ChannelType::INSTAGRAM): Channel
{
    return Channel::factory()->create([
        'type' => $type,
        'is_active' => $active,
        'credentials' => [
            'access_token' => $token,
            'channel_id' => '321',
            'account_name' => 'studio',
            'granted_scopes' => ['instagram_business_basic'],
            'expires_at' => now()->addDays($days)->toIso8601String(),
        ],
    ]);
}

test('продлевает только подходящий токен и сохраняет права и аккаунт', function (): void {
    $channel = instagramRenewalChannel(30);
    instagramRenewalChannel(31);
    instagramRenewalChannel(2, active: false);
    instagramRenewalChannel(2, type: ChannelType::FACEBOOK);
    $original = $channel->credentials ?? [];
    $earliest = now()->addDays(60)->getTimestamp();
    Http::preventStrayRequests();
    Http::fake(['https://graph.instagram.com/refresh_access_token?*' => Http::response(['access_token' => 'renewed', 'expires_in' => 5184000])]);

    consoleCommand('instagram:refresh-tokens')->assertSuccessful();
    consoleCommand('instagram:refresh-tokens')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'GET'
        && $request['access_token'] === 'old' && $request['grant_type'] === 'ig_refresh_token');
    $channel->refresh();
    $credentials = $channel->credentials;
    $expiry = $credentials['expires_at'] ?? null;
    expect($credentials)
        ->toEqual(['access_token' => 'renewed', 'expires_at' => $expiry] + $original)
        ->and(is_string($expiry) ? Carbon::parse($expiry)->getTimestamp() : null)
        ->toBeBetween($earliest, now()->addDays(60)->getTimestamp())
        ->and($channel->getRawOriginal('credentials'))
        ->not->toContain('renewed');
});

test('сохраняет токен при ошибках и продолжает со следующим каналом', function (): void {
    $expired = instagramRenewalChannel(-1, 'expired');
    $refused = instagramRenewalChannel(5, 'revoked');
    $timeout = instagramRenewalChannel(4, 'timeout');
    $broken = instagramRenewalChannel(1, 'broken');
    $valid = instagramRenewalChannel(2, 'valid');
    Http::preventStrayRequests();
    Http::fake([
        '*access_token=revoked*' => Http::response(['error' => ['code' => 190]], 400),
        '*access_token=timeout*' => Http::failedConnection(),
        '*access_token=broken*' => Http::response(['access_token' => 'short']),
        '*access_token=valid*' => Http::response(['access_token' => 'renewed', 'expires_in' => 5183999]),
    ]);

    consoleCommand('instagram:refresh-tokens')
        ->expectsOutput("Instagram channel {$expired->id}: expired, reconnect required.")
        ->assertFailed();

    Http::assertSentCount(4);

    foreach ([$expired, $refused, $timeout, $broken] as $channel) {
        $original = $channel->credentials;
        $channel->refresh();
        expect($channel->credentials)->toEqual($original);
    }
    $valid->refresh();
    expect($valid->credentials['access_token'] ?? null)->toBe('renewed');
});

test('не перезаписывает новое подключение запоздалым ответом Instagram', function (): void {
    $channel = instagramRenewalChannel(10);
    Http::fake(static function () use ($channel) {
        $channel->update(['credentials' => ['access_token' => 'reconnected', 'channel_id' => '654']]);

        return Http::response(['access_token' => 'stale', 'expires_in' => 5184000]);
    });

    consoleCommand('instagram:refresh-tokens')->assertSuccessful();

    $channel->refresh();
    expect($channel->credentials)->toEqual(['access_token' => 'reconnected', 'channel_id' => '654']);
});
