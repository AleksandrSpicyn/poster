<?php

declare(strict_types=1);

use App\Actions\Episodes\ImportEpisodeReleaseAction;
use App\Data\Episodes\ImportedEpisodeData;
use App\Data\Publications\PreparedPublicationData;
use App\Enums\ChannelType;
use App\Enums\PublicationStatus;
use App\Exceptions\PublicationRejectedException;
use App\Models\Channel;
use App\Models\Episode;
use App\Models\PublicationRequest;
use App\Models\Series;
use App\Tasks\Publications\ClaimPublication;
use App\Tasks\Publications\PrepareEpisodePublication;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Tests\Support\consoleCommand;
use function Tests\Support\serialOperator;

test('импортирует выпуск один раз и ждёт публикации предыдущей части', function (): void {
    Storage::fake('local');
    $series = Series::factory()->recycle(serialOperator())->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['project_id' => $series->project_id, 'type' => ChannelType::INSTAGRAM, 'credentials' => ['access_token' => 'test']]);
    $directory = sys_get_temp_dir() . '/episode-import-' . bin2hex(random_bytes(8));
    File::makeDirectory($directory);
    File::copy(base_path('tests/Fixtures/shot.mp4'), $directory . '/episode.mp4');
    File::put($directory . '/release.json', json_encode(['number' => 1, 'title' => 'Эпизод', 'caption' => 'Описание', 'duration_ms' => 1000,
        'source' => 'episode.mp4', 'tags' => ['сериал'], 'parts' => ['episode.mp4', 'episode.mp4']], JSON_THROW_ON_ERROR));
    $arguments = ['project' => $series->project_id, 'series' => $series->id, 'channel' => $channel->id, 'platform' => 'instagram',
        'manifest' => $directory . '/release.json', 'slot' => now()->subHour()->toIso8601String()];

    try {
        consoleCommand('episodes:import-release', $arguments)->assertSuccessful();
        consoleCommand('episodes:import-release', $arguments)->assertSuccessful();

        expect(Episode::query()->count())->toBe(1);
        $requests = PublicationRequest::query()->with('channel')->orderBy('part_number')->get();
        expect($requests)->toHaveCount(2);
        $first = $requests->firstOrFail();
        $second = $requests->where('part_number', 2)->firstOrFail();
        expect($second)->toBeInstanceOf(PublicationRequest::class);
        expect(app(ClaimPublication::class)->run($second))->toBeFalse();
        expect(app(ClaimPublication::class)->run($first))->toBeTrue();
        $first->update(['status' => PublicationStatus::PUBLISHED]);
        expect(app(ClaimPublication::class)->run($second))->toBeTrue();
    } finally {
        File::deleteDirectory($directory);
    }
});

test('отклоняет чужой канал до создания эпизода', function (): void {
    $series = Series::factory()->recycle(serialOperator())->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['type' => ChannelType::YOUTUBE, 'credentials' => ['access_token' => 'test']]);
    $action = app(ImportEpisodeReleaseAction::class);
    $data = new ImportedEpisodeData(1, 'Episode', 'Caption', 1000, 'shot.mp4', [], ['shot.mp4']);

    expect(fn() => $action->run($series->project_id, $series->id, $channel->id, ChannelType::YOUTUBE, $data, base_path('tests/Fixtures'), now()))
        ->toThrow(RuntimeException::class, 'Release scope or channel connection is invalid.');

    expect(Episode::query()->count())->toBe(0);
});

test('импортирует в S3 и готовит подписанный экспорт с проверкой байтов без публикации', function (): void {
    $local = Storage::fake('local');
    $remote = Storage::fake('s3');
    config(['media-library.disk_name' => 's3']);
    $owner = serialOperator();
    $series = Series::factory()->recycle($owner)->create(['automation_enabled' => false]);
    $channel = Channel::factory()->create(['project_id' => $series->project_id, 'type' => ChannelType::INSTAGRAM, 'credentials' => ['access_token' => 'fixture']]);
    $directory = $local->path('canary-input');
    $local->makeDirectory('canary-input');
    $contents = File::get(base_path('tests/Fixtures/shot.mp4'));
    $local->put('canary-input/episode.mp4', $contents);
    $local->put('canary-input/release.json', json_encode([
        'number' => 1, 'title' => 'Canary', 'caption' => 'Fixture', 'duration_ms' => 1000,
        'source' => 'episode.mp4', 'tags' => ['canary'], 'parts' => ['episode.mp4'],
    ], JSON_THROW_ON_ERROR));
    $arguments = ['project' => $series->project_id, 'series' => $series->id, 'channel' => $channel->id, 'platform' => 'instagram',
        'manifest' => $directory . '/release.json', 'slot' => now()->subMinute()->toIso8601String()];

    consoleCommand('episodes:import-release', $arguments)->assertSuccessful();
    consoleCommand('episodes:import-release', $arguments)->assertSuccessful();

    $request = PublicationRequest::query()->sole();
    $media = $request->assembly->media()->sole();
    expect($media->disk)->toBe('s3')->and($media->conversions_disk)->toBe('s3');
    $path = $media->getPathRelativeToRoot();
    $remote->assertExists($path);
    $local->assertMissing($path);
    expect(app(ClaimPublication::class)->run($request))->toBeTrue();

    [$url, $temporary] = app(PrepareEpisodePublication::class)->withPrepared($request, function (PreparedPublicationData $context) use ($contents): array {
        expect(File::get($context->video->path))->toBe($contents);

        return [$context->video->url, $context->video->path];
    });

    expect(is_file($temporary))->toBeFalse();
    get(explode('?', $url, 2)[0])->assertForbidden();
    $response = get($url, ['Range' => 'bytes=37-68'])->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 37-68/' . strlen($contents));

    ob_start();

    try {
        $response->baseResponse->sendContent();
        expect(ob_get_contents())->toBe(substr($contents, 37, 32));
    } finally {
        ob_end_clean();
    }

    expect($local->allFiles('media-http-exports'))->toBe([]);
    $remote->put($path, str_repeat('x', strlen($contents)));
    expect(fn() => app(PrepareEpisodePublication::class)->withPrepared($request, fn() => test()->fail('Corrupt file reached publish preparation.')))
        ->toThrow(PublicationRejectedException::class);
    get($url)->assertNotFound();
    $remote->delete($path);
    expect(fn() => app(PrepareEpisodePublication::class)->withPrepared($request, fn() => test()->fail('Missing file reached publish preparation.')))
        ->toThrow(PublicationRejectedException::class);
    get($url)->assertServiceUnavailable();
    expect($local->allFiles('media-http-exports'))->toBe([]);
    expect($local->allFiles('media-work'))->toBe([]);
    Http::assertNothingSent();
});
