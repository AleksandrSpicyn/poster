<?php

declare(strict_types=1);

use App\Actions\Shots\SaveOpeningFrameDraftAction;
use App\Enums\RevisionStatus;
use App\Models\Episode;
use App\Models\Project;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\postJson;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;
use function Tests\Support\storyFixture;
use function Tests\Support\storyScriptPayload;
use function Tests\Support\workspaceOwner;

/**
 * @param array<string, mixed> $args
 * @return TestResponse<Response>
 */
function draftCall(array $args, string $token = 'draft', string $tool = 'poster_save_draft'): TestResponse
{
    return postJson('https://localhost' . route('mcp.production', absolute: false), [
        'jsonrpc' => '2.0', 'method' => 'tools/call', 'id' => 7, 'params' => ['name' => $tool, 'arguments' => $args],
    ], ['Authorization' => 'Bearer ' . $token]);
}

beforeEach(function (): void {
    config(['production.mcp_draft_token_sha256' => hash('sha256', 'draft'), 'production.mcp_read_token_sha256' => hash('sha256', 'reader')]);
});

test('отдельный ключ черновиков не может активировать генерацию или другие инструменты', function (): void {
    config(['production.mcp_read_token_sha256' => hash('sha256', 'reader'), 'production.mcp_token_sha256' => hash('sha256', 'operator'),
        'production.mcp_submit_enabled' => true, 'production.mcp_review_enabled' => true, 'production.mcp_draft_enabled' => true]);
    $url = 'https://localhost' . route('mcp.production', absolute: false);
    $request = ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1];

    postJson($url, $request, ['Authorization' => 'Bearer draft'])->assertOk()
        ->assertJsonCount(1, 'result.tools')->assertJsonPath('result.tools.0.name', 'poster_save_draft');

    foreach (['poster_submit_generation', 'poster_record_review', 'poster_update_shot_draft', 'poster_list_series'] as $tool) {
        draftCall([], 'draft', $tool)->assertBadRequest();
    }

    foreach (['reader', 'operator'] as $token) {
        draftCall([], $token)->assertBadRequest();
        config(['production.mcp_draft_token_sha256' => hash('sha256', $token)]);
        draftCall([], $token)->assertBadRequest();
    }
});

test('сериал и эпизод сохраняются однократно до выбора персонажей без публикаций и заказов', function (): void {
    $owner = workspaceOwner();
    $anchor = Project::factory()->create(['owner_id' => $owner->id]);
    config(['production.mcp_read_project_id' => $anchor->id]);
    Http::fake();
    Bus::fake();
    $create = ['kind' => 'series', 'project_id' => $anchor->id, 'request_id' => (string) Str::uuid(),
        'payload' => ['name' => 'Фонари', 'premise' => 'Герои тайно зажигают звёзды.', 'language' => 'ru']];

    $result = draftCall($create)->assertOk()->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($create)->assertJsonPath('result.structuredContent', $result);
    draftCall([...$create, 'payload' => [...$create['payload'], 'name' => 'Подмена']])->assertJsonPath('result.content.0.text', 'request_conflict');

    $series = Series::query()->sole();
    expect($series->project?->owner_id)->toBe($owner->id)
        ->and($series->automation_enabled)->toBeFalse()
        ->and($series->auto_publish)->toBeFalse();
    $scope = ['project_id' => $result['project_id'], 'series_id' => $result['series_id']];
    $episode = [...$scope, 'kind' => 'episode', 'request_id' => (string) Str::uuid(), 'payload' => ['title' => 'Спичка']];
    $created = draftCall($episode)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($episode)->assertJsonPath('result.structuredContent', $created);
    $scope['episode_id'] = $created['episode_id'];
    $prose = [...$scope, 'kind' => 'script', 'request_id' => (string) Str::uuid(), 'expected_version' => $created['expected_version'], 'payload' => ['text' => 'Первый вариант']];
    $saved = draftCall($prose)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    $rewrite = [...$prose, 'request_id' => (string) Str::uuid(), 'payload' => ['text' => 'Второй вариант']];
    draftCall($rewrite)->assertJsonPath('result.content.0.text', 'version_conflict');
    draftCall([...$rewrite, 'expected_version' => $saved['expected_version']])->assertJsonPath('result.isError', false);
    draftCall($prose)->assertJsonPath('result.structuredContent', $saved);
    draftCall($scope, 'reader', 'poster_get_episode')->assertOk()
        ->assertJsonPath('result.structuredContent.draft_script.text', 'Второй вариант')
        ->assertJsonPath('result.structuredContent.draft_script.request_id', $rewrite['request_id']);
    assertDatabaseCount('episodes', 1);
    assertDatabaseCount('poster_draft_receipts', 4);
    assertDatabaseCount('episode_revisions', 0);
    assertDatabaseCount('generation_operations', 0);
    assertDatabaseCount('publication_requests', 0);
    assertDatabaseCount('production_runs', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('раскадровка и промпт создают версии только своего эпизода', function (): void {
    $ctx = storyFixture();
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    $anchor = Project::factory()->create(['owner_id' => workspaceOwner()->id]);
    $other = Series::factory()->create();
    config(['production.mcp_read_project_id' => $anchor->id]);
    Http::fake();
    Bus::fake();
    $scope = ['project_id' => $series->project_id, 'series_id' => $series->id, 'episode_id' => $episode->id];
    $board = [...$scope, 'kind' => 'storyboard', 'request_id' => (string) Str::uuid(), 'expected_version' => $episode->lock_version,
        'payload' => ['script' => storyScriptPayload($ctx['character'])]];

    draftCall([...$board, 'project_id' => $other->project_id])->assertJsonPath('result.content.0.text', 'project_access_denied');
    draftCall([...$board, 'series_id' => $other->id])->assertJsonPath('result.content.0.text', 'draft_target_not_found');
    draftCall([...$board, 'payload' => ['script' => []]])->assertJsonPath('result.isError', true);

    $saved = draftCall($board)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($board)->assertJsonPath('result.structuredContent', $saved);
    $shot = Shot::query()->firstOrFail();
    $prompt = [...$scope, 'kind' => 'prompt', 'request_id' => (string) Str::uuid(), 'expected_version' => $saved['expected_version'],
        'shot_id' => $shot->id, 'payload' => ['text' => 'Камера неподвижна.']];
    $otherEpisode = Episode::factory()->for($series)->create(['number' => 2]);
    draftCall([...$prompt, 'episode_id' => $otherEpisode->id, 'expected_version' => $otherEpisode->refresh()->lock_version])->assertJsonPath('result.isError', true);
    $edited = draftCall($prompt)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($prompt)->assertJsonPath('result.structuredContent', $edited);
    expect($edited['revision_id'])->not->toBe($saved['revision_id'])
        ->and($episode->refresh()->currentRevision?->scenes->first()?->shots->first()?->direction()?->notes)->toBe('Камера неподвижна.');
    assertDatabaseCount('episode_revisions', 2);
    assertDatabaseCount('poster_draft_receipts', 2);
    assertDatabaseCount('generation_operations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('кадр привязан к актуальному плану черновика и рассчитан один раз без запуска', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $other = episodeHttpFixture();
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    $anchor = Project::factory()->create(['owner_id' => $series->project()->firstOrFail()->owner_id]);
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $ctx['revision']->update(['status' => RevisionStatus::DRAFT]);
    $ctx['shot']->update(['duration_ms' => 14000, 'camera' => ['direction' => ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']]]);
    config(['production.mcp_read_project_id' => $anchor->id]);
    Http::fake();
    Bus::fake();
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/portrait.png'));
    $payload = ['base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)];
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'episode_id' => $episode->id,
        'shot_id' => $ctx['shot']->id, 'kind' => 'frame', 'request_id' => (string) Str::uuid(), 'expected_version' => $episode->lock_version,
        'payload' => $payload];

    draftCall([...$args, 'project_id' => Series::factory()->create()->project_id])->assertJsonPath('result.content.0.text', 'project_access_denied');
    draftCall([...$args, 'shot_id' => $other['shot']->id])->assertJsonPath('result.content.0.text', 'draft_target_not_found');
    draftCall([...$args, 'payload' => [...$payload, 'sha256' => hash('sha256', 'other')]])->assertJsonPath('result.isError', true);
    $large = str_repeat('a', 5 * 1024 * 1024);
    expect(fn() => app(SaveOpeningFrameDraftAction::class)->run($ctx['shot'], $series, $ctx['user'], base64_encode($large), hash('sha256', $large)))
        ->toThrow(ValidationException::class, 'invalid_image');
    unset($large);
    draftCall([...$args, 'payload' => ['base64' => base64_encode('bad'), 'sha256' => hash('sha256', 'bad')]])->assertJsonPath('result.isError', true);
    assertDatabaseCount('poster_draft_receipts', 0);

    $saved = draftCall($args)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($args)->assertJsonPath('result.structuredContent', $saved);
    draftCall([...$args, 'request_id' => (string) Str::uuid()])->assertJsonPath('result.content.0.text', 'version_conflict');
    draftCall([...$args, 'payload' => [...$payload, 'sha256' => hash('sha256', 'other')]])->assertJsonPath('result.content.0.text', 'request_conflict');
    $frame = $series->getMedia(Series::ASSETS)->sole();
    expect($saved)->toMatchArray(['expected_version' => $episode->lock_version + 1, 'revision_id' => $ctx['revision']->id, 'shot_id' => $ctx['shot']->id,
        'frame_media_id' => $frame->id, 'frame_sha256' => $payload['sha256'], 'pricing_status' => 'estimated'])
        ->and(data_get($saved, 'quote.estimated_cents'))->toBe(79)
        ->and($frame->mime_type)->toBe('image/png')
        ->and(hash_file('sha256', $frame->getPath()))->toBe($payload['sha256'])
        ->and(json_encode($saved))->not->toContain($payload['base64'])
        ->and($ctx['revision']->refresh()->status)->toBe(RevisionStatus::DRAFT);
    assertDatabaseCount('poster_draft_receipts', 1);
    assertDatabaseCount('generation_operations', 0);
    assertDatabaseCount('generation_reservations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});
