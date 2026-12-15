<?php

declare(strict_types=1);

use App\Classes\Billing\LooplingQuote;
use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\SubmitGeneration;
use App\Models\GenerationOperation;
use App\Models\ProductionRun;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\episodeHttpFixture;

/** @param array<string, mixed> $overrides */
function developmentVideoOperation(Series $series, Shot $shot, int $number, array $overrides = []): GenerationOperation
{
    $snapshot = [...[
        'series_id' => $series->id, 'video_prompt' => 'A hand closes the door.', 'characters' => [], 'asset_rights' => [],
        'video' => ['provider' => 'loopling', 'model' => 'magi-2', 'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p', 'generate_audio' => true],
        'loopling_quote' => LooplingQuote::forClip('magi-2', '1080p', 10, null),
    ], ...$overrides];
    $take = Prompt::factory()->for($shot)->create(['project_id' => $series->project_id, 'take_number' => $number, 'input_hash' => Snapshot::hash($snapshot)]);
    $take->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_IMAGE);

    return $take->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::FRAME_REVIEW,
        'request_key' => "dev-$number", 'idempotency_key' => "dev-$number", 'request_snapshot' => $snapshot]);
}

function configureDevelopmentVideo(Series $series): void
{
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_submit_enabled' => true,
        'production.development_enabled' => true, 'production.development_project_id' => $series->project_id, 'production.development_series_id' => $series->id,
        'production.development_owner_id' => $series->project()->firstOrFail()->owner_id, 'production.development_max_usd_cents' => 65, 'production.development_budget_cents' => 100]);
}

test('повтор разработки сохраняет одно разрешение и резервирует остаток для других операций', function (): void {
    Storage::fake('local');
    Bus::fake();
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    configureDevelopmentVideo($series);
    $asset = $series->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Series::ASSETS);
    $operation = developmentVideoOperation($series, $ctx['shot'], 1, ['asset_rights' => [$asset->id => 'unknown'], 'missing_dialogue_delivery_lines' => [1]]);
    $second = developmentVideoOperation($series, $ctx['shot'], 2);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id, 'operation_id' => $operation->id, 'asset_id' => $asset->id];

    PosterServer::tool(SubmitGeneration::class, $args)->assertStructuredContentPath('job_id', $operation->id);
    $grant = $operation->refresh()->result_snapshot['submit_approval'] ?? null;
    PosterServer::tool(SubmitGeneration::class, $args)->assertStructuredContentPath('job_id', $operation->id);
    PosterServer::tool(SubmitGeneration::class, [...$args, 'asset_id' => null])->assertHasErrors(['approval_mismatch']);
    PosterServer::tool(SubmitGeneration::class, [...$args, 'operation_id' => $second->id])->assertHasErrors(['development_budget_exceeded']);

    expect($operation->refresh()->result_snapshot['submit_approval'] ?? null)->toBe($grant)
        ->and(data_get($grant, 'approved_by'))->toBe($ctx['user']->id)
        ->and(data_get($grant, 'development'))->toBeTrue()
        ->and(data_get($grant, 'warnings_hash'))->toBe(Snapshot::hash(['missing_dialogue_delivery_lines' => [1], 'unverified_rights_ids' => [$asset->id], 'frame_rights_unknown' => true]))
        ->and(data_get($grant, 'reserved_usd_cents'))->toBe(62)
        ->and($second->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW)
        ->and(data_get($second->result_snapshot, 'submit_approval'))->toBeNull();
    Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    Http::assertNothingSent();
});

test('закрывает временное согласование при изменении условий', function (string $condition, string $error): void {
    Storage::fake('local');
    Bus::fake();
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    configureDevelopmentVideo($series);
    $asset = $series->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Series::ASSETS);
    $operation = developmentVideoOperation($series, $ctx['shot'], 1, ['asset_rights' => [$asset->id => 'unknown'],
        'missing_dialogue_delivery_lines' => []]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $ctx['shot']->id, 'operation_id' => $operation->id];

    match ($condition) {
        'disabled' => config(['production.development_enabled' => false]),
        'owner' => config(['production.development_owner_id' => $ctx['user']->id + 1]),
        'series' => config(['production.development_series_id' => $series->id + 1]),
        'project' => config(['production.development_project_id' => $series->project_id + 1]),
        'cap' => config(['production.development_max_usd_cents' => 61]),
        'run' => $operation->update(['production_run_id' => ProductionRun::factory()->create()->id]),
        'rights' => $asset->setCustomProperty('rights', 'restricted')->save(),
        'grant' => $args['snapshot_hash'] = str_repeat('a', 64),
        default => null,
    };

    PosterServer::tool(SubmitGeneration::class, $args)->assertHasErrors([$error]);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW)
        ->and(data_get($operation->result_snapshot, 'submit_approval'))->toBeNull();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
})->with([
    ['disabled', 'development_approval_unavailable'], ['owner', 'development_approval_unavailable'],
    ['series', 'development_approval_unavailable'], ['project', 'development_approval_unavailable'],
    ['run', 'development_approval_unavailable'], ['cap', 'development_budget_exceeded'],
    ['rights', 'development_rights_changed'], ['grant', 'invalid_arguments'],
]);
