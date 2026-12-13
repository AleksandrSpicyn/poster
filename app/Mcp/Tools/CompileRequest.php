<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Classes\Story\Snapshot;
use App\Models\Shot;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_compile_request')]
#[Description('Собирает тело видеозапроса адаптера с символическими HTTPS-адресами материалов. Стартовый кадр подставляется перед отправкой.')]
#[IsReadOnly]
final class CompileRequest extends PreparedShotTool
{
    /** @param array<string, mixed> $snapshot */
    protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory
    {
        $payload = $this->compiler->run($snapshot);

        return Response::structured([
            'ready' => true,
            'preparation_hash' => Snapshot::hash(['project_id' => $project, 'shot_id' => $shot->id, 'snapshot' => $snapshot]),
            'payload' => $payload,
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'ready' => $schema->boolean()->required(),
            'errors' => $schema->object(),
            'preparation_hash' => $schema->string(),
            'payload' => $schema->object(),
        ];
    }
}
