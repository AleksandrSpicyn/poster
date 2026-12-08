<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\ChannelCredentials;
use App\Classes\Channels\FacebookOAuth;
use App\Enums\ChannelType;
use Database\Factories\ChannelFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Общий канал публикации: тип выбирает адаптер, credentials содержат его
 * OAuth/API-данные; один Prompt может породить Post в нескольких каналах.
 *
 * @property int|null $owner_id
 * @property int $id
 * @property string|null $external_account
 * @property string $name
 * @property ChannelType $type
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property array<array-key, mixed>|null $credentials
 * @property int|null $project_id Legacy owner; membership uses projects.
 * @property bool $is_active
 * @property-read Collection<int, Project> $projects
 * @property-read int|null $projects_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Post> $posts
 * @property-read int|null $posts_count
 * @property-read int|null $publication_requests_count
 * @property-read Collection<int, PublicationRequest> $publicationRequests
 * @property-read Project|null $project
 */
class Channel extends Model
{
    /** @use HasFactory<ChannelFactory> */
    use HasFactory;

    protected $fillable = [
        'external_account',
        'name',
        'type',
        'client_id',
        'client_secret',
        'credentials',
        'is_active',
    ];

    protected $hidden = ['client_secret', 'credentials'];

    protected $attributes = ['is_active' => true];

    protected $casts = [
        'is_active' => 'boolean',
        'type' => ChannelType::class,
        'credentials' => ChannelCredentials::class,
    ];

    public function metricAccount(): ?string
    {
        $account = $this->external_account ?? $this->credentials[$this->type === ChannelType::INSTAGRAM ? 'account_name' : 'channel_id'] ?? null;

        return is_string($account) ? $account : null;
    }

    /** @return list<string> */
    public function metricAccounts(): array
    {
        $accounts = [$this->metricAccount(), $this->credentials['channel_id'] ?? null];

        return array_values(array_unique(array_filter($accounts, is_string(...))));
    }

    public function canSendTiktokInboxVideo(): bool
    {
        return $this->external_account === null && $this->hasTiktokScope('video.upload');
    }

    public function canReceiveManualEpisode(): bool
    {
        if ($this->type !== ChannelType::FACEBOOK) {
            return $this->canReceiveProduction();
        }

        return $this->is_active && config()->boolean('services.facebook.manual_reels')
            && is_array($this->credentials['granted_scopes'] ?? null)
            && array_all(FacebookOAuth::SCOPES, fn(string $scope): bool => in_array($scope, $this->credentials['granted_scopes'], true))
            && filled($this->external_account) && $this->external_account === ($this->credentials['channel_id'] ?? null)
            && filled($this->credentials['access_token'] ?? null);
    }

    public function canReceiveProduction(): bool
    {
        return $this->is_active && match ($this->type) {
            ChannelType::YOUTUBE, ChannelType::INSTAGRAM => filled($this->credentials['access_token'] ?? null),
            ChannelType::TIKTOK => ! $this->isTiktokSandbox() && $this->canSendTiktokInboxVideo(),
            ChannelType::FACEBOOK, ChannelType::VK => false,
        };
    }

    public function canDirectPostTiktok(): bool
    {
        return $this->external_account === null && $this->allowsTiktokDirectPost() && $this->hasTiktokScope('video.publish');
    }

    public function allowsTiktokDirectPost(): bool
    {
        return $this->isTiktokSandbox() || config()->boolean('services.tiktok.direct_post');
    }

    public function isTiktokSandbox(): bool
    {
        return $this->type === ChannelType::TIKTOK && filled($this->client_id)
            && $this->client_id === config('services.tiktok.sandbox_client_id')
            && $this->client_id !== config('services.tiktok.client_id');
    }

    public function canVerifyPublication(): bool
    {
        if ($this->type === ChannelType::FACEBOOK) {
            return filled($this->external_account) && $this->external_account === ($this->credentials['channel_id'] ?? null)
                && filled($this->credentials['access_token'] ?? null);
        }

        return $this->is_active && match ($this->type) {
            ChannelType::TIKTOK => $this->hasTiktokScope('video.list'),
            ChannelType::INSTAGRAM, ChannelType::YOUTUBE => filled($this->credentials['access_token'] ?? null),
            ChannelType::VK => false,
        };
    }

    public function hasTiktokScope(string $permission): bool
    {
        if (! $this->is_active || $this->type !== ChannelType::TIKTOK) {
            return false;
        }

        $credentials = $this->credentials;
        $scope = $credentials['scope'] ?? null;

        return filled($credentials['access_token'] ?? null) && is_string($scope) && in_array($permission, explode(',', $scope), true);
    }

    public function oauthClientId(): ?string
    {
        return $this->oauthSetting('client_id', $this->client_id);
    }

    public function oauthClientSecret(): ?string
    {
        if ($this->isTiktokSandbox()) {
            $secret = config('services.tiktok.sandbox_client_secret');

            return is_string($secret) && filled($secret) ? $secret : null;
        }

        return $this->oauthSetting('client_secret', $this->client_secret);
    }

    private function oauthSetting(string $key, ?string $override): ?string
    {
        if ($this->client_id !== null || $this->client_secret !== null || ! in_array($this->type, ChannelType::oauthProviders(), true)) {
            return $override;
        }

        $value = config('services.' . $this->type->value . '.' . $key);

        return is_string($value) ? $value : null;
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    /** @return HasMany<PublicationRequest, $this> */
    public function publicationRequests(): HasMany
    {
        return $this->hasMany(PublicationRequest::class);
    }

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }
}
