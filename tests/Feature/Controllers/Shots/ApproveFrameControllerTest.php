<?php

declare(strict_types=1);

use App\Classes\Billing\LooplingQuote;
use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\Prompt;
use App\Models\Series;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('выбранный кадр из кабинета проходит общую политику бюджета', function (bool $enabled, int $budget, bool $allowed, ?string $scenario = null): void {
    Storage::fake('local');
    Bus::fake();
    $ctx = episodeHttpFixture();
    $series = $ctx['episode']->series()->firstOrFail();
    $project = $series->project()->firstOrFail();
    config([
        'production.development_enabled' => $enabled,
        'production.development_owner_id' => $ctx['user']->id,
        'production.development_project_id' => $project->id,
        'production.development_series_id' => $series->id,
        'production.development_max_usd_cents' => 100,
        'production.development_budget_cents' => $budget,
    ]);
    $snapshot = [
        'development_video_requested' => true, 'series_id' => $series->id, 'actor_id' => $ctx['user']->id,
        'asset_rights' => [], 'characters' => [], 'video_prompt' => 'The cook looks up.',
        'video' => ['provider' => 'loopling', 'model' => 'seedance-2.5-flash', 'duration' => 7, 'resolution' => '480p', 'aspect_ratio' => '9:16', 'generate_audio' => true],
        'loopling_quote' => LooplingQuote::forClip('seedance-2.5-flash', '480p', 7, null),
    ];
    $take = Prompt::factory()
        ->for($project)
        ->for($ctx['shot'])
        ->create(['input_snapshot' => $snapshot, 'input_hash' => Snapshot::hash($snapshot)]);
    $asset = $series->addMedia(base_path('tests/Fixtures/portrait.png'))
        ->preservingOriginal()
        ->toMediaCollection(Series::ASSETS);
    $operation = $take->generationOperations()->create([
        'stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::FRAME_REVIEW,
        'request_key' => 'cabinet-frame', 'idempotency_key' => 'cabinet-frame-video', 'request_snapshot' => $snapshot,
    ]);
    $url = route('shots.frame.approve', [...$ctx['params'], 'prompt' => $take, 'operation' => $operation]);

    actingAs($ctx['user'])
        ->get(route('episodes.show', ['series' => $series, 'episode' => $ctx['episode']]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('episode.current_revision.scenes.0.shots.0.takes.0.operations.0.loopling_video', true)
            ->where('episode.current_revision.scenes.0.shots.0.takes.0.operations.0.budget_approval', ! $enabled));
    $payload = ['asset_id' => $asset->id];
    $error = 'approval';

    if ($scenario !== null) {
        /** @var array{input_hash:string,payload_hash:string,frame_sha256:string,estimate:array{estimated_cents:int},warnings_hash:?string} $preview */
        $preview = actingAs($ctx['user'])
            ->getJson(route('shots.submit-approval.preview', [...$ctx['params'], 'prompt' => $take, 'operation' => $operation, 'asset_id' => $asset->id]))
            ->assertOk()
            ->json();
        $payload['approval'] = [
            'asset_id' => $scenario === 'asset' ? null : $asset->id,
            'input_hash' => $preview['input_hash'],
            'payload_hash' => $scenario === 'snapshot' ? str_repeat('a', 64) : $preview['payload_hash'],
            'frame_sha256' => $preview['frame_sha256'],
            'max_usd_cents' => $scenario === 'budget' ? 1 : $preview['estimate']['estimated_cents'],
            'acknowledged_warnings_hash' => $preview['warnings_hash'],
        ];
        $error = in_array($scenario, ['budget', 'snapshot'], true) ? $scenario : 'approval';
    }

    if ($scenario === 'paused') {
        $series->update(['cycle_paused_at' => now()]);
    }

    $response = actingAs($ctx['user'])->postJson($url, $payload);

    if ($allowed) {
        $response->assertRedirect();
        actingAs($ctx['user'])
            ->postJson($url, $payload)
            ->assertRedirect();

        if (isset($payload['approval'])) {
            $payload['approval']['max_usd_cents']++;
            actingAs($ctx['user'])
                ->postJson($url, $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('approval');
        }
        expect($operation->refresh()->status)->toBe(GenerationOperationStatus::PLANNED)
            ->and(data_get($operation->result_snapshot, 'approved_frame_id'))->toBe($asset->id)
            ->and(data_get($operation->result_snapshot, 'submit_approval.development', false))->toBe($enabled)
            ->and(data_get($operation->result_snapshot, 'submit_approval.consumed_at'))->toBeInt();
        Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors($error);
        expect($operation->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW)
            ->and(data_get($operation->result_snapshot, 'submit_approval'))->toBeNull();
        Bus::assertNothingDispatched();
    }

    Http::assertNothingSent();
})->with([
    'заранее разрешён' => [true, 100, true],
    'бюджет исчерпан' => [true, 1, false],
    'режим отключён' => [false, 100, false],
    'одно нажатие владельца' => [false, 100, true, 'launch'],
    'одно нажатие в разработке' => [true, 100, true, 'launch'],
    'исчерпан общий лимит' => [true, 1, false, 'launch'],
    'изменён запрос' => [false, 100, false, 'snapshot'],
    'изменён запрос в разработке' => [true, 100, false, 'snapshot'],
    'откат при остановке сериала' => [false, 100, false, 'paused'],
    'заменён кадр' => [false, 100, false, 'asset'],
    'цена выше показанной' => [false, 100, false, 'budget'],
    'цена выше показанной в разработке' => [true, 100, false, 'budget'],
]);
