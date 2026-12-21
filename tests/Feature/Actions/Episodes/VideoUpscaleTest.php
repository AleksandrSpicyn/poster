<?php

declare(strict_types=1);

use App\Actions\Episodes\RequestEpisodeAssemblyAction;
use App\Actions\Series\BuildSeriesAssemblyAction;
use App\Actions\Upscale\RequestVideoUpscaleAction;
use App\Classes\Media\ReadableMediaFile;
use App\Data\Episodes\AssemblyManifestData;
use App\Data\Episodes\AssemblyShotData;
use App\Data\Publications\PreparedPublicationData;
use App\Data\Series\AcceptSeriesVideoData;
use App\Data\Upscale\RequestVideoUpscaleData;
use App\Enums\AssemblyStatus;
use App\Enums\PublicationStatus;
use App\Enums\UpscaleExport;
use App\Enums\UpscaleOperationStatus;
use App\Jobs\AdvanceVideoUpscaleJob;
use App\Models\EpisodeAssembly;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\SeriesAssembly;
use App\Models\VideoUpscaleOperation;
use App\Tasks\Publications\PrepareEpisodePublication;
use App\Tasks\Series\AcceptSeriesAssembly;
use App\Tasks\Series\SaveSeriesAssembly;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

use function Pest\Laravel\get;
use function Tests\Support\assemblyFixture;
use function Tests\Support\markSeriesBoundariesReviewed;
use function Tests\Support\serialOperator;
use function Tests\Support\singleVideoFixture;

require_once dirname(__DIR__, 3) . '/Support/Assemblies.php';

test('выпускает приватный экспорт выбранной сборки с исходным звуком', function (UpscaleExport $export, string $outputDisk): void {
    $disk = Storage::fake('local');
    Storage::fake('s3');
    config(['media-library.disk_name' => $outputDisk]);
    Queue::fake();
    URL::forceScheme('https');
    ['revision' => $revision, 'prompt' => $prompt] = assemblyFixture();
    $assembly = app(RequestEpisodeAssemblyAction::class)->run($revision, new AssemblyManifestData([new AssemblyShotData($prompt->id, 0, 1000)]));
    $assembly->update(['status' => AssemblyStatus::READY]);

    config(['services.upscale.budget_e8' => 100_000_000, 'services.fal.key' => 'test']);
    $result = $disk->path('fal.mp4');
    $width = $export->width();
    Process::run(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "color=size={$width}x" . intdiv($width * 16, 9) . ':rate=24', '-t', '1', '-threads', '2', $result])->throw();
    Http::fake([
        'https://queue.fal.run/topaz/*' => Http::response(['request_id' => 'abc', 'status_url' => 'https://queue.fal.run/status', 'response_url' => 'https://queue.fal.run/result']),
        'https://queue.fal.run/status' => Http::response(['status' => 'COMPLETED']),
        'https://queue.fal.run/result' => Http::response(['video' => ['url' => 'https://v3.fal.media/export.mp4']]),
        'https://v3.fal.media/export.mp4' => Http::response(File::get($result), 200, ['Content-Type' => 'video/mp4']),
    ]);

    $action = app(RequestVideoUpscaleAction::class);
    $action->run($assembly, serialOperator(), new RequestVideoUpscaleData($export));
    $action->run($assembly, serialOperator(), new RequestVideoUpscaleData($export));

    $operation = VideoUpscaleOperation::query()->sole();
    $job = new AdvanceVideoUpscaleJob($operation->id);
    app()->call($job->handle(...));
    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::SUBMITTED);
    $input = $assembly->getFirstMedia(EpisodeAssembly::UPSCALE_INPUT);
    expect($input)->not->toBeNull();
    expect($input?->disk)->toBe($outputDisk);
    $inputPath = $input?->getPath() ?? throw new LogicException('Missing input.');

    if ($outputDisk === 's3') {
        $contents = Storage::disk('s3')->get($input->getPathRelativeToRoot()) ?? throw new LogicException('Missing input object.');
        $inputPath = $disk->path('probe-input.mp4');
        File::put($inputPath, $contents);
    }
    $streams = Process::run(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,width,height', '-of', 'json', $inputPath])->output();
    expect($streams)->toContain('"width": 486')->toContain('"height": 864');
    expect($streams)->not->toContain('"audio"');

    app()->call($job->handle(...));
    app()->call($job->handle(...));

    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::READY);
    $media = $assembly->fresh()?->getFirstMedia(EpisodeAssembly::UPSCALED);
    expect($media?->id)->toBe($operation->result_media_id);
    expect($media?->disk)->toBe($outputDisk);
    expect(hash('sha256', Storage::disk($outputDisk)->get($media?->getPathRelativeToRoot() ?? '') ?? ''))->toBe($operation->result_sha256);
    expect(Storage::disk('local')->allFiles('media-work'))->toBe([]);
    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'POST'))->toHaveCount(1);
    Http::assertSent(fn(Request $request): bool => $request->url() === 'https://v3.fal.media/export.mp4' && ! $request->hasHeader('Authorization'));
})->with(UpscaleExport::cases())->with(['local', 's3']);

test('одиночный ролик на 301 секунду собирает два фрагмента в один выпуск с исходным звуком', function (string $partDisk): void {
    $disk = Storage::fake('local');
    Storage::fake('s3');
    Queue::fake();
    $owner = serialOperator();
    $project = Project::factory()->for($owner, 'owner')->create();
    $prompt = Prompt::factory()->for($project)->create(['generated' => true]);
    $sample = $disk->path('one.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'color=size=1080x1920:rate=24', '-t', '1', '-bf', '0', '-threads', '2', '-pix_fmt', 'yuv420p', $sample])->throw();
    $original = $disk->path('original.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-stream_loop', '-1', '-i', $sample, '-f', 'lavfi', '-i', 'anullsrc',
        '-t', '301', '-c:v', 'copy', '-c:a', 'aac', $original])->throw();
    $prompt->addMedia($original)->toMediaCollection();

    $request = app(RequestVideoUpscaleAction::class);
    $export = new RequestVideoUpscaleData(UpscaleExport::FULL_HD);
    $operation = $request->run($prompt, $owner, $export);
    expect($request->run($prompt, $owner, $export)->id)->toBe($operation->id);
    $parts = $operation->parts()->get();
    expect($parts->pluck('source_snapshot.start_ms')->all())->toBe([0, 300000])
        ->and($parts->pluck('source_snapshot.duration_ms')->all())->toBe([300000, 1000]);
    $job = new AdvanceVideoUpscaleJob($operation->id);
    app()->call($job->handle(...));
    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::PROCESSING);

    foreach ($parts as $part) {
        $clip = $disk->path('part-' . $part->id . '.mp4');
        Process::run(['ffmpeg', '-v', 'error', '-stream_loop', '-1', '-i', $sample, '-t', (string) ($part->durationMs() / 1000), '-c', 'copy', $clip])->throw();
        $checksum = hash_file('sha256', $clip);
        $file = $prompt->addMedia($clip)->withCustomProperties(['upscale_operation_id' => $part->id, 'checksum' => $checksum])
            ->toMediaCollection(EpisodeAssembly::UPSCALED, $partDisk);
        $part->forceFill(['status' => UpscaleOperationStatus::READY, 'result_media_id' => $file->id, 'result_sha256' => $checksum])->save();
    }

    app()->call($job->handle(...));

    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::READY);
    $file = $prompt->media()->findOrFail($operation->result_media_id);
    $streams = Process::run(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,width,height,duration', '-of', 'json', $file->getPath()])->throw()->output();
    expect($streams)->toContain('"width": 1080', '"height": 1920', '"audio"', '301.000000');
    expect($disk->allFiles('upscale-operations'))->toBe([]);
    Http::assertNothingSent();
})->with(['local', 's3']);

test('готовый монтаж из S3 проходит апскейл и готовит выпуск без отправки', function (): void {
    $local = Storage::fake('local');
    $remote = Storage::fake('s3');
    Queue::fake();
    URL::forceScheme('https');
    config(['media-library.disk_name' => 's3',
        'services.upscale.budget_e8' => 100_000_000, 'services.fal.key' => 'test']);
    $context = singleVideoFixture(1, 's3');
    $assembly = app(SaveSeriesAssembly::class)->run($context['series']);
    app(BuildSeriesAssemblyAction::class)->run($assembly->id);
    $assembly->refresh();
    markSeriesBoundariesReviewed($assembly);
    $assembly = app(AcceptSeriesAssembly::class)->run($assembly, new AcceptSeriesVideoData($assembly->lock_version, true, 'Checked test video.'), $context['user']);
    $source = $assembly->getFirstMedia(SeriesAssembly::VIDEO) ?? throw new LogicException('Missing source.');
    $measured = app(ReadableMediaFile::class)->withPath($source, function (string $path): int {
        $probe = Process::run(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=duration', '-of', 'csv=p=0', $path])->throw();

        return (int) round((float) trim($probe->output()) * 1000);
    });
    expect($source->getCustomProperty('video_duration_ms'))->toBe($measured);

    $result = $local->path('fal-final.mp4');
    Process::run(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=size=1080x1920:rate=24', '-t', '1', '-threads', '2', $result])->throw();
    Http::fake([
        'https://queue.fal.run/topaz/*' => Http::response(['request_id' => 'fake-final', 'status_url' => 'https://queue.fal.run/status', 'response_url' => 'https://queue.fal.run/result']),
        'https://queue.fal.run/status' => Http::response(['status' => 'COMPLETED']),
        'https://queue.fal.run/result' => Http::response(['video' => ['url' => 'https://v3.fal.media/final.mp4']]),
        'https://v3.fal.media/final.mp4' => Http::response(File::get($result)),
    ]);

    $operation = app(RequestVideoUpscaleAction::class)->run($assembly, $context['user'], new RequestVideoUpscaleData(UpscaleExport::FULL_HD));
    expect($operation->source_snapshot['duration_ms'])->toBe($measured);
    $job = new AdvanceVideoUpscaleJob($operation->id);
    app()->call($job->handle(...));
    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::SUBMITTED);
    app()->call($job->handle(...));
    app()->call($job->handle(...));
    expect($operation->refresh()->status)->toBe(UpscaleOperationStatus::READY);

    $output = $assembly->media()->findOrFail($operation->result_media_id);
    $contents = $remote->get($output->getPathRelativeToRoot()) ?? throw new LogicException('Missing result.');
    expect($output->disk)->toBe('s3');
    expect(hash('sha256', $contents))->toBe($operation->result_sha256);

    $publication = $assembly->publications()->create([
        'channel_id' => $context['channel']->id, 'created_by' => $context['user']->id,
        'status' => PublicationStatus::PLANNED,
        'payload' => ['title' => 'Fixture', 'description' => '', 'made_for_kids' => false,
            'media_id' => $output->id, 'sha256' => $operation->result_sha256, 'export_operation_id' => $operation->id],
    ]);
    [$url, $temp] = app(PrepareEpisodePublication::class)->withPrepared($publication, function (PreparedPublicationData $prepared) use ($contents): array {
        expect(File::get($prepared->video->path))->toBe($contents);

        return [$prepared->video->url, $prepared->video->path];
    });
    expect($temp)->not->toBeFile();
    $response = get($url, ['Range' => 'bytes=10-25'])->assertStatus(206)->assertHeader('Content-Length', '16');
    ob_start();

    try {
        $response->baseResponse->sendContent();
        expect(ob_get_contents())->toBe(substr($contents, 10, 16));
    } finally {
        ob_end_clean();
    }
    expect($local->allFiles('media-http-exports'))->toBe([]);
    expect($local->allFiles('media-work'))->toBe([]);
    expect($assembly->publications()->sole()->status)->toBe(PublicationStatus::PLANNED);
    expect(Http::recorded(fn(Request $request): bool => $request->method() === 'POST'))->toHaveCount(1);
});
