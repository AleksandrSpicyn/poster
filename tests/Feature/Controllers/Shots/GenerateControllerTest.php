<?php

declare(strict_types=1);

use App\Actions\Shots\SubmitShotGenerationAction;
use App\Classes\Generators\ImageGenerator\ImageGenerator;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\mock;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('выключенный проект не создаёт новый дубль', function (): void {
    Storage::fake('local');
    $context = episodeHttpFixture();
    $context['episode']->series?->project?->update(['is_active' => false]);
    Bus::fake();

    actingAs($context['user'])->postJson(route('shots.generate', $context['params']), ['request_key' => 'disabled-shot', 'new_take' => false])
        ->assertUnprocessable();

    expect($context['shot']->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('запуск дубля создаёт долговечный intent до внешней генерации', function (): void {
    config([
        'services.video.provider' => VideoProvider::SEEDANCE->value,
        'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615',
        'services.seedance.resolution' => '720p',
    ]);
    Storage::fake('local');
    $context = episodeHttpFixture();
    $character = $context['revision']->characterRevisions()->firstOrFail();
    serialReferenceMedia($character);
    Bus::fake();
    Process::fake();

    actingAs($context['user'])
        ->post(route('shots.generate', $context['params']), ['request_key' => 'http-shot-request', 'new_take' => false])
        ->assertRedirect(route('episodes.show', ['series' => $context['episode']->series_id, 'episode' => $context['episode']->id]) . '#shots')
        ->assertSessionHasNoErrors();

    $take = $context['shot']->prompts()->firstOrFail();
    expect($take->generationOperations()->first()?->status->value)->toBe('planned');
    expect($take->generated)->toBeFalse();
    Bus::assertDispatched(SubmitShotGenerationJob::class);
    Process::assertNothingRan();
    Http::assertNothingSent();
});

test('подмена утверждённого изображения блокирует создание дубля', function (): void {
    config([
        'services.video.provider' => VideoProvider::SEEDANCE->value,
        'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615',
        'services.seedance.resolution' => '720p',
    ]);
    Storage::fake('local');
    $context = episodeHttpFixture();
    $reference = serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    $reference->setCustomProperty('checksum', hash_file('sha256', $reference->getPath()));
    $reference->save();
    file_put_contents($reference->getPath(), 'changed bytes');
    Bus::fake();

    actingAs($context['user'])
        ->postJson(route('shots.generate', $context['params']), ['request_key' => 'changed-reference', 'new_take' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('references');

    expect($context['shot']->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('неутверждённый сценарий не создаёт платный дубль', function (): void {
    Storage::fake('local');
    $context = episodeHttpFixture(false);
    Bus::fake();

    actingAs($context['user'])
        ->postJson(route('shots.generate', $context['params']), [])
        ->assertUnprocessable();

    expect($context['shot']->prompts()->count())->toBe(0);
    Bus::assertNothingDispatched();
});

test('дубль получает локальную цель и финал только последнего плана', function (int $position, bool $receivesFinalState): void {
    config([
        'services.video.provider' => VideoProvider::SEEDANCE->value,
        'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615',
        'services.seedance.resolution' => '720p',
    ]);
    Storage::fake('local');
    $context = episodeHttpFixture(specification: [
        'visual_style' => 'Warm clay animation',
        'shot_duration_seconds' => 15,
        'episode_duration_seconds' => 30,
        'narrative_rules' => 'No dialogue or narration.',
        'story_outline' => 'Next season the cat chases a brass bell.',
    ]);
    serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    $context['scene']->update([
        'objective' => 'Shelter the paper boat.',
        'initial_state' => ['description' => 'Water flows toward a paper boat.'],
        'expected_final_state' => ['description' => 'The paper boat reaches the tray.'],
    ]);
    $context['shot']->update(['action' => 'The cat tilts a leaf toward the tray.']);
    $lastShot = Shot::factory()
        ->for($context['scene'])
        ->create(['position' => 2, 'action' => 'The cat guides the boat into the tray.']);
    $shot = $position === 1 ? $context['shot'] : $lastShot;
    $shot->update(['plan_type' => 'Крупный план']);
    Bus::fake([SubmitShotGenerationJob::class]);
    Process::fake();

    actingAs($context['user'])
        ->postJson(route('shots.generate', [...$context['params'], 'shot' => $shot->id]), ['request_key' => 'local-story-' . $position, 'new_take' => false])
        ->assertRedirect();

    $take = $shot->prompts()->sole();
    expect(data_get($take->input_snapshot, 'video_prompt'))->toContain('Крупный план');
    expect(($position === 1 ? $lastShot : $context['shot'])->prompts()->count())->toBe(0);
    expect(data_get($take->input_snapshot, 'image_prompt'))
        ->toContain('Shelter the paper boat.', 'Water flows toward a paper boat.', $shot->action, 'Warm clay animation', 'No dialogue or narration.');
    expect(data_get($take->input_snapshot, 'image_prompt'))
        ->not->toContain('The paper boat reaches the tray.', 'Next season the cat chases a brass bell.');
    expect(data_get($take->input_snapshot, 'video_prompt'))
        ->toContain('Shelter the paper boat.', $shot->action, 'No dialogue or narration.');
    expect(data_get($take->input_snapshot, 'video_prompt'))
        ->not->toContain('Next season the cat chases a brass bell.', 'shot_duration_seconds', 'episode_duration_seconds');
    expect(data_get($take->input_snapshot, 'image_prompt'))
        ->not->toContain('shot_duration_seconds', 'episode_duration_seconds');
    expect(str_contains($take->prompt, 'The paper boat reaches the tray.'))->toBe($receivesFinalState);
    Bus::assertDispatched(SubmitShotGenerationJob::class);
    Process::assertNothingRan();
    Http::assertNothingSent();
})->with(['промежуточный план' => [1, false], 'последний план' => [2, true]]);

test('Flash разделяет первый кадр и последующие события', function (bool $invalid): void {
    config(['services.video.provider' => 'seedance', 'services.seedance.model' => 'dreamina-seedance-2-5-flash-261115', 'services.seedance.resolution' => '480p']);
    Storage::fake('local');
    $context = episodeHttpFixture();
    $character = $context['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($character);
    $series = $context['episode']->series()->firstOrFail();
    $ending = $series->addMedia(base_path('tests/Fixtures/landscape.png'))
        ->preservingOriginal()
        ->withCustomProperties(['kind' => 'ensemble', 'checksum' => hash_file('sha256', base_path('tests/Fixtures/landscape.png'))])
        ->toMediaCollection(Series::ASSETS, 'local');
    $context['scene']->update(['objective' => 'The ferry lands.', 'expected_final_state' => ['description' => 'The ferry lands.']]);
    Shot::factory()->for($context['scene'])->create(['position' => 2]);
    $openingId = $invalid ? $ending->id : $portrait->id;
    $context['shot']->update(['action' => 'Turn toward the water.', 'camera' => ['direction' => [
        'visible_character_ids' => [$character->character_id], 'reference_ids' => [$ending->id, $portrait->id],
        'use_video_references' => true, 'video_only_reference_ids' => [$ending->id],
        'opening_frame' => "An empty pier with the witness from @Image 3 (ref #{$openingId}).",
    ]]]);
    Bus::fake();

    $response = actingAs($context['user'])->postJson(route('shots.generate', $context['params']), ['request_key' => 'separate-opening', 'new_take' => false]);

    if ($invalid) {
        $response->assertUnprocessable();
        Bus::assertNothingDispatched();

        return;
    }

    $response->assertRedirect();
    $snapshot = $context['shot']->prompts()->sole()->input_snapshot;
    expect(data_get($snapshot, 'image_prompt'))->toContain('An empty pier with the witness from Image 1.', 'Image 1 = ' . $character->character()->firstOrFail()->name);
    expect(data_get($snapshot, 'image_prompt'))->not->toContain('The ferry lands.', 'Turn toward the water.');
    expect(data_get($snapshot, 'reference_media_ids'))->toBe([$portrait->id]);
    expect(data_get($snapshot, 'video_references.*.media_id'))->toBe([$ending->id, $portrait->id]);
    expect(data_get($snapshot, 'video_prompt'))->toContain('Starting pose and composition at 0 seconds: An empty pier with the witness from @Image 3.');
    expect(data_get($snapshot, 'video_prompt'))->toContain('Turn toward the water.', '(on screen, silent)', 'Include music only if explicitly requested for this shot.');
    expect(data_get($snapshot, 'video_prompt'))->not->toContain('The ferry lands.');
    Http::assertNothingSent();
})->with([false, true]);

test('видео из материалов нельзя передать как изображение кадра', function (): void {
    config([
        'services.video.provider' => VideoProvider::SEEDANCE->value,
        'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615',
        'services.seedance.resolution' => '720p',
    ]);
    Storage::fake('local');
    $context = episodeHttpFixture();
    serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    $series = $context['episode']->series()->firstOrFail();
    $video = $series->addMedia(base_path('tests/Fixtures/shot.mp4'))
        ->preservingOriginal()
        ->withCustomProperties(['kind' => 'insert', 'checksum' => hash_file('sha256', base_path('tests/Fixtures/shot.mp4'))])
        ->toMediaCollection(Series::ASSETS);
    $shot = $context['shot'];
    $shot->update(['camera' => [...$shot->camera, 'direction' => ['reference_ids' => [$video->id]]]]);
    Bus::fake();

    actingAs($context['user'])
        ->postJson(route('shots.generate', $context['params']), ['request_key' => 'invalid-video-frame', 'new_take' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('references');

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
});

test('ручной запуск одного плана учитывает разрешённый бюджет разработки', function (bool $inScope, int $budget, bool $submitted): void {
    Storage::fake('local');
    Storage::fake('public');
    $context = episodeHttpFixture(specification: ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $shot = $context['shot'];
    $series = $context['episode']->series()->firstOrFail();
    config([
        'production.development_enabled' => true,
        'production.development_owner_id' => $context['user']->id,
        'production.development_project_id' => $series->project_id,
        'production.development_series_id' => $inScope ? $series->id : $series->id + 1,
        'production.development_max_usd_cents' => 1000,
        'production.development_budget_cents' => $budget,
    ]);
    $shot->update(['camera' => [...$shot->camera, 'direction' => ['review_frame' => ! $inScope]]]);
    serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    $frame = file_get_contents(base_path('tests/Fixtures/portrait.png'));
    assert(is_string($frame));
    Storage::disk('public')->put('generated-images/development.png', $frame);
    mock(ImageGenerator::class)->shouldReceive('generate')->once()->andReturn(Storage::disk('public')->url('generated-images/development.png'));
    Bus::fake();

    actingAs($context['user'])
        ->post(route('shots.generate', $context['params']), ['request_key' => 'manual-development'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    $take = $shot->prompts()->sole();
    $image = $take->generationOperations()->sole();
    expect($take->input_snapshot['development_video_requested'] ?? false)->toBe($inScope)
        ->and(data_get($take->input_snapshot, 'direction.review_frame'))->toBeTrue();
    Bus::fake();
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($image->id);
    $submit->run($image->id);

    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    expect($image->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED)
        ->and($video->production_run_id)->toBeNull()
        ->and($video->status)->toBe($submitted ? GenerationOperationStatus::PLANNED : GenerationOperationStatus::FRAME_REVIEW)
        ->and(data_get($video->result_snapshot, 'submit_approval.development', false))->toBe($submitted)
        ->and($video->error_code)->toBe($inScope && ! $submitted ? 'development_budget_exceeded' : null);
    Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, $submitted ? 1 : 0);
    Http::assertNothingSent();
})->with([
    'выбранный сериал' => [true, 1000, true],
    'исчерпанный бюджет' => [true, 1, false],
    'другой сериал' => [false, 1000, false],
]);

test('новый дубль не превышает показанную стоимость видео', function (?int $limit, bool $allowed): void {
    Storage::fake('local');
    $context = episodeHttpFixture(specification: ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $context['shot']->update(['duration_ms' => 7000, 'camera' => ['direction' => ['review_frame' => true]]]);
    serialReferenceMedia($context['revision']->characterRevisions()->firstOrFail());
    Bus::fake();

    $response = actingAs($context['user'])
        ->postJson(route('shots.generate', $context['params']), ['request_key' => 'quoted-take', 'launch_video' => true, 'max_usd_cents' => $limit]);

    if ($allowed) {
        $response->assertRedirect();
        $take = $context['shot']->prompts()->sole();
        expect(data_get($take->input_snapshot, 'direction.review_frame'))->toBeFalse()
            ->and(data_get($context['shot']->refresh()->camera, 'direction.review_frame'))->toBeTrue();
        Bus::assertDispatched(SubmitShotGenerationJob::class);
    } else {
        $response->assertUnprocessable()
            ->assertJsonValidationErrors('max_usd_cents');
        Bus::assertNothingDispatched();
    }
    expect($context['shot']->prompts()->count())->toBe($allowed ? 1 : 0);
    Http::assertNothingSent();
})->with([[null, false], [39, false], [40, true], [41, true]]);
