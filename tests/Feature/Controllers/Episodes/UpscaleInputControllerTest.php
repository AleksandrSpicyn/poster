<?php

declare(strict_types=1);

use App\Enums\UpscaleOperationStatus;
use App\Enums\UpscaleProvider;
use App\Models\EpisodeAssembly;
use App\Models\VideoUpscaleOperation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

use function Pest\Laravel\get;
use function Tests\Support\acceptedEpisodePublication;

test('ссылка fal выдаёт только закреплённый вход действующей операции', function (string $disk): void {
    Storage::fake('local');
    Storage::fake('s3');
    $fixture = acceptedEpisodePublication();
    $assembly = $fixture['assembly'];
    $media = $assembly->addMedia(UploadedFile::fake()->createWithContent('input.mp4', 'private-input'))->toMediaCollection(EpisodeAssembly::UPSCALE_INPUT, $disk);
    $checksum = hash('sha256', 'private-input');
    $operation = VideoUpscaleOperation::query()->create([
        'episode_assembly_id' => $assembly->id, 'initiator_id' => $fixture['user']->id, 'attempt' => 1, 'operation_key' => str_repeat('a', 64),
        'provider' => UpscaleProvider::FAL, 'status' => UpscaleOperationStatus::SUBMITTING, 'source_snapshot' => [], 'profile_snapshot' => [],
        'currency' => 'USD', 'estimated_cost_e8' => 0,
    ]);
    $operation->source_media_id = $media->id;
    $operation->source_sha256 = $checksum;
    $operation->save();

    $params = ['operation' => $operation->id, 'checksum' => $checksum];
    $url = URL::temporarySignedRoute('upscales.input', now()->addHour(), $params);

    get(route('upscales.input', $params))->assertForbidden();
    $response = get($url, ['Range' => 'bytes=0-6'])->assertStatus(206)->assertHeader('Content-Length', '7');
    ob_start();

    try {
        $response->baseResponse->sendContent();
        expect(ob_get_contents())->toBe('private');
    } finally {
        ob_end_clean();
    }
    expect(Storage::disk('local')->allFiles('media-http-exports'))->toBe([]);

    $operation->update(['status' => UpscaleOperationStatus::READY]);
    get($url)->assertNotFound();
})->with(['local', 's3']);
