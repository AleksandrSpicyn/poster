<?php

declare(strict_types=1);

use App\Actions\Shots\PreviewVideoApprovalAction;
use App\Actions\Shots\RequestShotGenerationAction;
use App\Actions\Shots\SubmitShotGenerationAction;
use App\Classes\Billing\LooplingQuote;
use App\Classes\Generators\ImageGenerator\ImageGenerator;
use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\SubmitGeneration;
use App\Models\Prompt;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\mock;
use function Pest\Laravel\travel;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('одно согласование ограничивает сумму, снимок и срок выдачи видеозадания', function (bool $expire): void {
    Storage::fake('local');
    Storage::fake('public');
    $ctx = episodeHttpFixture();
    $shot = $ctx['shot'];
    $series = $ctx['episode']->series()->firstOrFail();
    $series->update(['specification' => [...$series->specification, 'video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']]);
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_submit_enabled' => true]);
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    serialReferenceMedia($character);
    $shot->update([
        'camera' => [...$shot->camera, 'direction' => ['review_frame' => true]],
        'dialogue' => [['character_id' => $character->character_id, 'text' => 'Who is there?']],
    ]);
    $frame = file_get_contents(base_path('tests/Fixtures/portrait.png'));
    assert(is_string($frame));
    Storage::disk('public')->put('generated-images/approval.png', $frame);
    mock(ImageGenerator::class)->shouldReceive('generate')->once()->andReturn(Storage::disk('public')->url('generated-images/approval.png'));
    Bus::fake();
    $take = app(RequestShotGenerationAction::class)->run($shot, $ctx['user']);
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($take->generationOperations()->sole()->id);

    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    $url = route('shots.submit-approval', [...$ctx['params'], 'prompt' => $take, 'operation' => $video]);
    $preview = app(PreviewVideoApprovalAction::class)->run($series, $take, $video, null);
    $payload = ['acknowledged_warnings_hash' => $preview['warnings_hash'], 'payload_hash' => $preview['payload_hash'], 'input_hash' => $take->input_hash, 'frame_sha256' => hash('sha256', $frame), 'max_usd_cents' => 100];

    expect($preview['warnings']['missing_dialogue_delivery_lines'] ?? null)->toBe([1]);
    actingAs($ctx['user'])->postJson($url, [...$payload, 'max_usd_cents' => 1])->assertUnprocessable();
    actingAs($ctx['user'])->postJson($url, [...$payload, 'frame_sha256' => str_repeat('0', 64)])->assertUnprocessable();
    actingAs($ctx['user'])->postJson($url, [...$payload, 'payload_hash' => str_repeat('0', 64)])->assertUnprocessable();
    actingAs($ctx['user'])->postJson($url, [...$payload, 'acknowledged_warnings_hash' => null])->assertUnprocessable()->assertJsonValidationErrors('warnings');
    $grant = actingAs($ctx['user'])->postJson($url, $payload)->assertOk()->json();
    assert(is_array($grant) && is_string($grant['id']) && is_string($grant['hash']));
    actingAs($ctx['user'])->postJson($url, $payload)->assertOk()->assertJsonPath('id', $grant['id']);
    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW);
    Bus::fake();
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id,
        'operation_id' => $video->id, 'approval_id' => $grant['id'], 'snapshot_hash' => $grant['hash']];

    PosterServer::tool(SubmitGeneration::class, [...$args, 'snapshot_hash' => str_repeat('0', 64)])
        ->assertHasErrors(['approval_unavailable']);

    if ($expire) {
        travel(16)->minutes();
        PosterServer::tool(SubmitGeneration::class, $args)->assertHasErrors(['approval_inactive']);
        Bus::assertNothingDispatched();
    } else {
        PosterServer::tool(SubmitGeneration::class, $args)->assertStructuredContentPath('job_id', $video->id);
        PosterServer::tool(SubmitGeneration::class, $args)->assertStructuredContentPath('job_id', $video->id);
        Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
        travel(16)->minutes();
        $submit->run($video->id);
        expect($video->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW);
    }

    Http::assertNothingSent();
})->with(['срок действует' => false, 'срок истёк' => true]);

test('разрешает снижение тарифа для того же расчётного объёма', function (int $rateDelta, int $extraSeconds, bool $allowed, bool $legacy = false): void {
    Storage::fake('local');
    Bus::fake();
    $ctx = episodeHttpFixture();
    $shot = $ctx['shot'];
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    config(['production.mcp_read_project_id' => $project->id, 'production.mcp_submit_enabled' => true]);
    $current = LooplingQuote::forClip('magi-2', '1080p', 10, null);
    $rate = $current['rate_e4'] + $rateDelta;
    $billable = 10 + $extraSeconds;
    $snapshot = [
        'video_prompt' => 'Героиня застёгивает ремень.', 'characters' => [],
        'video' => ['provider' => 'loopling', 'model' => 'magi-2', 'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p', 'generate_audio' => true],
        'loopling_quote' => [...$current, 'rate_e4' => $rate, 'billable_seconds' => $billable, 'estimated_cents' => intdiv($rate * $billable + 99, 100)],
    ];
    $take = Prompt::factory()->for($project)->for($shot)->create(['input_hash' => Snapshot::hash($snapshot)]);
    $take->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_IMAGE);
    $operation = $take->generationOperations()->create([
        'stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::FRAME_REVIEW,
        'request_key' => 'rate-change', 'idempotency_key' => 'rate-change', 'request_snapshot' => $snapshot,
    ]);
    $params = [...$ctx['params'], 'prompt' => $take, 'operation' => $operation];

    $preview = actingAs($ctx['user'])
        ->getJson(route('shots.submit-approval.preview', $params))
        ->assertOk()
        ->assertJsonPath('estimate', $allowed ? $current : null);
    $response = actingAs($ctx['user'])
        ->postJson(route('shots.submit-approval', $params), [
            'input_hash' => $take->input_hash, 'frame_sha256' => $preview->json('frame_sha256'), 'payload_hash' => $preview->json('payload_hash'),
            'max_usd_cents' => $current['estimated_cents'],
        ]);

    if (! $allowed) {
        $response->assertUnprocessable()->assertJsonValidationErrors('budget');
        Bus::assertNothingDispatched();

        return;
    }

    $response->assertOk()->assertJsonPath('estimated_usd_cents', $current['estimated_cents']);

    if ($legacy) {
        $receipt = $operation->refresh()->result_snapshot;
        $grant = $receipt['submit_approval'] ?? null;

        if (! is_array($grant)) {
            throw new RuntimeException('Ожидалось сохранённое разрешение.');
        }
        unset($grant['rate_e4']);
        $operation->update(['result_snapshot' => [...($receipt ?? []), 'submit_approval' => [
            ...$grant, 'estimated_usd_cents' => $snapshot['loopling_quote']['estimated_cents'], 'max_usd_cents' => $snapshot['loopling_quote']['estimated_cents'],
        ]]]);
    }

    PosterServer::tool(SubmitGeneration::class, [
        'project_id' => $project->id, 'series_id' => $series->id, 'shot_id' => $shot->id, 'operation_id' => $operation->id,
        'approval_id' => $response->json('id'), 'snapshot_hash' => $response->json('hash'),
    ])->assertStructuredContentPath('job_id', $operation->id);

    $receipt = $operation->refresh()->result_snapshot;
    expect(data_get($receipt, 'submit_approval.reserved_usd_cents'))->toBe($current['estimated_cents'])
        ->and(data_get($receipt, 'submit_approval.reserved_rate_e4'))->toBe($current['rate_e4'])
        ->and(Snapshot::hash($operation->request_snapshot))->toBe($take->input_hash);
    Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    Http::assertNothingSent();
})->with([
    'новый тариф ниже' => [100, 0, true],
    'тариф снизился после выдачи старого разрешения' => [100, 0, true, true],
    'новый тариф выше' => [-1, 0, false],
    'иной расчётный объём' => [100, 1, false],
]);
