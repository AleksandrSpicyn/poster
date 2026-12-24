<?php

declare(strict_types=1);

use App\Actions\Shots\RecordTakeReviewAction;
use App\Data\Shots\TakeReviewData;
use App\Models\Prompt;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('экспортирует отмеченный фрагмент отдельно от исходника при повторном запросе', function (string $disk): void {
    Storage::fake('local');
    Storage::fake('s3');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($series->project()->firstOrFail())->for($ctx['shot'])->create();
    $source = $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO, $disk);
    $review = TakeReviewData::validateAndCreate(['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'partial',
        'defects' => [['start_ms' => 0, 'end_ms' => 200, 'kind' => 'motion', 'evidence' => 'Скачок', 'confidence' => 1]],
        'usable_intervals' => [['start_ms' => 200, 'end_ms' => 800]]]);
    app(RecordTakeReviewAction::class)->run($series->project_id, $ctx['shot']->id, $take->id, $review, $ctx['user']);
    $url = route('shots.fragments.store', [...$ctx['params'], 'prompt' => $take, 'version' => 1, 'interval' => 0]);

    $id = actingAs($ctx['user'])->postJson($url)->assertOk()->json('media_id');
    actingAs($ctx['user'])->postJson($url)->assertOk()->assertJsonPath('media_id', $id);
    $all = route('shots.fragments.store', [...$ctx['params'], 'prompt' => $take, 'version' => 1, 'interval' => 'all']);
    actingAs($ctx['user'])->postJson($all)->assertOk()->assertJsonPath('media_id', $id);
    $fragment = $take->refresh()->getMedia(Prompt::SHOT_FRAGMENT)->sole();
    expect($fragment->getCustomProperty('source_sha256'))->toBe(hash_file('sha256', base_path('tests/Fixtures/shot.mp4')))
        ->and($fragment->getCustomProperty('checksum'))->toBe(hash_file('sha256', $fragment->getPath()));
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
    file_put_contents($fragment->getPath(), 'changed');
    actingAs($ctx['user'])->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('fragment');
})->with(['local', 's3']);

test('склеивает все отмеченные интервалы в отдельную проверенную версию', function (bool $sound): void {
    $disk = Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($series->project()->firstOrFail())->for($ctx['shot'])->create();
    $path = $disk->path('colors.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i',
        'color=red:s=96x64:r=25:d=0.4[r];color=green:s=96x64:r=25:d=0.4[g];color=blue:s=96x64:r=25:d=0.4[b];[r][g][b]concat=n=3:v=1:a=0',
        ...($sound ? ['-itsoffset', '0.2', '-f', 'lavfi', '-i', 'anullsrc=d=0.6:r=48000'] : []), '-threads', '1', $path])
        ->throw();
    $source = $take->addMedia($path)->toMediaCollection(Prompt::SHOT_VIDEO);
    $hash = hash_file('sha256', $source->getPath());
    $spans = [['start_ms' => 0, 'end_ms' => 400], ['start_ms' => 800, 'end_ms' => 1200]];
    $review = TakeReviewData::validateAndCreate(['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'partial',
        'defects' => [['start_ms' => 400, 'end_ms' => 800, 'kind' => 'motion', 'evidence' => 'Скачок', 'confidence' => 1]],
        'usable_intervals' => $spans]);
    app(RecordTakeReviewAction::class)->run($series->project_id, $ctx['shot']->id, $take->id, $review, $ctx['user']);
    $url = route('shots.fragments.store', [...$ctx['params'], 'prompt' => $take, 'version' => 1, 'interval' => 'all']);

    $id = actingAs($ctx['user'])->postJson($url)->assertOk()->json('media_id');

    actingAs($ctx['user'])->postJson($url)->assertOk()->assertJsonPath('media_id', $id);
    $file = $take->refresh()->getMedia(Prompt::SHOT_FRAGMENT)->sole();
    $pixels = Process::run(['ffmpeg', '-v', 'error', '-i', $file->getPath(), '-vf', 'scale=1:1', '-pix_fmt', 'rgb24', '-f', 'rawvideo', '-'])
        ->throw()->output();
    expect(strlen($pixels))->toBe(60)
        ->and(ord($pixels[27]))->toBeGreaterThan(200)
        ->and(ord($pixels[32]))->toBeGreaterThan(200)
        ->and($file->getCustomProperty('intervals'))->toBe($spans)
        ->and($file->getCustomProperty('duration_ms'))->toBe(800)
        ->and($file->getCustomProperty('has_audio'))->toBe($sound)
        ->and($file->getCustomProperty('source_sha256'))->toBe($hash)
        ->and(hash_file('sha256', $source->getPath()))->toBe($hash)
        ->and($disk->allFiles('shot-work'))->toBe([]);

    file_put_contents($file->getPath(), 'changed');
    actingAs($ctx['user'])->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('fragment');
})->with([true, false]);

test('не выдаёт неполный монтаж при интервале между кадрами', function (): void {
    $disk = Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($series->project()->firstOrFail())->for($ctx['shot'])->create();
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $review = TakeReviewData::validateAndCreate(['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'partial',
        'defects' => [['start_ms' => 200, 'end_ms' => 400, 'kind' => 'motion', 'evidence' => 'Скачок', 'confidence' => 1]],
        'usable_intervals' => [['start_ms' => 1, 'end_ms' => 2], ['start_ms' => 400, 'end_ms' => 900]]]);
    app(RecordTakeReviewAction::class)->run($series->project_id, $ctx['shot']->id, $take->id, $review, $ctx['user']);
    $url = route('shots.fragments.store', [...$ctx['params'], 'prompt' => $take, 'version' => 1, 'interval' => 'all']);

    actingAs($ctx['user'])->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('fragment');

    expect($take->refresh()->getMedia(Prompt::SHOT_FRAGMENT))->toBeEmpty()
        ->and($disk->allFiles('shot-work'))->toBe([]);
});
