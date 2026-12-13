<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Shot;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_estimate_cost')]
#[Description('Оценивает стоимость одной видеогенерации по локальному тарифу для выбранной модели, длительности, разрешения и аниматика.')]
#[IsReadOnly]
final class EstimateCost extends PreparedShotTool
{
    /** @param array<string, mixed> $snapshot */
    protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory
    {
        $quote = $snapshot['loopling_quote'] ?? null;

        return Response::structured([
            'ready' => true,
            'stage' => 'video',
            'pricing_status' => $quote === null ? 'unknown' : 'estimated',
            'quote' => $quote,
            'video' => $snapshot['video'],
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'ready' => $schema->boolean()->required(),
            'errors' => $schema->object(),
            'stage' => $schema->string(),
            'pricing_status' => $schema->string(),
            'quote' => $schema->object([
                'currency' => $schema->string()->required(),
                'rate_e4' => $schema->integer()->required(),
                'input_ms' => $schema->integer()->nullable()->required(),
                'output_seconds' => $schema->integer()->required(),
                'billable_seconds' => $schema->integer()->required(),
                'estimated_cents' => $schema->integer()->required(),
            ])->nullable(),
            'video' => $schema->object(),
        ];
    }
}
