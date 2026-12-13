<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\GenerationOperation;
use App\Models\Shot;
use App\Repositories\GenerationOperationRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_job_status')]
#[Description('Сохранённое состояние операции без опроса внешнего провайдера.')]
#[IsReadOnly]
class GetJobStatus extends ScopedShotTool
{
    public function __construct(private readonly GenerationOperationRepository $operations) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        $id = $request->get('operation_id');

        if (! is_int($id) || $id < 1) {
            return Response::error('invalid_arguments');
        }

        $job = $this->operations->forShotProject($id, $shot->id, $project);

        if (! $job instanceof GenerationOperation) {
            return Response::error('operation_not_found');
        }

        return Response::structured($this->fields($job));
    }

    /** @return array<string, mixed> */
    protected function fields(GenerationOperation $job): array
    {
        return ['job_id' => $job->id, 'stage' => $job->stage->value, 'status' => $job->status->value, 'take_id' => $job->prompt_id,
            'error_code' => $job->error_code === null || preg_match('/^[a-zA-Z0-9_.\\\\-]{1,180}$/D', $job->error_code) ? $job->error_code : 'provider_error', 'updated_at' => $job->updated_at->toISOString()];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'operation_id' => $schema->integer()->min(1)->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['job_id' => $schema->integer()->required(), 'stage' => $schema->string()->required(),
            'status' => $schema->string()->required(), 'take_id' => $schema->integer()->required(),
            'error_code' => $schema->string()->nullable()->required(), 'updated_at' => $schema->string()->required()];
    }
}
