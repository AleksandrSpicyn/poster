<?php

declare(strict_types=1);

use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetEpisode;
use App\Mcp\Tools\ListEpisodes;
use App\Models\Episode;
use App\Models\Series;

test('агент находит серии с пропусками номеров и открывает найденную по ID только в своём проекте', function (): void {
    $series = Series::factory()->create();
    $other = Series::factory()->create();
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id];
    $last = Episode::factory()->for($series)->create(['number' => 90, 'title' => 'Последний рейс']);

    foreach (range(20, 1) as $n) {
        Episode::factory()->for($series)->create(['number' => $n * 2]);
    }
    Episode::factory()->for($other)->create(['number' => 1]);

    PosterServer::tool(ListEpisodes::class, $args)->assertStructuredContentCount(20, 'episodes')
        ->assertStructuredContentPath('episodes.0.number', 2)
        ->assertStructuredContentPath('next_after_number', 40);
    PosterServer::tool(ListEpisodes::class, [...$args, 'after_number' => 40])->assertStructuredContentCount(1, 'episodes')
        ->assertStructuredContentPath('episodes.0.episode_id', $last->id)
        ->assertStructuredContentPath('episodes.0.title', 'Последний рейс')
        ->assertStructuredContentPath('next_after_number', null);
    PosterServer::tool(GetEpisode::class, [...$args, 'episode_id' => $last->id])->assertStructuredContentPath('number', 90);
    PosterServer::tool(ListEpisodes::class, [...$args, 'series_id' => $other->id])->assertStructuredContentCount(0, 'episodes');
    PosterServer::tool(ListEpisodes::class, [...$args, 'project_id' => $other->project_id])->assertHasErrors(['project_access_denied']);
    PosterServer::tool(ListEpisodes::class, [...$args, 'after_number' => -1])->assertHasErrors(['invalid_arguments']);
});
