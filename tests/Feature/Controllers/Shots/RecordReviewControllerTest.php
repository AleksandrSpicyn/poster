<?php

declare(strict_types=1);

use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetMetrics;
use App\Mcp\Tools\ListTakes;
use App\Mcp\Tools\ProposeRepair;
use App\Mcp\Tools\RecordReview;
use App\Models\Prompt;
use App\Models\TakeReview;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('владелец сохраняет пригодный интервал и историю оценок', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $shot = $ctx['shot'];
    $planned = ['aspect' => 'prop', 'subject' => 'замок', 'value' => 'закрыт'];
    $take = Prompt::factory()->for($series->project()->firstOrFail())->for($shot)->create(['take_number' => 1, 'input_snapshot' => ['planned_state' => ['after' => [$planned]]]]);
    $media = $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    $url = route('shots.reviews.store', [...$ctx['params'], 'prompt' => $take]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id, 'take_id' => $take->id];
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_review_enabled' => true]);
    $review = ['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'partial', 'observed_state' => [[...$planned, 'value' => 'открыт']],
        'defects' => [['start_ms' => 0, 'end_ms' => 300, 'kind' => 'motion', 'evidence' => 'Дрожание рук', 'confidence' => 0.8]],
        'usable_intervals' => [['start_ms' => 300, 'end_ms' => 1000]]];

    PosterServer::tool(RecordReview::class, [...$args, 'review' => $review])->assertStructuredContentPath('source', 'recommendation');
    PosterServer::tool(RecordReview::class, [...$args, 'review' => $review])->assertStructuredContentPath('version', 1);
    PosterServer::tool(ProposeRepair::class, $args)->assertStructuredContentPath('method', 'trim')->assertStructuredContentPath('intervals.0.start_ms', 300);
    $human = [...$review, 'review_seconds' => 37, 'request_id' => (string) Str::uuid(), 'expected_version' => 1];
    actingAs($ctx['user'])->postJson($url, [...$human, 'usable_intervals' => [['start_ms' => 300, 'end_ms' => 1001]]])->assertUnprocessable();
    actingAs($ctx['user'])->postJson($url, $human)->assertOk()->assertJsonPath('usable_ms', 700)
        ->assertJsonPath('continuity_differences.0.planned', 'закрыт')
        ->assertJsonPath('continuity_differences.0.observed', 'открыт');
    actingAs($ctx['user'])->postJson($url, $human)->assertOk()->assertJsonPath('version', 2);
    actingAs($ctx['user'])->postJson($url, [...$human, 'request_id' => (string) Str::uuid()])->assertUnprocessable();

    expect(TakeReview::query()->count())->toBe(2)
        ->and(TakeReview::query()->whereNull('user_id')->sole()->media_sha256)->toBe(hash_file('sha256', $media->getPath()))
        ->and(TakeReview::query()->where('user_id', $ctx['user']->id)->sole()->duration_ms)->toBe(1000);
    $later = [...$review, 'defects' => [[...$review['defects'][0], 'kind' => 'identity']], 'request_id' => (string) Str::uuid(), 'expected_version' => 2];
    PosterServer::tool(RecordReview::class, [...$args, 'review' => $later])
        ->assertStructuredContentPath('version', 3);

    PosterServer::tool(ProposeRepair::class, $args)
        ->assertStructuredContentPath('source', 'human')
        ->assertStructuredContentPath('review_version', 2)
        ->assertStructuredContentPath('export_interval', 'all');
    PosterServer::tool(ListTakes::class, ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id])
        ->assertStructuredContentPath('takes.0.review_version', 3)
        ->assertStructuredContentPath('takes.0.defects_review_version', 2)
        ->assertStructuredContentPath('takes.0.defects.0.kind', 'motion');
    $rejected = [...$human, 'review_seconds' => 19, 'decision' => 'rejected', 'request_id' => (string) Str::uuid(), 'expected_version' => 3, 'usable_intervals' => [],
        'defects' => [[...$review['defects'][0], 'kind' => 'anatomy']]];
    actingAs($ctx['user'])->postJson($url, $rejected)->assertOk();

    PosterServer::tool(ProposeRepair::class, $args)
        ->assertStructuredContentPath('method', 'masked_inpaint')
        ->assertStructuredContentPath('repair_regions.0.end_ms', 300)
        ->assertStructuredContentPath('workflow_template.9.class_type', 'ImageCompositeMasked');
    $metrics = [...$args, 'revision_id' => $ctx['revision']->id];
    PosterServer::tool(GetMetrics::class, $metrics)
        ->assertStructuredContentPath('metrics.first_pass_yield', 0);
    actingAs($ctx['user'])->postJson($url, [...$rejected, 'request_id' => (string) Str::uuid(), 'expected_version' => 4,
        'decision' => 'accepted', 'review_seconds' => null, 'defects' => []])->assertOk();
    PosterServer::tool(GetMetrics::class, $metrics)
        ->assertStructuredContentPath('metrics.human_review_entries', 3)
        ->assertStructuredContentPath('metrics.timed_reviews', 2)
        ->assertStructuredContentPath('metrics.untimed_reviews', 1)
        ->assertStructuredContentPath('metrics.recorded_review_seconds', 56)
        ->assertStructuredContentPath('metrics.accepted_first_takes', 1)
        ->assertStructuredContentPath('metrics.first_pass_yield', 1);
    $second = Prompt::factory()->for($series->project()->firstOrFail())->for($shot)->create(['take_number' => 2, 'generated' => true]);
    $second->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO);
    Prompt::factory()->for($series->project()->firstOrFail())->for($shot)->create(['take_number' => 3, 'generated' => true,
        'input_snapshot' => ['reused_from' => ['prompt_id' => $take->id]]]);
    Prompt::factory()->for($series->project()->firstOrFail())->for($shot)->create(['take_number' => 4, 'generated' => true,
        'input_snapshot' => ['imported_media_id' => $media->id]]);
    PosterServer::tool(GetMetrics::class, $metrics)
        ->assertStructuredContentPath('metrics.original_video_defects.videos', 2)
        ->assertStructuredContentPath('metrics.original_video_defects.reviewed', 1)
        ->assertStructuredContentPath('metrics.original_video_defects.rate', null);

    $secondUrl = route('shots.reviews.store', [...$ctx['params'], 'prompt' => $second]);
    actingAs($ctx['user'])->postJson($secondUrl, [...$rejected, 'request_id' => (string) Str::uuid(), 'expected_version' => 0,
        'defects' => [[...$review['defects'][0], 'kind' => 'identity'], [...$review['defects'][0], 'kind' => 'continuity']]])->assertOk();

    PosterServer::tool(GetMetrics::class, $metrics)
        ->assertStructuredContentPath('metrics.original_video_defects.reviewed', 2)
        ->assertStructuredContentPath('metrics.original_video_defects.with_identity_or_continuity_defect', 1)
        ->assertStructuredContentPath('metrics.original_video_defects.rate', 0.5);
    file_put_contents($media->getPath(), 'changed');
    PosterServer::tool(ProposeRepair::class, $args)->assertHasErrors(['review_source_changed']);
    Http::assertNothingSent();
});

test('отказ без причины можно исправить с тем же номером запроса', function (bool $recommendation): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $take = Prompt::factory()
        ->for($series->project()->firstOrFail())
        ->for($ctx['shot'])
        ->create();
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))
        ->preservingOriginal()
        ->toMediaCollection(Prompt::SHOT_VIDEO);
    $url = route('shots.reviews.store', [...$ctx['params'], 'prompt' => $take]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id, 'take_id' => $take->id];
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_review_enabled' => true]);
    $review = ['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'rejected'];
    $defect = ['start_ms' => 400, 'end_ms' => 600, 'kind' => 'continuity', 'evidence' => 'Ключ исчезает из руки.', 'confidence' => 1];

    foreach ([[], [[...$defect, 'evidence' => '   ']]] as $defects) {
        $invalid = [...$review, 'defects' => $defects];

        if ($recommendation) {
            PosterServer::tool(RecordReview::class, [...$args, 'review' => $invalid])->assertHasErrors();
        } else {
            actingAs($ctx['user'])->postJson($url, $invalid)->assertUnprocessable();
        }

        expect(TakeReview::query()->count())->toBe(0);
    }

    $valid = [...$review, 'defects' => [$defect]];

    if ($recommendation) {
        PosterServer::tool(RecordReview::class, [...$args, 'review' => $valid])->assertStructuredContentPath('version', 1);
    } else {
        actingAs($ctx['user'])->postJson($url, $valid)->assertOk()->assertJsonPath('version', 1);
    }

    $saved = TakeReview::query()->sole();
    expect($saved->user_id)->toBe($recommendation ? null : $ctx['user']->id)
        ->and($saved->request_id)->toBe($review['request_id'])
        ->and(data_get($saved->observations, 'defects.0.evidence'))->toBe($defect['evidence'])
        ->and($saved->usable_ms)->toBe(0);
})->with(['кабинет' => false, 'MCP' => true]);

test('противоречивые наблюдения нельзя скрыть порядком записи', function (): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $fact = ['aspect' => 'prop', 'subject' => 'ключ', 'value' => 'в руке'];
    $take = Prompt::factory()
        ->for($ctx['episode']->series()->firstOrFail()->project()->firstOrFail())
        ->for($ctx['shot'])
        ->create(['input_snapshot' => ['planned_state' => ['after' => [$fact]]]]);
    $take->addMedia(base_path('tests/Fixtures/shot.mp4'))
        ->preservingOriginal()
        ->toMediaCollection(Prompt::SHOT_VIDEO);
    $url = route('shots.reviews.store', [...$ctx['params'], 'prompt' => $take]);
    $review = ['request_id' => (string) Str::uuid(), 'expected_version' => 0, 'decision' => 'accepted'];
    $observed = [...$fact, 'value' => 'на столе'];

    actingAs($ctx['user'])
        ->postJson($url, [...$review, 'observed_state' => [$observed, $fact]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('observed_state');

    expect(TakeReview::query()->count())->toBe(0);

    actingAs($ctx['user'])
        ->postJson($url, [...$review, 'observed_state' => [$observed]])
        ->assertOk()
        ->assertJsonPath('version', 1)
        ->assertJsonPath('continuity_differences.0.observed', 'на столе');
});
