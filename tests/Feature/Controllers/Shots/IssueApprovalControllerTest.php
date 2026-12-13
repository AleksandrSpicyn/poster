<?php

declare(strict_types=1);

use App\Actions\Shots\PreviewVideoApprovalAction;
use App\Actions\Shots\RequestShotGenerationAction;
use App\Actions\Shots\SubmitShotGenerationAction;
use App\Classes\Generators\ImageGenerator\ImageGenerator;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\SubmitGeneration;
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
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $shot->update(['camera' => [...$shot->camera, 'direction' => ['review_frame' => true]]]);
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
