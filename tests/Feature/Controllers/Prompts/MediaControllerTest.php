<?php

declare(strict_types=1);

use App\Data\Publications\PreparedPublicationData;
use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Project;
use App\Models\Prompt;
use App\Repositories\PublicationRequestRepository;
use App\Tasks\Prompts\SaveGeneratedVideo;
use App\Tasks\Publications\PrepareEpisodePublication;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\get;
use function Tests\Support\workspaceOwner;

test('сохраняет короткий ролик в S3 и выдаёт подписанный диапазон без отправки', function (): void {
    $local = Storage::fake('local');
    $remote = Storage::fake('s3');
    config(['media-library.disk_name' => 's3']);
    $owner = workspaceOwner();
    $project = Project::factory()->for($owner, 'owner')->create();
    $channel = Channel::factory()->for($project)->recycle($owner)->create(['type' => ChannelType::YOUTUBE, 'credentials' => ['access_token' => 'fixture']]);
    $prompt = Prompt::factory()->for($project)->create(['generated' => true]);
    $contents = File::get(base_path('tests/Fixtures/shot.mp4'));
    $local->put('prepared.mp4', $contents);

    app(SaveGeneratedVideo::class)->run($prompt, $local->path('prepared.mp4'));
    $media = $prompt->refresh()->getFirstMedia() ?? throw new LogicException('Missing media.');
    expect($media->disk)->toBe('s3')->and($media->conversions_disk)->toBe('s3');
    expect($remote->get($media->getPathRelativeToRoot()))->toBe($contents);
    $request = app(PublicationRequestRepository::class)->forShort($prompt, $channel, $owner->id);
    [$url, $temp] = app(PrepareEpisodePublication::class)->withPrepared($request, function (PreparedPublicationData $prepared) use ($contents): array {
        expect(File::get($prepared->video->path))->toBe($contents);

        return [$prepared->video->url, $prepared->video->path];
    });

    expect($temp)->not->toBeFile();
    get(explode('?', $url, 2)[0])->assertForbidden();
    $range = get($url, ['Range' => 'bytes=0-15'])->assertStatus(206);
    ob_start();

    try {
        $range->baseResponse->sendContent();
        expect(ob_get_contents())->toBe(substr($contents, 0, 16));
    } finally {
        ob_end_clean();
    }
    $remote->put($media->getPathRelativeToRoot(), str_repeat('x', strlen($contents)));
    get($url)->assertNotFound();
    expect($local->allFiles('media-http-exports'))->toBe([]);
    Http::assertNothingSent();
});
