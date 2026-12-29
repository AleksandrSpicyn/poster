<?php

declare(strict_types=1);

use App\Actions\Episodes\RequestEpisodePublicationAction;
use App\Actions\Shots\RequestShotGenerationAction;
use App\Data\Episodes\PublishEpisodeData;
use App\Enums\GenerationOperationStatus;
use App\Enums\PublicationStatus;
use App\Enums\ScriptGenerationStatus;
use App\Enums\UpscaleOperationStatus;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetAsset;
use App\Mcp\Tools\GetEpisode;
use App\Mcp\Tools\GetGeneration;
use App\Mcp\Tools\GetJobStatus;
use App\Mcp\Tools\GetMetrics;
use App\Mcp\Tools\GetUnknownOutcomes;
use App\Mcp\Tools\ListAssets;
use App\Mcp\Tools\ListSeries;
use App\Mcp\Tools\ListTakes;
use App\Mcp\Tools\UpdateShotDraft;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Tests\Support\acceptedEpisodePublication;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('каталог проекта открывает эпизод, материал, дубль и операцию в пределах сериала', function (string $disk): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture();
    $other = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $character = $ctx['revision']->characterRevisions()->firstOrFail();
    $portrait = serialReferenceMedia($character);

    if ($disk === 's3') {
        Storage::fake('s3')->put($portrait->getPathRelativeToRoot(), Storage::disk('local')->get($portrait->getPathRelativeToRoot()) ?? '');
        Storage::disk('local')->delete($portrait->getPathRelativeToRoot());
        $portrait->forceFill(['disk' => 's3'])->save();
    }

    $foreign = serialReferenceMedia($other['revision']->characterRevisions()->firstOrFail());
    config(['production.mcp_read_project_id' => $series->project_id, 'services.video.provider' => 'seedance']);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id];
    Bus::fake();
    $take = app(RequestShotGenerationAction::class)->run($ctx['shot'], $ctx['user']);
    $job = $take->generationOperations()->sole();
    $shotArgs = [...$args, 'shot_id' => $ctx['shot']->id, 'operation_id' => $job->id];

    PosterServer::tool(ListSeries::class, $args)->assertStructuredContentPath('series.0.id', $series->id);
    PosterServer::tool(GetEpisode::class, [...$args, 'episode_number' => 1])->assertStructuredContentPath('scenes.0.shots.0.id', $ctx['shot']->id);
    PosterServer::tool(GetEpisode::class, [...$args, 'episode_id' => $other['episode']->id])->assertHasErrors(['episode_not_found']);
    PosterServer::tool(ListAssets::class, [...$args, 'character_id' => $character->character_id, 'kind' => 'front'])
        ->assertStructuredContentCount(1, 'assets')->assertStructuredContentPath('assets.0.id', $portrait->id);
    PosterServer::tool(GetAsset::class, [...$args, 'asset_id' => $portrait->id])
        ->assertStructuredContentPath('workspace_path', route('characters.references.show', [$character, $portrait], false));
    PosterServer::tool(GetAsset::class, [...$args, 'asset_id' => $foreign->id])->assertHasErrors(['asset_not_found']);
    PosterServer::tool(ListTakes::class, $shotArgs)->assertStructuredContentPath('takes.0.operations.0.id', $job->id);
    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $ctx['revision']->id])
        ->assertStructuredContentPath('model_lab.0.variants.0.repetitions', 0)
        ->assertStructuredContentPath('model_lab.0.variants.0.unconfirmed_attempts', 1)
        ->assertStructuredContentPath('model_lab.0.variants.0.insufficient_repeats', true)
        ->assertStructuredContentPath('metrics.takes_without_receipt', 1);
    PosterServer::tool(GetJobStatus::class, $shotArgs)->assertStructuredContentPath('status', 'planned');
    PosterServer::tool(GetGeneration::class, $shotArgs)->assertStructuredContentPath('input_hash', $take->input_hash)
        ->assertStructuredContentPath('submission_payload', null);
    Http::assertNothingSent();
})->with(['local', 's3']);

test('создаёт отдельную редакцию и отклоняет правку устаревшего плана', function (): void {
    $ctx = episodeHttpFixture();
    $episode = $ctx['episode']->refresh();
    $shot = $ctx['shot'];
    $series = $episode->series()->firstOrFail();
    config(['production.mcp_read_project_id' => $series->project_id, 'production.mcp_draft_enabled' => true]);
    $args = ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id,
        'expected_version' => $episode->lock_version, 'patch' => ['action' => 'Герой закрывает окно.']];

    PosterServer::tool(GetMetrics::class, [...$args, 'revision_id' => $ctx['revision']->id])
        ->assertStructuredContentPath('metrics.planned_shots', 1)
        ->assertStructuredContentPath('metrics.first_pass_yield', null);
    PosterServer::tool(UpdateShotDraft::class, $args)->assertStructuredContentPath('expected_version', $episode->lock_version + 1);
    PosterServer::tool(UpdateShotDraft::class, $args)->assertHasErrors(['version_conflict']);
    expect($episode->refresh()->currentRevision()->firstOrFail()->scenes()->firstOrFail()->shots()->firstOrFail()->action)->toBe('Герой закрывает окно.')
        ->and($shot->refresh()->action)->not->toBe('Герой закрывает окно.');
    Http::assertNothingSent();
});

test('сводка учитывает потерянные подтверждения одного проекта и выделяет повторы Loopling', function (): void {
    Storage::fake('local');
    Bus::fake();
    config(['services.video.provider' => 'seedance']);
    $ctx = episodeHttpFixture();
    $project = $ctx['episode']->series()->firstOrFail()->project_id;
    config(['production.mcp_read_project_id' => $project]);
    $args = ['project_id' => $project];
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $take = app(RequestShotGenerationAction::class)->run($ctx['shot'], $ctx['user']);
    $job = $take->generationOperations()->sole();
    PosterServer::tool(GetUnknownOutcomes::class, $args)
        ->assertStructuredContentPaths(['generations' => 0, 'loopling_replay_pending' => 0]);
    $job->update(['status' => GenerationOperationStatus::SUBMISSION_UNKNOWN, 'error_code' => 'loopling_replay_pending']);
    $ctx['episode']->forceFill(['script_generation_status' => ScriptGenerationStatus::OUTCOME_UNKNOWN])->save();
    $other = episodeHttpFixture();
    $other['episode']->forceFill(['script_generation_status' => ScriptGenerationStatus::OUTCOME_UNKNOWN])->save();

    PosterServer::tool(GetUnknownOutcomes::class, $args)
        ->assertStructuredContentCount(6)
        ->assertStructuredContentPaths(['publications' => 0, 'generations' => 1, 'loopling_replay_pending' => 1, 'upscales' => 0, 'scripts' => 1]);
    $job->update(['error_code' => 'timeout']);
    PosterServer::tool(GetUnknownOutcomes::class, $args)
        ->assertStructuredContentPaths(['generations' => 1, 'loopling_replay_pending' => 0]);
    PosterServer::tool(GetUnknownOutcomes::class, ['project_id' => $other['episode']->series()->firstOrFail()->project_id])
        ->assertHasErrors(['project_access_denied']);
    Http::assertNothingSent();
});

test('сводка публикаций и увеличений разрешения учитывает только владельца проекта', function (): void {
    Storage::fake('local');
    Bus::fake();
    ['assembly' => $assembly, 'channel' => $channel, 'user' => $user] = acceptedEpisodePublication();
    $request = app(RequestEpisodePublicationAction::class)->run($assembly, new PublishEpisodeData([$channel->id]), $user)->firstOrFail();
    $request->update(['status' => PublicationStatus::SUBMISSION_UNKNOWN]);
    $operation = $assembly->upscales()->sole();
    $operation->update(['status' => UpscaleOperationStatus::SUBMISSION_UNKNOWN]);
    config(['production.mcp_read_project_id' => $channel->project_id]);
    $args = ['project_id' => $channel->project_id];

    foreach ([1, 2] as $read) {
        PosterServer::tool(GetUnknownOutcomes::class, $args)
            ->assertStructuredContentPaths(['publications' => 1, 'upscales' => 1]);
    }

    $other = User::factory()->create();
    $channel->forceFill(['owner_id' => $other->id])->save();
    $operation->update(['initiator_id' => $other->id]);
    PosterServer::tool(GetUnknownOutcomes::class, $args)
        ->assertStructuredContentPaths(['publications' => 0, 'upscales' => 0]);
    Http::assertNothingSent();
});

test('пропавший разрешённый проект не возвращает нулевые счётчики', function (): void {
    config(['production.mcp_read_project_id' => 2147483647]);

    PosterServer::tool(GetUnknownOutcomes::class, ['project_id' => 2147483647])
        ->assertHasErrors(['project_access_denied']);
});
