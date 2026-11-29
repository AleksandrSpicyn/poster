<?php

declare(strict_types=1);

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\ClippingAccountMapping;
use App\Models\ClippingConnection;
use App\Models\ClippingSyncRun;
use App\Models\OpusClip;
use App\Models\OpusSource;
use App\Models\Post;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationObservation;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\get;
use function Tests\Support\consoleCommand;

test('объединяет собственный ролик и импорт по подтверждённому аккаунту и media ID', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $channel = Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE,
        'credentials' => ['channel_id' => 'UC-studio', 'access_token' => 'fake', 'created' => now()->timestamp, 'expires_in' => 3600]]);
    Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE, 'external_account' => 'UC-studio']);
    $prompt = Prompt::factory()->for($project)->create();
    Post::factory()->for($prompt)->for($channel)->create(['url' => 'https://youtu.be/abcdefghijk']);
    Post::factory()->for($prompt)->for($channel)->create(['url' => 'https://youtu.be/other012345']);
    $connection = ClippingConnection::factory()->create(['owner_id' => $owner->id]);
    ClippingAccountMapping::query()->create(['clipping_connection_id' => $connection->id, 'provider_account_id' => 'profile',
        'platform' => 'youtube', 'external_id' => 'UC-studio', 'channel_id' => $channel->id]);
    $clip = OpusClip::factory()->for(OpusSource::factory()->for($project)->state(['clipping_connection_id' => $connection->id]), 'source')
        ->create(['publications' => [['platform' => 'youtube', 'url' => 'https://www.youtube.com/shorts/abcdefghijk']]]);

    $run = ClippingSyncRun::query()->create(['opus_source_id' => $clip->opus_source_id, 'completed_at' => now()]);
    $clip->latestMetrics()->create(['platform' => 'youtube', 'media_id' => 'abcdefghijk', 'observed_on' => now('UTC')->toDateString(), 'metrics' => ['views' => 77]]);
    Http::fake(['*/youtube/v3/videos*' => Http::response(['items' => [
        ['id' => 'abcdefghijk', 'snippet' => ['channelId' => 'UC-studio'], 'statistics' => ['viewCount' => '77', 'likeCount' => '0']],
        ['id' => 'other012345', 'snippet' => ['channelId' => 'another'], 'statistics' => ['viewCount' => '50']],
    ]])]);

    consoleCommand('publications:metrics')->assertSuccessful();
    consoleCommand('publications:metrics')->assertSuccessful();

    assertDatabaseCount('clipping_sync_observations', 1);
    assertDatabaseHas('clipping_sync_observations', ['clipping_sync_run_id' => $run->id, 'opus_source_id' => $clip->opus_source_id]);
    assertDatabaseCount('publication_observations', 1);
    assertDatabaseCount('publication_metric_origins', 2);
    $observation = PublicationObservation::query()->sole();
    expect($observation->metrics)->toEqual(['views' => 77, 'likes' => 0])
        ->and($observation->opus_clip_id)->toBe($clip->id)
        ->and($observation->post_id)->not->toBeNull();
    actingAs($owner);
    get(route('dashboard'))->assertInertia(fn(Assert $page): Assert => $page->has('analytics.publications', 1)
        ->where('analytics.publications.0.url', 'https://youtu.be/abcdefghijk')
        ->where('analytics.publications.0.snapshots.' . now('UTC')->toDateString(), 77));
    get(route('dashboard.analytics', ['project' => $project->id]))->assertInertia(fn(Assert $page): Assert => $page->has('analytics.publications', 1));
    get(route('dashboard.analytics', ['project' => $project->id, 'channel' => $channel->id]))
        ->assertInertia(fn(Assert $page): Assert => $page->has('analytics.publications', 1)
            ->where('analytics.channelReport.observations.' . now('UTC')->toDateString(), 77));
    actingAs(User::factory()->create());
    get(route('dashboard.analytics', ['project' => $project->id]))->assertInertia(fn(Assert $page): Assert => $page->has('analytics.publications', 0)->has('analytics.projects', 0));
    get(route('dashboard'))->assertInertia(fn(Assert $page): Assert => $page->has('analytics.publications', 0));
    Http::assertSentCount(2);
});

test('продолжает сбор после таймаута и пропускает канал без video.list', function (): void {
    $project = Project::factory()->create();
    $prompt = Prompt::factory()->for($project)->create();
    $youtube = Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE,
        'credentials' => ['channel_id' => 'yt', 'access_token' => 'fake', 'created' => now()->timestamp, 'expires_in' => 3600]]);
    Post::factory()->for($prompt)->for($youtube)->create(['url' => 'https://youtu.be/abcdefghijk']);
    $instagram = Channel::factory()->for($project)->create(['type' => ChannelType::INSTAGRAM,
        'credentials' => ['channel_id' => '123', 'username' => 'studio', 'access_token' => 'fake']]);
    Post::factory()->for($prompt)->for($instagram)->create(['url' => 'https://www.instagram.com/reel/sunset/']);
    $tiktok = Channel::factory()->for($project)->create(['type' => ChannelType::TIKTOK,
        'credentials' => ['channel_id' => 'tt', 'scope' => 'video.upload', 'access_token' => 'fake']]);
    Post::factory()->for($prompt)->for($tiktok)->create(['url' => 'https://www.tiktok.com/@studio/video/123']);
    Http::fake([
        '*/youtube/v3/videos*' => Http::failedConnection(),
        '*/321/insights*' => Http::response(['error' => ['code' => 10]], 403),
        '*/123/media*' => Http::response(['data' => [['id' => '321', 'permalink' => 'https://www.instagram.com/reel/sunset/', 'like_count' => 0, 'comments_count' => 2]]]),
    ]);

    consoleCommand('publications:metrics')->assertFailed();

    expect(PublicationObservation::query()->sole()->metrics)->toEqual(['likes' => 0, 'comments' => 2]);
    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $youtube->id, 'status' => 'temporary_error']);
    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $tiktok->id, 'status' => 'no_permission']);
    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $instagram->id, 'status' => 'collected']);
});

test('фиксирует ограничение платформы отдельно от временных ошибок', function (): void {
    $project = Project::factory()->create();
    $channel = Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE,
        'credentials' => ['channel_id' => 'studio', 'access_token' => 'fake', 'created' => now()->timestamp, 'expires_in' => 3600]]);
    $prompt = Prompt::factory()->for($project)->create();
    Post::factory()->for($prompt)->for($channel)->create(['url' => 'https://youtu.be/abcdefghijk']);
    Http::fake(['*/youtube/v3/videos*' => Http::response([], 429)]);

    consoleCommand('publications:metrics')->assertFailed();

    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $channel->id, 'status' => 'rate_limited']);
    assertDatabaseCount('clipping_sync_observations', 0);
});

test('сохраняет дневную статистику Reels выбранной страницы Facebook', function (): void {
    $project = Project::factory()->create();
    $channel = Channel::factory()->for($project)->create([
        'type' => ChannelType::FACEBOOK,
        'external_account' => '42',
        'credentials' => ['channel_id' => '42', 'access_token' => 'page-token', 'granted_scopes' => ['read_insights']],
    ]);
    $prompt = Prompt::factory()->for($project)->create();
    $post = Post::factory()->for($prompt)->for($channel)->create(['external_id' => '123', 'url' => null]);
    Post::factory()->for($prompt)->for($channel)->create(['url' => 'https://www.facebook.com/reel/124/']);
    Http::preventStrayRequests();
    Http::fake([
        '*/123?*' => Http::response(['id' => '123', 'from' => ['id' => '42'], 'likes' => ['summary' => ['total_count' => 0]]]),
        '*/124?*' => Http::response(['id' => '124', 'from' => ['id' => '99']]),
        '*/123/video_insights?*' => Http::response(['data' => [
            ['name' => 'fb_reels_total_plays', 'values' => [['value' => 27]]],
            ['name' => 'post_video_social_actions', 'values' => [['value' => ['SHARE' => 3, 'COMMENT' => 2]]]],
            ['name' => 'post_video_avg_time_watched', 'values' => [['value' => 4500]]],
            ['name' => 'post_video_view_time', 'values' => [['value' => 90000]]],
        ]]),
    ]);

    consoleCommand('publications:metrics')->assertSuccessful();
    consoleCommand('publications:metrics')->assertSuccessful();

    $observation = PublicationObservation::query()->sole();
    expect($observation->post_id)->toBe($post->id)
        ->and($observation->metrics)->toEqual([
            'views' => 27, 'likes' => 0, 'comments' => 2, 'shares' => 3,
            'averageViewDuration' => 4.5, 'estimatedMinutesWatched' => 1.5,
        ]);
    assertDatabaseHas('publication_metric_identities', ['platform' => 'facebook', 'account' => '42', 'media_id' => '123']);
    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $channel->id, 'status' => 'collected']);
    actingAs($project->owner()->firstOrFail());
    get(route('dashboard.analytics', ['platform' => 'facebook', 'channel' => $channel->id]))
        ->assertInertia(fn(Assert $page): Assert => $page->where('analytics.publications.0.snapshots.' . now('UTC')->toDateString(), 27));
    Http::assertSent(fn(Request $request): bool => str_contains($request->url(), '/123/video_insights?')
        && $request['metric'] === 'fb_reels_total_plays,post_video_avg_time_watched,post_video_view_time,post_video_social_actions');
    Http::assertSentCount(6);
});

test('читает доступные счётчики Facebook со старыми правами страницы', function (): void {
    $project = Project::factory()->create();
    $channel = Channel::factory()->for($project)->create(['type' => ChannelType::FACEBOOK,
        'credentials' => ['channel_id' => '42', 'access_token' => 'page-token', 'granted_scopes' => ['pages_read_engagement']]]);
    Post::factory()->for(Prompt::factory()->for($project))->for($channel)->create(['url' => 'https://www.facebook.com/reel/123/']);
    Http::fake(['*/123?*' => Http::response(['id' => '123', 'from' => ['id' => '42'], 'comments' => ['summary' => ['total_count' => 0]]])]);

    consoleCommand('publications:metrics')->assertSuccessful();

    expect(PublicationObservation::query()->sole()->metrics)->toBe(['comments' => 0]);
    Http::assertSentCount(1);
});

test('сохраняет базовые метрики при отказе Facebook Insights', function (int $code, string $status): void {
    $project = Project::factory()->create();
    $channel = Channel::factory()->for($project)->create([
        'type' => ChannelType::FACEBOOK,
        'credentials' => ['channel_id' => '42', 'access_token' => 'token', 'granted_scopes' => ['read_insights']],
    ]);
    Post::factory()->for(Prompt::factory()->for($project))->for($channel)->create(['external_id' => '123']);
    Http::fake([
        '*/123?*' => Http::response(['id' => '123', 'from' => ['id' => '42'], 'likes' => ['summary' => ['total_count' => 5]]]),
        '*/123/video_insights?*' => Http::response(['error' => ['code' => $code]], 400),
    ]);

    consoleCommand('publications:metrics')->assertFailed();

    expect(PublicationObservation::query()->sole()->metrics)->toBe(['likes' => 5]);
    assertDatabaseHas('channel_metric_syncs', ['channel_id' => $channel->id, 'status' => $status]);
})->with([[200, 'no_permission'], [80001, 'rate_limited']]);
