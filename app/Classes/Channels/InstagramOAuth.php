<?php

declare(strict_types=1);

namespace App\Classes\Channels;

use App\Models\Channel;
use App\Support\Integrations\Payload;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final readonly class InstagramOAuth
{
    /**
     * @param list<string> $requiredScopes
     * @return array<string, mixed>
     */
    public function exchange(Channel $channel, string $code, string $redirectUri, array $requiredScopes): array
    {
        $response = Http::asForm()->timeout(20)->post(config()->string('services.instagram.token_url'), [
            'client_id' => $channel->oauthClientId(),
            'client_secret' => $channel->oauthClientSecret(),
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);
        $this->checkResponse($channel, 'authorization_code', $response);
        $shortToken = Payload::string($response->json('data.0.access_token', $response->json('access_token')), 'access_token');
        $permissions = $response->json('data.0.permissions', $response->json('permissions'));
        $granted = is_string($permissions) ? explode(',', $permissions) : $permissions;

        if ($granted !== null && (! is_array($granted) || array_diff($requiredScopes, array_filter($granted, is_string(...))) !== [])) {
            throw new RuntimeException('Required permissions were not granted.');
        }

        $response = Http::timeout(20)->get(config()->string('services.instagram.graph_url') . '/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => $channel->oauthClientSecret(),
            'access_token' => $shortToken,
        ]);
        $this->checkResponse($channel, 'long_lived_token', $response);
        $token = Payload::string($response->json('access_token'), 'access_token');
        $profile = Http::withToken($token)->timeout(20)->get(config()->string('services.instagram.graph_url') . '/me', ['fields' => 'user_id,username']);
        $this->checkResponse($channel, 'profile', $profile);
        $id = $profile->json('data.0.user_id', $profile->json('user_id'));
        $id = is_int($id) ? (string) $id : $id;

        return [
            'access_token' => $token,
            'channel_id' => Payload::string($id, 'channel_id'),
            'account_name' => Payload::string($profile->json('data.0.username', $profile->json('username')), 'account_name'),
            'granted_scopes' => is_array($granted) ? array_values(array_filter($granted, is_string(...))) : null,
            'expires_at' => now()->addSeconds(TokenLifetime::seconds($response->json('expires_in'), 5184000))->toIso8601String(),
        ];
    }

    /** @return array{access_token: string, expires_at: string} */
    public function refresh(Channel $channel): array
    {
        $response = Http::withoutRedirecting()->timeout(20)->get(config()->string('services.instagram.graph_url') . '/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => Payload::string($channel->credentials['access_token'] ?? null, 'access_token'),
        ]);

        if (! $response->successful()) {
            $code = $response->json('error.code');
            Log::warning('Instagram token refresh rejected.', [
                'channel' => $channel->id,
                'status' => $response->status(),
                'provider_code' => is_int($code) ? $code : null,
            ]);

            throw new RuntimeException('Instagram token refresh rejected.');
        }

        $seconds = TokenLifetime::seconds($response->json('expires_in'), 0);

        if ($seconds <= 86400 || $seconds > 5184000) {
            throw new RuntimeException('Unexpected Instagram token lifetime.');
        }

        return [
            'access_token' => Payload::string($response->json('access_token'), 'access_token'),
            'expires_at' => now()->addSeconds($seconds)->toIso8601String(),
        ];
    }

    private function checkResponse(Channel $channel, string $stage, Response $response): void
    {
        if (! $response->failed()) {
            return;
        }

        $code = $response->json('error.code', $response->json('code'));
        $subcode = $response->json('error.error_subcode');

        Log::warning('Instagram OAuth request rejected.', [
            'channel' => $channel->id,
            'stage' => $stage,
            'status' => $response->status(),
            'provider_code' => is_int($code) ? $code : null,
            'provider_subcode' => is_int($subcode) ? $subcode : null,
        ]);

        $response->throw();
    }
}
