<?php

declare(strict_types=1);

use App\Enums\VideoModel;
use App\Mcp\Servers\PosterServer;
use App\Mcp\Tools\ListModels;
use Illuminate\Support\Facades\Http;

test('каталог MCP возвращает возможности моделей без обращения к провайдерам', function (): void {
    Http::fake();

    PosterServer::tool(ListModels::class)
        ->assertOk()
        ->assertStructuredContentCount(count(VideoModel::cases()), 'models')
        ->assertStructuredContentFragment(['provider' => 'hailuo', 'supportsLastFrame' => true, 'lastFrameResolutions' => ['768P', '1080P']])
        ->assertStructuredContentFragment(['provider' => 'runway', 'model' => 'gen4_turbo', 'minDuration' => 2, 'maxDuration' => 10, 'durations' => []])
        ->assertStructuredContentFragment(['model' => 'magi-2', 'provider' => 'loopling', 'requiresAudio' => true])
        ->assertStructuredContentFragment(['model' => VideoModel::V2_5_FLASH->value, 'provider' => 'seedance']);

    Http::assertNothingSent();
});
