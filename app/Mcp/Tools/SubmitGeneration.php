<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\ConsumeVideoApprovalAction;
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
#[Description('Использует однократное разрешение владельца на одну видеогенерацию. Повтор возвращает ту же операцию.')]
#[IsDestructive]
#[IsIdempotent]
final class SubmitGeneration extends ScopedShotTool
{
    public function __construct(private readonly ConsumeVideoApprovalAction $consume, #[Config('production.mcp_submit_enabled')] private readonly bool $enabled) {}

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

        if (! is_int($operation) || $operation < 1 || ! is_string($id) || ! Str::isUuid($id)
            || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            return Response::error('invalid_arguments');
        }

        try {
            $job = $this->consume->run($shot, $project, $series, $operation, $id, $hash);
        } catch (ModelNotFoundException) {
            return Response::error('approval_unavailable');
        } catch (ValidationException $exception) {
            return Response::error($exception->validator->errors()->first('approval'));
        }

        return Response::structured(['job_id' => $job->id, 'status' => $job->status->value]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'operation_id' => $schema->integer()->min(1)->required(),
            'approval_id' => $schema->string()->required(),
            'snapshot_hash' => $schema->string()->required(),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['job_id' => $schema->integer()->required(), 'status' => $schema->string()->required()];
    }
}
