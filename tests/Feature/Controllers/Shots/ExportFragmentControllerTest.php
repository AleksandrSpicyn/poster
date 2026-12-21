<?php

declare(strict_types=1);

use App\Actions\Shots\RecordTakeReviewAction;
use App\Data\Shots\TakeReviewData;
use App\Models\Prompt;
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
    $fragment = $take->refresh()->getMedia(Prompt::SHOT_FRAGMENT)->sole();
    expect($fragment->getCustomProperty('source_sha256'))->toBe(hash_file('sha256', base_path('tests/Fixtures/shot.mp4')))
        ->and($fragment->getCustomProperty('checksum'))->toBe(hash_file('sha256', $fragment->getPath()));
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
})->with(['local', 's3']);
