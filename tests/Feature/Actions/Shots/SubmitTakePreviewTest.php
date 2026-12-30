<?php

declare(strict_types=1);

use App\Actions\Episodes\SaveProductionDraftAction;
use App\Actions\Shots\InspectTakePreviewAction;
use App\Actions\Shots\SubmitShotGenerationAction;
use App\Actions\Shots\SubmitTakePreviewAction;
use App\Classes\Story\Snapshot;
use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\RevisionStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\assertDatabaseCount;
use function Tests\Support\episodeHttpFixture;
use function Tests\Support\serialReferenceMedia;

test('подтверждённый дубль из черновика использует выбранный кадр и запускает только одно видео', function (bool $legacy): void {
    Storage::fake('local');
    $ctx = episodeHttpFixture(false, ['video_model' => 'seedance-2.5-flash', 'video_resolution' => '480p']);
    $episode = $ctx['episode']->refresh();
    $series = $episode->series()->firstOrFail();
    serialReferenceMedia($ctx['revision']->characterRevisions()->firstOrFail());
    $shot = $ctx['shot'];
    $shot->update(['duration_ms' => 14000]);
    config(['services.loopling.api_key' => 'test-loopling', 'filesystems.disks.loopling-inputs.root' => Storage::disk('local')->path('')]);
    URL::forceScheme('https');
    Bus::fake();
    Http::preventStrayRequests();
    Http::fake([
        'loopling.ai/v1/models/*' => Http::response(['available' => true, 'id' => 'seedance-2.5-flash',
            'availability' => ['resolutions' => ['480p' => true]], 'pricing' => ['usd_payg_per_second' => ['480p' => 0.0564]]]),
        'loopling.ai/v1/video/generations' => Http::response(['id' => 'approved-preview'], 202),
    ]);
    $bytes = (string) file_get_contents(base_path('tests/Fixtures/portrait.png'));
    $frame = ['kind' => 'frame', 'request_id' => (string) Str::uuid(), 'project_id' => $series->project_id, 'series_id' => $series->id,
        'episode_id' => $episode->id, 'shot_id' => $shot->id, 'expected_version' => $episode->lock_version,
        'payload' => ['base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)]];
    $save = app(SaveProductionDraftAction::class);
    $saved = $save->run($frame, $series->project_id);
    $receipt = $save->run([...$frame, 'kind' => 'video_prompt', 'request_id' => (string) Str::uuid(),
        'expected_version' => $saved['expected_version'], 'payload' => ['text' => 'The key turns twice.']], $series->project_id);
    $script = $episode->refresh()->currentRevision ?? throw new RuntimeException();
    $next = $script->scenes->sole()->shots->sole();
    $asset = $series->getMedia($series::ASSETS)->sole();
    $inspect = app(InspectTakePreviewAction::class);

    if ($legacy) {
        $snapshot = $inspect->run($next, $series->project_id, $series->id, $asset->id)['snapshot'];
        $snapshot['asset_rights'] = array_fill_keys(array_filter((array) $snapshot['pinned_media_ids'], 'is_int'), 'unknown');
        unset($snapshot['pinned_media_ids']);
        DB::table('poster_draft_receipts')->where('request_id', $receipt['request_id'])->update([
            'receipt' => json_encode([...$receipt, 'input_hash' => Snapshot::hash($snapshot)], JSON_THROW_ON_ERROR),
        ]);
    }

    $preview = $inspect->run($next, $series->project_id, $series->id, $asset->id)['preview'];
    $approval = IssueVideoApprovalData::from([...$preview, 'max_usd_cents' => 79, 'asset_id' => $asset->id, 'acknowledged_warnings_hash' => $preview['warnings_hash']]);
    $owner = $series->project->owner ?? throw new RuntimeException();
    $action = app(SubmitTakePreviewAction::class);
    $args = [$series->project_id, $series->id, $episode->id, $script->id, $next->id, $episode->lock_version, $approval];
    expect($action->find(...$args))->toBeNull();
    expect(fn() => $action->run(User::factory()->create(), ...$args))->toThrow(AuthorizationException::class);
    expect(fn() => $action->run($owner, ...array_replace($args, [5 => $episode->lock_version - 1])))->toThrow(ValidationException::class);

    foreach (['input_hash', 'frame_sha256', 'payload_hash', 'acknowledged_warnings_hash', 'max_usd_cents'] as $field) {
        $wrong = clone $approval;
        $wrong->{$field} = $field === 'max_usd_cents' ? 80 : str_repeat('f', 64);
        expect(fn() => $action->run($owner, ...array_replace($args, [6 => $wrong])))->toThrow(ValidationException::class);
    }

    $series->update(['cycle_paused_at' => now()]);
    expect(fn() => $action->run($owner, ...$args))->toThrow(ValidationException::class);
    $series->update(['cycle_paused_at' => null]);
    expect($script->refresh()->status)->toBe(RevisionStatus::DRAFT);
    assertDatabaseCount('generation_operations', 0);
    Bus::assertNotDispatched(SubmitShotGenerationJob::class);

    $video = $action->run($owner, ...$args);
    expect($video->stage)->toBe(GenerationOperationStage::VIDEO)
        ->and($video->status)->toBe(GenerationOperationStatus::PLANNED)
        ->and($script->refresh()->status)->toBe(RevisionStatus::APPROVED)
        ->and(data_get($video->result_snapshot, 'submit_approval.development'))->toBeNull()
        ->and(data_get($video->result_snapshot, 'submit_approval.reserved_usd_cents'))->toBe(79)
        ->and(data_get($video->result_snapshot, 'approved_frame_id'))->toBe($asset->id)
        ->and($action->run($owner, ...$args)->id)->toBe($video->id)
        ->and($action->find(...$args)?->id)->toBe($video->id);
    $different = clone $approval;
    $different->max_usd_cents = 80;
    expect(fn() => $action->run($owner, ...array_replace($args, [6 => $different])))->toThrow(ValidationException::class);
    assertDatabaseCount('generation_operations', 1);
    Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    Http::assertNothingSent();

    app(SubmitShotGenerationAction::class)->run($video->id);
    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMITTED)
        ->and($video->external_id)->toBe('approved-preview')
        ->and($action->run($owner, ...$args)->id)->toBe($video->id);
    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'POST'))->toHaveCount(1);
    $receipt = $video->result_snapshot ?? [];
    unset($receipt['submit_approval']);
    $video->update(['result_snapshot' => $receipt]);
    expect($action->find(...$args)?->id)->toBe($video->id);
})->with([false, true]);
