<?php

declare(strict_types=1);

use App\Enums\VideoModel;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\CompileRequest;
use App\Mcp\Tools\EstimateCost;
use App\Mcp\Tools\PreflightShot;
use App\Mcp\Tools\ResolveReferences;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\assertDatabaseCount;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;
use function Tests\Support\serialVoiceWav;

test('предварительная проверка использует настройки и утверждённые материалы без создания дубля', function (): void {
    Storage::fake('local');
    $context = episodeHttpFixture();
    $series = $context['episode']->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $context['shot']->id];
    Bus::fake();

    PosterServer::tool(PreflightShot::class, $args)
        ->assertOk()
        ->assertStructuredContentPath('ready', false);
    $portrait = serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertOk()
        ->assertStructuredContentPath('opening_references.0.media_id', $portrait->id)
        ->assertStructuredContentPath('opening_references.0.sha256', hash_file('sha256', $portrait->getPath()))
        ->assertStructuredContentPath('opening_references.0.selection', 'automatic')
        ->assertStructuredContentPath('uses_previous_frame', false);

    $hash = '';
    PosterServer::tool(PreflightShot::class, $args)
        ->assertOk()
        ->assertStructuredContentPath('preparation_hash', function (string $value) use (&$hash): bool {
            $hash = $value;

            return preg_match('/^[a-f0-9]{64}$/', $value) === 1;
        })
        ->assertStructuredContentPath('ready', true)
        ->assertStructuredContentPath('reference_media_ids.0', $portrait->id)
        ->assertStructuredContentPath('video.duration', intdiv($context['shot']->duration_ms, 1000))
        ->assertStructuredContentPath('estimate', null);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('preparation_hash', $hash);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertOk()
        ->assertStructuredContentPath('preparation_hash', $hash)
        ->assertStructuredContentPath('payload.content.1.role', 'first_frame')
        ->assertStructuredContentPath('payload.content.1.image_url.url', 'https://media.invalid/opening-frame');
    $context['shot']->update(['action' => 'A new action.']);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('preparation_hash', static fn(string $value): bool => $value !== $hash);
    PosterServer::tool(PreflightShot::class, [...$args, 'series_id' => $series->id + 1])
        ->assertHasErrors(['shot_not_found']);
    PosterServer::tool(PreflightShot::class, [...$args, 'animatic_id' => '1'])
        ->assertHasErrors(['invalid_arguments']);
    PosterServer::tool(PreflightShot::class, [...$args, 'source_prompt_id' => 999999])
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['source_prompt_id']]);
    PosterServer::tool(EstimateCost::class, $args)
        ->assertStructuredContentPath('pricing_status', 'unknown')
        ->assertStructuredContentPath('quote', null);
    $series->update(['specification' => [...$series->specification, 'video_model' => VideoModel::LOOPLING_FLASH->value, 'video_resolution' => '480p']]);
    PosterServer::tool(EstimateCost::class, $args)
        ->assertStructuredContentPath('pricing_status', 'estimated')
        ->assertStructuredContentPath('quote.currency', 'USD')
        ->assertStructuredContentPath('quote.estimated_cents', intdiv(intdiv($context['shot']->duration_ms, 1000) * 564 + 99, 100));
    assertDatabaseCount('prompts', 0);
    assertDatabaseCount('generation_operations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('третий сериал компилируется со своим стилем и отклоняет портрет соседнего проекта', function (): void {
    Storage::fake('local');
    $casts = [];

    foreach (['Etching', 'Clay', 'Paper cutouts'] as $style) {
        $context = episodeHttpFixture(specification: ['visual_style' => $style]);
        $series = $context['episode']->series()->firstOrFail();
        $series->update(['specification' => [...$series->specification, 'visual_style' => 'Future episode style']]);
        $casts[] = serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    }

    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $context['shot']->id];
    Bus::fake();

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentCount(1, 'opening_references')
        ->assertStructuredContentPath('opening_references.0.media_id', $casts[2]->id);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.content.0.text', static fn(string $text): bool => str_contains($text, 'Paper cutouts') && ! str_contains($text, 'Etching'));

    $context['shot']->update(['camera' => ['direction' => ['reference_ids' => [$casts[0]->id]]]]);

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['references']]);
    assertDatabaseCount('prompts', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('соседний план наследует реквизит и блокирует противоречивое начальное состояние', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $fact = ['aspect' => 'prop', 'subject' => 'brass key', 'value' => 'left pocket'];
    $ctx['shot']->update(['camera' => ['direction' => ['state_after' => [$fact]]]]);
    $shot = Shot::factory()->for($ctx['scene'])->create(['position' => 2, 'transition_mode' => 'new_shot']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id];
    Bus::fake();

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', true)
        ->assertStructuredContentPath('planned_state.before.0.value', 'left pocket');
    $shot->update(['camera' => ['direction' => ['state_before' => [[...$fact, 'value' => 'table']]]]]);

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['continuity']]);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('компилятор различает конечный кадр, ограничения прав и требования к ракурсу', function (string $rights): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($character);
    $file = base_path('tests/Fixtures/portrait.png');
    $frame = $series->addMedia($file)->preservingOriginal()->withCustomProperties(['kind' => 'insert', 'rights' => 'owned', 'checksum' => hash_file('sha256', $file)])->toMediaCollection(Series::ASSETS);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];
    $direction = ['last_frame_asset_id' => $frame->id, 'reference_requirements' => [['character_id' => $character->character_id, 'view' => 'profile']]];
    $ctx['shot']->update(['camera' => ['direction' => $direction]]);

    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false);
    $ctx['shot']->update(['camera' => ['direction' => [...$direction, 'reference_ids' => [$portrait->id]]]]);
    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('opening_references.0.reason', 'manual_override')
        ->assertStructuredContentPath('opening_references.0.required_attributes.view', 'profile');
    PosterServer::tool(CompileRequest::class, $args)->assertStructuredContentPath('payload.content.2.role', 'last_frame')
        ->assertStructuredContentPath('payload.content.2.image_url.url', 'https://media.invalid/images/' . $frame->id . '/' . hash_file('sha256', $file));
    $frame->setCustomProperty('rights', $rights)->save();
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['rights']]);
    Http::assertNothingSent();
})->with(['restricted', 'revoked']);

test('проверяет измеренную запись реплики до расхода на видео', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    serialReferenceMedia($character);
    $bytes = serialVoiceWav();
    $audio = $series->addMediaFromString($bytes)->usingFileName('line.wav')->withCustomProperties(['kind' => 'sound', 'rights' => 'owned',
        'checksum' => hash('sha256', $bytes)])->toMediaCollection(Series::ASSETS);
    $ctx['shot']->update(['duration_ms' => 6000, 'dialogue' => [['character_id' => $character->character_id, 'text' => 'Стоп.', 'start_ms' => 100, 'end_ms' => 1200]],
        'camera' => ['direction' => ['dialogue_track_asset_id' => $audio->id]]]);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'hailuo']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];

    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', true)
        ->assertStructuredContentPath('dialogue_track.media_id', $audio->id)
        ->assertStructuredContentPath('dialogue_track.duration_ms', 3000)
        ->assertStructuredContentPath('missing_dialogue_delivery_lines', []);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.prompt', static fn(string $prompt): bool => str_contains($prompt, 'The approved dialogue soundtrack')
            && ! str_contains($prompt, 'Dialogue clock'));
    $audio->setCustomProperty('duration_ms', 6000)->save();
    $ctx['shot']->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'Стоп.', 'start_ms' => 100, 'end_ms' => 5900]]]);
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['dialogue_track_asset_id']]);
    Http::assertNothingSent();
});

test('компилирует Runway из паспорта и Hailuo с конечным кадром из постановки', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => 'gen4_turbo', 'video_resolution' => '720p', 'audio_mode' => 'silent']);
    $series = $ctx['episode']->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $ctx['shot']->update(['dialogue' => [], 'duration_ms' => 3000]);
    $file = base_path('tests/Fixtures/portrait.png');
    $frame = $series->addMedia($file)->preservingOriginal()->withCustomProperties(['kind' => 'insert', 'rights' => 'owned', 'checksum' => hash_file('sha256', $file)])->toMediaCollection(Series::ASSETS);
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];

    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.model', 'gen4_turbo')
        ->assertStructuredContentPath('payload.duration', 3);

    $direction = ['video_model' => 'MiniMax-Hailuo-02', 'video_resolution' => '768P', 'last_frame_asset_id' => $frame->id];
    $ctx['shot']->update(['camera' => ['direction' => $direction], 'duration_ms' => 6000]);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.resolution', '768P')
        ->assertStructuredContentPath('payload.last_frame_image', 'https://media.invalid/images/' . $frame->id . '/' . hash_file('sha256', $file));
    $ctx['shot']->update(['camera' => ['direction' => [...$direction, 'video_resolution' => '512P']]]);
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['last_frame_asset_id']]);

    $ctx['shot']->update(['duration_ms' => 10000, 'camera' => ['direction' => [...$direction, 'video_resolution' => '1080P']]]);
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['generation']]);

    assertDatabaseCount('generation_operations', 0);
    Http::assertNothingSent();
});

test('проверяет длительность одного аниматика по модели конкретного плана', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => 'seedance-2.0', 'video_resolution' => '480p']);
    $series = $ctx['episode']->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $ctx['shot']->update(['duration_ms' => 5000, 'dialogue' => []]);
    $clip = Process::run(['ffmpeg', '-v', 'error', '-stream_loop', '-1', '-i', base_path('tests/Fixtures/shot.mp4'), '-t', '16', '-c', 'copy', '-f', 'mp4', '-movflags', 'frag_keyframe+empty_moov', 'pipe:1'])
        ->throw()
        ->output();
    $asset = $series->addMediaFromString($clip)
        ->usingFileName('motion.mp4')
        ->withCustomProperties(['kind' => 'insert', 'rights' => 'owned', 'checksum' => hash('sha256', $clip)])
        ->toMediaCollection(Series::ASSETS);
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id, 'animatic_id' => $asset->id];

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['animatic_id']]);

    $ctx['shot']->update(['camera' => ['direction' => ['video_model' => 'seedance-2.5-flash']]]);

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', true);
    assertDatabaseCount('generation_operations', 0);
    Http::assertNothingSent();
});

test('разделяет ручной реквизит только для видео и автоматически выбранный портрет', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => 'magi-2', 'video_resolution' => '1080p']);
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($character);
    $path = base_path('tests/Fixtures/portrait.png');
    $prop = $series->addMedia($path)->preservingOriginal()
        ->withCustomProperties(['kind' => 'prop', 'checksum' => hash_file('sha256', $path)])
        ->toMediaCollection(Series::ASSETS);
    $ctx['shot']->update(['duration_ms' => 5000, 'camera' => ['direction' => ['opening_frame' => 'The actor waits at the door.',
        'visible_character_ids' => [$character->character_id], 'use_video_references' => true,
        'reference_ids' => [$prop->id], 'video_only_reference_ids' => [$prop->id],
        'reference_requirements' => [['character_id' => $character->character_id, 'view' => 'front']]]]]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentCount(1, 'opening_references')
        ->assertStructuredContentPath('opening_references.0.media_id', $portrait->id)
        ->assertStructuredContentPath('opening_references.0.opening_image_number', 1)
        ->assertStructuredContentPath('video_references.0.media_id', $prop->id)
        ->assertStructuredContentPath('video_references.0.opening_image_number', null)
        ->assertStructuredContentPath('video_references.0.video_image_number', 2)
        ->assertStructuredContentPath('video_references.0.reason', 'manual_override')
        ->assertStructuredContentPath('video_references.1.media_id', $portrait->id)
        ->assertStructuredContentPath('video_references.1.opening_image_number', 1)
        ->assertStructuredContentPath('video_references.1.video_image_number', 3)
        ->assertStructuredContentPath('video_references.1.reason', 'matches_character_requirements');
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.prompt', static fn(string $text): bool => str_contains($text, 'Starting pose and composition at 0 seconds: The actor waits at the door.'))
        ->assertStructuredContentPath('payload.reference_image_urls.0', 'https://media.invalid/opening-frame')
        ->assertStructuredContentPath('payload.reference_image_urls.1', 'https://media.invalid/images/' . $prop->id . '/' . hash_file('sha256', $path))
        ->assertStructuredContentPath('payload.reference_image_urls.2', 'https://media.invalid/images/' . $portrait->id . '/' . hash_file('sha256', $portrait->getPath()));
    $frame = ['media_id' => $prop->id, 'time_ms' => 2500];
    $ctx['shot']->update(['camera' => ['direction' => ['reference_ids' => [$portrait->id], 'intermediate_frame' => $frame]]]);
    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentCount(1, 'opening_references')
        ->assertStructuredContentPath('opening_references.0.media_id', $portrait->id)
        ->assertStructuredContentCount(1, 'video_references')
        ->assertStructuredContentPath('video_references.0.intermediate_time_ms', 2500)
        ->assertStructuredContentPath('video_references.0.opening_image_number', null);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.prompt', static fn(string $text): bool => str_contains($text, 'At 2500 ms, match the composition in @Image 2.'))
        ->assertStructuredContentPath('payload.reference_image_urls.1', 'https://media.invalid/images/' . $prop->id . '/' . hash_file('sha256', $path));
    $ctx['shot']->update(['camera' => ['direction' => ['intermediate_frame' => [...$frame, 'time_ms' => 5000]]]]);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['intermediate_frame']]);
    $foreign = Series::factory()->create()->addMedia($path)->preservingOriginal()
        ->withCustomProperties(['kind' => 'insert', 'checksum' => hash_file('sha256', $path)])
        ->toMediaCollection(Series::ASSETS);
    $ctx['shot']->update(['camera' => ['direction' => ['intermediate_frame' => [...$frame, 'media_id' => $foreign->id]]]]);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['references']]);
    assertDatabaseCount('generation_operations', 0);
    Http::assertNothingSent();
});

test('различает кадр продолжения и вставку исходного кадра между портретами', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $front = serialReferenceMedia($character);
    $second = serialReferenceMedia($character);
    $take = Prompt::factory()->for($ctx['shot'])->create(['project_id' => $series->project_id, 'generated' => true]);
    $source = $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $shot = Shot::factory()->for($ctx['scene'])->create(['position' => 2, 'transition_mode' => 'new_shot', 'source_prompt_id' => $take->id]);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id];

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('source_media_id', $source->id)
        ->assertStructuredContentPath('source_frame_role', 'opening_reference')
        ->assertStructuredContentPath('source_opening_image_number', 2)
        ->assertStructuredContentPath('opening_references.0.media_id', $front->id)
        ->assertStructuredContentPath('opening_references.0.opening_image_number', 1)
        ->assertStructuredContentPath('opening_references.1.media_id', $second->id)
        ->assertStructuredContentPath('opening_references.1.opening_image_number', 3);

    $shot->update(['transition_mode' => 'continue_scene']);

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('source_media_id', $source->id)
        ->assertStructuredContentPath('source_frame_role', 'opening_frame')
        ->assertStructuredContentPath('source_opening_image_number', null)
        ->assertStructuredContentCount(0, 'opening_references');
    Http::assertNothingSent();
});

test('закадровая реплика проходит подготовку без портрета', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $ctx['shot']->update([
        'duration_ms' => 6000,
        'camera' => ['direction' => ['visible_character_ids' => []]],
        'dialogue' => [['character_id' => $character->character_id, 'text' => 'Закрой дверь.', 'start_ms' => 100, 'end_ms' => 1400]],
    ]);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('ready', true)
        ->assertStructuredContentCount(0, 'opening_references')
        ->assertStructuredContentCount(0, 'video_references');
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath('payload.content.0.text', static fn(string $text): bool => str_contains($text, 'Off-screen speaker ' . $character->character()->firstOrFail()->name)
            && str_contains($text, 'Закрой дверь.'));
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', true);

    $ctx['shot']->update(['camera' => ['direction' => ['visible_character_ids' => [$character->character_id]]]]);
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', false)
        ->assertStructuredContentStructure(['errors' => ['characters']]);
    assertDatabaseCount('generation_operations', 0);
    Http::assertNothingSent();
});

test('компилирует подачу отдельно от слов и отмечает пропуски по номеру реплики', function (VideoModel $model, string $promptPath): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(specification: ['video_model' => $model->value, 'video_resolution' => '480p', 'audio_mode' => 'native',
        'visual_style' => 'Ink and charcoal.', 'narrative_rules' => 'End each episode at the observatory.']);
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    serialReferenceMedia($character);
    $ctx['shot']->update(['duration_ms' => 6000, 'camera' => ['direction' => [
        'notes' => 'Hold the locked door in frame.',
    ]], 'dialogue' => [
        ['character_id' => $character->character_id, 'text' => 'Stay here.', 'start_ms' => 100, 'end_ms' => 1200, 'delivery' => 'A low whisper, suddenly clipped.'],
        ['character_id' => $character->character_id, 'text' => 'Please.', 'start_ms' => 1500, 'end_ms' => 2200],
    ]]);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];

    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('ready', true)
        ->assertStructuredContentPath('missing_dialogue_delivery_lines', [2]);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath($promptPath, static fn(string $prompt): bool => substr_count($prompt, 'A low whisper, suddenly clipped.') === 1
            && str_contains($prompt, 'Line 1 (' . $character->character()->firstOrFail()->name . '): A low whisper, suddenly clipped.')
            && str_contains($prompt, "A low whisper, suddenly clipped.\nShot direction")
            && str_contains($prompt, 'Hold the locked door in frame.')
            && str_contains($prompt, 'Ink and charcoal.')
            && ! str_contains($prompt, 'observatory')
            && str_contains($prompt, 'unspoken acting directions')
            && str_starts_with($prompt, 'Dialogue clock from the first video frame (0 ms).')
            && str_contains($prompt, 'Outside the dialogue windows')
            && str_contains($prompt, 'Speech ends by 2200 ms; continue the shot through 6000 ms.')
            && substr_count($prompt, 'Stay here.') === 1
            && substr_count($prompt, 'Please.') === 1
            && strpos($prompt, 'Please.') < strpos($prompt, $ctx['shot']->action));
    $ctx['shot']->update(['camera' => ['description' => 'One uninterrupted locked take.', 'direction' => ['continuous_take' => true, 'notes' => 'On line 1, she closes the latch.']], 'dialogue' => [[
        'character_id' => $character->character_id, 'text' => "Don't blink, captain!", 'start_ms' => 100, 'end_ms' => 1200,
        'delivery' => 'Clip “don’t blink”; soften «captain». Remember the sign “Exit”.',
    ]]]);
    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath($promptPath, static fn(string $prompt): bool => substr_count($prompt, "Don't blink, captain!") === 1
            && str_contains($prompt, 'Clip words 1–2; soften word 3. Remember the sign “Exit”.')
            && str_contains($prompt, 'Say each line once, in order, at its cue')
            && str_contains($prompt, 'One uninterrupted locked take.')
            && str_contains($prompt, 'One continuous take from the opening frame to the end.')
            && str_contains($prompt, 'On line 1, she closes the latch.'));

    $ctx['shot']->update(['camera' => [], 'dialogue' => [
        ['character_id' => $character->character_id, 'text' => 'Stay here.', 'start_ms' => 100, 'end_ms' => 1200],
        ['character_id' => $character->character_id, 'text' => 'Please.'],
    ]]);

    PosterServer::tool(CompileRequest::class, $args)
        ->assertStructuredContentPath($promptPath, static fn(string $prompt): bool => str_starts_with($prompt, 'Dialogue clock')
            && ! str_contains($prompt, 'Outside the dialogue windows')
            && ! str_contains($prompt, 'Speech ends by')
            && ! str_contains($prompt, 'One continuous take')
            && str_contains($prompt, 'End each episode at the observatory.')
            && ! str_contains($prompt, 'Direction: End each episode'));
    Http::assertNothingSent();
})->with([
    'Loopling Flash' => [VideoModel::LOOPLING_FLASH, 'payload.prompt'],
    'Seedance Mini' => [VideoModel::V2_0_MINI, 'payload.content.0.text'],
]);

test('учитывает место при автоматическом выборе предыдущего кадра', function (?string $location, ?string $previousLocation, bool $warn): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $ctx['scene']->update(['setting' => ['location' => 'Studio']]);
    $ctx['shot']->update(['camera' => ['direction' => ['location' => $previousLocation]]]);
    $take = Prompt::factory()->for($ctx['shot'])->create(['project_id' => $series->project_id, 'generated' => true]);
    $source = $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $shot = Shot::factory()->for($ctx['scene'])->create(['position' => 2, 'transition_mode' => 'new_shot', 'camera' => ['direction' => ['location' => $location]]]);
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id];

    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('source_media_id', $source->id);
    $warning = $warn ? static fn(string $message): bool => str_contains($message, 'Studio') && str_contains($message, 'Gallery') && str_contains($message, 'new_scene') : null;
    PosterServer::tool(PreflightShot::class, $args)
        ->assertStructuredContentPath('source_location_warning', $warning);
    PosterServer::tool(PreflightShot::class, [...$args, 'source_prompt_id' => $take->id])
        ->assertStructuredContentPath('ready', true)
        ->assertStructuredContentPath('source_location_warning', null)
        ->assertStructuredContentPath('source_media_id', $source->id);
    $shot->update(['source_prompt_id' => $take->id]);
    PosterServer::tool(ResolveReferences::class, $args)
        ->assertStructuredContentPath('source_media_id', $source->id);
    Http::assertNothingSent();
})->with([
    'переход в новое помещение' => ['Gallery', null, true],
    'возврат в место сцены' => [null, 'Gallery', true],
    'тот же интерьер' => ['studio', null, false],
    'сценарий без указаний плана' => [null, null, false],
]);

test('расчёт черновика сохраняет цену при длинном промпте без разрешения запуска', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id]);
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $ctx['shot']->update(['duration_ms' => 14000, 'action' => str_repeat('Движение. ', 510), 'camera' => ['direction' => ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']]]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id];
    Bus::fake();
    Http::fake();
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false);
    $ctx['revision']->update(['status' => App\Enums\RevisionStatus::DRAFT]);
    PosterServer::tool(EstimateCost::class, $args)->assertStructuredContentPaths(['ready' => false, 'quote.estimated_cents' => 79])
        ->assertStructuredContentStructure(['errors' => ['video']]);
    PosterServer::tool(PreflightShot::class, $args)->assertStructuredContentPath('ready', false);
    assertDatabaseCount('generation_operations', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});
