<?php

declare(strict_types=1);

use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Models\Prompt;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Tests\Support\episodeHttpFixture;

test('восстанавливает запрос видеооперации только для владельца', function (): void {
    Storage::fake('local');
    $fixture = episodeHttpFixture();
    $project = $fixture['episode']->series()->firstOrFail()->project()->firstOrFail();
    $take = Prompt::factory()->for($project)->for($fixture['shot'])->create();
    $url = route('shots.takes.request', [...$fixture['params'], 'prompt' => $take]);
    actingAs(User::factory()->create())->getJson($url)->assertNotFound();
    actingAs($fixture['user'])->getJson($url)->assertUnprocessable();

    $operation = $take->generationOperations()->create([
        'stage' => GenerationOperationStage::VIDEO, 'status' => GenerationOperationStatus::FRAME_REVIEW,
        'request_key' => 'preview-test', 'idempotency_key' => 'preview-test',
        'request_snapshot' => [
            'video_prompt' => 'Камера неподвижна. Героиня застёгивает ремень.', 'characters' => [],
            'video' => ['provider' => 'loopling', 'model' => 'magi-2', 'generate_audio' => true,
                'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p'],
        ],
    ]);
    $preview = actingAs($fixture['user'])
        ->getJson($url)
        ->assertOk();

    expect($preview->json())->toEqual([
        'model' => 'magi-2', 'prompt' => 'Камера неподвижна. Героиня застёгивает ремень.',
        'duration' => 10, 'aspect_ratio' => '9:16', 'resolution' => '1080p',
        'reference_image_urls' => ['https://media.invalid/opening-frame'],
    ]);
    $snapshot = $operation->request_snapshot;

    foreach ([['video_references' => [null]], ['characters' => [['voice_sample' => ['media_id' => 7]]]], ['video_prompt' => null]] as $partial) {
        $operation->update(['request_snapshot' => [...$snapshot, ...$partial]]);
        actingAs($fixture['user'])->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('video');
    }
    $original = $preview->json();
    assert(is_array($original));
    $frozen = [...$original, 'archived_provider_option' => 'original'];
    $operation->update(['result_snapshot' => ['submission_payload' => $frozen], 'request_snapshot' => []]);

    actingAs($fixture['user'])->getJson($url)->assertOk()->assertExactJson($frozen);
    Http::assertNothingSent();
});
