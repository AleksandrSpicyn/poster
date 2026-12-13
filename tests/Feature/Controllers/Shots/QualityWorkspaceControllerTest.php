<?php

declare(strict_types=1);

use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetShot;
use App\Models\Shot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('рабочее место показывает запрос адаптера и доступно владельцу плана', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => 'magi-2', 'video_resolution' => '1080p']);
    $url = route('shots.quality-workspace', $ctx['params']);
    actingAs(User::factory()->create())->getJson($url)->assertNotFound();
    actingAs($ctx['user'])->getJson($url)->assertOk()->assertJsonPath('payload', null);
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());

    actingAs($ctx['user'])->getJson($url)->assertOk()
        ->assertJsonPath('payload.model', 'magi-2')
        ->assertJsonPath('payload.reference_image_urls.0', 'https://media.invalid/opening-frame')
        ->assertJsonPath('lab', [])->assertJsonPath('errors', []);
    Http::assertNothingSent();
});

test('передача ключа видна до загрузки портрета и сохраняет направление движения', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $key = ['aspect' => 'prop', 'subject' => 'key', 'value' => 'Ada'];
    $left = ['aspect' => 'screen_direction', 'subject' => 'Ada', 'value' => 'left'];
    $right = ['aspect' => 'screen_direction', 'subject' => 'Lev', 'value' => 'right'];
    $ctx['shot']->update(['camera' => ['direction' => ['state_after' => [$key, $left, $right]]]]);
    $handoff = [...$key, 'value' => 'Lev'];
    $shot = Shot::factory()->for($ctx['scene'])->create(['position' => 2, 'transition_mode' => 'new_shot',
        'camera' => ['direction' => ['state_after' => [$handoff]]]]);
    $series = $ctx['episode']->series()->firstOrFail();
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id];
    config(['production.mcp_read_project_id' => $series->project_id]);

    actingAs($ctx['user'])->getJson(route('shots.quality-workspace', [...$ctx['params'], 'shot' => $shot->id]))
        ->assertOk()
        ->assertJsonPath('payload', null)
        ->assertJsonPath('state.before', [$key, $left, $right])
        ->assertJsonPath('state.after', [$handoff, $left, $right]);
    PosterServer::tool(GetShot::class, $args)
        ->assertStructuredContentPath('planned_state.before.0.value', 'Ada')
        ->assertStructuredContentPath('planned_state.after.0.value', 'Lev')
        ->assertStructuredContentCount(0, 'continuity_errors');

    $next = Shot::factory()->for($ctx['scene'])->create(['position' => 3, 'transition_mode' => 'new_shot']);
    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => $next->id])
        ->assertStructuredContentPath('planned_state.before.0.value', 'Lev')
        ->assertStructuredContentPath('planned_state.before.1.value', 'left')
        ->assertStructuredContentPath('planned_state.before.2.value', 'right');
    $next->update(['transition_mode' => 'new_scene']);
    PosterServer::tool(GetShot::class, [...$args, 'shot_id' => $next->id])
        ->assertStructuredContentCount(0, 'planned_state.before');

    $shot->update(['camera' => ['direction' => ['state_before' => [$handoff]]]]);

    PosterServer::tool(GetShot::class, $args)
        ->assertStructuredContentPath('planned_state', null)
        ->assertStructuredContentCount(1, 'continuity_errors');
    Http::assertNothingSent();
});
