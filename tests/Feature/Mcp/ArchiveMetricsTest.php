<?php

declare(strict_types=1);

use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetMetrics;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\assemblyFixture;
use function Tests\Support\episodeHttpFixture;

require_once dirname(__DIR__, 2) . '/Support/Assemblies.php';

test('старая монтажная ведомость учитывает обрезанное видео сериала и проверяет принадлежность', function (): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $take, 'media' => $original] = assemblyFixture();
    $episode = $revision->episode()->firstOrFail();
    $series = $episode->series()->firstOrFail();
    $other = episodeHttpFixture()['episode']->series()->firstOrFail();
    $hash = hash_file('sha256', $original->getPath());
    $copy = $series->addMedia($original->getPath())->preservingOriginal()->toMediaCollection(Series::ASSETS);
    $foreign = $other->addMedia($original->getPath())->preservingOriginal()->toMediaCollection(Series::ASSETS);
    $row = ['source_take' => $take->id, 'media_id' => $copy->id, 'trim_end_ms' => 750, 'checksum' => $hash];
    $assembly = EpisodeAssembly::factory()->for($revision)->ready()->create(['accepted_at' => now(), 'manifest' => [
        'duration_ms' => 750, 'editorial_sources' => [$row],
    ]]);
    $episode->update(['accepted_assembly_id' => $assembly->id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id];
    config(['production.mcp_read_project_id' => $series->project_id]);

    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.approved_seconds', 0.75)
        ->assertStructuredContentPath('metrics.accepted_intervals_complete', true)
        ->assertStructuredContentPath('metrics.accepted_first_takes', 1);

    foreach ([['media_id' => $foreign->id], ['checksum' => str_repeat('a', 64)], ['trim_end_ms' => 749]] as $patch) {
        $assembly->update(['manifest' => ['duration_ms' => 750, 'editorial_sources' => [[...$row, ...$patch]]]]);

        PosterServer::tool(GetMetrics::class, $args)
            ->assertStructuredContentPath('metrics.accepted_intervals_complete', false)
            ->assertStructuredContentPath('metrics.approved_seconds', null);
    }
    $assembly->update(['manifest' => ['duration_ms' => 750, 'source_assembly_id' => 1, 'edit' => 'audio']]);
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.accepted_assembly_seconds', 0.75)
        ->assertStructuredContentPath('metrics.approved_shots', null);
});

test('лаборатория различает первый кадр, копию и ключ отправки', function (): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $cancelled] = assemblyFixture();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    $cancelled->update(['generated' => false]);
    $cancelled->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::CANCELLED,
        'request_key' => 'cancelled', 'idempotency_key' => 'cancelled', 'request_snapshot' => []]);
    $inputs = ['dialogue' => [['text' => 'Hello.'], ['text' => 'Come in.']], 'video_prompt' => 'A child opens the door.', 'video' => ['model' => 'fixed-model', 'duration' => 6]];
    $first = null;

    foreach ([2 => 'a', 3 => 'a', 4 => 'b'] as $number => $frame) {
        $key = 'archive-' . $number;
        $take = Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $cancelled->shot_id,
            'take_number' => $number, 'generated' => true, 'input_snapshot' => [...$inputs, 'request_key' => $key]]);
        $first ??= $take;
        $take->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::SUCCEEDED,
            'request_key' => $key, 'idempotency_key' => $key, 'request_snapshot' => [], 'result_snapshot' => ['approved_frame_sha256' => str_repeat($frame, 64)]]);
    }
    Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $cancelled->shot_id, 'take_number' => 5,
        'generated' => true, 'input_snapshot' => [...$inputs, 'reused_from' => ['prompt_id' => $first->id]]]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id];

    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.takes_stopped_before_video', 1)
        ->assertStructuredContentPath('metrics.completed_first_attempts', 1)
        ->assertStructuredContentPath('lineage_metrics.completed_first_attempts', 1)
        ->assertStructuredContentPath('model_lab.0.reused_copies', 1)
        ->assertStructuredContentPath('model_lab.0.variants.0.repetitions', 0)
        ->assertStructuredContentPath('model_lab.0.variants.0.unconfirmed_attempts', 1)
        ->assertStructuredContentPath('model_lab.0.variants.1.dialogue_lines', 2)
        ->assertStructuredContentPath('model_lab.0.variants.1.repetitions', 2)
        ->assertStructuredContentPath('model_lab.0.variants.1.opening_sha256', str_repeat('a', 64))
        ->assertStructuredContentPath('model_lab.0.variants.2.repetitions', 1)
        ->assertStructuredContentPath('model_lab.0.variants.2.opening_sha256', str_repeat('b', 64));
});

test('лаборатория разделяет неизвестные стартовые кадры и разные фактические запросы', function (): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $first] = assemblyFixture();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id]);
    $input = ['video_prompt' => 'Open the door.', 'video' => ['model' => 'archive-model']];
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id];
    $first->update(['input_snapshot' => $input]);

    foreach ([2 => null, 3 => '720p', 4 => '1080p', 5 => '720p', 6 => '720p'] as $number => $resolution) {
        $take = Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $first->shot_id,
            'take_number' => $number, 'generated' => true, 'input_snapshot' => $input]);

        if ($resolution !== null) {
            $take->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::SUCCEEDED,
                'request_key' => 'actual-' . $number, 'idempotency_key' => 'actual-' . $number, 'request_snapshot' => $input,
                'result_snapshot' => ['opening_frame_sha256' => str_repeat('a', 64), 'submission_payload' => ['resolution' => $resolution],
                    'submission_audio_inputs' => [['media_id' => 10, 'duration_ms' => 4000, 'sha256' => str_repeat($number === 6 ? 'b' : 'a', 64)]]]]);
        }
    }

    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentCount(5, 'model_lab.0.variants')
        ->assertStructuredContentPath('model_lab.0.variants.0.preparation_known', false)
        ->assertStructuredContentPath('model_lab.0.variants.0.repetitions', 1)
        ->assertStructuredContentPath('model_lab.0.variants.1.preparation_known', false)
        ->assertStructuredContentPath('model_lab.0.variants.1.repetitions', 1)
        ->assertStructuredContentPath('model_lab.0.variants.2.preparation_known', true)
        ->assertStructuredContentPath('model_lab.0.variants.2.repetitions', 2)
        ->assertStructuredContentPath('model_lab.0.variants.2.resolution', '720p')
        ->assertStructuredContentPath('model_lab.0.variants.3.repetitions', 1)
        ->assertStructuredContentPath('model_lab.0.variants.3.resolution', '1080p')
        ->assertStructuredContentPath('model_lab.0.variants.4.resolution', '720p')
        ->assertStructuredContentPath('model_lab.0.variants.4.repetitions', 1);
});

test('монтажный импорт входит в принятые секунды без новой попытки модели', function (string $field): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $take] = assemblyFixture();
    $episode = $revision->episode()->firstOrFail();
    $series = $episode->series()->firstOrFail();
    $take->update(['input_snapshot' => [$field => 77]]);
    $assembly = EpisodeAssembly::factory()->for($revision)->ready()->create(['accepted_at' => now(), 'manifest' => ['shots' => [
        ['shot_id' => $take->shot_id, 'prompt_id' => $take->id, 'trim_start_ms' => 0, 'trim_end_ms' => 800],
    ]]]);
    $episode->update(['accepted_assembly_id' => $assembly->id]);
    config(['production.mcp_read_project_id' => $series->project_id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id];

    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.approved_seconds', 0.8)
        ->assertStructuredContentPath('metrics.imported_videos', 1)
        ->assertStructuredContentPath('metrics.completed_first_attempts', 0)
        ->assertStructuredContentPath('metrics.first_pass_yield', null)
        ->assertStructuredContentPath('metrics.attributable_cost_per_approved_second', null)
        ->assertStructuredContentPath('lineage_metrics.completed_first_attempts', 0)
        ->assertStructuredContentPath('model_lab.0.imported_videos', 1)
        ->assertStructuredContentCount(0, 'model_lab.0.variants');
})->with(['imported_media_id', 'imported_from_prompt_id']);

test('принятие через цепочку восстановлений засчитывается исходному дублю в показателях редакции и замысла', function (): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $first] = assemblyFixture();
    $episode = $revision->episode()->firstOrFail();
    $series = $episode->series()->firstOrFail();
    $neighbor = Shot::factory()->create(['scene_id' => $first->shot()->firstOrFail()->scene_id, 'position' => 2]);
    $foreign = Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $neighbor->id, 'take_number' => 1, 'generated' => false]);
    $first->update(['generated' => false]);
    $parent = $first;

    foreach ([2, 3] as $number) {
        $parent = Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $first->shot_id, 'take_number' => $number,
            'generated' => true, 'input_snapshot' => ['reused_from' => ['prompt_id' => $parent->id]]]);
    }
    $assembly = EpisodeAssembly::factory()->for($revision)->ready()->create(['accepted_at' => now(), 'manifest' => ['shots' => [[
        'shot_id' => $first->shot_id, 'prompt_id' => $parent->id, 'trim_start_ms' => 0, 'trim_end_ms' => 800,
    ]]]]);
    $episode->update(['accepted_assembly_id' => $assembly->id]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id];
    config(['production.mcp_read_project_id' => $series->project_id]);

    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.first_pass_yield', 1)
        ->assertStructuredContentPath('lineage_metrics.first_pass_yield', 1)
        ->assertStructuredContentPath('metrics.original_video_defects.videos', 1)
        ->assertStructuredContentPath('metrics.original_video_defects.reviewed', 0)
        ->assertStructuredContentPath('metrics.original_video_defects.rate', null)
        ->assertStructuredContentPath('metrics.reused_copies', 2)
        ->assertStructuredContentPath('metrics.approved_seconds', 0.8);

    $first->update(['generated' => true]);
    $parent->update(['input_snapshot' => ['reused_from' => ['prompt_id' => $foreign->id]]]);
    PosterServer::tool(GetMetrics::class, $args)
        ->assertStructuredContentPath('metrics.original_video_defects.videos', 1)
        ->assertStructuredContentPath('metrics.accepted_first_takes', 0)
        ->assertStructuredContentPath('lineage_metrics.first_pass_yield', 0)
        ->assertStructuredContentPath('metrics.unfinished_first_attempts', 1);
});

test('лаборатория различает провайдера и модель фактической видеооперации', function (): void {
    Storage::fake('local');
    ['revision' => $revision, 'prompt' => $first] = assemblyFixture();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id]);
    $input = ['video_prompt' => 'Open the door.', 'video' => ['provider' => 'seedance', 'model' => 'planned']];
    $first->update(['input_snapshot' => $input]);

    foreach ([[null, null], ['loopling', 'revision-a'], ['loopling', 'revision-b'], ['seedance', 'revision-a'], ['loopling', 'revision-a']] as $index => [$provider, $model]) {
        $take = $index === 0 ? $first : Prompt::factory()->create(['project_id' => $series->project_id, 'shot_id' => $first->shot_id,
            'take_number' => $index + 1, 'generated' => true, 'input_snapshot' => $input]);
        $take->generationOperations()->create(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::SUCCEEDED,
            'request_key' => 'target-' . $index, 'idempotency_key' => 'target-' . $index, 'provider' => $provider, 'model' => $model,
            'request_snapshot' => $input, 'result_snapshot' => ['opening_frame_sha256' => str_repeat('a', 64)]]);
    }

    PosterServer::tool(GetMetrics::class, ['project_id' => $series->project_id, 'series_id' => $series->id, 'revision_id' => $revision->id])
        ->assertStructuredContentCount(4, 'model_lab.0.variants')
        ->assertStructuredContentPath('model_lab.0.variants.0.model', 'planned')
        ->assertStructuredContentPath('model_lab.0.variants.1.provider', 'loopling')
        ->assertStructuredContentPath('model_lab.0.variants.1.model', 'revision-a')
        ->assertStructuredContentPath('model_lab.0.variants.1.repetitions', 2)
        ->assertStructuredContentPath('model_lab.0.variants.2.model', 'revision-b')
        ->assertStructuredContentPath('model_lab.0.variants.3.provider', 'seedance');
});
