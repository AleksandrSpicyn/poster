<?php

declare(strict_types=1);

use App\Models\Prompt;
use App\Models\Series;
use App\Models\TakeReview;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('инспектор связывает замечание с кадром дубля и оставляет решение владельцу', function (?int $time, int $count, bool $sampled): void {
    $disk = Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($ctx['shot'])->for($series->project()->firstOrFail())->create(['input_snapshot' => $time === null ? [] : ['direction' => ['intermediate_frame' => ['time_ms' => $time]]]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake(['*codex*' => function (PendingProcess $process) use ($time, $sampled) {
        File::put(($process->path ?? '') . '/result.json', json_encode(['action_order' => null, 'findings' => [['kind' => 'continuity', 'evidence' => 'На первом кадре исчез ремень.',
            'confidence' => 0.75, 'frame_ms' => $sampled ? $time : 0]]], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()->assertJsonPath('source', 'recommendation')->assertJsonPath('duration_ms', 1000)
        ->assertJsonPath('quality.staging.finding_indexes', [0])
        ->assertJsonPath('quality.characters.portrait_count', 0)
        ->assertJsonCount($count, 'frame_times_ms')->assertJsonPath('findings.0.frame_ms', $sampled ? $time : 0);

    if ($time !== null) {
        $response->assertJsonPath('intermediate_frame.time_ms', $time)->assertJsonPath('intermediate_frame.sampled', $sampled);
    }

    expect(TakeReview::query()->count())->toBe(0)->and($disk->allDirectories('shot-work'))->toBe([]);
})->with([
    'архивный дубль' => [null, 6, false],
    'между регулярными отсчётами' => [417, 7, true],
    'последняя миллисекунда' => [999, 7, true],
    'вне готового ролика' => [1000, 6, false],
]);

test('инспектор получает постановку зеркала и отмечает расхождение в исходном кадре', function (): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $reflection = 'The driver and her image in the windshield lift the same hand together.';
    $take = Prompt::factory()->for($ctx['shot'])->for($series->project()->firstOrFail())
        ->create(['input_snapshot' => ['direction' => ['reflection' => $reflection]]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake(['*codex*' => function (PendingProcess $process) use ($reflection) {
        expect($process->input)->toContain($reflection, 'same video frame', 'mouths have matching open', 'scripted delay or independent double', 'Occlusion');
        File::put($process->path . '/result.json', json_encode(['findings' => [['kind' => 'continuity', 'frame_ms' => 0,
            'evidence' => 'Her raised hand is visible beside her face. The corresponding reflected hand is visible resting on the wheel.', 'confidence' => 0.9]], 'action_order' => null], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()
        ->assertJsonPath('findings.0.kind', 'continuity')
        ->assertJsonPath('findings.0.frame_ms', 0);
});

test('инспектор сверяет постановку с разрешённым закреплённым изображением', function (string $variant): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path(''), 'production.frame_count' => 10]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    $owner = $variant === 'foreign' ? Series::factory()->for($project)->create() : $series;
    $path = base_path('tests/Fixtures/portrait.png');
    $hash = hash_file('sha256', $path);
    $asset = $owner->addMedia($path)->preservingOriginal()
        ->withCustomProperties(['rights' => $variant === 'revoked' ? 'restricted' : 'owned'])
        ->toMediaCollection(Series::ASSETS);
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => [
        'direction' => ['intermediate_frame' => ['media_id' => $asset->id, 'time_ms' => 417]],
        'asset_rights' => [$asset->id => 'owned'],
        'video_references' => [['media_id' => $asset->id, 'sha256' => $variant === 'changed' ? str_repeat('a', 64) : $hash]],
    ]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $attached = in_array($variant, ['valid', 'revoked'], true);
    Process::fake(['*codex*' => function (PendingProcess $process) use ($attached, $hash) {
        $references = File::files($process->path . '/references');
        $received = array_map(static fn(SplFileInfo $file): string|false => hash_file('sha256', $file->getPathname()), $references);
        expect($received)->toHaveCount(10)
            ->and(in_array($hash, $received, true))->toBe($attached);
        File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

        return Process::result();
    }]);

    actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()
        ->assertJsonPath('intermediate_frame.reference_attached', $attached)
        ->assertJsonPath('intermediate_frame.sampled', true)
        ->assertJsonCount($attached ? 9 : 10, 'frame_times_ms');
})->with(['valid', 'revoked', 'changed', 'foreign']);

test('инспектор сверяет начало дубля с фактически отправленным изображением', function (array $payload, ?string $expectedMode, string $variant): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => ['series_id' => $series->id,
        'direction' => ['opening_frame' => 'Start with the bare hand raised.']]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $file = base_path('tests/Fixtures/portrait.png');
    $hash = hash_file('sha256', $file);
    $owner = $variant === 'foreign' ? Series::factory()->for($project)->create() : $series;
    $frame = $variant === 'take'
        ? $take->addMedia($file)->preservingOriginal()->toMediaCollection(Prompt::SHOT_IMAGE)
        : $owner->addMedia($file)->preservingOriginal()->withCustomProperties(['rights' => $variant === 'revoked' ? 'revoked' : 'unknown'])->toMediaCollection(Series::ASSETS);
    $take->generationOperations()->create(['stage' => 'video', 'status' => 'succeeded', 'request_key' => 'opening-role',
        'idempotency_key' => 'opening-role', 'request_snapshot' => [],
        'result_snapshot' => ['submission_payload' => $payload, 'opening_frame_sha256' => $variant === 'changed' ? str_repeat('b', 64) : $hash,
            'approved_frame_id' => $variant === 'take' ? null : $frame->id]]);
    $attached = $expectedMode !== null && in_array($variant, ['series', 'take', 'revoked'], true);
    Process::fake(['*codex*' => function (PendingProcess $process) use ($hash, $attached) {
        $references = File::files($process->path . '/references');
        expect(in_array($hash, array_map(static fn(SplFileInfo $file): string|false => hash_file('sha256', $file->getPathname()), $references), true))->toBe($attached);
        File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()
        ->assertJsonPath('frame_times_ms.0', 0);

    if (! $attached) {
        $response->assertJsonMissingPath('opening_framing');
    }

    if ($expectedMode === null) {
        $response->assertJsonMissingPath('opening_frame');
    } else {
        $response->assertJsonPath('opening_frame.input_mode', $expectedMode)
            ->assertJsonPath('opening_frame.reference_attached', $attached);
    }
})->with([
    'Loopling первый кадр' => [['first_frame_url' => 'https://media.invalid/opening-frame'], 'first_frame', 'take'],
    'Loopling композиция' => [['reference_image_urls' => ['https://media.invalid/opening-frame']], 'references', 'series'],
    'Seedance первый кадр' => [['content' => [['role' => 'first_frame', 'image_url' => ['url' => 'https://media.invalid/opening-frame']]]], 'first_frame', 'series'],
    'Seedance композиция' => [['content' => [['role' => 'reference_image', 'image_url' => ['url' => 'https://media.invalid/opening-frame']]]], 'references', 'series'],
    'изменился файл' => [['first_frame_url' => 'https://media.invalid/opening-frame'], 'first_frame', 'changed'],
    'устаревшая метка' => [['first_frame_url' => 'https://media.invalid/opening-frame'], 'first_frame', 'revoked'],
    'чужой сериал' => [['first_frame_url' => 'https://media.invalid/opening-frame'], 'first_frame', 'foreign'],
    'нет сохранённой роли' => [[], null, 'series'],
]);

test('проверяет тайминг только для собственной синтезируемой реплики', function (string $variant, ?int $end): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $ctx['shot']->update(['dialogue' => [['start_ms' => 200, 'end_ms' => 650, 'text' => 'Wait.', 'character_id' => 1]]]);
    $snapshot = ['episode_revision_id' => $ctx['revision']->id, 'audio_mode' => $variant === 'silent' ? 'silent' : 'native'];

    if ($variant === 'snapshot') {
        $snapshot['dialogue'] = [['start_ms' => 200, 'end_ms' => 500]];
    } elseif ($variant === 'foreign_revision') {
        $snapshot['episode_revision_id']++;
    } elseif ($variant === 'recorded') {
        $snapshot['dialogue_track'] = ['media_id' => 1];
    }
    $take = Prompt::factory()->for($ctx['shot'])->for($series->project()->firstOrFail())->create(['input_snapshot' => $snapshot]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake(['*codex*' => function (PendingProcess $process) {
        File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk();

    if ($end === null) {
        $response->assertJsonCount(0, 'dialogue_acoustics');
    } else {
        $response->assertJsonPath('dialogue_acoustics.0.planned_end_ms', $end)
            ->assertJsonPath('dialogue_acoustics.0.status', 'audio_unavailable');
    }
})->with([
    'тайминг дубля имеет приоритет' => ['snapshot', 500],
    'архив со ссылкой на редакцию' => ['legacy', 650],
    'архив другой редакции' => ['foreign_revision', null],
    'немой дубль' => ['silent', null],
    'реплика накладывается при монтаже' => ['recorded', null],
]);

test('сверяет порядок по цитате постановки и выбранным кадрам', function (string $variant, ?string $expected): void {
    $disk = Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $quote = 'Release the latch before the flag rises.';
    $project = $ctx['episode']->series()->firstOrFail()->project()->firstOrFail();
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => ['video_prompt' => $quote]]);
    $source = $disk->path('sequence.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=64x64:rate=2:duration=1', '-threads', '1', $source])->throw();
    $take->addMedia($source)->toMediaCollection(Prompt::SHOT_VIDEO);

    Process::fake(['*codex*' => function (PendingProcess $process) use ($variant, $quote) {
        $observations = [
            ['frame_ms' => 200, 'prerequisite' => 'established', 'response' => 'pending', 'evidence' => 'Latch clear, flag down.'],
            ['frame_ms' => 800, 'prerequisite' => 'established', 'response' => 'established', 'evidence' => 'Flag raised.'],
        ];

        match ($variant) {
            'early' => $observations[0] = ['frame_ms' => 200, 'prerequisite' => 'pending', 'response' => 'established', 'evidence' => 'Latch still locked, flag raised.'],
            'reset' => $observations[1]['prerequisite'] = 'pending',
            'simultaneous' => $observations = [$observations[1]],
            'same pixels' => $observations[1]['frame_ms'] = 286,
            'duplicate timestamp' => $observations[1]['frame_ms'] = 200,
            'unsampled' => $observations[0]['frame_ms'] = 310,
            'foreign quote' => $quote = 'A different shot.',
            default => null,
        };
        $order = ['instruction_quote' => $quote, 'prerequisite' => 'Release latch', 'response' => 'Flag rises', 'observations' => $observations];
        File::put($process->path . '/result.json', json_encode(['findings' => [], 'action_order' => $order], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    $result = actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]), [
        'inspection_window' => ['start_ms' => 200, 'end_ms' => 800],
    ]);

    if ($expected === null) {
        $result->assertUnprocessable()->assertJsonValidationErrors('inspection');
    } else {
        $result->assertOk()
            ->assertJsonCount(10, 'frame_times_ms')
            ->assertJsonPath('frame_times_ms.0', 0)
            ->assertJsonPath('frame_times_ms.9', 999)
            ->assertJsonPath('action_order.status', $expected)
            ->assertJsonPath('action_order.instruction_quote', $quote);
    }

    expect(TakeReview::query()->count())->toBe(0);
})->with([
    'сначала причина, затем ответ' => ['ordered', 'observed_in_order'],
    'ответ до события' => ['early', 'response_before_prerequisite'],
    'противоречивые признаки' => ['reset', 'insufficient_evidence'],
    'в одном кадре оба уже произошли' => ['simultaneous', 'insufficient_evidence'],
    'показан тот же декодированный кадр' => ['same pixels', 'insufficient_evidence'],
    'метка повторена' => ['duplicate timestamp', null],
    'метка между отсчётами' => ['unsampled', null],
    'выдуманная инструкция' => ['foreign quote', null],
]);

test('отклоняет интервал наблюдения за пределами дубля до анализа', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $project = $ctx['episode']->series()->firstOrFail()->project()->firstOrFail();
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create();
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);

    actingAs($ctx['user'])
        ->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]), [
            'inspection_window' => ['start_ms' => 500, 'end_ms' => 1500],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('inspection_window');
});

test('сопоставляет общее кадрирование с пикселями проверенного исходника', function (bool $localChange): void {
    $disk = Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($ctx['shot'])->for($series->project()->firstOrFail())->create(['input_snapshot' => ['series_id' => $series->id]]);
    $source = base_path('tests/Fixtures/shot.mp4');
    $take->addMedia($source)->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $path = $disk->path('reference.jpg');
    $scale = 'scale=384:-2' . ($localChange ? ',drawbox=x=50:y=40:w=14:h=14:color=white:t=fill' : '');
    Process::run(['ffmpeg', '-v', 'error', '-i', $source, '-map', '0:v:0', '-frames:v', '1', '-vf', $scale, '-threads', '1', '-q:v', '3', $path])->throw();
    $sha = hash_file('sha256', $path);
    $take->addMedia($path)->toMediaCollection(Prompt::SHOT_IMAGE);
    $take->generationOperations()->create(['stage' => 'video', 'status' => 'succeeded', 'request_key' => 'framing', 'idempotency_key' => 'framing',
        'request_snapshot' => [], 'result_snapshot' => ['submission_payload' => ['first_frame_url' => 'https://media.invalid/opening-frame'], 'opening_frame_sha256' => $sha]]);
    Process::fake(['*codex*' => function (PendingProcess $process) {
        $findings = [
            ['kind' => 'staging', 'evidence' => 'Wider crop than submitted.', 'confidence' => 0.98, 'frame_ms' => 0, 'opening_framing_only' => true],
            ['kind' => 'staging', 'evidence' => 'A prop differs from the script.', 'confidence' => 0.97, 'frame_ms' => 0, 'opening_framing_only' => false],
            ['kind' => 'anatomy', 'evidence' => 'Malformed hand.', 'confidence' => 0.96, 'frame_ms' => 0, 'opening_framing_only' => true],
            ['kind' => 'staging', 'evidence' => 'Unexpected camera move.', 'confidence' => 0.95, 'frame_ms' => 900, 'opening_framing_only' => true],
        ];
        File::put($process->path . '/result.json', json_encode(['action_order' => null, 'findings' => $findings], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])
        ->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]), [])
        ->assertOk()
        ->assertJsonPath('opening_framing.near_match', ! $localChange);

    $expected = ['A prop differs from the script.', 'Malformed hand.', 'Unexpected camera move.'];

    if ($localChange) {
        array_unshift($expected, 'Wider crop than submitted.');
        expect($response->json('opening_framing.mean_rgb_difference'))->toBeLessThan(3);
    }

    $response->assertJsonCount(count($expected), 'findings');

    foreach ($expected as $index => $evidence) {
        $response->assertJsonPath("findings.$index.evidence", $evidence);
    }
})->with(['тот же кадр' => false, 'локальное изменение при малой средней разнице' => true]);

test('привязывает распознанное время к видео конкретного дубля', function (): void {
    $disk = Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $project = $ctx['episode']->series()->firstOrFail()->project()->firstOrFail();
    $snapshot = ['audio_mode' => 'native', 'dialogue' => [['start_ms' => 100, 'end_ms' => 450, 'text' => 'Please stop.']]];
    $path = $disk->path('take.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-i', base_path('tests/Fixtures/shot.mp4'), '-f', 'lavfi', '-i', 'sine=frequency=250:duration=1', '-map', '0:v:0', '-map', '1:a:0', '-c:v', 'copy', '-c:a', 'aac', $path])->throw();
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => $snapshot]);
    $take->addMedia($path)->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $otherTake = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => $snapshot, 'take_number' => 2]);
    $otherTake->addMedia($path)->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $route = route('shots.inspection', [...$ctx['params'], 'prompt' => $take]);
    Process::fake(['*codex*' => function (PendingProcess $process) {
        File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

        return Process::result();
    }]);
    $word = ['text' => 'stop!', 'start_ms' => 650, 'end_ms' => 900, 'probability' => 0.99];
    $words = [
        ['text' => 'Please', 'start_ms' => 600, 'end_ms' => 650, 'probability' => 0.95],
        $word,
        ['text' => 'Stop.', 'start_ms' => 920, 'end_ms' => 980, 'probability' => 0.98],
    ];
    $checksum = hash_file('sha256', $path);

    actingAs($ctx['user'])->postJson($route, ['transcript' => ['media_sha256' => str_repeat('b', 64), 'words' => [$word]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transcript.media_sha256');

    actingAs($ctx['user'])->postJson($route, ['transcript' => ['media_sha256' => $checksum, 'words' => [$word, $word]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transcript.words.1');

    actingAs($ctx['user'])->postJson($route, ['transcript' => ['media_sha256' => $checksum, 'words' => $words, 'gaps_rechecked' => true]])
        ->assertOk()
        ->assertJsonPath('dialogue_timing.0.status', 'outside_window')
        ->assertJsonPath('dialogue_repetitions.0', ['after_line' => 1, 'word' => 'Stop', 'start_ms' => 920, 'end_ms' => 980, 'probability' => 0.98])
        ->assertJsonPath('quality.repair_suggestions.0', ['method' => 'retime_dialogue', 'reason' => 'outside_window', 'line' => 1,
            'start_ms' => 600, 'end_ms' => 900, 'target_start_ms' => 100, 'target_end_ms' => 450])
        ->assertJsonPath('quality.repair_suggestions.1', ['method' => 'replace_audio', 'reason' => 'repeated_word',
            'start_ms' => 920, 'end_ms' => 980, 'repetition_index' => 0])
        ->assertJsonPath('dialogue_timing.0.start_delta_ms', 500)
        ->assertJsonPath('dialogue_timing.0.end_delta_ms', 450);

    actingAs($ctx['user'])->postJson($route)
        ->assertOk()
        ->assertJsonPath('speech_evidence.gaps_rechecked', true)
        ->assertJsonPath('dialogue_repetitions.0.start_ms', 920)
        ->assertJsonPath('dialogue_timing.0.observed_start_ms', 600);

    actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $otherTake]))
        ->assertOk()
        ->assertJsonCount(0, 'dialogue_repetitions')
        ->assertJsonCount(0, 'quality.repair_suggestions')
        ->assertJsonPath('speech_evidence.transcript_available', false)
        ->assertJsonPath('dialogue_timing.0.status', 'transcript_unavailable');
});

test('проверяет монтаж по указанию автора или отдельному запросу', function (?bool $continuous, string $camera, bool $manual, bool $checked, ?bool $expected): void {
    $disk = Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture(specification: ['visual_style' => 'Cyanotype photograms']);
    $project = $ctx['episode']->series()->firstOrFail()->project()->firstOrFail();
    $snapshot = ['video_prompt' => 'Camera: ' . json_encode(['description' => $camera], JSON_THROW_ON_ERROR)];

    if ($continuous !== null) {
        $snapshot['direction'] = ['continuous_take' => $continuous];
    }
    $take = Prompt::factory()->for($ctx['shot'])->for($project)->create(['input_snapshot' => $snapshot]);
    $path = $disk->path('switch.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=black:size=64x64:rate=10:duration=1',
        '-vf', "drawbox=color=white:x=0:y=0:w=iw:h=ih:t=fill:enable='gte(t,0.5)'", '-threads', '1', $path])->throw();
    $take->addMedia($path)->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake(['*codex*' => function (PendingProcess $process) {
        File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

        return Process::result();
    }]);
    $route = route('shots.inspection', [...$ctx['params'], 'prompt' => $take]);

    $response = actingAs($ctx['user'])->postJson($route, ['inspect_transitions' => $manual])
        ->assertOk()
        ->assertJsonPath('shot_transitions.continuous_take', $expected)
        ->assertJsonPath('shot_transitions.checked', $checked);

    if ($checked) {
        $response->assertJsonPath('shot_transitions.candidates.0.frame_ms', 500);
        expect($response->json('frame_times_ms'))->toContain(499, 501);
        actingAs($ctx['user'])->postJson($route)
            ->assertOk()
            ->assertJsonPath('shot_transitions.checked', true)
            ->assertJsonPath('shot_transitions.candidates.0.frame_ms', 500);
    } else {
        $response->assertJsonPath('shot_transitions.candidates', null);
    }
    expect($take->refresh()->input_snapshot)->toBe($snapshot);
})->with([
    'непрерывный план' => [true, 'Follow her around the turn.', false, true, true],
    'монтаж разрешён' => [false, 'One continuous take.', false, false, false],
    'крупность без запрета монтажа' => [null, 'Hold a close two-shot.', false, false, null],
    'наблюдение по отдельному запросу' => [null, 'Hold a close two-shot.', true, true, null],
    'однозначное авторское указание в старом плане' => [null, 'No cuts.', false, true, true],
]);

test('инспектор получает только использованный референс персонажа своей серии', function (string $case, bool $attached): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path(''), 'production.frame_count' => $case === 'full' ? 10 : 6]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $owner = $case === 'foreign' ? episodeHttpFixture() : $ctx;
    $cast = $owner['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($cast);
    $hash = hash_file('sha256', $portrait->getPath());

    if ($case === 'revoked') {
        $portrait->setCustomProperty('rights', 'revoked')->save();
    }
    $take = Prompt::factory()
        ->for($ctx['shot'])
        ->for($series->project()->firstOrFail())
        ->create(['input_snapshot' => [
            'series_id' => $series->id,
            'characters' => [['id' => $cast->id, 'character_id' => $cast->character_id, 'name' => $cast->character?->name,
                'references' => [['media_id' => $portrait->id, 'sha256' => $case === 'changed' ? hash('sha256', 'different') : $hash]]]],
            'asset_rights' => [$portrait->id => 'unknown'],
            'reference_media_ids' => $case === 'unused' || $case === 'video' ? [] : [$portrait->id],
            'video_references' => $case === 'video' ? [['media_id' => $portrait->id, 'sha256' => $hash]] : [],
        ]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake(['*codex*' => function (PendingProcess $process) use ($attached, $hash, $case) {
        $files = File::files($process->path . '/references');
        $received = array_map(static fn(SplFileInfo $file): string|false => hash_file('sha256', $file->getPathname()), $files);
        expect(in_array($hash, $received, true))->toBe($attached);
        $frames = match ($case) {
            'invalid' => [9999], 'duplicate' => [0, 0], 'video' => [], default => [0, 900],
        };
        File::put($process->path . '/result.json', json_encode(['findings' => [], 'action_order' => null, 'portrait_observations' => [
            ['readable_frames_ms' => $frames, 'evidence' => $frames === [] ? 'Лицо скрыто.' : 'Виден шрам над бровью.'],
        ]], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])
        ->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]));

    if (in_array($case, ['invalid', 'duplicate'], true)) {
        $response->assertUnprocessable()->assertJsonValidationErrors('inspection');

        return;
    }

    $response->assertOk()
        ->assertJsonPath('quality.characters.coverage', $attached ? [['media_id' => $portrait->id, 'readable_frames' => $case === 'video' ? 0 : 2]] : [])
        ->assertJsonCount($case === 'full' ? 10 : 6, 'frame_times_ms')
        ->assertJsonPath('identity_reference_ids', $attached ? [$portrait->id] : []);
    expect(TakeReview::query()->count())->toBe(0);
})->with([
    ['opening', true], ['invalid', true], ['duplicate', true], ['video', true], ['unused', false], ['changed', false],
    ['revoked', true], ['foreign', false], ['full', false],
]);

test('тишина в окне реплики требует полного измерения', function (int $samples, bool $quiet): void {
    Storage::fake('local');
    $home = Storage::fake('codex');
    $home->put('auth.json', '{}');
    config(['services.codex.home' => $home->path('')]);
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()
        ->for($ctx['shot'])
        ->for($series->project()->firstOrFail())
        ->create(['input_snapshot' => ['audio_mode' => 'native', 'dialogue' => [
            ['start_ms' => 200, 'end_ms' => 650, 'text' => 'Wait.'],
        ]]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Process::fake([
        '*s16le*' => Process::result(output: str_repeat(chr(0), $samples * 2)),
        '*codex*' => function (PendingProcess $process) {
            File::put($process->path . '/result.json', '{"findings":[],"action_order":null}');

            return Process::result();
        },
    ]);

    $response = actingAs($ctx['user'])
        ->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]));

    $response->assertOk()
        ->assertJsonPath('dialogue_acoustics.0.near_silent', $quiet ? true : null)
        ->assertJsonCount($quiet ? 1 : 0, 'findings');

    if ($quiet) {
        $response->assertJsonPath('findings.0.kind', 'audio')
            ->assertJsonPath('findings.0.frame_ms', null);
    }
})->with(['окно целиком' => [16000, true], 'запись обрывается' => [8000, false]]);
