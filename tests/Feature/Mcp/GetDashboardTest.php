<?php

declare(strict_types=1);

use App\Actions\Dashboard\GetPublicationAnalyticsAction;
use App\Data\MetricOriginData;
use App\Data\MetricPeriodData;
use App\Data\MetricTargetData;
use App\Enums\ChannelType;
use App\Enums\PublicationStatus;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetDashboard;
use App\Models\Channel;
use App\Models\OpusClip;
use App\Models\OpusSource;
use App\Models\Post;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\User;
use App\Repositories\PublicationObservationRepository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

test('статистика MCP совпадает с Dashboard и не открывает каталог других проектов', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $sibling = Project::factory()->create(['owner_id' => $owner->id]);
    $foreign = Project::factory()->create();
    $allowed = Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE, 'external_account' => 'private-account',
        'is_active' => true, 'credentials' => ['channel_id' => 'private-account', 'access_token' => 'fixture-secret']]);
    $allowed->projects()->attach($sibling);
    $private = Channel::factory()->for($sibling)->create(['type' => ChannelType::INSTAGRAM, 'external_account' => 'sibling']);
    $outside = Channel::factory()->for($foreign)->create(['type' => ChannelType::YOUTUBE, 'external_account' => 'other-owner']);

    foreach ([$project, $sibling, $foreign] as $index => $origin) {
        $clip = OpusClip::factory()->for(OpusSource::factory()->for($origin), 'source')->create();

        foreach ([7 => 100, 5 => 145, 4 => 142] as $days => $value) {
            $clip->latestMetrics()->create([
                'platform' => 'youtube', 'media_id' => 'abc1234567' . $index, 'observed_on' => now('UTC')->subDays($days)->toDateString(),
                'metrics' => ['views' => $value * ($index + 1), 'likes' => 0],
            ]);
        }

        if ($index < 2) {
            $mediaId = 'abc1234567' . $index;
            $target = new MetricTargetData($mediaId, 'Private title', [new MetricOriginData(OpusClip::class, $clip->id, $origin->id)]);
            expect(app(PublicationObservationRepository::class)->record($allowed, [$target], 'private-account', [['views' => 150 * ($index + 1)]]))->toBe(1);
        }
    }

    Http::fake();
    Bus::fake();
    config(['production.mcp_read_project_id' => $project->id]);
    $args = ['project_id' => $project->id];
    $from = now('UTC')->subDays(6)->toDateString();
    $to = now('UTC')->toDateString();

    foreach ([[], ['days' => 14], ['from' => $from, 'to' => $to, 'platform' => 'youtube', 'channel' => $allowed->id, 'metric' => 'likes'], ['days' => 30, 'exclude_channels' => [$allowed->id]]] as $filters) {
        $period = MetricPeriodData::validateAndCreate(['project' => $project->id, ...$filters]);
        $dashboard = app(GetPublicationAnalyticsAction::class)->run($owner, $period, includeProduction: true);
        PosterServer::tool(GetDashboard::class, [...$args, ...$filters])->assertExactStructuredContent([
            'project_id' => $project->id,
            'metric' => $period->metric->value,
            'platform' => $period->platform?->value,
            'channel' => $period->channel,
            'from' => array_key_first($dashboard->daily),
            'to' => $dashboard->to,
            'baseline' => $dashboard->from,
            'updated_at' => $dashboard->updatedAt,
            'change' => $dashboard->change,
            'summaries' => $dashboard->summaries,
            'totals' => $dashboard->totals,
            'daily' => $dashboard->daily,
            'coverage' => $dashboard->coverage,
            'publications_count' => count($dashboard->publications),
        ]);
    }

    PosterServer::tool(GetDashboard::class, $args)
        ->assertStructuredContentPaths(['publications_count' => 1, 'change' => 50, 'totals.views' => 150,
            'from' => $from, 'to' => $to, 'daily.' . $from => null, 'summaries.likes' => 0, 'summaries.shares' => null, 'coverage.0.id' => $allowed->id])
        ->assertStructuredContentCount(1, 'coverage')
        ->assertDontSee(['private-account', 'other-owner', 'sibling', 'Private title', 'fixture-secret']);

    foreach ([['project_id' => $sibling->id], ['project_id' => $foreign->id], ['channel' => $private->id], ['exclude_channels' => [$outside->id]]] as $selection) {
        PosterServer::tool(GetDashboard::class, [...$args, ...$selection])->assertHasErrors(['project_access_denied']);
    }

    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

test('MCP отклоняет подмену проекта, неизвестные фильтры и неверный период Dashboard', function (): void {
    config(['production.mcp_read_project_id' => 42]);

    foreach ([['project' => 1], ['owner_id' => 1], ['from' => '2026-01-01'],
        ['from' => '2020-01-02', 'to' => '2020-01-01'], ['from' => '2020-01-01', 'to' => '2500-01-01'], ['days' => 4], ['metric' => 'cost'], ['platform' => 'unknown'], ['exclude_channels' => [0]]] as $filters) {
        PosterServer::tool(GetDashboard::class, ['project_id' => 42, ...$filters])->assertHasErrors(['invalid_arguments']);
    }

    PosterServer::tool(GetDashboard::class, ['project_id' => 42])->assertHasErrors(['project_access_denied']);
});

test('пустой дашборд за две недели не выдаёт отсутствие измерений за нулевой прирост', function (): void {
    $project = Project::factory()->create();
    config(['production.mcp_read_project_id' => $project->id]);

    PosterServer::tool(GetDashboard::class, ['project_id' => $project->id, 'days' => 14])
        ->assertStructuredContentCount(14, 'daily')
        ->assertStructuredContentPaths(['publications_count' => 0, 'change' => null, 'updated_at' => null]);
});

test('MCP находит последнюю публикацию по квитанции и различает отсутствие замера и ноль', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $sibling = Project::factory()->create(['owner_id' => $owner->id]);
    $channel = Channel::factory()->for($project)->create(['type' => ChannelType::YOUTUBE, 'external_account' => 'private-account',
        'is_active' => true, 'credentials' => ['channel_id' => 'private-account', 'access_token' => 'fixture-secret']]);
    $channel->projects()->attach($sibling);
    $prompt = Prompt::factory()->for($project)->create();
    $at = now()->subDays(10)->startOfSecond();
    $receipt = PublicationRequest::query()->create([
        'created_by' => $owner->id, 'channel_id' => $channel->id, 'prompt_id' => $prompt->id,
        'status' => PublicationStatus::PUBLISHED, 'published_at' => $at, 'payload' => ['title' => 'Заголовок'],
    ]);
    $post = Post::factory()->for($prompt)->for($channel)->create(['created_at' => $at->copy()->subDays(2), 'publication_request_id' => $receipt->id]);
    $previous = Post::factory()->for($prompt)->for($channel)->create(['created_at' => $at->copy()->subDay()]);
    Post::factory()->for(Prompt::factory()->for($sibling))->for($channel)->create(['title' => 'Чужой проект']);
    config(['production.mcp_read_project_id' => $project->id]);
    $args = ['project_id' => $project->id, 'recent' => 1];

    PosterServer::tool(GetDashboard::class, $args)
        ->assertStructuredContentCount(1, 'recent_publications')
        ->assertStructuredContentPaths(['recent_publications.0.post_id' => $post->id, 'recent_publications.0.published_at' => $at->toIso8601String(),
            'recent_publications.0.views' => null, 'recent_publications.0.observed_on' => null]);
    $targets = [
        new MetricTargetData('abc12345678', 'Новое', [new MetricOriginData(Post::class, $post->id, $project->id)]),
        new MetricTargetData('abc12345679', 'Старое', [new MetricOriginData(Post::class, $previous->id, $project->id)]),
    ];
    app(PublicationObservationRepository::class)->record($channel, $targets, 'private-account', [['views' => 0, 'likes' => 5], ['views' => 234]]);
    PosterServer::tool(GetDashboard::class, [...$args, 'metric' => 'likes'])->assertStructuredContentPaths(['recent_publications.0.likes' => 5]);
    PosterServer::tool(GetDashboard::class, [...$args, 'from' => now('UTC')->subDays(12)->toDateString(), 'to' => now('UTC')->subDay()->toDateString()])
        ->assertStructuredContentPaths(['recent_publications.0.post_id' => $post->id, 'recent_publications.0.views' => null]);
    PosterServer::tool(GetDashboard::class, [...$args, 'recent' => 5])
        ->assertStructuredContentCount(2, 'recent_publications')
        ->assertStructuredContentPaths(['recent_publications.0.views' => 0, 'recent_publications.0.observed_on' => now('UTC')->toDateString(),
            'recent_publications.1.views' => 234, 'recent_publications.1.post_id' => $previous->id])
        ->assertDontSee(['Чужой проект', 'fixture-secret']);

    foreach ([['platform' => 'instagram'], ['exclude_channels' => [$channel->id]], ['from' => now('UTC')->subDay()->toDateString(), 'to' => now('UTC')->toDateString()]] as $filters) {
        PosterServer::tool(GetDashboard::class, [...$args, ...$filters])->assertStructuredContentCount(0, 'recent_publications');
    }

    foreach ([0, -1, '1', null] as $invalid) {
        PosterServer::tool(GetDashboard::class, [...$args, 'recent' => $invalid])->assertHasErrors(['invalid_arguments']);
    }
    PosterServer::tool(GetDashboard::class, ['recent' => 1])->assertHasErrors(['invalid_arguments']);
});

test('схема Dashboard подсказывает разрешённый проект и сохраняет обязательность параметра', function (): void {
    config(['production.mcp_read_project_id' => 42]);
    $schema = app(GetDashboard::class)->toArray();
    expect(data_get($schema, 'inputSchema.properties.project_id.default'))->toBe(42)
        ->and(data_get($schema, 'inputSchema.required'))->toContain('project_id');
});
