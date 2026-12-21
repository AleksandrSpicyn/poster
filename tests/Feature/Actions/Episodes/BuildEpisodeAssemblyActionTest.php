<?php

declare(strict_types=1);

use App\Actions\Episodes\BuildEpisodeAssemblyAction;
use App\Actions\Episodes\RequestEpisodeAssemblyAction;
use App\Classes\Media\ReadableMediaFile;
use App\Data\Episodes\AssemblyManifestData;
use App\Data\Episodes\AssemblyShotData;
use App\Enums\AssemblyStatus;
use App\Enums\SeriesAudioMode;
use App\Jobs\BuildEpisodeAssemblyJob;
use App\Models\EpisodeAssembly;
use App\Models\Series;
use App\Tasks\Shots\InspectTakeMedia;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Tests\Support\assemblyFixture;
use function Tests\Support\serialVoiceWav;

require_once dirname(__DIR__, 3) . '/Support/Assemblies.php';

test('выключение проекта блокирует монтаж уже стоящий в очереди', function (): void {
    Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));
    $prompt->project?->update(['is_active' => false]);
    Process::fake();

    expect(fn() => app(BuildEpisodeAssemblyAction::class)->run($assembly))->toThrow(ValidationException::class);

    expect($assembly->refresh()->status)->toBe(AssemblyStatus::FAILED);
    expect($assembly->getFirstMedia(EpisodeAssembly::VIDEO))->toBeNull();
    Process::assertNothingRan();
});

test('реальный FFmpeg собирает видео и финальные референсы один раз', function (string $outputDisk): void {
    $disk = Storage::fake('local');
    Storage::fake('s3');
    config(['media-library.disk_name' => $outputDisk]);
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));
    $action = app(BuildEpisodeAssemblyAction::class);

    $action->run($assembly);
    $action->run($assembly);

    $assembly->refresh();
    expect($assembly->status)->toBe(AssemblyStatus::READY);
    expect($assembly->duration_ms)->toBeGreaterThanOrEqual(950)->toBeLessThanOrEqual(1100);
    expect($assembly->media)->toHaveCount(3);
    $media = $assembly->media;
    $video = $media->where('collection_name', EpisodeAssembly::VIDEO)->sole();
    $frame = $media->where('collection_name', EpisodeAssembly::CONTINUATION_FRAME)->sole();
    $tail = $media->where('collection_name', EpisodeAssembly::CONTINUATION_TAIL)->sole();

    foreach ([$video, $frame, $tail] as $file) {
        expect($file->disk)->toBe($outputDisk)->and($file->conversions_disk)->toBe($outputDisk);
        Storage::disk($outputDisk)->assertExists($file->getPathRelativeToRoot());
    }

    expect(getimagesizefromstring(Storage::disk($outputDisk)->get($frame->getPathRelativeToRoot()) ?? ''))->toMatchArray([0 => 720, 1 => 1280]);
    expect($disk->allDirectories('episode-builds'))->toBe([]);

    $probe = app(ReadableMediaFile::class)->withPath($video, fn(string $path) => Process::run([
        'ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,width,height', '-of', 'json', $path,
    ]));
    expect($probe->successful())->toBeTrue();
    expect($probe->output())->toContain('"audio"')->toContain('"width": 720')->toContain('"height": 1280');
    expect($disk->allFiles('media-work'))->toBe([]);
})->with(['local', 's3']);

test('ошибка FFmpeg не создает готовое медиа', function (): void {
    $disk = Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));
    Process::preventStrayProcesses();
    Process::fake(['*' => Process::result(exitCode: 1)]);

    expect(fn() => app(BuildEpisodeAssemblyAction::class)->run($assembly))->toThrow(RuntimeException::class);

    expect($assembly->refresh()->status)->toBe(AssemblyStatus::FAILED);
    expect($assembly->getFirstMedia(EpisodeAssembly::VIDEO))->toBeNull();
    expect($assembly->error_message)->not->toContain('/var/www');
    expect($disk->allDirectories('episode-builds'))->toBe([]);
});

test('немой монтаж убирает фактический звук дубля по сохранённому режиму', function (): void {
    $disk = Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt, 'media' => $media] = assemblyFixture();
    $input = $disk->path('with-sound.mp4');
    Process::run([
        'ffmpeg', '-v', 'error', '-nostdin', '-y', '-i', $media->getPath(),
        '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
        '-t', '1', '-c:v', 'copy', '-c:a', 'aac', $input,
    ])->throw();
    $media->delete();
    $prompt->addMedia($input)->toMediaCollection('shot-video', 'local');
    $prompt->update(['input_snapshot' => [...($prompt->input_snapshot ?? []), 'audio_mode' => SeriesAudioMode::SILENT->value]]);
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));

    app(BuildEpisodeAssemblyAction::class)->run($assembly);

    expect(data_get($assembly->manifest, 'shots.0.mute_audio'))->toBeTrue();
    expect($assembly->refresh()->status)->toBe(AssemblyStatus::READY);

    $output = $assembly->media()->where('collection_name', EpisodeAssembly::VIDEO)->firstOrFail();
    $levels = Process::run(['ffmpeg', '-hide_banner', '-nostdin', '-i', $output->getPath(), '-af', 'volumedetect', '-vn', '-f', 'null', '-']);
    expect($levels->successful())->toBeTrue();
    expect($levels->errorOutput())->toContain('max_volume: -91.0 dB');

    $disk->assertExists($output->getPathRelativeToRoot());
});

test('собирает фрагмент короче ста миллисекунд', function (int $start, int $end): void {
    Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, $start, $end)]));

    app(BuildEpisodeAssemblyAction::class)->run($assembly);

    expect($assembly->refresh()->status)->toBe(AssemblyStatus::READY);
    expect($assembly->manifest['duration_ms'])->toBe($end - $start);
    expect($assembly->duration_ms)->toBe($end - $start);

    $video = $assembly->getFirstMedia(EpisodeAssembly::VIDEO);
    assert($video !== null);
    $decoded = Process::run(['ffmpeg', '-v', 'error', '-nostdin', '-i', $video->getPath(), '-map', '0:v:0', '-frames:v', '1', '-f', 'framemd5', '-']);

    expect($decoded->successful())->toBeTrue();
    expect($decoded->output())->toMatch('/^0,.*[a-f0-9]{32}$/m');
})->with([[999, 1000], [310, 330], [480, 579]]);

test('монтирует титр, вставку и записанный звук с учётом обрезки', function (): void {
    Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $shot = $prompt->shot()->firstOrFail();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    $assets = [];
    $cues = [];
    $sources = ['insert' => File::get(base_path('tests/Fixtures/portrait.png')), 'sound' => serialVoiceWav()];

    foreach ($sources as $kind => $bytes) {
        $digest = hash('sha256', $bytes);
        $asset = $series->addMediaFromString($bytes)->usingFileName($kind === 'insert' ? 'cover.png' : 'sound.wav')
            ->withCustomProperties(['kind' => $kind, 'checksum' => $digest])->toMediaCollection(Series::ASSETS);
        $assets[$asset->id] = ['kind' => $kind, 'checksum' => $digest];
        $cues[] = ['kind' => $kind, 'asset_id' => $asset->id, 'text' => $kind, 'start_ms' => 0, 'end_ms' => 650];
    }

    $cues[] = ['kind' => 'text', 'text' => 'Which comes first, your bread or your army?', 'start_ms' => 600, 'end_ms' => 1000];
    $direction = ['cues' => $cues];
    $shot->update(['camera' => [...$shot->camera, 'direction' => $direction]]);
    $prompt->update(['input_snapshot' => [...($prompt->input_snapshot ?? []), 'direction' => $direction, 'series_assets' => $assets]]);

    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 200, 1000)]));
    app(BuildEpisodeAssemblyAction::class)->run($assembly);

    expect($assembly->refresh()->status)->toBe(AssemblyStatus::READY)
        ->and($assembly->manifest['requires_audio_review'])->toBeTrue()
        ->and($assembly->duration_ms)->toBeGreaterThanOrEqual(770)->toBeLessThanOrEqual(870);
    $path = $assembly->getFirstMedia(EpisodeAssembly::VIDEO)?->getPath();
    $streams = Process::run(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'csv=p=0', $path]);
    expect($streams->output())->toContain('audio')->toContain('video');

    $caption = Process::run(['ffmpeg', '-ss', '0.6', '-i', $path, '-frames:v', '1', '-vf', 'bbox=min_val=180', '-f', 'null', '-'])->throw();

    if (preg_match('/x1:(\d+) x2:(\d+) y1:(\d+) y2:(\d+)/', $caption->errorOutput(), $bounds) !== 1) {
        throw new RuntimeException('Caption pixels are missing from the assembled frame.');
    }

    expect((int) $bounds[1])->toBeGreaterThanOrEqual(36)
        ->and((int) $bounds[2])->toBeLessThanOrEqual(566)
        ->and((int) $bounds[3])->toBeGreaterThanOrEqual(154)
        ->and((int) $bounds[4])->toBeLessThanOrEqual(960);
});

test('останавливает монтаж кадра с репликой без слышимого сигнала', function (bool $silentTrack): void {
    $disk = Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt, 'media' => $media] = assemblyFixture();

    if ($silentTrack) {
        $path = $disk->path('silent-source.mp4');
        Process::run(['ffmpeg', '-v', 'error', '-nostdin', '-y', '-i', $media->getPath(), '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo',
            '-shortest', '-c:v', 'copy', '-c:a', 'aac', $path])->throw();
        $media->delete();
        $prompt->addMedia($path)->toMediaCollection('shot-video', 'local');
    }

    $shot = $prompt->shot()->firstOrFail();
    $shot->update(['dialogue' => [['character_id' => 1, 'text' => 'Come in.', 'start_ms' => 100, 'end_ms' => 800]]]);

    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));

    expect(fn() => app(BuildEpisodeAssemblyAction::class)->run($assembly))->toThrow(RuntimeException::class, $silentTrack ? 'дорожка пуста' : 'отсутствует звуковая дорожка');

    expect($assembly->refresh()->status)->toBe(AssemblyStatus::FAILED);
    expect($assembly->getFirstMedia(EpisodeAssembly::VIDEO))->toBeNull();
})->with([false, true]);

test('закреплённая реплика заменяет исходный звук после обрезки дубля', function (int $offset): void {
    $disk = Storage::fake('local');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $take, 'media' => $media] = assemblyFixture();
    $shot = $take->shot()->firstOrFail();
    $series = $revision->episode()->firstOrFail()->series()->firstOrFail();
    $input = $disk->path('source-with-tone.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-nostdin', '-y', '-i', $media->getPath(),
        '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-map', '0:v:0', '-map', '1:a:0',
        '-c:v', 'copy', '-c:a', 'aac', $input])->throw();
    $media->delete();
    $take->addMedia($input)->toMediaCollection('shot-video', 'local');
    $recording = $disk->path('approved.wav');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=frequency=1000:duration=0.5',
        '-f', 'lavfi', '-i', 'sine=frequency=2000:duration=0.5', '-filter_complex', '[0:a][1:a]concat=n=2:v=0:a=1',
        '-ar', '8000', $recording])->throw();
    $voice = File::get($recording);
    $checksum = hash('sha256', $voice);
    $track = $series->addMediaFromString($voice)->usingFileName('voice.wav')
        ->withCustomProperties(['kind' => 'sound', 'checksum' => $checksum])->toMediaCollection(Series::ASSETS);
    $direction = ['dialogue_track_asset_id' => $track->id];
    $shot->update(['camera' => $offset < 0 ? [] : [...$shot->camera, 'direction' => $direction]]);
    $take->update(['input_snapshot' => [...($take->input_snapshot ?? []), 'direction' => $direction,
        'series_assets' => [$track->id => ['kind' => 'sound', 'checksum' => $checksum]],
        'dialogue_track' => ['media_id' => $track->id, 'duration_ms' => 1000, 'sha256' => $checksum]]]);

    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($take->id, 200, 900, $offset)]));
    app(BuildEpisodeAssemblyAction::class)->run($assembly);

    $path = $assembly->refresh()->getFirstMedia(EpisodeAssembly::VIDEO)?->getPath();
    expect($assembly->status)->toBe(AssemblyStatus::READY)
        ->and(data_get($assembly->manifest, 'shots.0.replace_source_audio'))->toBeTrue();
    expect(data_get($assembly->selection(), '0.dialogue_offset_ms', 0))->toBe($offset);

    if ($offset > 0) {
        $leading = Process::run(['ffmpeg', '-v', 'error', '-i', $path, '-t', '0.05', '-vn', '-ac', '1', '-ar', '8000', '-f', 's16le', '-'])->throw();
        expect(trim($leading->output(), "\0"))->toBe('');
    }
    $decoded = Process::run(['ffmpeg', '-v', 'error', '-ss', '0.17', '-i', $path,
        '-t', '0.08', '-vn', '-ac', '1', '-ar', '8000', '-f', 's16le', '-'])->throw();
    /** @var list<int> $samples */
    $samples = array_values(unpack('v*', $decoded->output()) ?: []);
    $crossings = 0;

    foreach ($samples as $index => $sample) {
        if ($index > 0 && $sample >= 32768 && $samples[$index - 1] < 32768) {
            $crossings++;
        }
    }

    // После сдвига −200 мс в этом окне слышна вторая половина записи (2000 Гц).
    $expected = $offset < 0 ? 160 : 80;
    expect(abs($crossings - $expected))->toBeLessThan(5);
})->with([0, 350, -200]);

test('собирает приватный дубль на S3 и не оставляет временный оригинал', function (): void {
    $scratch = Storage::fake('local');
    $remote = Storage::fake('s3');
    Queue::fake([BuildEpisodeAssemblyJob::class]);
    ['revision' => $revision, 'prompt' => $prompt, 'media' => $media] = assemblyFixture();
    $path = $media->getPathRelativeToRoot();
    $remote->put($path, File::get($media->getPath()));
    $scratch->delete($path);
    $media->forceFill(['disk' => 's3'])->save();

    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));

    $inspected = app(InspectTakeMedia::class)->run($prompt->fresh());
    app(BuildEpisodeAssemblyAction::class)->run($assembly);

    expect($inspected['media_sha256'])->toBe(hash_file('sha256', base_path('tests/Fixtures/shot.mp4')));
    expect($assembly->refresh()->status)->toBe(AssemblyStatus::READY);
    $remote->assertExists($path);
    $scratch->assertMissing($path);
    expect($scratch->allFiles('media-work'))->toBe([]);
    expect($scratch->allDirectories('episode-builds'))->toBe([]);
});
