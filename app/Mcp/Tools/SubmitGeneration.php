<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\ConsumeVideoApprovalAction;
use App\Actions\Shots\SubmitDevelopmentVideoAction;
use App\Models\Shot;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('poster_submit_generation')]
#[Description('Запускает одну видеооперацию. Передайте разрешение владельца или используйте его предварительное согласие для выбранного сериала в режиме разработки. Повтор возвращает ту же операцию.')]
#[IsDestructive]
#[IsIdempotent]
final class SubmitGeneration extends ScopedShotTool
{
    public function __construct(private readonly ConsumeVideoApprovalAction $consume, private readonly SubmitDevelopmentVideoAction $development, #[Config('production.mcp_submit_enabled')] private readonly bool $enabled) {}

    public function shouldRegister(): bool
    {
        return $this->enabled && ! request()->attributes->getBoolean('poster_mcp_read_only');
    }

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        if (! $this->shouldRegister()) {
            return Response::error('generation_submit_denied');
        }

        $operation = $request->get('operation_id');
        $id = $request->get('approval_id');
        $hash = $request->get('snapshot_hash');

        $asset = $request->get('asset_id');
        $manual = array_key_exists('approval_id', $request->all()) || array_key_exists('snapshot_hash', $request->all());

        if (! is_int($operation) || $operation < 1 || ($asset !== null && (! is_int($asset) || $asset < 1))) {
            return Response::error('invalid_arguments');
        }

        try {
            if ($manual) {
                if (! is_string($id) || ! Str::isUuid($id) || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash) || $asset !== null) {
                    return Response::error('invalid_arguments');
                }

                $job = $this->consume->run($shot, $project, $series, $operation, $id, $hash);
            } else {
                $job = $this->development->run($shot, $project, $series, $operation, $asset);
            }
        } catch (ModelNotFoundException) {
            return Response::error('approval_unavailable');
        } catch (ValidationException $exception) {
            return Response::error($exception->validator->errors()->first());
        }

        return Response::structured(['job_id' => $job->id, 'status' => $job->status->value]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'operation_id' => $schema->integer()->min(1)->required(),
            'asset_id' => $schema->integer()->min(1)->description('Выбранный стартовый кадр в режиме разработки.'),
            'approval_id' => $schema->string()->description('Разрешение владельца для обычного запуска.'),
            'snapshot_hash' => $schema->string()->description('Хеш, выданный вместе с разрешением.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['job_id' => $schema->integer()->required(), 'status' => $schema->string()->required()];
    }
}
