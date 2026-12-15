<?php

declare(strict_types=1);

use App\Data\VideoUsageData;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\VideoProvider;
use App\Enums\VideoReceiptStatus;
use App\Models\Prompt;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\GenerationProviderUsageRepository;

use function Tests\Support\episodeHttpFixture;

test('резерв тестового видео заменяется суммой окончательной квитанции', function (int $charged, VideoReceiptStatus $status): void {
    $fixture = episodeHttpFixture();
    $series = $fixture['episode']->series()->firstOrFail();
    $take = Prompt::factory()->for($fixture['shot'])->create(['project_id' => $series->project_id]);
    $operation = $take->generationOperations()->create([
        'stage' => GenerationOperationStage::VIDEO,
        'status' => GenerationOperationStatus::SUBMITTED,
        'request_key' => 'development-budget',
        'idempotency_key' => 'development-budget',
        'request_snapshot' => ['series_id' => $series->id],
        'result_snapshot' => ['submit_approval' => ['development' => true, 'reserved_usd_cents' => 40, 'consumed_at' => now()->timestamp]],
    ]);
    $repository = app(GenerationOperationRepository::class);

    expect($repository->reservedDevelopmentCents($series->project_id, $series->id))->toBe(40)
        ->and($repository->reservedDevelopmentCents($series->project_id, $series->id + 1))->toBe(0);

    app(GenerationProviderUsageRepository::class)->record(VideoProvider::LOOPLING, 'test-receipt', $operation, new VideoUsageData($status, chargedCents: $charged));

    expect($repository->reservedDevelopmentCents($series->project_id, $series->id))->toBe($charged);
})->with([
    'более низкая цена' => [37, VideoReceiptStatus::SUCCEEDED],
    'бесплатный отказ' => [0, VideoReceiptStatus::FAILED],
]);
