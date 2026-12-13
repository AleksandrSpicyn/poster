<?php

declare(strict_types=1);

use App\Classes\Story\Snapshot;
use App\Data\Shots\PreparationCostReportData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetMetrics;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Repositories\EpisodeRevisionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\consoleCommand;
use function Tests\Support\episodeHttpFixture;

test('сверка включает брак и подготовку в стоимость принятых секунд', function (): void {
    $disk = Storage::fake('local');
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $revision = $ctx['revision'];
    $shot = $ctx['shot'];
    $project = $series->project()->firstOrFail();
    $external = Prompt::factory()->create();
    $first = Prompt::factory()->for($project)->for($shot)->create(['take_number' => 1, 'generated' => true]);
    $second = Prompt::factory()->for($project)->for($shot)->create(['take_number' => 2, 'generated' => true]);

    $copy = Prompt::factory()->for($project)->for($shot)->create(['take_number' => 3, 'generated' => true,
        'input_snapshot' => ['reused_from' => ['prompt_id' => $second->id]]]);
    $montageCopy = Prompt::factory()->for($project)->for($shot)->create(['take_number' => 4, 'generated' => true,
        'input_snapshot' => ['reused_from' => ['prompt_id' => $copy->id]]]);
    $import = Prompt::factory()->for($project)->for($shot)->create(['take_number' => 5, 'generated' => true,
        'input_snapshot' => ['imported_media_id' => 888]]);

    foreach ([$first, $second] as $take) {
        DB::table('generation_provider_usage')->insert(['provider' => 'loopling', 'external_id' => 'video-' . $take->id,
            'prompt_id' => $take->id, 'status' => 'succeeded', 'observed_at' => now(), 'currency' => 'USD', 'charge_e8' => 100_000_000]);
    }
    $clip = ['shot_id' => $shot->id, 'prompt_id' => $montageCopy->id, 'trim_start_ms' => 100, 'trim_end_ms' => 2100];
    $assembly = EpisodeAssembly::factory()->for($revision)->ready()->create(['accepted_at' => now(), 'manifest' => ['shots' => [$clip]]]);
    $ctx['episode']->update(['accepted_assembly_id' => $assembly->id]);
    $ids = ['project' => $project->id, 'series' => $series->id, 'revision' => $revision->id];
    $args = ['project_id' => $project->id, 'series_id' => $series->id, 'revision_id' => $revision->id];
    config(['production.mcp_read_project_id' => $project->id]);
    $cohort = app(EpisodeRevisionRepository::class)->qualityCohort($revision->id, $series->id, $project->id);
    expect($cohort)->not->toBeNull();
    $hash = PreparationCostReportData::cohortHash($cohort ?? throw new LogicException());
    $report = ['cohort_hash' => $hash, 'report_reference' => 'archive-statement-12', 'lines' => [
        ['receipt_line' => 'image-41', 'currency' => 'USD', 'amount_e8' => 50_000_000],
    ]];
    $file = $disk->path('report.json');
    $disk->put('report.json', json_encode($report, JSON_THROW_ON_ERROR));
    $command = 'billing:reconcile-preparation';

    PosterServer::tool(GetMetrics::class, $args)->assertStructuredContentPath('metrics.attributable_cost_per_approved_second', null);
    consoleCommand($command, $ids)->expectsOutput('cohort_hash=' . $hash)->assertSuccessful();
    consoleCommand($command, [...$ids, 'series' => $series->id + 1, '--file' => $file])->assertFailed();
    consoleCommand($command, [...$ids, '--file' => $file])->assertSuccessful();
    consoleCommand($command, [...$ids, '--file' => $file])->assertSuccessful();
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.takes_without_receipt', 3)
        ->assertStructuredContentPath('metrics.takes_with_unresolved_video_cost', 0)
        ->assertStructuredContentPath('metrics.average_paid_attempts', 2)
        ->assertStructuredContentPath('metrics.attributable_cost_per_approved_second.0.per_approved_second_e8', 125_000_000);

    $copy->update(['input_snapshot' => ['reused_from' => ['prompt_id' => $external->id]]]);
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.takes_with_unresolved_video_cost', 1)
        ->assertStructuredContentPath('metrics.attributable_cost_per_approved_second', null);
    $copy->update(['input_snapshot' => ['reused_from' => ['prompt_id' => $second->id]]]);

    $disk->put('report.json', json_encode([...$report, 'lines' => [$report['lines'][0], $report['lines'][0]]], JSON_THROW_ON_ERROR));
    consoleCommand($command, [...$ids, '--file' => $file, '--previous' => Snapshot::hash($report)])->assertFailed();
    $disk->put('report.json', json_encode([...$report, 'lines' => []], JSON_THROW_ON_ERROR));
    consoleCommand($command, [...$ids, '--file' => $file])->assertFailed();
    consoleCommand($command, [...$ids, '--file' => $file, '--previous' => Snapshot::hash($report)])->assertSuccessful();
    PosterServer::tool(GetMetrics::class, $args)->assertStructuredContentPath('metrics.attributable_cost_per_approved_second.0.preparation_e8', 0);

    $second->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::SUBMITTED,
        'request_key' => 'another-video', 'idempotency_key' => 'another-video', 'request_snapshot' => []]);
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.preparation_report_current', false)
        ->assertStructuredContentPath('metrics.video_operations_without_receipt', 1)
        ->assertStructuredContentPath('metrics.average_paid_attempts', null)
        ->assertStructuredContentPath('metrics.attributable_cost_per_approved_second', null);
    consoleCommand($command, [...$ids, '--file' => $file])->assertFailed();

    $assembly->update(['manifest' => ['shots' => [[...$clip, 'prompt_id' => $import->id]]]]);
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.takes_with_unresolved_video_cost', 1);
});
