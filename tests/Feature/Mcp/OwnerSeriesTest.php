<?php

declare(strict_types=1);

use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetAsset;
use App\Mcp\Tools\GetDashboard;
use App\Mcp\Tools\GetEpisode;
use App\Mcp\Tools\GetShot;
use App\Mcp\Tools\GetUnknownOutcomes;
use App\Mcp\Tools\ListAssets;
use App\Mcp\Tools\ListEpisodes;
use App\Mcp\Tools\ListSeries;
use App\Mcp\Tools\SubmitGeneration;
use App\Mcp\Tools\UpdateShotDraft;
use App\Models\Channel;
use App\Models\EpisodeAssembly;
use App\Models\Post;
use App\Models\Project;
use App\Models\Series;

use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('все сериалы владельца доступны для чтения без расширения доступа к записи', function (): void {
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    $anchor = Project::factory()->create(['owner_id' => $project->owner_id]);
    $foreign = Series::factory()->create();
    config(['production.mcp_read_project_id' => $anchor->id, 'production.mcp_draft_enabled' => true, 'production.mcp_submit_enabled' => true]);

    $args = ['project_id' => $project->id, 'series_id' => $series->id];
    $shot = [...$args, 'shot_id' => $ctx['shot']->id];
    $all = ['project_id' => $anchor->id, 'all_projects' => true];

    PosterServer::tool(ListSeries::class, ['project_id' => $anchor->id])->assertStructuredContentCount(0, 'series');
    PosterServer::tool(ListSeries::class, $all)
        ->assertStructuredContentCount(1, 'series')
        ->assertStructuredContentPaths(['series.0.id' => $series->id, 'series.0.project_id' => $project->id]);
    PosterServer::tool(ListSeries::class, [...$all, 'after_id' => $series->id])->assertStructuredContentCount(0, 'series');
    PosterServer::tool(ListSeries::class, [...$all, 'project_id' => $foreign->project_id])->assertHasErrors(['project_access_denied']);
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($character);
    PosterServer::tool(ListAssets::class, $args)
        ->assertStructuredContentPaths(['assets.0.id' => $portrait->id, 'assets.0.character_revision_id' => $character->id]);
    PosterServer::tool(ListAssets::class, ['project_id' => $foreign->project_id, 'series_id' => $foreign->id])->assertHasErrors(['project_access_denied']);
    PosterServer::tool(ListAssets::class, [...$args, 'series_id' => $foreign->id])->assertStructuredContentCount(0, 'assets');
    PosterServer::tool(GetAsset::class, [...$args, 'asset_id' => $portrait->id])->assertStructuredContentPath('asset.id', $portrait->id);
    PosterServer::tool(GetAsset::class, ['project_id' => $foreign->project_id, 'series_id' => $foreign->id, 'asset_id' => $portrait->id])->assertHasErrors(['project_access_denied']);
    PosterServer::tool(ListEpisodes::class, $args)->assertStructuredContentPath('episodes.0.episode_id', $ctx['episode']->id);
    PosterServer::tool(GetEpisode::class, [...$args, 'episode_id' => $ctx['episode']->id])->assertOk();
    PosterServer::tool(GetShot::class, $shot)->assertStructuredContentPath('shot_id', $ctx['shot']->id);
    PosterServer::tool(UpdateShotDraft::class, $shot)->assertHasErrors(['project_access_denied']);
    PosterServer::tool(SubmitGeneration::class, $shot)->assertHasErrors(['project_access_denied']);
    PosterServer::tool(GetUnknownOutcomes::class, $args)->assertHasErrors(['project_access_denied']);

    config(['production.mcp_read_project_id' => null]);
    PosterServer::tool(ListAssets::class, $args)->assertHasErrors(['project_access_denied']);
    PosterServer::tool(ListSeries::class, $all)->assertHasErrors(['project_access_denied']);
    PosterServer::tool(GetShot::class, $shot)->assertHasErrors(['project_access_denied']);
});

test('публикации сериала другого проекта владельца содержат связь с эпизодом по монтажу', function (): void {
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    $anchor = Project::factory()->create(['owner_id' => $project->owner_id]);
    $foreign = Series::factory()->create();
    $channel = Channel::factory()->for($project)->create();
    $assembly = EpisodeAssembly::factory()->for($ctx['revision'])->ready()->create();
    $post = Post::factory()->for($channel)->for($assembly)->create(['prompt_id' => null]);
    config(['production.mcp_read_project_id' => $anchor->id]);

    PosterServer::tool(GetDashboard::class, ['project_id' => $project->id, 'recent' => 1])
        ->assertStructuredContentPaths([
            'recent_publications.0.post_id' => $post->id,
            'recent_publications.0.series_id' => $series->id,
            'recent_publications.0.episode_id' => $ctx['episode']->id,
            'recent_publications.0.episode_assembly_id' => $assembly->id,
        ]);
    PosterServer::tool(GetDashboard::class, ['project_id' => $foreign->project_id])->assertHasErrors(['project_access_denied']);
});
