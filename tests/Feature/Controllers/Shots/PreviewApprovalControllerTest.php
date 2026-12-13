<?php

declare(strict_types=1);

use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Models\Prompt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('предпросмотр возвращает полный запрос адаптера для закреплённого кадра', function (): void {
    Storage::fake('local');
    $fixture = episodeHttpFixture();
    $project = $fixture['episode']->series()->firstOrFail()->project()->firstOrFail();
    $take = Prompt::factory()->for($project)->for($fixture['shot'])->create();
    $frame = $take->addMedia(base_path('tests/Fixtures/portrait.png'))
        ->preservingOriginal()
        ->toMediaCollection(Prompt::SHOT_IMAGE);
    $operation = $take->generationOperations()->create([
        'stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::FRAME_REVIEW,
        'request_key' => 'preview-test', 'idempotency_key' => 'preview-test',
        'request_snapshot' => [
            'video_prompt' => 'Камера неподвижна. Героиня застёгивает ремень.', 'characters' => [],
            'video' => ['provider' => 'loopling', 'model' => 'magi-2', 'generate_audio' => true,
                'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p'],
        ],
    ]);
    $url = route('shots.submit-approval.preview', [...$fixture['params'], 'prompt' => $take, 'operation' => $operation]);

    $preview = actingAs($fixture['user'])
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('frame_sha256', hash_file('sha256', $frame->getPath()));

    expect($preview->json('payload'))->toEqual([
        'model' => 'magi-2', 'prompt' => 'Камера неподвижна. Героиня застёгивает ремень.',
        'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p',
        'reference_image_urls' => ['https://media.invalid/opening-frame'],
    ]);
    Http::assertNothingSent();
});
