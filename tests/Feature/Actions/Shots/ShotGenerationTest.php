<?php

declare(strict_types=1);

use App\Actions\Shots\CancelShotGenerationAction;
use App\Actions\Shots\CheckShotGenerationAction;
use App\Actions\Shots\ReconcileShotGenerationsAction;
use App\Actions\Shots\RequestShotGenerationAction;
use App\Actions\Shots\ResolveUnknownShotGenerationAction;
use App\Actions\Shots\RetryShotDownloadAction;
use App\Actions\Shots\SubmitShotGenerationAction;
use App\Classes\Generators\ImageGenerator\ImageGenerator;
use App\Classes\Generators\VoiceSample;
use App\Classes\Story\Snapshot;
use App\Data\ImageReferenceData;
use App\Data\Series\SeriesCastData;
use App\Data\Shots\ResolveShotGenerationData;
use App\Enums\AssemblyStatus;
use App\Enums\BillingProduct;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\RevisionStatus;
use App\Enums\TransitionMode;
use App\Jobs\CheckShotGenerationJob;
use App\Jobs\SubmitShotGenerationJob;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\GetGeneration;
use App\Models\Character;
use App\Models\CharacterRevision;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Series;
use App\Models\Shot;
use App\Models\TakeReview;
use App\Models\User;
use App\Support\Integrations\Payload;
use App\Tasks\Episodes\BuildEpisodeContext;
use App\Tasks\Shots\CompileShotPreview;
use App\Tasks\Shots\DownloadShotVideo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\get;
use function Pest\Laravel\mock;
use function Pest\Laravel\travel;
use function Tests\Support\consoleCommand;
use function Tests\Support\fakeCodexImages;
use function Tests\Support\serialOperator;
use function Tests\Support\serialReferenceMedia;
use function Tests\Support\serialVoiceWav;
use function Tests\Support\workspaceOwner;

test('выключение проекта блокирует ожидающий внешний этап', function (GenerationOperationStage $stage): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'disable-project-shot');
    $operation = $prompt->generationOperations()->sole();
    $operation->update(['stage' => $stage]);
    $prompt->project?->update(['is_active' => false]);

    app(SubmitShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::CANCELLED);
    expect($operation->cancel_requested_at)->not->toBeNull();
    expect($prompt->refresh()->generated)->toBeFalse();
    expect($prompt->generationOperations()->count())->toBe(1);
    Http::assertNothingSent();
})->with([GenerationOperationStage::IMAGE, GenerationOperationStage::VIDEO]);

test('повтор запроса возвращает тот же дубль без запуска внешних систем', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    Http::fake();

    $first = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'request-1');
    $second = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'request-1');

    expect($second->id)->toBe($first->id);
    expect($shot->prompts()->count())->toBe(1);
    expect($first->input_snapshot)->toMatchArray(['series_id' => $shot->scene?->episodeRevision?->episode?->series_id]);
    expect($first->generationOperations()->firstOrFail()->status)->toBe(GenerationOperationStatus::PLANNED);
    Bus::assertDispatched(SubmitShotGenerationJob::class);
    Http::assertNothingSent();
});

test('завершённый дубль хранится приватно без публикации и повторной отправки', function (string $disk): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Storage::fake('s3');
    config(['media-library.disk_name' => $disk]);
    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake([
        '*contents/generations/tasks' => Http::response(['id' => 'remote-1']),
        '*contents/generations/tasks/remote-1' => Http::response(['status' => 'succeeded', 'usage' => ['completion_tokens' => 324900], 'generate_audio' => true, 'content' => ['video_url' => 'https://cdn.example.com/video.mp4', 'last_frame_url' => 'https://cdn.example.com/native.png']]),
        'https://cdn.example.com/native.png' => Http::response(File::get(base_path('tests/Fixtures/portrait.png'))),
        'https://cdn.example.com/video.mp4' => Http::response(File::get(base_path('tests/Fixtures/shot.mp4'))),
    ]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'complete-1');
    $image = $prompt->generationOperations()->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($image->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($video->id);
    app(SubmitShotGenerationAction::class)->run($video->id);

    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);
    $download = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($download->id);

    expect($prompt->fresh()?->getFirstMedia(Prompt::SHOT_LAST_FRAME)?->getCustomProperty('checksum'))->toBe(hash_file('sha256', base_path('tests/Fixtures/portrait.png')));
    expect($prompt->refresh()->generated)->toBeTrue();
    assertDatabaseCount('generation_reservations', 1);
    assertDatabaseHas('generation_reservations', ['owner_id' => $actor->id, 'prompt_id' => $prompt->id, 'request_hash' => $prompt->input_hash, 'status' => 'consumed']);
    assertDatabaseCount('generation_credit_entries', 0);
    assertDatabaseHas('generation_provider_usage', ['operation_id' => $video->id, 'external_id' => 'remote-1', 'completion_tokens' => 324900, 'charge_e8' => null]);
    $saved = $prompt->getFirstMedia(Prompt::SHOT_VIDEO) ?? throw new RuntimeException('Missing take.');
    $lastFrame = $prompt->getFirstMedia(Prompt::SHOT_LAST_FRAME) ?? throw new RuntimeException('Missing native frame.');
    expect($saved->disk)->toBe($disk)->and($saved->conversions_disk)->toBe($disk);
    expect($lastFrame->disk)->toBe($disk)->and($lastFrame->conversions_disk)->toBe($disk);
    $bytes = File::get(base_path('tests/Fixtures/shot.mp4'));
    expect(Storage::disk($disk)->get($saved->getPathRelativeToRoot()))->toBe($bytes);
    expect($saved->getCustomProperty('checksum'))->toBe(hash('sha256', $bytes));
    expect(app(DownloadShotVideo::class)->run($download->refresh())->id)->toBe($saved->id);

    if ($disk === 's3') {
        Storage::disk('local')->assertMissing($saved->getPathRelativeToRoot());
        Storage::disk('s3')->put($saved->getPathRelativeToRoot(), str_repeat('x', strlen($bytes)));
        expect(fn() => app(DownloadShotVideo::class)->run($download->refresh()))->toThrow(RuntimeException::class, 'no longer matches its checksum');
        Storage::disk('s3')->put($saved->getPathRelativeToRoot(), $bytes);
    }

    expect(Storage::disk('local')->allFiles('shot-work'))->toBe([]);
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
    expect($prompt->getFirstMedia(Prompt::SHOT_IMAGE)?->disk)->toBe($disk);
    expect($prompt->posts()->exists())->toBeFalse();
    Storage::disk('public')->assertMissing('generated-images/serial-frame.png');
    Http::assertSentCount(4);
    Http::assertSent(function (Request $request): bool {
        $image = data_get($request->data(), 'content.1.image_url.url');

        return str_ends_with($request->url(), '/contents/generations/tasks')
            && is_string($image) && str_starts_with($image, 'data:image/png;base64,');
    });
    Bus::assertDispatched(CheckShotGenerationJob::class);
})->with(['local', 's3']);

test('неизвестный запуск не повторяется и блокирует новый платный дубль', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::failedConnection()]);
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'unknown-1');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();

    app(SubmitShotGenerationAction::class)->run($video->id);
    app(SubmitShotGenerationAction::class)->run($video->id);

    assertDatabaseHas('generation_reservations', ['prompt_id' => $prompt->id, 'status' => 'held']);
    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN);
    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'unknown-2', newTake: true))->toThrow(ValidationException::class);
    Http::assertSentCount(1);
});

test('изменившийся контекст останавливает платный этап', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake();
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'stale-1');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    $shot->scene?->episodeRevision?->episode?->series?->increment('specification_version');

    app(SubmitShotGenerationAction::class)->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FAILED);
    Http::assertNothingSent();
});

test('reconciler восстанавливает доставку и не повторяет прерванную отправку', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'interrupted-1');
    $operation = $prompt->generationOperations()->firstOrFail();
    $operation->update(['status' => GenerationOperationStatus::SUBMITTING, 'updated_at' => now()->subMinutes(11)]);
    Bus::fake();
    Http::fake();

    app(ReconcileShotGenerationsAction::class)->run();

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN);
    Bus::assertNotDispatched(SubmitShotGenerationJob::class);
    Http::assertNothingSent();
});

test('отмена запланированного дубля предотвращает генерацию', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    Http::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'cancel-1');
    $operation = $prompt->generationOperations()->firstOrFail();

    app(CancelShotGenerationAction::class)->run($prompt, $actor);
    app(SubmitShotGenerationAction::class)->run($operation->id);

    assertDatabaseHas('generation_reservations', ['prompt_id' => $prompt->id, 'status' => 'released']);
    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::CANCELLED);
    expect($prompt->refresh()->generated)->toBeFalse();
    Http::assertNothingSent();
});

test('продолжение учитывает последний выбор монтажёра', function (array $history, ?int $expected, ?int $manual = null, bool $changed = false): void {
    ['shot' => $previous, 'actor' => $actor] = serialShotFixture();
    $scene = $previous->scene ?? throw new RuntimeException('Scene missing.');
    $shot = Shot::factory()->for($scene)->create(['position' => 2, 'transition_mode' => TransitionMode::CONTINUE_SCENE]);
    $sources = [];
    Bus::fake();
    Http::fake();

    /** @var list<list<string>> $history */
    foreach ($history as $index => $decisions) {
        $source = Prompt::factory()
            ->recycle(workspaceOwner())
            ->create(['project_id' => $scene->episodeRevision?->episode?->series?->project_id,
                'shot_id' => $previous->id, 'take_number' => $index + 1, 'generated' => true]);
        $sources[] = $source->id;
        $bytes = "video-$index";
        $media = $source->addMediaFromString($bytes)
            ->usingFileName('source.mp4')
            ->toMediaCollection(Prompt::SHOT_VIDEO, 'local');

        foreach ($decisions as $version => $decision) {
            TakeReview::create([
                'prompt_id' => $source->id, 'version' => $version + 1,
                'user_id' => $decision === 'machine' ? null : $actor->id,
                'decision' => $decision === 'machine' ? 'accepted' : $decision,
                'request_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', $decision),
                'media_id' => $media->id, 'media_sha256' => hash('sha256', $changed ? 'old' : $bytes),
                'duration_ms' => 5000, 'usable_ms' => $decision === 'accepted' ? 5000 : 0,
                'observations' => ['defects' => [], 'usable_intervals' => [], 'observed_state' => []],
            ]);
        }
    }

    $launch = fn(): Prompt => app(RequestShotGenerationAction::class)->run($shot, $actor, $sources[$manual] ?? null, 'auto-source');

    if ($expected === null) {
        expect($launch)->toThrow(ValidationException::class);
        expect($shot->prompts()->exists())->toBeFalse();
        Bus::assertNothingDispatched();
    } else {
        $take = $launch();

        expect(data_get($take->input_snapshot, 'source_prompt_id'))->toBe($sources[$expected]);
        Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    }

    Http::assertNothingSent();
})->with([
    'принят первый из трёх' => [[['accepted'], [], ['rejected']], 0],
    'решение пересмотрено' => [[['accepted', 'rejected'], []], 1],
    'машина не меняет выбор человека' => [[['rejected', 'machine'], ['accepted']], 1],
    'нужен выбор между двумя принятыми' => [[['accepted'], ['accepted']], null],
    'несколько без оценки' => [[[], []], null],
    'оценка машины не определяет выбор' => [[['machine'], []], null],
    'отклонённый дубль' => [[['rejected']], null],
    'принят только фрагмент' => [[['partial']], null],
    'файл заменён после приёмки' => [[['accepted']], null, null, true],
    'явный источник важнее автовыбора' => [[['accepted'], []], 1, 1],
]);

test('продолжение использует финальный кадр готового предыдущего дубля', function (bool $native, string $disk, bool $tamper = false): void {
    ['shot' => $firstShot, 'actor' => $actor] = serialShotFixture();
    $scene = $firstShot->scene ?? throw new RuntimeException('Scene missing.');
    $scene->update(['is_closed' => true]);

    $shot = Shot::factory()->for($scene)->create(['position' => 2, 'transition_mode' => TransitionMode::CONTINUE_SCENE, 'source_anchor' => ['time_ms' => 0]]);
    $source = Prompt::factory()->recycle(workspaceOwner())->create(['project_id' => $firstShot->scene->episodeRevision?->episode?->series?->project_id, 'shot_id' => $firstShot->id, 'take_number' => 1, 'generated' => true]);
    Storage::fake('s3');
    $source->addMediaFromString('synthetic previous video')->usingFileName('previous.mp4')->toMediaCollection(Prompt::SHOT_VIDEO, $disk);
    Bus::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    Process::preventStrayProcesses();

    if ($native) {
        $source->addMedia(base_path('tests/Fixtures/landscape.png'))->preservingOriginal()
            ->withCustomProperties(['checksum' => hash_file('sha256', base_path('tests/Fixtures/landscape.png'))])->toMediaCollection(Prompt::SHOT_LAST_FRAME, $disk);
    }

    Process::fake(['*ffmpeg*' => function (PendingProcess $process): ProcessResult {
        $command = $process->command;
        expect($command)->toBeArray();

        if (! is_array($command)) {
            throw new RuntimeException('Expected an argument-vector command.');
        }

        $offset = array_search('-i', $command, true);

        if (! is_int($offset) || ! is_string($command[$offset + 1] ?? null)) {
            throw new RuntimeException('Missing FFmpeg input path.');
        }

        expect(File::get($command[$offset + 1]))->toBe('synthetic previous video');
        $output = end($command);

        expect($output)->not->toBe('');

        File::copy(base_path('tests/Fixtures/portrait.png'), $output);

        return Process::result();
    }]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'continue-1');
    $operation = $prompt->generationOperations()->sole();

    if ($tamper) {
        $sourceMedia = $source->getFirstMedia($native ? Prompt::SHOT_LAST_FRAME : Prompt::SHOT_VIDEO) ?? throw new RuntimeException('Source media missing.');
        $key = $sourceMedia->getPathRelativeToRoot();
        $remote = Storage::disk('s3');
        $remote->put($key, str_repeat('x', strlen($remote->get($key) ?? '')));
    }

    app(SubmitShotGenerationAction::class)->run($operation->id);

    if ($tamper) {
        expect($operation->refresh()->status)->toBe(GenerationOperationStatus::FAILED);
        expect($prompt->refresh()->getFirstMedia(Prompt::SHOT_IMAGE))->toBeNull();
        expect(Storage::disk('local')->allFiles('shot-work'))->toBe([]);
        expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
        Process::assertNothingRan();
        Http::assertNothingSent();

        return;
    }

    expect($prompt->getFirstMedia(Prompt::SHOT_IMAGE)?->disk)->toBe('local');
    expect($prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->exists())->toBeTrue();

    if ($native) {
        Process::assertNothingRan();
        expect(hash_file('sha256', $prompt->getFirstMediaPath(Prompt::SHOT_IMAGE)))->toBe(hash_file('sha256', base_path('tests/Fixtures/landscape.png')));
    } else {
        Process::assertRan(fn(PendingProcess $process): bool => is_array($process->command) && in_array('-sseof', $process->command, true));
    }
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
})->with([[true, 'local'], [false, 'local'], [true, 's3'], [false, 's3'], [true, 's3', true], [false, 's3', true]]);

/** @return array{shot: Shot, actor: User} */
function serialShotFixture(): array
{
    Storage::fake('local');
    Storage::fake('public');
    config(['services.video.provider' => 'seedance', 'services.seedance.api_key' => 'test']);
    $series = Series::factory()->recycle(workspaceOwner())->create();
    $character = Character::factory()->for($series)->create();
    $version = CharacterRevision::factory()->for($character)->approved()->create(['voice' => ['tone' => 'calm and warm']]);
    $version->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(CharacterRevision::REFERENCES, 'local');
    $episode = Episode::factory()->recycle(workspaceOwner())->for($series)->create();
    $revision = EpisodeRevision::factory()->for($episode)->approved()->create(['context_snapshot' => ['specification_version' => $series->specification_version]]);
    $revision->characterRevisions()->attach($version);
    $episode->update(['current_revision_id' => $revision->id]);
    $scene = Scene::factory()->for($revision, 'episodeRevision')->create();

    return ['shot' => Shot::factory()->for($scene)->create(), 'actor' => serialOperator()];
}

function fakeSerialOpeningFrame(): void
{
    mock(ImageGenerator::class)->shouldReceive('generate')->once()->andReturnUsing(function (string $prompt, array $references): string {
        expect($prompt)->toContain('series visual style');
        expect($references)->not->toBeEmpty();
        Storage::disk('public')->put('generated-images/serial-frame.png', File::get(base_path('tests/Fixtures/portrait.png')));

        return Storage::disk('public')->url('generated-images/serial-frame.png');
    });
}

test('поздний результат отменённой задачи сохраняется без принятия дубля', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake([
        '*contents/generations/tasks' => Http::response(['id' => 'cancelled-remote']),
        '*contents/generations/tasks/cancelled-remote' => Http::response(['status' => 'succeeded', 'generate_audio' => true, 'content' => ['video_url' => 'https://cdn.example.com/late.mp4']]),
        'https://cdn.example.com/late.mp4' => Http::response(File::get(base_path('tests/Fixtures/shot.mp4'))),
    ]);
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'late-1');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($video->id);

    app(CancelShotGenerationAction::class)->run($prompt, $actor);

    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);
    $download = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($download->id);

    assertDatabaseHas('generation_reservations', ['prompt_id' => $prompt->id, 'status' => 'released']);
    expect($download->refresh()->status)->toBe(GenerationOperationStatus::CANCELLED);
    expect($prompt->refresh()->generated)->toBeFalse();
    expect($prompt->getFirstMedia(Prompt::SHOT_VIDEO))->not->toBeNull();
    expect($prompt->posts()->exists())->toBeFalse();
    Http::assertSentCount(3);
});

test('сбой скачивания повторяет только загрузку готового результата', function (bool $diskFailure): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $remote = Storage::fake('s3');

    if ($diskFailure) {
        config(['media-library.disk_name' => 's3']);
    }

    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake([
        '*contents/generations/tasks' => Http::response(['id' => 'download-remote']),
        '*contents/generations/tasks/download-remote' => Http::response(['status' => 'succeeded', 'generate_audio' => true, 'content' => ['video_url' => 'https://cdn.example.com/retry.mp4']]),
        'https://cdn.example.com/retry.mp4' => $diskFailure ? Http::sequence()->push(File::get(base_path('tests/Fixtures/shot.mp4')))->push(File::get(base_path('tests/Fixtures/shot.mp4'))) : Http::sequence()->push('unavailable', 503)->push(File::get(base_path('tests/Fixtures/shot.mp4'))),
    ]);
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'download-1');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($video->id);
    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);
    $download = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->firstOrFail();

    if ($diskFailure) {
        Storage::set('s3', Mockery::mock($remote)->shouldReceive('put')->once()->andReturn(false)->getMock());
    }

    app(SubmitShotGenerationAction::class)->run($download->id);
    expect($download->refresh()->status)->toBe(GenerationOperationStatus::PLANNED);
    assertDatabaseHas('generation_reservations', ['prompt_id' => $prompt->id, 'status' => 'held']);

    if ($diskFailure) {
        expect($prompt->refresh()->getFirstMedia(Prompt::SHOT_VIDEO))->toBeNull();
        Storage::set('s3', $remote);
    }

    travel(61)->seconds();
    app(SubmitShotGenerationAction::class)->run($download->id);

    assertDatabaseCount('generation_reservations', 1);
    assertDatabaseHas('generation_reservations', ['prompt_id' => $prompt->id, 'status' => 'consumed']);
    expect($prompt->refresh()->generated)->toBeTrue();
    expect($download->refresh()->check_count)->toBe(2);
    Http::assertSentCount(4);
    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'POST')->count())->toBe(1);
    expect($prompt->refresh()->getFirstMedia(Prompt::SHOT_VIDEO)?->disk)->toBe($diskFailure ? 's3' : 'local');
})->with(['ошибка CDN' => false, 'ошибка записи S3' => true]);

test('реплики и голос персонажа фиксируются в сценарном промпте', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $character = $shot->scene?->episodeRevision?->characterRevisions()->firstOrFail() ?? throw new RuntimeException('Character missing.');
    $shot->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'The adventure begins.']]]);
    Bus::fake();
    Http::fake();

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'dialogue-1');

    expect(data_get($prompt->input_snapshot, 'characters.0'))->not->toHaveKey('voice_sample');
    expect($prompt->prompt)->toContain('The adventure begins.', 'calm and warm', 'Spoken language: en', 'pinned voice blueprint');
    expect(data_get($prompt->input_snapshot, 'video.generate_audio'))->toBeTrue();
    expect(data_get($prompt->input_snapshot, 'audio_mode'))->toBe('native');
    Http::assertNothingSent();
});

test('немой дубль фиксирует звук до очереди и сохраняет payload после смены конфигурации', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    $series->update(['specification' => [...$series->specification, 'audio_mode' => 'silent']]);

    $revision->update(['context_snapshot' => [...$revision->context_snapshot, 'specification' => $series->specification]]);
    consoleCommand('billing:shadow-usage', ['owner' => $actor->id, '--enable' => true])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'silent-remote'])]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'silent-1');
    $snapshot = $prompt->input_snapshot;
    config(['services.video.provider' => 'runway', 'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615', 'services.seedance.resolution' => '480p']);
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($video->id);

    assertDatabaseCount('generation_reservations', 0);
    expect(data_get($snapshot, 'audio_mode'))->toBe('silent');
    expect(data_get($snapshot, 'video.generate_audio'))->toBeFalse();
    expect($prompt->refresh()->input_snapshot)->toEqual($snapshot);
    expect($video->refresh()->request_snapshot)->toEqual($snapshot);
    expect($video->status)->toBe(GenerationOperationStatus::SUBMITTED);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($snapshot): bool {
        $text = data_get($request->data(), 'content.0.text');

        return $request->method() === 'POST'
            && $request['generate_audio'] === false
            && $request['model'] === data_get($snapshot, 'video.model')
            && $request['resolution'] === data_get($snapshot, 'video.resolution')
            && is_string($text) && str_contains($text, 'Completely silent video');
    });
});

test('закреплённый немой режим запрещает реплики до создания платного дубля', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $character = $revision->characterRevisions()->firstOrFail();
    $revision->update(['context_snapshot' => [...$revision->context_snapshot, 'specification' => ['audio_mode' => 'silent']]]);
    $shot->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'No audio allowed.']]]);
    Bus::fake();
    Process::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'forbidden-silent-1'))
        ->toThrow(ValidationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Process::assertNothingRan();
    Http::assertNothingSent();
});

test('реплики native требуют поддержки звука до создания платного дубля', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $character = $shot->scene?->episodeRevision?->characterRevisions()->firstOrFail() ?? throw new RuntimeException('Character missing.');
    $shot->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'Speech needs audio support.']]]);
    config(['services.video.provider' => 'runway']);
    Bus::fake();
    Process::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'unsupported-native-1'))
        ->toThrow(ValidationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Process::assertNothingRan();
    Http::assertNothingSent();
});

test('истёкшее право инициатора блокирует ещё не отправленную задачу', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    Http::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'actor-1');
    $operation = $prompt->generationOperations()->firstOrFail();
    $actor->forceFill(['email_verified_at' => null])->save();

    app(SubmitShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::FAILED);
    expect($operation->error_code)->toBe('invalid_actor_or_snapshot');
    Http::assertNothingSent();
});

test('источником служит ранний дубль исторической версии того же эпизода', function (int $sourcePosition, bool $allowed): void {
    ['shot' => $oldShot, 'actor' => $actor] = serialShotFixture();
    $oldShot->update(['position' => $sourcePosition]);
    $oldRevision = $oldShot->scene->episodeRevision ?? throw new RuntimeException('Revision missing.');
    $episode = $oldRevision->episode ?? throw new RuntimeException('Episode missing.');
    $source = Prompt::factory()->recycle(workspaceOwner())->create(['project_id' => $episode->series?->project_id, 'shot_id' => $oldShot->id, 'take_number' => 1, 'generated' => true]);
    $source->addMediaFromString('synthetic historical video')->usingFileName('historical.mp4')->toMediaCollection(Prompt::SHOT_VIDEO, 'local');
    $revision = EpisodeRevision::factory()->for($episode)->approved()->create(['context_snapshot' => ['specification_version' => 1]]);
    $revision->characterRevisions()->attach($oldRevision->characterRevisions->modelKeys());
    $episode->update(['current_revision_id' => $revision->id]);
    $scene = Scene::factory()->for($revision, 'episodeRevision')->create();
    $shot = Shot::factory()->for($scene)->create(['position' => 2, 'transition_mode' => TransitionMode::CONTINUE_SCENE]);
    Bus::fake();
    Http::fake();

    if (! $allowed) {
        expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, $source->id, 'history-1'))->toThrow(ValidationException::class);
        expect($shot->prompts()->exists())->toBeFalse();
        Http::assertNothingSent();

        return;
    }

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, $source->id, 'history-1');

    expect(data_get($prompt->input_snapshot, 'source_prompt_id'))->toBe($source->id);
    expect(data_get($prompt->input_snapshot, 'episode_revision_id'))->toBe($revision->id);
    Http::assertNothingSent();
})->with(['ранний кадр' => [1, true], 'будущий кадр' => [3, false]]);

test('подтверждение неизвестной задачи читает готовый результат без новой оплаты', function (): void {
    ['operation' => $operation, 'actor' => $actor, 'prompt' => $prompt] = unknownSerialVideoFixture();
    Http::fake(['*contents/generations/tasks/found-remote' => Http::response([
        'status' => 'succeeded', 'generate_audio' => true,
        'model' => data_get($operation->request_snapshot, 'video.model'),
        'content' => ['video_url' => 'https://cdn.example.com/found.mp4'],
    ])]);
    $data = new ResolveShotGenerationData('found-remote', 'Verified in the provider console.');

    app(ResolveUnknownShotGenerationAction::class)->run($operation, $data, $actor);
    app(ResolveUnknownShotGenerationAction::class)->run($operation, $data, $actor);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED);
    assertDatabaseCount('generation_provider_usage', 1);
    assertDatabaseHas('generation_provider_usage', ['operation_id' => $operation->id, 'prompt_id' => $prompt->id, 'external_id' => 'found-remote', 'completion_tokens' => null]);
    expect($operation->external_id)->toBe('found-remote');
    expect(data_get($operation->result_snapshot, 'resolved_by'))->toBe($actor->id);
    expect($prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->count())->toBe(1);
    Http::assertSentCount(1);
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'POST');
});

test('подтверждение чужой модели сохраняет неизвестный исход', function (): void {
    ['operation' => $operation, 'actor' => $actor, 'prompt' => $prompt] = unknownSerialVideoFixture();
    Http::fake(['*contents/generations/tasks/wrong-model' => Http::response([
        'status' => 'succeeded', 'generate_audio' => true, 'model' => 'another-model',
        'content' => ['video_url' => 'https://cdn.example.com/another.mp4'],
    ])]);

    expect(fn() => app(ResolveUnknownShotGenerationAction::class)->run($operation, new ResolveShotGenerationData('wrong-model'), $actor))->toThrow(ValidationException::class);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN);
    assertDatabaseMissing('generation_provider_usage', ['external_id' => 'wrong-model']);
    expect($operation->external_id)->toBeNull();
    expect($prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->exists())->toBeFalse();
    Http::assertSentCount(1);
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'POST');
});

test('подтверждённая ожидающая задача получает новый ограниченный срок опроса', function (): void {
    ['operation' => $operation, 'actor' => $actor] = unknownSerialVideoFixture();
    $operation->update(['check_count' => 62]);
    Http::fake(['*contents/generations/tasks/still-running' => Http::response(['status' => 'running'])]);

    app(ResolveUnknownShotGenerationAction::class)->run($operation, new ResolveShotGenerationData('still-running'), $actor);
    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::RUNNING);
    expect($operation->check_count)->toBe(63);
    expect(data_get($operation->result_snapshot, 'polling_limit'))->toBe(123);
    Http::assertSentCount(2);
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'POST');
});

test('оператор повторяет только остановленную загрузку того же результата', function (): void {
    ['operation' => $operation, 'actor' => $actor, 'prompt' => $prompt] = unknownSerialVideoFixture();
    Http::fake([
        '*contents/generations/tasks/download-only' => Http::response([
            'status' => 'succeeded', 'generate_audio' => true,
            'model' => data_get($operation->request_snapshot, 'video.model'),
            'content' => ['video_url' => 'https://cdn.example.com/download-only.mp4'],
        ]),
        'https://cdn.example.com/download-only.mp4' => Http::response(File::get(base_path('tests/Fixtures/shot.mp4'))),
    ]);
    app(ResolveUnknownShotGenerationAction::class)->run($operation, new ResolveShotGenerationData('download-only'), $actor);
    $download = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->firstOrFail();
    $download->update(['status' => GenerationOperationStatus::FAILED, 'check_count' => 3]);

    $first = app(RetryShotDownloadAction::class)->run($prompt, $actor);
    $second = app(RetryShotDownloadAction::class)->run($prompt, $actor);
    app(SubmitShotGenerationAction::class)->run($download->id);

    expect($first->id)->toBe($second->id);
    expect($download->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED);
    expect($download->check_count)->toBe(4);
    expect(data_get($download->result_snapshot, 'retry_limit'))->toBe(6);
    expect($prompt->refresh()->generated)->toBeTrue();
    Http::assertSentCount(2);
    Http::assertNotSent(fn(Request $request): bool => $request->method() === 'POST');
});

test('один ключ с другим источником не заменяет исходный запрос', function (): void {
    ['shot' => $firstShot, 'actor' => $actor] = serialShotFixture();
    $scene = $firstShot->scene ?? throw new RuntimeException('Scene missing.');
    $secondShot = Shot::factory()->for($scene)->create(['position' => 2]);
    $target = Shot::factory()->for($scene)->create(['position' => 3, 'transition_mode' => TransitionMode::CONTINUE_SCENE]);
    $sources = collect([$firstShot, $secondShot])->map(function (Shot $shot): Prompt {
        $source = Prompt::factory()->recycle(workspaceOwner())->create(['project_id' => $shot->scene?->episodeRevision?->episode?->series?->project_id,
            'shot_id' => $shot->id, 'take_number' => 1, 'generated' => true]);
        $source->addMediaFromString('synthetic source video')->usingFileName('source.mp4')->toMediaCollection(Prompt::SHOT_VIDEO, 'local');

        return $source;
    });
    Bus::fake();
    Http::fake();
    $first = $sources->firstOrFail();
    $second = $sources->last() ?? throw new RuntimeException('Source missing.');

    $prompt = app(RequestShotGenerationAction::class)->run($target, $actor, $first->id, 'same-key');
    expect(fn() => app(RequestShotGenerationAction::class)->run($target, $actor, $second->id, 'same-key'))->toThrow(ValidationException::class);

    expect($target->prompts()->count())->toBe(1);
    expect(data_get($prompt->refresh()->input_snapshot, 'source_prompt_id'))->toBe($first->id);
    Http::assertNothingSent();
});

/** @return array{operation: GenerationOperation, actor: User, prompt: Prompt} */
function unknownSerialVideoFixture(): array
{
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    fakeSerialOpeningFrame();
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'operator-1');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $operation = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    $operation->update(['status' => GenerationOperationStatus::SUBMISSION_UNKNOWN]);

    return ['operation' => $operation, 'actor' => $actor, 'prompt' => $prompt];
}

test('подтверждённый пользователь без операторского доступа не создаёт дубль', function (): void {
    ['shot' => $shot] = serialShotFixture();
    $actor = User::factory()->create();
    Bus::fake();
    Http::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'forbidden-1'))->toThrow(AuthorizationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('синхронный запуск проверяет свежее право инициатора', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    User::query()->whereKey($actor->id)->update(['email_verified_at' => null]);
    Bus::fake();
    Http::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'stale-actor-1'))->toThrow(AuthorizationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('отзыв операторского доступа после очереди предотвращает внешний запуск', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    Http::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'revoked-operator-1');
    $operation = $prompt->generationOperations()->firstOrFail();
    $actor->forceFill(['email_verified_at' => null])->save();

    app(SubmitShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::FAILED);
    expect($operation->error_code)->toBe('invalid_actor_or_snapshot');
    Http::assertNothingSent();
});

test('недопустимая длительность возвращает ошибку до сохранения платной задачи', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    config(['services.seedance.model' => 'dreamina-seedance-2-0-mini-260615']);
    $shot->update(['duration_ms' => 20000]);
    Bus::fake();
    Http::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'duration-1'))->toThrow(ValidationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('reconciler продолжает после сохранённого кадра без повторной генерации', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    Http::fake();
    mock(ImageGenerator::class)->shouldNotReceive('generate');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'recovered-image-1');
    $image = $prompt->addMedia(base_path('tests/Fixtures/portrait.png'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_IMAGE, 'local');
    $operation = $prompt->generationOperations()->firstOrFail();
    $operation->update(['status' => GenerationOperationStatus::SUBMITTING, 'updated_at' => now()->subMinutes(11)]);
    Bus::fake();

    app(ReconcileShotGenerationsAction::class)->run();

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED);
    expect(data_get($operation->result_snapshot, 'image_media_id'))->toBe($image->id);
    expect($prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->count())->toBe(1);
    Bus::assertDispatched(SubmitShotGenerationJob::class);
    Http::assertNothingSent();
});

test('занятая авторизация откладывает тот же дубль и продолжает после освобождения', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    Http::fake();
    fakeCodexImages();
    $home = realpath(config()->string('services.codex.home'));

    if ($home === false) {
        throw new RuntimeException('Codex fixture home missing.');
    }

    $lock = Cache::lock('codex:' . hash('sha256', $home), 120);
    expect($lock->get())->toBeTrue();
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'busy-image-1');
    $operation = $prompt->generationOperations()->firstOrFail();

    try {
        app(SubmitShotGenerationAction::class)->run($operation->id);

        expect($operation->refresh()->status)->toBe(GenerationOperationStatus::PLANNED);
        expect($operation->next_check_at?->isFuture())->toBeTrue();
        expect($operation->error_code)->toBeNull();
        expect($shot->prompts()->count())->toBe(1);
        expect($prompt->generationOperations()->count())->toBe(1);
        Process::assertNothingRan();
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }

    travel(61)->seconds();
    app(SubmitShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED);
    expect($shot->prompts()->count())->toBe(1);
    expect($prompt->getMedia(Prompt::SHOT_IMAGE))->toHaveCount(1);
    expect($prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->count())->toBe(1);
    Process::assertRanTimes(fn(PendingProcess $process): bool => is_array($process->command) && in_array('exec', $process->command, true), 1);
    Http::assertNothingSent();
});

test('передаёт выбранный голос в реальный запрос видео только при включённом флажке', function (bool $enabled, string $lead): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $episode = $revision->episode()->firstOrFail();
    $series = $episode->series()->firstOrFail();
    $character = $revision->characterRevisions()->firstOrFail();
    $character->character()->firstOrFail()->update(['current_revision_id' => $character->id]);

    $leadId = $lead === 'none' ? null : $character->character_id;

    if ($lead === 'other') {
        $other = Character::factory()->for($series)->create();
        $version = CharacterRevision::factory()->for($other)->approved()->create();
        $other->update(['current_revision_id' => $version->id]);
        $leadId = $other->id;
    }

    $series->update(['cast_settings' => new SeriesCastData($leadId, 'Bright baritone with short pauses', $enabled)]);
    $pinned = app(BuildEpisodeContext::class)->run($episode);
    $revision->update(['context_snapshot' => $pinned]);
    $series->update(['cast_settings' => new SeriesCastData($character->character_id, 'Different voice for future episodes', true)]);
    $shot->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'Here is the letter.']]]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'fake-voice'])]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'pinned-series-voice');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail()->id);

    expect($pinned['lead_character_id'] ?? null)->toBe($leadId);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($enabled, $lead): bool {
        $text = data_get($request->data(), 'content.0.text');

        return $request->method() === 'POST' && $request['generate_audio'] === true && is_string($text)
            && str_contains($text, 'Here is the letter.')
            && str_contains($text, 'Bright baritone with short pauses') === ($enabled && $lead !== 'other') && str_contains($text, 'calm and warm') && ! str_contains($text, 'Different voice for future episodes');
    });
})->with([true, false])->with(['speaker', 'other', 'none']);

test('восемь секунд купленного пакета списываются после доставки вертикального видео', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $shot->update(['duration_ms' => 8000]);
    config(['app.url' => 'https://poster.example', 'billing.merchants.sandbox.shop' => 'pilot', 'billing.merchants.sandbox.credentials.secret' => 'test']);
    consoleCommand('billing:pilot', ['owner' => $actor->id, '--mode' => 'enforced', '--sales' => 'on'])->assertSuccessful();
    Bus::fake();
    fakeSerialOpeningFrame();
    $file = Storage::disk('local')->path('eight-seconds.mp4');
    Process::timeout(30)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=496x864:rate=5', '-f', 'lavfi', '-i', 'anullsrc',
        '-t', '8', '-c:v', 'libx264', '-preset', 'ultrafast', '-threads', '1', '-c:a', 'aac', '-y', $file])->throw();
    Http::fake([
        '*contents/generations/tasks' => Http::response(['id' => 'paid-video']),
        '*contents/generations/tasks/paid-video' => Http::response(['status' => 'succeeded', 'generate_audio' => true, 'duration' => 8, 'content' => ['video_url' => 'https://cdn.example.test/clip.mp4']]),
        'https://cdn.example.test/clip.mp4' => Http::response(File::get($file)),
        '*/me' => Http::response(['account_id' => 'pilot', 'test' => true]),
        '*/payments*' => function (Request $request) {
            if ($request->method() === 'POST') {
                /** @var array{attempt_id: string, order_id: string} $meta */
                $meta = $request->data()['metadata'];

                return Http::response(['id' => $meta['attempt_id'], 'recipient' => ['account_id' => 'pilot'], 'test' => true, 'status' => 'pending', 'amount' => $request['amount'], 'metadata' => $meta]);
            }

            $id = basename($request->url());
            /** @var object{order_id: int, amount_kopecks: int} $payment */
            $payment = DB::table('billing_payments')->where('id', $id)->firstOrFail();

            return Http::response(['id' => $id, 'recipient' => ['account_id' => 'pilot'], 'test' => true, 'status' => 'succeeded', 'paid' => true,
                'amount' => ['currency' => 'RUB', 'value' => number_format($payment->amount_kopecks / 100, 2, '.', '')], 'metadata' => ['order_id' => (string) $payment->order_id, 'attempt_id' => $id]]);
        },
    ]);
    $buy = function (string $product) use ($actor): void {
        actingAs($actor)->post(route('billing.orders.store', $product), ['request_key' => (string) Str::uuid(), 'catalog_version' => BillingProduct::CATALOG_VERSION])->assertSessionHasNoErrors();
        travel(61)->seconds();
        consoleCommand('billing:sync-checkouts')->assertSuccessful();
    };
    $buy('one_off');
    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'paid-eight');
    assertDatabaseHas('generation_grants', ['owner_id' => $actor->id, 'available_seconds' => 22, 'held_seconds' => 8]);
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->where('stage', GenerationOperationStage::IMAGE)->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($video->id);
    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);
    expect([$video->refresh()->status->value, $video->error_code, $video->external_id])->toBe(['succeeded', null, 'paid-video']);
    $delivery = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->firstOrFail();
    app(SubmitShotGenerationAction::class)->run($delivery->id);
    app(SubmitShotGenerationAction::class)->run($delivery->id);

    expect($prompt->refresh()->generated)->toBeTrue();
    assertDatabaseHas('generation_grants', ['owner_id' => $actor->id, 'available_seconds' => 22, 'held_seconds' => 0, 'consumed_seconds' => 8]);
    $buy('author');
    actingAs($actor)->get(route('billing.show'))->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page->where('balance.available', 142)->where('balance.consumed', 8)->has('sources', 2));
    assertDatabaseHas('billing_accounts', ['owner_id' => $actor->id, 'renewal_consent' => false]);
    consoleCommand('billing:audit')->assertSuccessful();
});

test('закрепляет 480p в новых и существующих ревизиях и передаёт его BytePlus', function (bool $newRevision): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $episode = $revision->episode()->firstOrFail();
    config(['services.seedance.resolution' => '480p',
        'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615']);

    if ($newRevision) {
        $revision->update(['context_snapshot' => app(BuildEpisodeContext::class)->run($episode)]);
    }

    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'fake-resolution'])]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'pilot-resolution');
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->firstOrFail()->id);
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail()->id);

    $expected = '480p';
    expect(data_get($take->input_snapshot, 'video.resolution'))->toBe($expected);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && $request['resolution'] === $expected);
})->with([true, false]);

test('дубль передаёт закреплённую запись только при реплике её владельца', function (bool $speaks, string $disk): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()->characterRevisions()->sole();
    Storage::fake('s3');
    $wav = serialVoiceWav();
    $cast->addMediaFromString($wav)->usingFileName('voice.wav')
        ->withCustomProperties(['duration_ms' => 3000, 'checksum' => hash('sha256', $wav)])
        ->toMediaCollection(CharacterRevision::VOICE_SAMPLE, $disk);
    $shot->update(['dialogue' => $speaks ? [['character_id' => $cast->character_id, 'text' => 'Откройте мост.']] : []]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'voice-take'])]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'voice-sample');
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->sole()->id);
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole()->id);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($speaks, $wav, $cast): bool {
        $content = $request['content'];

        if (! is_array($content)) {
            return false;
        }

        $spokenText = data_get($content, '0.text');

        if (! $speaks) {
            return count($content) === 2 && data_get($content, '1.role') === 'first_frame';
        }

        return count($content) === 3 && data_get($content, '1.role') === 'reference_image' && data_get($content, '2.role') === 'reference_audio'
            && data_get($content, '2.audio_url.url') === 'data:audio/wav;base64,' . base64_encode($wav)
            && is_string($spokenText) && str_contains($spokenText, 'Audio 1 is the voice of ' . $cast->character?->name)
            && str_contains($spokenText, 'Откройте мост.');
    });
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
})->with([[true, 'local'], [false, 'local'], [true, 's3'], [false, 's3']]);

test('передаёт референс независимо от старой метки', function (string $rights): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    fakeSerialOpeningFrame();
    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'revoked-before-image');
    $operation = $take->generationOperations()->sole();
    $portrait = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()->characterRevisions()->sole()
        ->getMedia(CharacterRevision::REFERENCES)->sole();
    $portrait->setCustomProperty('rights', $rights)->save();

    app(SubmitShotGenerationAction::class)->run($operation->id);

    expect($operation->refresh()->status)->toBe(GenerationOperationStatus::SUCCEEDED)
        ->and($take->generationOperations()->count())->toBe(2);
    Http::assertNothingSent();
})->with(['restricted', 'revoked']);

test('останавливает отправку при удалении закреплённого портрета', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    fakeSerialOpeningFrame();
    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'revoked-rights');
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($take->generationOperations()->sole()->id);

    $portrait = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()
        ->characterRevisions()->sole()->getMedia(CharacterRevision::REFERENCES)->sole();
    $portrait->delete();
    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();

    $submit->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FAILED);
    Http::assertNothingSent();
});

test('отправляет видео один раз после согласования текущего снимка', function (bool $change, bool $remote): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $shot->update(['camera' => [...$shot->camera, 'direction' => ['review_frame' => true]]]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'reviewed-take'])]);
    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'approve-opening');
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($take->generationOperations()->firstOrFail()->id);

    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->firstOrFail();

    $submit->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW);
    Http::assertNothingSent();
    $scene = $shot->scene()->firstOrFail();
    $revision = $scene->episodeRevision()->firstOrFail();
    $episode = $revision->episode()->firstOrFail();
    $url = route('shots.frame.approve', ['series' => $episode->series_id, 'episode' => $episode, 'revision' => $revision, 'scene' => $scene, 'shot' => $shot, 'prompt' => $take, 'operation' => $video]);
    $frame = null;

    if ($remote) {
        Storage::fake('s3');
        $frame = $episode->series()->firstOrFail()->addMedia(base_path('tests/Fixtures/portrait.png'))
            ->preservingOriginal()
            ->toMediaCollection(Series::ASSETS, 's3');
        actingAs($actor)->getJson(route('shots.submit-approval.preview', [
            'series' => $episode->series_id, 'episode' => $episode, 'revision' => $revision, 'scene' => $scene,
            'shot' => $shot, 'prompt' => $take, 'operation' => $video, 'asset_id' => $frame->id,
        ]))->assertOk()->assertJsonPath('frame_sha256', hash_file('sha256', base_path('tests/Fixtures/portrait.png')));
    }

    $approval = $frame === null ? [] : ['asset_id' => $frame->id];
    actingAs($actor)->post($url, $approval)->assertSessionHasNoErrors()->assertRedirect();
    actingAs($actor)->post($url, $approval)->assertSessionHasNoErrors()->assertRedirect();

    if ($change) {
        $snapshot = [...$video->refresh()->request_snapshot, 'video_prompt' => 'Changed direction.'];
        $video->update(['request_snapshot' => $snapshot]);
        $take->update(['input_snapshot' => $snapshot, 'input_hash' => Snapshot::hash($snapshot)]);

        $submit->run($video->id);

        expect($video->refresh()->status)->toBe(GenerationOperationStatus::FRAME_REVIEW);
        expect($video->error_code)->toBe('frame_approval_stale');
        Http::assertNothingSent();
        actingAs($actor)->post($url, $approval)->assertSessionHasNoErrors()->assertRedirect();
    }

    $submit->run($video->id);
    $submit->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMITTED);
    Http::assertSentCount(1);
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
})->with(['исходные входы' => [false, false], 'после изменения постановки' => [true, false], 'первый кадр S3' => [false, true]]);

test('отправляет первые 15 секунд длинной пробы говорящего персонажа', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    config(['services.seedance.model' => 'dreamina-seedance-2-0-mini-260615']);
    $character = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()->characterRevisions()->sole();
    $prefix = str_repeat(pack('v*', 500, 65036), 180000);
    $wav = VoiceSample::fromPcm($prefix . str_repeat(pack('v', 1000), 129120))->wav;
    $sample = $character->addMediaFromString($wav)
        ->usingFileName('voice.wav')
        ->withCustomProperties(['duration_ms' => 20380, 'checksum' => hash('sha256', $wav)])
        ->toMediaCollection(CharacterRevision::VOICE_SAMPLE);
    $shot->update(['dialogue' => [['character_id' => $character->character_id, 'text' => 'Вы можете вернуть моего папу?']]]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'long-voice'])]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor);
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($take->generationOperations()->sole()->id);
    $submit->run($take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole()->id);

    Http::assertSentCount(1);
    Http::assertSent(fn(Request $request): bool => data_get($request['content'], '2.audio_url.url')
        === 'data:audio/wav;base64,' . base64_encode(VoiceSample::fromPcm($prefix)->wav));
    expect(File::get($sample->getPath()))->toBe($wav);
});

test('два голоса остаются за своими репликами после смены версии персонажа', function (int $seconds, string $model, int $expectedSeconds): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    config(['services.seedance.model' => $model]);
    $script = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $series = $script->episode()->firstOrFail()->series()->firstOrFail();
    $first = $script->characterRevisions()->sole();
    $firstWav = serialVoiceWav();
    $first->addMediaFromString($firstWav)
        ->usingFileName('first.wav')
        ->withCustomProperties(['duration_ms' => 3000, 'checksum' => hash('sha256', $firstWav)])
        ->toMediaCollection(CharacterRevision::VOICE_SAMPLE);
    $character = Character::factory()->for($series)->create();
    $draft = CharacterRevision::factory()->for($character)->create();
    serialReferenceMedia($draft);
    $params = ['project' => $series->project_id, 'series' => $series, 'character' => $character];
    $revisionParams = [...$params, 'revision' => $draft];
    $upload = fn(int $seconds): UploadedFile => UploadedFile::fake()->createWithContent('sample.wav', serialVoiceWav($seconds));

    actingAs($actor)->post(route('characters.references.store', $revisionParams), ['view' => 'voice', 'file' => $upload($seconds), 'lock_version' => 0])
        ->assertSessionHasNoErrors();
    actingAs($actor)->post(route('characters.revisions.approve', $revisionParams), ['lock_version' => 1])
        ->assertSessionHasNoErrors();
    $script->characterRevisions()->attach($draft);
    $secondWav = File::get($draft->refresh()->getFirstMediaPath(CharacterRevision::VOICE_SAMPLE));
    $expectedWav = $secondWav;

    if ($seconds > $expectedSeconds) {
        $pcm = substr($secondWav, 44, $expectedSeconds * 48000);
        $expectedWav = VoiceSample::fromPcm($pcm)->wav;
    }

    $shot->update(['action' => "The reply takes its timbre from @Audio 1 (ref #{$character->id}).", 'dialogue' => [
        ['character_id' => $character->id, 'text' => 'Кто на мосту?'],
        ['character_id' => $first->character_id, 'text' => 'Это я.'],
    ]]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'dialogue'])]);
    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'two-speakers');

    actingAs($actor)->post(route('characters.revisions.store', $params), ['description' => 'Новый образ'])
        ->assertSessionHasNoErrors();
    $new = $character->revisions()->latest('number')->firstOrFail();
    $oldSample = $draft->getFirstMedia(CharacterRevision::VOICE_SAMPLE);
    actingAs($actor)
        ->postJson(route('characters.references.store', $revisionParams), [
            'view' => 'voice',
            'file' => $upload(3),
            'replace_voice_id' => $oldSample?->id,
            'lock_version' => $draft->lock_version,
        ])
        ->assertUnprocessable()->assertJsonValidationErrors('revision');

    $retained = $draft->refresh()->getMedia(CharacterRevision::VOICE_SAMPLE)->sole();
    expect($draft->status)->toBe(RevisionStatus::APPROVED)
        ->and($character->refresh()->current_revision_id)->toBe($draft->id)
        ->and($retained->id)->toBe($oldSample?->id);
    $nextShot = Shot::factory()->create(['scene_id' => $shot->scene_id, 'position' => 2, 'dialogue' => $shot->dialogue]);
    $nextTake = app(RequestShotGenerationAction::class)->run($nextShot, $actor, requestKey: 'changed-voice');
    expect(data_get($nextTake->input_snapshot, 'characters.1.voice_sample.media_id'))->toBe($retained->id);

    $newParams = [...$params, 'revision' => $new];
    actingAs($actor)->post(route('characters.references.store', $newParams), [
        'view' => 'voice', 'file' => $upload(5), 'lock_version' => $new->lock_version,
        'replace_voice_id' => $new->getFirstMedia(CharacterRevision::VOICE_SAMPLE)?->id,
    ])->assertSessionHasNoErrors();
    serialReferenceMedia($new);
    actingAs($actor)->post(route('characters.revisions.approve', $newParams), ['lock_version' => $new->refresh()->lock_version])
        ->assertSessionHasNoErrors();
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($take->generationOperations()->sole()->id);
    $submit->run($take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole()->id);

    $operation = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    config(['production.mcp_read_project_id' => $series->project_id]);
    PosterServer::tool(GetGeneration::class, ['project_id' => $series->project_id, 'series_id' => $series->id, 'shot_id' => $shot->id, 'operation_id' => $operation->id])
        ->assertStructuredContentPath('submission_audio_inputs.0.sha256', hash('sha256', $firstWav))
        ->assertStructuredContentPath('submission_audio_inputs.1.media_id', $retained->id)
        ->assertStructuredContentPath('submission_audio_inputs.1.sha256', hash('sha256', $expectedWav))
        ->assertStructuredContentPath('submission_audio_inputs.1.duration_ms', $expectedSeconds * 1000);
    expect(data_get($take->input_snapshot, 'characters.1.voice_sample.duration_ms'))->toBe($seconds * 1000)
        ->and(data_get($take->input_snapshot, 'characters.1.voice_sample.sha256'))->toBe(hash('sha256', $secondWav));
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($first, $character, $firstWav, $expectedWav): bool {
        $text = data_get($request['content'], '0.text');

        return is_string($text) && str_contains($text, 'Кто на мосту?') && str_contains($text, 'Это я.')
            && str_contains($text, 'Audio 1 is the voice of ' . $first->character?->name . ' (character_id ' . $first->character_id . ')')
            && str_contains($text, 'The reply takes its timbre from @Audio 2.')
            && str_contains($text, 'Audio 2 is the voice of ' . $character->name . ' (character_id ' . $character->id . ')')
            && data_get($request['content'], '2.audio_url.url') === 'data:audio/wav;base64,' . base64_encode($firstWav)
            && data_get($request['content'], '3.audio_url.url') === 'data:audio/wav;base64,' . base64_encode($expectedWav);
    });
})->with([
    'короткие пробы' => [4, 'dreamina-seedance-2-0-mini-260615', 4],
    '3 и 12 секунд в общем лимите Mini' => [21, 'dreamina-seedance-2-0-mini-260615', 12],
    'максимум 15 секунд на голос у модели 2.5' => [21, 'dreamina-seedance-2-5-260628', 15],
]);

test('передаёт закреплённый портрет в видео и останавливает подмену до отправки', function (string $variant, string $disk): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene?->episodeRevision?->characterRevisions()->sole() ?? throw new RuntimeException();
    $portrait = $cast->getFirstMedia(CharacterRevision::REFERENCES) ?? throw new RuntimeException();
    $series = $cast->character->series ?? throw new RuntimeException();
    $portraitBytes = File::get($portrait->getPath());
    $propBytes = File::get(base_path('tests/Fixtures/landscape.png'));

    if ($disk === 's3') {
        $remote = Storage::fake('s3');
        $remote->put($portrait->getPathRelativeToRoot(), $portraitBytes);
        Storage::disk('local')->delete($portrait->getPathRelativeToRoot());
        $portrait->forceFill(['disk' => 's3'])->save();
    }

    $prop = $series->addMedia(base_path('tests/Fixtures/landscape.png'))->preservingOriginal()
        ->withCustomProperties(['kind' => 'prop', 'checksum' => hash_file('sha256', base_path('tests/Fixtures/landscape.png'))])
        ->toMediaCollection(Series::ASSETS, $disk);
    $shot->update([
        'action' => "Keep the prop from @Image 3 (ref #{$prop->id}) beside the character from @Image 2 (ref #{$portrait->id}).",
        'camera' => ['direction' => ['reference_ids' => [$prop->id], 'visible_character_ids' => [$cast->character_id], 'use_video_references' => true]],
    ]);
    Bus::fake();
    mock(ImageGenerator::class)->shouldReceive('generate')->once()->andReturnUsing(function (string $prompt, array $references) use ($propBytes, $portraitBytes): string {
        expect($prompt)->toContain('series visual style');
        /** @var list<ImageReferenceData> $references */
        expect(array_map(static fn(ImageReferenceData $reference): string => File::get($reference->path), $references))->toBe([$propBytes, $portraitBytes]);
        Storage::disk('public')->put('generated-images/serial-frame.png', File::get(base_path('tests/Fixtures/portrait.png')));

        return Storage::disk('public')->url('generated-images/serial-frame.png');
    });
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'visual-take'])]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'visual-reference');
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->sole()->id);
    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();

    expect(data_get($take->input_snapshot, 'video_prompt'))
        ->toContain('Keep the prop from @Image 2 beside the character from @Image 3.')
        ->and(data_get($take->input_snapshot, 'image_prompt'))
        ->not->toContain('(ref #');

    if ($variant === 'legacy_revocation') {
        $snapshot = $take->input_snapshot ?? throw new RuntimeException();
        unset($snapshot['pinned_media_ids']);
        $snapshot['asset_rights'] = [$portrait->id => 'revoked'];
        $take->update(['input_snapshot' => $snapshot, 'input_hash' => Snapshot::hash($snapshot)]);
        $video->update(['request_snapshot' => $snapshot]);
        $portrait->setCustomProperty('rights', 'revoked')->save();
    } elseif ($variant === 'changed') {
        Storage::disk($disk)->put($portrait->getPathRelativeToRoot(), $propBytes);
    } elseif ($variant === 'missing') {
        Storage::disk($disk)->delete($portrait->getPathRelativeToRoot());
    }

    app(SubmitShotGenerationAction::class)->run($video->id);

    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);

    if (! in_array($variant, ['ready', 'legacy_revocation'], true)) {
        Http::assertNothingSent();
        expect($video->refresh()->status)->toBe(GenerationOperationStatus::FAILED);

        return;
    }

    Http::assertSent(fn(Request $request): bool => data_get($request['content'], '2.role') === 'reference_image'
        && data_get($request['content'], '2.image_url.url') === 'data:image/png;base64,' . base64_encode($propBytes)
        && data_get($request['content'], '3.image_url.url') === 'data:image/png;base64,' . base64_encode($portraitBytes));
})->with([
    'local ready' => ['ready', 'local'],
    'local modified' => ['changed', 'local'],
    'local revoked' => ['legacy_revocation', 'local'],
    'S3 ready' => ['ready', 's3'],
    'S3 modified' => ['changed', 's3'],
    'S3 revoked' => ['legacy_revocation', 's3'],
    'S3 missing' => ['missing', 's3'],
]);

test('требует вернуть удалённый референс из постановки', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $shot->update(['action' => 'Set down the boot from @Image 2 (ref #987654321).']);
    Http::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'missing-script-reference'))
        ->toThrow(ValidationException::class, 'Missing prompt reference');
    Http::assertNothingSent();
});

test('сохраняет код отказа и номер вложения без ссылки из ответа', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['error' => [
        'code' => 'InputImageSensitiveContentDetected.PrivacyInformation',
        'message' => 'Invalid content[1] https://example.test/private-token',
    ]], 400)]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'provider-rejection');
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->sole()->id);
    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    app(SubmitShotGenerationAction::class)->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FAILED)
        ->and($video->error_code)->toBe('HTTP 400 InputImageSensitiveContentDetected.PrivacyInformation content[1]');
    expect($video->result_snapshot['rejected_image_hashes'] ?? null)->toBe([hash_file('sha256', base_path('tests/Fixtures/portrait.png'))]);

    $cast = $shot->scene?->episodeRevision?->characterRevisions()->sole() ?? throw new RuntimeException();
    $shot->update(['camera' => ['direction' => ['visible_character_ids' => [$cast->character_id], 'use_video_references' => true]]]);
    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'blocked-by-hash'))->toThrow(ValidationException::class);

    Http::assertSentCount(1);
});

test('автоподбор сохраняет требования и явный выбор изображения', function (string $scenario, bool $allowed): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene?->episodeRevision?->characterRevisions()->sole() ?? throw new RuntimeException();
    $first = $cast->getFirstMedia(CharacterRevision::REFERENCES) ?? throw new RuntimeException();
    $first->setCustomProperty('view', 'front');
    $first->setCustomProperty('wardrobe', 'coat');
    $first->setCustomProperty('checksum', hash_file('sha256', $first->getPath()));
    $first->save();
    $backup = $cast->addMedia(base_path('tests/Fixtures/landscape.png'))
        ->preservingOriginal()
        ->withCustomProperties([
            'view' => $scenario === 'profile' ? 'profile' : 'front',
            'wardrobe' => $scenario === 'wardrobe' ? 'suit' : 'coat',
            'rights' => $scenario === 'rights' ? 'revoked' : 'owned',
        ])
        ->toMediaCollection(CharacterRevision::REFERENCES, 'local');
    $direction = ['use_video_references' => true,
        'reference_requirements' => [['character_id' => $cast->character_id, 'view' => 'front', 'wardrobe' => 'coat']]];

    if ($scenario !== 'implicit') {
        $direction['visible_character_ids'] = [$cast->character_id];
    }

    if ($scenario === 'manual') {
        $direction['reference_ids'] = [$first->id];
    }

    if ($scenario === 'changed') {
        File::put($first->getPath(), 'replaced');
    } elseif ($scenario !== 'implicit') {
        File::delete($first->getPath());
    }
    $shot->update(['camera' => ['direction' => $direction]]);
    Bus::fake();
    Http::fake();

    $launch = fn(): Prompt => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'auto-portrait');

    if ($allowed) {
        $take = $launch();
        $expected = $scenario === 'implicit' ? $first : $backup;

        expect(data_get($take->input_snapshot, 'reference_media_ids'))->toBe([$expected->id])
            ->and(data_get($take->input_snapshot, 'video_references.0.media_id'))->toBe($expected->id)
            ->and(data_get($take->input_snapshot, 'video_references.0.sha256'))->toBe(hash_file('sha256', $expected->getPath()));
        Bus::assertDispatchedTimes(SubmitShotGenerationJob::class, 1);
    } else {
        expect($launch)->toThrow(ValidationException::class);
        expect($shot->prompts()->exists())->toBeFalse();
        Bus::assertNothingDispatched();
    }

    Http::assertNothingSent();
})->with([
    'состав унаследован' => ['implicit', true],
    'файл недоступен' => ['missing', true],
    'явный выбор недоступен' => ['manual', false],
    'подмена файла' => ['changed', false],
    'не тот ракурс' => ['profile', false],
    'не та одежда' => ['wardrobe', false],
    'старая метка' => ['rights', true],
]);

test('слишком маленький референс останавливает создание дубля до внешних этапов', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene?->episodeRevision?->characterRevisions()->sole() ?? throw new RuntimeException();
    $small = $cast->addMedia(base_path('tests/Fixtures/small.png'))->preservingOriginal()
        ->toMediaCollection(CharacterRevision::REFERENCES, 'local');
    $shot->update(['camera' => ['direction' => ['reference_ids' => [$small->id], 'use_video_references' => true]]]);
    Bus::fake();
    Http::fake();

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'small-ref'))->toThrow(ValidationException::class);

    expect($shot->prompts()->exists())->toBeFalse();
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('автоматически выбирает уже использованный в успешном видео ракурс из утверждённой версии', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene?->episodeRevision?->characterRevisions()->sole() ?? throw new RuntimeException();
    $alternative = $cast->addMedia(base_path('tests/Fixtures/landscape.png'))->preservingOriginal()
        ->toMediaCollection(CharacterRevision::REFERENCES, 'local');
    $shot->update(['camera' => ['direction' => ['reference_ids' => [$alternative->id], 'use_video_references' => true]]]);
    Bus::fake();
    Http::fake();
    $previous = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'prior-angle');
    $previous->generationOperations()->sole()->update(['stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::SUCCEEDED]);
    $shot->update(['camera' => ['direction' => ['visible_character_ids' => [$cast->character_id], 'use_video_references' => true]]]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'automatic-angle', newTake: true);

    expect(data_get($take->input_snapshot, 'video_references.0.media_id'))->toBe($alternative->id);
    Http::assertNothingSent();
});

test('при нескольких дублях автоматически продолжает только принятый монтаж', function (bool $hasSelection): void {
    ['shot' => $previous, 'actor' => $actor] = serialShotFixture();
    $scene = $previous->scene ?? throw new RuntimeException();
    $revision = $scene->episodeRevision ?? throw new RuntimeException();
    $episode = $revision->episode ?? throw new RuntimeException();
    $first = null;

    foreach ([1, 2] as $number) {
        $take = Prompt::factory()->create(['project_id' => $episode->series?->project_id, 'shot_id' => $previous->id, 'take_number' => $number, 'generated' => true]);
        $take->addMedia(base_path('tests/Fixtures/shot.mp4'))->preservingOriginal()->toMediaCollection(Prompt::SHOT_VIDEO, 'local');
        $first ??= $take->id;
    }

    if ($hasSelection) {
        $accepted = EpisodeAssembly::factory()->for($revision, 'episodeRevision')->create(['status' => AssemblyStatus::ACCEPTED,
            'manifest' => ['shots' => [['shot_id' => $previous->id, 'prompt_id' => $first, 'trim_start_ms' => 0, 'trim_end_ms' => 400]]]]);
        $episode->update(['accepted_assembly_id' => $accepted->id]);
    }

    $shot = Shot::factory()->for($scene)->create(['position' => 2, 'transition_mode' => TransitionMode::CONTINUE_SCENE]);
    Bus::fake();
    Http::fake();
    $request = fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'chosen-continuation');

    if ($hasSelection) {
        $continuation = $request();
        $snapshot = $continuation->input_snapshot;
        app(SubmitShotGenerationAction::class)->run($continuation->generationOperations()->sole()->id);
        $expected = Storage::disk('local')->path('trim-frame.png');
        Process::run(['ffmpeg', '-v', 'error', '-nostdin', '-i', base_path('tests/Fixtures/shot.mp4'), '-t', '0.4', '-map', '0:v:0',
            '-fps_mode', 'passthrough', '-update', '1', '-y', $expected])->throw();
        expect(hash_file('sha256', $continuation->getFirstMediaPath(Prompt::SHOT_IMAGE)))->toBe(hash_file('sha256', $expected));
        expect(data_get($snapshot, 'source_prompt_id'))->toBe($first)
            ->and(data_get($snapshot, 'source_trim_end_ms'))->toBe(400);
    } else {
        expect($request)->toThrow(ValidationException::class);
        expect($shot->prompts()->exists())->toBeFalse();
    }

    Http::assertNothingSent();
})->with([true, false]);

test('сохраняет безопасную причину отказа голосовой пробы при опросе Seedance', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $cast = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail()->characterRevisions()->sole();
    $wav = serialVoiceWav();
    $cast->addMediaFromString($wav)->usingFileName('voice.wav')
        ->withCustomProperties(['duration_ms' => 3000, 'checksum' => hash('sha256', $wav)])
        ->toMediaCollection(CharacterRevision::VOICE_SAMPLE);
    $shot->update(['dialogue' => [['character_id' => $cast->character_id, 'text' => 'Come in.']]]);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake([
        '*contents/generations/tasks' => Http::response(['id' => 'voice-rejection']),
        '*tasks/voice-rejection' => Http::response(['status' => 'failed', 'error' => ['code' => 'InputAudioSensitiveContentDetected',
            'param' => 'content[2].audio_url', 'message' => 'private-source-token']]),
    ]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'poll-rejection');
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->sole()->id);
    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    app(SubmitShotGenerationAction::class)->run($video->id);
    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::FAILED)
        ->and($video->error_code)->toBe('InputAudioSensitiveContentDetected content[2]');
    Http::assertSent(fn(Request $request): bool => data_get($request->data(), 'content.2.role') === 'reference_audio');
    Http::assertSentCount(2);
});

test('передаёт модель сериала и реплику в запрос Flash', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene->episodeRevision ?? throw new RuntimeException();
    $series = $revision->episode->series ?? throw new RuntimeException();
    $cast = $revision->characterRevisions()->sole();
    $series->update(['specification' => [...$series->specification, 'video_model' => 'dreamina-seedance-2-5-flash-261115', 'video_resolution' => '720p']]);
    $shot->update(['dialogue' => [['character_id' => $cast->character_id, 'start_ms' => 1000, 'end_ms' => 3000, 'text' => 'Stay here.']]]);
    config(['services.video.provider' => 'runway', 'services.seedance.model' => 'dreamina-seedance-2-0-mini-260615']);
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake(['*contents/generations/tasks' => Http::response(['id' => 'flash-shot'])]);

    $take = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'flash-model-passport');
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->oldest('id')->firstOrFail()->id);
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->latest('id')->firstOrFail()->id);

    Http::assertSent(fn(Request $request): bool => $request['model'] === 'dreamina-seedance-2-5-flash-261115'
        && $request['resolution'] === '720p'
        && is_string($text = data_get($request->data(), 'content.0.text')) && str_contains($text, '{Stay here.}'));
});

test('Loopling отправляет закреплённый кадр с необязательным аниматиком и скачивает результат', function (string $model, bool $withAnimatic, bool $lostResponse, ?string $change = null, bool $remote = false): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $series = $shot->scene?->episodeRevision?->episode->series ?? throw new RuntimeException('Missing series');
    $series->update(['specification' => [...$series->specification, 'video_model' => $model]]);

    $shot->update(['duration_ms' => 5000]);
    Storage::fake('s3');
    Bus::fake();
    config(['services.loopling.api_key' => 'test-loopling', 'filesystems.disks.loopling-inputs.root' => Storage::disk('local')->path('')]);
    URL::forceScheme('https');
    $framePath = getenv('AFTER_LIGHTS_OUT_FRAME') ?: base_path('tests/Fixtures/portrait.png');
    $frame = File::get($framePath);
    mock(ImageGenerator::class)->shouldReceive('generate')->once()->andReturnUsing(function () use ($frame): string {
        Storage::disk('public')->put('generated-images/loopling-frame.png', $frame);

        return Storage::disk('public')->url('generated-images/loopling-frame.png');
    });
    $animatic = null;

    if ($withAnimatic) {
        $clip = Process::run(['ffmpeg', '-v', 'error', '-stream_loop', '2', '-i', base_path('tests/Fixtures/shot.mp4'), '-t', '3', '-c', 'copy', '-f', 'mp4', '-movflags', 'frag_keyframe+empty_moov', 'pipe:1'])->throw()->output();
        $animatic = $series->addMediaFromString($clip)->usingFileName('camera.mp4')->withCustomProperties(['kind' => 'insert', 'checksum' => hash('sha256', $clip)])->toMediaCollection(Series::ASSETS, $remote ? 's3' : 'local');
    }

    $receipt = ['id' => 'vgen_test', 'model' => $model, 'status' => 'succeeded', 'ink_reserved' => 35, 'ink_charged' => 35, 'video' => ['url' => 'https://media.loopling.ai/test', 'duration_seconds' => 5]];
    Http::fake([
        'loopling.ai/v1/models/*' => Http::response(['available' => true, 'id' => $model, 'availability' => ['resolutions' => ['480p' => true, '1080p' => true]],
            'pricing' => ['usd_payg_per_second' => ['480p' => $model === 'seedance-2.0' ? 0.0590 : 0.0564, '1080p' => 0.0616], 'usd_payg_per_second_with_video' => ['480p' => $model === 'seedance-2.0' ? 0.0362 : 0.0347]]]),
        'loopling.ai/v1/video/generations' => $lostResponse ? Http::sequence()->pushStatus(503)->push(['id' => 'vgen_test'], 202) : Http::response(['id' => 'vgen_test'], 202),
        'loopling.ai/v1/video/generations/vgen_test' => Http::response($receipt),
        'media.loopling.ai/test' => Http::response(File::get(base_path('tests/Fixtures/shot.mp4'))),
    ]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'loopling-test', animaticId: $animatic?->id);
    app(SubmitShotGenerationAction::class)->run($prompt->generationOperations()->firstOrFail()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();

    if ($remote) {
        $opening = $prompt->getFirstMedia(Prompt::SHOT_IMAGE) ?? throw new RuntimeException('Opening missing.');
        $openingPath = $opening->getPathRelativeToRoot();
        Storage::disk('s3')->put($openingPath, $frame);
        Storage::disk('local')->delete($openingPath);
        $opening->forceFill(['disk' => 's3'])->save();
    }

    app(SubmitShotGenerationAction::class)->run($video->id);

    if ($lostResponse) {
        expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN);

        if ($change === 'frame') {
            File::append($prompt->getFirstMedia(Prompt::SHOT_IMAGE)?->getPath() ?? throw new RuntimeException(), 'other bytes');
        } elseif ($change === 'audio') {
            $video->update(['result_snapshot' => [...($video->result_snapshot ?? []), 'submission_audio_inputs' => [['media_id' => 1, 'sha256' => str_repeat('a', 64), 'duration_ms' => 3000]]]]);
        } elseif ($change === 'payload') {
            $video->update(['result_snapshot' => [...($video->result_snapshot ?? []), 'submission_payload' => ['model' => 'prior-adapter']]]);
        }
        travel(61)->seconds();
        app(SubmitShotGenerationAction::class)->run($video->id);
    }

    if ($change !== null) {
        expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN)
            ->and(Http::recorded(fn(Request $sent): bool => $sent->method() === 'POST'))->toHaveCount(1);

        return;
    }

    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMITTED);
    $requests = Http::recorded(fn(Request $r): bool => $r->method() === 'POST');
    expect($requests)->toHaveCount($lostResponse ? 2 : 1);

    foreach ($requests as [$sent]) {
        expect($sent->hasHeader('Idempotency-Key', $video->idempotency_key))->toBeTrue()
            ->and($sent->data())->toBe($requests->firstOrFail()[0]->data());
    }

    $submitted = $requests->firstOrFail()[0];
    $preview = app(CompileShotPreview::class)->run($video->request_snapshot);
    $normalized = $submitted->data();

    if (isset($normalized['first_frame_url'])) {
        $normalized['first_frame_url'] = 'https://media.invalid/opening-frame';
    } else {
        assert(is_array($normalized['reference_image_urls']));
        $normalized['reference_image_urls'][0] = 'https://media.invalid/opening-frame';
    }

    if ($animatic !== null) {
        assert(is_array($normalized['reference_video_urls']));
        $normalized['reference_video_urls'][0] = 'https://media.invalid/video/' . $animatic->id . '/' . Payload::string($animatic->getCustomProperty('checksum'), 'checksum');
    }

    expect($preview)->toBe($normalized)
        ->and($video->result_snapshot['submission_payload'] ?? null)->toEqual($normalized);
    config(['production.mcp_read_project_id' => $series->project_id]);
    PosterServer::tool(GetGeneration::class, ['project_id' => $series->project_id, 'series_id' => $series->id,
        'shot_id' => $shot->id, 'operation_id' => $video->id])
        ->assertStructuredContentPath('submission_payload.model', $model)
        ->assertStructuredContentPath('opening_frame_sha256', hash('sha256', $frame));
    expect($submitted->hasHeader('Idempotency-Key', $video->idempotency_key))->toBeTrue();
    expect($submitted['model'])->toBe($model);
    expect(isset($submitted['reference_video_urls']))->toBe($withAnimatic);

    $url = Payload::string($submitted['first_frame_url'] ?? data_get($submitted->data(), 'reference_image_urls.0'), 'frame');
    expect($url)->toStartWith('https://')->toContain($remote ? '/generation-objects/' : '/generation-inputs/', 'signature=');

    if ($remote) {
        $pins = $video->result_snapshot['loopling_media_inputs'] ?? [];
        expect($pins)->toHaveCount($withAnimatic ? 2 : 1);

        get(explode('?', $url, 2)[0])->assertForbidden();
        get(URL::temporarySignedRoute('loopling.generation-input', now()->addMinutes(5), [
            'operation' => $video, 'binding' => str_repeat('a', 64),
        ]))->assertNotFound();

        $range = get($url, ['Range' => 'bytes=11-29'])->assertStatus(206)->assertHeader('Content-Length', '19');
        ob_start();

        try {
            $range->baseResponse->sendContent();
            expect(ob_get_contents())->toBe(substr($frame, 11, 19));
        } finally {
            ob_end_clean();
        }

        $reader = Storage::disk('local');
        $store = Storage::disk('s3');
        expect($reader->allFiles('media-http-exports'))->toBe([]);
        expect($reader->allFiles('media-work'))->toBe([]);
        $store->put($openingPath, str_repeat('x', strlen($frame)));
        get($url)->assertNotFound();
        $store->put($openingPath, $frame);
        $opening->setCustomProperty('rights', 'revoked')->save();
        ob_start();

        try {
            get($url)->assertOk()->baseResponse->sendContent();
            expect(ob_get_contents())->toBe($frame);
        } finally {
            ob_end_clean();
        }
        $opening->forgetCustomProperty('rights')->save();
        $store->delete($openingPath);
        get($url)->assertServiceUnavailable();
        $store->put($openingPath, $frame);
        expect($reader->allFiles('media-http-exports'))->toBe([]);

        if ($animatic !== null) {
            $animaticUrl = Payload::string(data_get($submitted->data(), 'reference_video_urls.0'), 'animatic');
            $range = get($animaticUrl, ['Range' => 'bytes=0-15'])->assertStatus(206)->assertHeader('Content-Length', '16');
            ob_start();

            try {
                $range->baseResponse->sendContent();
                expect(ob_get_contents())->toBe(substr($clip, 0, 16));
            } finally {
                ob_end_clean();
            }
        }
    } else {
        expect(hash('sha256', get($url)->assertOk()->streamedContent()))->toBe(hash('sha256', $frame));

        if ($withAnimatic) {
            expect(hash('sha256', get(Payload::string(data_get($submitted->data(), 'reference_video_urls.0'), 'animatic'))->assertOk()->streamedContent()))->toBe($animatic->getCustomProperty('checksum'));
        }
    }

    travel(61)->seconds();
    app(CheckShotGenerationAction::class)->run($video->id);
    $download = $prompt->generationOperations()->where('stage', GenerationOperationStage::DOWNLOAD)->sole();
    app(SubmitShotGenerationAction::class)->run($download->id);

    expect($prompt->refresh()->generated)->toBeTrue();
    assertDatabaseHas('generation_provider_usage', ['provider' => 'loopling', 'external_id' => 'vgen_test', 'charge_e8' => 35000000, 'currency' => 'USD']);
})->with([['seedance-2.0', false, false], ['seedance-2.0', true, false], ['seedance-2.5-flash', false, false], ['seedance-2.5-flash', true, false], ['magi-2', false, false], ['seedance-2.5-flash', false, true],
    ['seedance-2.5-flash', false, true, 'frame'], ['seedance-2.5-flash', false, true, 'payload'], ['seedance-2.5-flash', false, true, 'audio'], ['seedance-2.5-flash', true, true, null, true]]);

test('отклоняет аниматик из другого сериала до создания дубля', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $series = $shot->scene?->episodeRevision?->episode->series ?? throw new RuntimeException();
    $series->update(['specification' => [...$series->specification, 'video_model' => 'seedance-2.5-flash']]);

    $other = Series::factory()->create();
    $clip = $other->addMediaFromString(File::get(base_path('tests/Fixtures/shot.mp4')))
        ->usingFileName('other.mp4')
        ->withCustomProperties(['kind' => 'insert'])
        ->toMediaCollection(Series::ASSETS);

    expect(fn() => app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'foreign-animatic', animaticId: $clip->id))
        ->toThrow(ValidationException::class, 'Выберите MP4 из материалов этого сериала.');

    expect($shot->prompts()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('проверяет живой тариф Loopling перед отправкой видео', function (float $price, ?array $grant, bool $allowed): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $series = $shot->scene?->episodeRevision?->episode->series ?? throw new RuntimeException('Missing series');
    $series->update(['specification' => [...$series->specification, 'video_model' => 'seedance-2.5-flash']]);
    $shot->update(['duration_ms' => 5000]);
    config(['services.loopling.api_key' => 'test-loopling', 'filesystems.disks.loopling-inputs.root' => Storage::disk('local')->path('')]);
    URL::forceScheme('https');
    Bus::fake();
    fakeSerialOpeningFrame();
    Http::fake([
        'loopling.ai/v1/models/*' => Http::response(['available' => true, 'id' => 'seedance-2.5-flash',
            'availability' => ['resolutions' => ['480p' => true]], 'pricing' => ['usd_payg_per_second' => ['480p' => $price]]]),
        'loopling.ai/v1/video/generations' => Http::response(['id' => 'approved-rate'], 202),
    ]);
    $take = app(RequestShotGenerationAction::class)->run($shot, $actor);
    app(SubmitShotGenerationAction::class)->run($take->generationOperations()->sole()->id);
    $video = $take->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();

    if ($grant !== null) {
        $grant['expires_at'] = now()->addMinute()->timestamp;
        $grant['consumed_at'] = now()->timestamp;
        $grant['payload_hash'] = Snapshot::hash(app(CompileShotPreview::class)->run($video->request_snapshot));
        $video->update(['result_snapshot' => [...($video->result_snapshot ?? []), 'submit_approval' => $grant]]);
    }

    app(SubmitShotGenerationAction::class)->run($video->id);

    expect($video->refresh()->status)->toBe($allowed ? GenerationOperationStatus::SUBMITTED : GenerationOperationStatus::FAILED)
        ->and($video->external_id)->toBe($allowed ? 'approved-rate' : null);
    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'POST'))->toHaveCount($allowed ? 1 : 0);
})->with([
    'снижение без делегирования' => [0.0463, null, true],
    'рост даже в дробной части тарифа' => [0.056401, null, false],
    'некорректный отрицательный тариф' => [-0.04, null, false],
    'старое разрешение без ставки' => [0.0463, ['reserved_usd_cents' => 29, 'max_usd_cents' => 30], true],
    'снижение после резерва' => [0.0400, ['reserved_rate_e4' => 450, 'reserved_usd_cents' => 23, 'max_usd_cents' => 25], true],
    'превышена ставка резерва' => [0.0451, ['reserved_rate_e4' => 450, 'reserved_usd_cents' => 23, 'max_usd_cents' => 25], false],
    'превышен резерв' => [0.0500, ['reserved_usd_cents' => 23, 'max_usd_cents' => 30], false],
    'превышен лимит' => [0.0500, ['reserved_usd_cents' => 29, 'max_usd_cents' => 24], false],
]);

test('Loopling получает из S3 именно закреплённый отрывок голоса', function (): void {
    ['shot' => $shot, 'actor' => $actor] = serialShotFixture();
    $revision = $shot->scene()->firstOrFail()->episodeRevision()->firstOrFail();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    $cast = $revision->characterRevisions()->sole();
    $series->update(['specification' => [...$series->specification, 'video_model' => 'seedance-2.5-flash']]);
    $shot->update(['duration_ms' => 5000, 'dialogue' => [['character_id' => $cast->character_id, 'start_ms' => 200, 'end_ms' => 2000, 'text' => 'Open the gate.']]]);
    Storage::fake('s3');
    Bus::fake();
    config(['services.loopling.api_key' => 'test-loopling', 'filesystems.disks.loopling-inputs.root' => Storage::disk('local')->path('')]);
    URL::forceScheme('https');
    fakeSerialOpeningFrame();
    $pcm = str_repeat("\x2a\x01", 24000 * 15);
    $wav = VoiceSample::fromPcm($pcm . str_repeat("\x33\x02", 24000 * 3))->wav;
    $expected = VoiceSample::fromPcm($pcm)->wav;
    $cast->addMediaFromString($wav)->usingFileName('voice.wav')
        ->withCustomProperties(['duration_ms' => 18000, 'checksum' => hash('sha256', $wav)])
        ->toMediaCollection(CharacterRevision::VOICE_SAMPLE, 's3');
    Http::fake([
        'loopling.ai/v1/models/*' => Http::response(['available' => true, 'id' => 'seedance-2.5-flash',
            'availability' => ['resolutions' => ['480p' => true]], 'pricing' => ['usd_payg_per_second' => ['480p' => 0.0564]]]),
        'loopling.ai/v1/video/generations' => Http::sequence()->pushStatus(503)->push(['id' => 'vgen_s3_voice'], 202),
    ]);

    $prompt = app(RequestShotGenerationAction::class)->run($shot, $actor, requestKey: 'loopling-s3-voice');
    $submit = app(SubmitShotGenerationAction::class);
    $submit->run($prompt->generationOperations()->sole()->id);
    $video = $prompt->generationOperations()->where('stage', GenerationOperationStage::VIDEO)->sole();
    $submit->run($video->id);
    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMISSION_UNKNOWN);
    travel(61)->seconds();
    $submit->run($video->id);

    $requests = Http::recorded(fn(Request $request): bool => $request->method() === 'POST')->values();
    expect($video->refresh()->status)->toBe(GenerationOperationStatus::SUBMITTED);
    expect($requests)->toHaveCount(2);
    $firstRequest = $requests->get(0)[0] ?? throw new RuntimeException('Missing first request.');
    $retry = $requests->get(1)[0] ?? throw new RuntimeException('Missing retry.');
    expect($firstRequest->data())->toBe($retry->data());
    expect($firstRequest->header('Idempotency-Key'))->toBe($retry->header('Idempotency-Key'));
    $url = Payload::string(data_get($firstRequest->data(), 'reference_audio_urls.0'), 'voice');
    $response = get($url)->assertOk()->assertHeader('Content-Length', (string) strlen($expected));
    ob_start();

    try {
        $response->baseResponse->sendContent();
        expect(hash('sha256', (string) ob_get_contents()))->toBe(hash('sha256', $expected));
    } finally {
        ob_end_clean();
    }
    expect(Storage::disk('local')->allFiles('media-http-exports'))->toBe([]);
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
    travel(6)->hours();
    get($url)->assertForbidden();
});
