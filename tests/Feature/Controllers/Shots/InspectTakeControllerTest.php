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
        File::put(($process->path ?? '') . '/result.json', json_encode(['findings' => [['kind' => 'continuity', 'evidence' => 'На первом кадре исчез ремень.',
            'confidence' => 0.75, 'frame_ms' => $sampled ? $time : 0]]], JSON_THROW_ON_ERROR));

        return Process::result();
    }]);

    $response = actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()->assertJsonPath('source', 'recommendation')->assertJsonPath('duration_ms', 1000)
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
    $attached = $variant === 'valid';
    Process::fake(['*codex*' => function (PendingProcess $process) use ($attached, $hash) {
        $references = File::files($process->path . '/references');
        $received = array_map(static fn(SplFileInfo $file): string|false => hash_file('sha256', $file->getPathname()), $references);
        expect($received)->toHaveCount(10)
            ->and(in_array($hash, $received, true))->toBe($attached);
        File::put($process->path . '/result.json', '{"findings":[]}');

        return Process::result();
    }]);

    actingAs($ctx['user'])->postJson(route('shots.inspection', [...$ctx['params'], 'prompt' => $take]))
        ->assertOk()
        ->assertJsonPath('intermediate_frame.reference_attached', $attached)
        ->assertJsonPath('intermediate_frame.sampled', true)
        ->assertJsonCount($attached ? 9 : 10, 'frame_times_ms');
})->with(['valid', 'revoked', 'changed', 'foreign']);
