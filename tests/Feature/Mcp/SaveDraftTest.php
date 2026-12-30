<?php

declare(strict_types=1);

use App\Actions\Shots\PrepareShotGenerationInputSubAction;
use App\Actions\Shots\SaveOpeningFrameDraftAction;
use App\Classes\Story\Snapshot;
use App\Enums\RevisionStatus;
use App\Models\Episode;
use App\Models\Project;
use App\Models\Series;
use App\Models\Shot;
use App\Tasks\Shots\AssertShotGenerationContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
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

test('отдельный видеопромпт сохраняет сценарий, первый кадр и звук, обновляя только оценку', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(false, ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    serialReferenceMedia($character);
    $shot = $ctx['shot'];
    $shot->update(['duration_ms' => 14000, 'camera' => ['description' => 'Medium shot', 'direction' => [
        'notes' => 'Keep the background dark.', 'use_video_references' => true, 'continuous_take' => true,
    ]], 'dialogue' => [['character_id' => $character->character_id, 'text' => 'We have the key!', 'start_ms' => 1000, 'end_ms' => 2300, 'delivery' => 'Overjoyed.']]]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    Http::fake();
    Bus::fake();
    $preview = fn(Shot $plan): array => app(PrepareShotGenerationInputSubAction::class)->estimate(
        app(AssertShotGenerationContext::class)->run($plan, allowDraftPreview: true),
        $ctx['user'],
        null,
    );
    $original = $preview($shot);
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/portrait.png'));
    $frame = ['kind' => 'frame', 'request_id' => (string) Str::uuid(), 'project_id' => $series->project_id, 'series_id' => $series->id,
        'episode_id' => $episode->id, 'shot_id' => $shot->id, 'expected_version' => $episode->lock_version,
        'payload' => ['base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)]];
    $saved = draftCall($frame)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    $text = '0–14s. The key turns twice in the lock.';
    $edit = [...$frame, 'kind' => 'video_prompt', 'request_id' => (string) Str::uuid(),
        'expected_version' => $saved['expected_version'], 'payload' => ['text' => $text]];
    $updated = draftCall($edit)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($edit)->assertJsonPath('result.structuredContent', $updated);
    draftCall([...$edit, 'request_id' => (string) Str::uuid()])->assertJsonPath('result.content.0.text', 'version_conflict');
    $next = $episode->refresh()->currentRevision?->scenes->sole()->shots->sole() ?? throw new RuntimeException();
    $snapshot = $preview($next);
    expect($updated)->toMatchArray(['source_shot_id' => $shot->id, 'shot_id' => $next->id, 'revision_id' => $episode->current_revision_id,
        'frame_media_id' => $saved['frame_media_id'], 'frame_sha256' => $saved['frame_sha256'], 'pricing_status' => 'estimated'])
        ->and(data_get($updated, 'quote.estimated_cents'))->toBe(79)
        ->and($updated['payload_hash'])->not->toBe($saved['payload_hash'])
        ->and($next->action)->toBe($shot->action)
        ->and($next->direction()?->video_prompt)->toBe($text)
        ->and($next->direction()?->notes)->toBe('Keep the background dark.')
        ->and($shot->refresh()->direction()?->video_prompt)->toBeNull()
        ->and($snapshot['image_prompt'])->toBe($original['image_prompt'])
        ->and($snapshot['video_references'])->toBe($original['video_references'])
        ->and($snapshot['video_prompt'])->toContain($text, '1000–2300 ms', 'Overjoyed.', 'We have the key!', '@Image 2', 'One continuous take');
    expect($snapshot['video_prompt'])->not->toContain($shot->action, 'Keep the background dark.');
    expect($series->getMedia(Series::ASSETS))->toHaveCount(1)
        ->and($episode->currentRevision?->status)->toBe(RevisionStatus::DRAFT);
    $retry = [...$edit, 'request_id' => (string) Str::uuid(), 'shot_id' => $next->id, 'expected_version' => $updated['expected_version']];
    $patch = ['opening_frame' => 'A locked door.', 'use_video_references' => true,
        'cues' => [['kind' => 'sound', 'start_ms' => 300, 'end_ms' => 800, 'text' => 'Click']]];

    foreach ([['video_model' => 'invalid'], ['reference_ids' => [999999]]] as $bad) {
        draftCall([...$retry, 'payload' => ['text' => $text, 'direction' => [...$patch, ...$bad]]])->assertJsonPath('result.isError', true);
        expect($episode->refresh()->current_revision_id)->toBe($updated['revision_id']);
    }
    $retry['payload'] = ['text' => 'The key turns once.', 'direction' => $patch];
    $new = draftCall($retry)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($retry)->assertJsonPath('result.structuredContent', $new);
    $revised = $episode->refresh()->currentRevision?->scenes->sole()->shots->sole() ?? throw new RuntimeException();
    expect($new['frame_media_id'])->toBe($saved['frame_media_id'])
        ->and($new['frame_sha256'])->toBe($saved['frame_sha256'])
        ->and($new['payload_hash'])->not->toBe($updated['payload_hash'])
        ->and($preview($revised)['video_prompt'])->toContain('The key turns once.', 'Click', '@Image 2')
        ->and($series->refresh()->getMedia(Series::ASSETS))->toHaveCount(1);
    assertDatabaseCount('poster_draft_receipts', 3);
    assertDatabaseCount('generation_operations', 0);
    assertDatabaseCount('generation_reservations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('кадр можно перенести только через подтверждённую единственную правку notes', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(false, ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $shot = $ctx['shot'];
    $shot->update(['duration_ms' => 14000]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    Http::fake();
    Bus::fake();
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/portrait.png'));
    $frame = ['kind' => 'frame', 'request_id' => (string) Str::uuid(), 'project_id' => $series->project_id, 'series_id' => $series->id,
        'episode_id' => $episode->id, 'shot_id' => $shot->id, 'expected_version' => $episode->lock_version,
        'payload' => ['base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)]];
    $saved = draftCall($frame)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    $old = 'An obsolete description of staging.';
    $prompt = [...$frame, 'kind' => 'prompt', 'request_id' => (string) Str::uuid(), 'expected_version' => $saved['expected_version'], 'payload' => ['text' => $old]];
    $prior = draftCall($prompt)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    $current = $episode->refresh()->currentRevision?->scenes->sole()->shots->sole() ?? throw new RuntimeException();
    $text = 'The key turns twice.';
    $edit = [...$prompt, 'request_id' => (string) Str::uuid(), 'kind' => 'video_prompt', 'shot_id' => $current->id,
        'expected_version' => $prior['expected_version'], 'payload' => ['text' => $text, 'frame_source_shot_id' => $shot->id]];
    draftCall([...$edit, 'payload' => ['text' => $text]])->assertJsonPath('result.content.0.text', 'frame_mismatch');
    draftCall([...$edit, 'payload' => ['text' => $text, 'frame_source_shot_id' => $current->id]])->assertJsonPath('result.content.0.text', 'frame_mismatch');
    $camera = $current->camera;
    $current->update(['camera' => ['direction' => ['notes' => 'Altered text.']]]);
    draftCall($edit)->assertJsonPath('result.content.0.text', 'frame_mismatch');
    $current->update(['camera' => $camera]);
    $receipt = draftCall($edit)->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    draftCall($edit)->assertJsonPath('result.structuredContent', $receipt);
    $next = $episode->refresh()->currentRevision->scenes->sole()->shots->sole();
    $snapshot = app(PrepareShotGenerationInputSubAction::class)->estimate(
        app(AssertShotGenerationContext::class)->run($next, allowDraftPreview: true),
        $ctx['user'],
        null,
    );
    expect($receipt)->toMatchArray(['frame_source_shot_id' => $shot->id, 'source_shot_id' => $current->id, 'shot_id' => $next->id,
        'frame_media_id' => $saved['frame_media_id'], 'frame_sha256' => $saved['frame_sha256'], 'pricing_status' => 'estimated'])
        ->and($series->getMedia(Series::ASSETS))->toHaveCount(1)
        ->and($next->direction()?->notes)->toBe($old)
        ->and($snapshot['video_prompt'])->toContain($text);
    expect($snapshot['video_prompt'])->not->toContain($old);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $next->id, 'asset_id' => $receipt['frame_media_id']];
    $cost = draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.isError', false)->collect('result.structuredContent')->all();
    expect($snapshot)->not->toHaveKey('asset_rights');
    expect((array) $cost['warnings'])->not->toHaveKeys(['frame_rights_unknown', 'unverified_rights_ids']);
    expect($cost)->toMatchArray(['ready' => true, 'stage' => 'video', 'mode' => 'take_preview', 'revision_id' => $receipt['revision_id'],
        'expected_version' => $receipt['expected_version'], 'frame_media_id' => $receipt['frame_media_id'], 'frame_sha256' => $receipt['frame_sha256'],
        'input_hash' => $receipt['input_hash'], 'payload_hash' => $receipt['payload_hash'], 'quote' => $receipt['quote']])
        ->and($cost)->not->toHaveKeys(['operation_id', 'prompt_id', 'active_approval']);
    draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent', $cost);
    $check = array_diff_key($args, ['asset_id' => true]);
    $anchor = Project::factory()->create(['owner_id' => $series->project()->firstOrFail()->owner_id]);
    $other = Series::factory()->create()->project_id;

    foreach (['poster_resolve_references', 'poster_compile_request', 'poster_preflight'] as $tool) {
        config(['production.mcp_read_project_id' => $other]);
        draftCall($check, 'reader', $tool)->assertJsonPath('result.content.0.text', 'project_access_denied');
        config(['production.mcp_read_project_id' => $anchor->id]);
        draftCall($check, 'reader', $tool)->assertJsonPath('result.structuredContent.ready', true);
    }
    config(['production.mcp_semantic_review' => true]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    draftCall([...$check, 'semantic_review' => true], 'reader', 'poster_preflight')->assertJsonPath('result.structuredContent.ready', false);
    $legacy = $snapshot;

    if (! is_array($snapshot['pinned_media_ids'])) {
        throw new RuntimeException('Missing pinned media list');
    }
    $legacy['asset_rights'] = array_fill_keys(array_filter($snapshot['pinned_media_ids'], 'is_int'), 'unknown');
    unset($legacy['pinned_media_ids']);
    $row = DB::table('poster_draft_receipts')->where('request_id', $receipt['request_id']);
    $row->update(['receipt' => json_encode([...$receipt, 'input_hash' => Snapshot::hash($legacy)], JSON_THROW_ON_ERROR)]);
    draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', true)
        ->assertJsonPath('result.structuredContent.input_hash', Snapshot::hash($legacy));
    $row->update(['receipt' => json_encode([...$receipt, 'input_hash' => str_repeat('0', 64)], JSON_THROW_ON_ERROR)]);
    draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', false);
    $row->update(['receipt' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
    draftCall([...$args, 'asset_id' => 99999], 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', false);
    draftCall([...$args, 'shot_id' => $current->id], 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', false);
    draftCall([...$args, 'source_prompt_id' => 1], 'reader', 'poster_estimate_cost')->assertJsonPath('result.content.0.text', 'invalid_arguments');
    $episode->refresh();
    $episode->update(['lock_version' => $episode->lock_version + 1]);
    draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', false);
    $episode->update(['lock_version' => $receipt['expected_version']]);
    $asset = $series->getMedia(Series::ASSETS)->sole();
    file_put_contents($asset->getPath(), 'modified');
    draftCall($args, 'reader', 'poster_estimate_cost')->assertJsonPath('result.structuredContent.ready', false);
    assertDatabaseCount('poster_draft_receipts', 3);
    assertDatabaseCount('generation_operations', 0);
    assertDatabaseCount('generation_reservations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('только студия может отправить точный расчёт, повтор и статус не создают второй заказ', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(false, ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $shot = $ctx['shot'];
    $shot->update(['duration_ms' => 14000]);
    config(['production.mcp_read_project_id' => $series->project_id,'production.mcp_studio_token_sha256' => hash('sha256', 'studio')]);
    Http::fake();
    Bus::fake();
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/portrait.png'));
    $frame = ['kind' => 'frame', 'request_id' => (string) Str::uuid(), 'project_id' => $series->project_id, 'series_id' => $series->id,
        'episode_id' => $episode->id, 'shot_id' => $shot->id, 'expected_version' => $episode->lock_version,
        'payload' => ['base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)]];
    $saved = draftCall($frame)->collect('result.structuredContent')->all();
    $edit = [...$frame,'request_id' => (string) Str::uuid(),'kind' => 'video_prompt','expected_version' => $saved['expected_version'],'payload' => ['text' => 'A gentle breeze.']];
    $receipt = draftCall($edit)->collect('result.structuredContent')->all();
    $args = ['project_id' => $series->project_id,'series_id' => $series->id,'shot_id' => $receipt['shot_id'],'asset_id' => $receipt['frame_media_id']];
    $price = draftCall($args, 'reader', 'poster_estimate_cost')->collect('result.structuredContent')->all();
    $input = [...$args,'episode_id' => $episode->id,'revision_id' => $price['revision_id'],'expected_version' => $price['expected_version'],
        'input_hash' => $price['input_hash'],'frame_sha256' => $price['frame_sha256'],'payload_hash' => $price['payload_hash'],
        'max_usd_cents' => 79,'acknowledged_warnings_hash' => $price['warnings_hash'],'action' => 'submit'];
    $tool = 'poster_studio_take';

    foreach (['draft','reader'] as $key) {
        draftCall($input, $key, $tool)->assertBadRequest();
    }
    draftCall($frame, 'studio')->assertBadRequest();
    draftCall([...$input,'action' => 'status'], 'studio', $tool)->assertJsonPath('result.structuredContent.status', 'idle');
    draftCall([...$input,'max_usd_cents' => 78], 'studio', $tool)->assertJsonPath('result.isError', true);
    assertDatabaseCount('generation_operations', 0);
    Bus::assertNothingDispatched();
    $id = draftCall($input, 'studio', $tool)->assertJsonPath('result.isError', false)->json('result.structuredContent.job_id');
    expect($id)->toBeInt();

    foreach (['submit','status'] as $action) {
        draftCall([...$input,'action' => $action], 'studio', $tool)->assertJsonPath('result.structuredContent.job_id', $id);
    }
    $status = [...$input, 'action' => 'status'];
    $job = \App\Models\GenerationOperation::query()->whereKey($id)->sole();
    $job->status = \App\Enums\GenerationOperationStatus::SUCCEEDED;
    $job->save();
    draftCall($status, 'studio', $tool)->assertJsonMissingPath('result.structuredContent.video_url');
    Storage::fake('s3')->buildTemporaryUrlsUsing(fn() => 'https://storage.example/take.mp4');
    $job->prompt()->firstOrFail()->addMediaFromString('video')->usingFileName('take.mp4')->toMediaCollection(\App\Models\Prompt::SHOT_VIDEO, 's3');
    draftCall($status, 'studio', $tool)->assertJsonPath('result.structuredContent.video_url', 'https://storage.example/take.mp4');
    draftCall([...$status, 'payload_hash' => str_repeat('a', 64)], 'studio', $tool)->assertJsonMissingPath('result.structuredContent.video_url');
    Bus::assertDispatchedTimes(\App\Jobs\SubmitShotGenerationJob::class, 1);
    Http::assertNothingSent();
});
