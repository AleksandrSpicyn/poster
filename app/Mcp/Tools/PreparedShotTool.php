<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\PrepareShotGenerationInputSubAction;
use App\Models\Shot;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

abstract class PreparedShotTool extends ScopedShotTool
{
    public function __construct(
        private readonly AssertShotGenerationContext $context,
        private readonly PrepareShotGenerationInputSubAction $prepare,
        protected readonly CompileShotPreview $compiler,
    ) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        $source = $request->get('source_prompt_id');
        $animatic = $request->get('animatic_id');

        if (($source !== null && (! is_int($source) || $source < 1)) || ($animatic !== null && (! is_int($animatic) || $animatic < 1))) {
            return Response::error('invalid_arguments');
        }

        try {
            $shot = $this->context->run($shot, allowDraftPreview: ($this instanceof PreflightShot && ! $request->get('semantic_review', false)) || $this instanceof EstimateCost || $this instanceof CompileRequest || $this instanceof ResolveReferences);
            $owner = $shot->scene?->episodeRevision?->episode?->series;

            if ($owner?->id !== $series || $owner->project_id !== $project) {
                return Response::error('shot_not_found');
            }

            $snapshot = $this instanceof EstimateCost
                ? $this->prepare->estimate($shot, null, $source, $animatic)
                : $this->prepare->run($shot, null, $source, $animatic);

            return $this->prepared($request, $shot, $project, $snapshot);
        } catch (ModelNotFoundException) {
            return Response::structured(['ready' => false, 'errors' => ['source' => ['Источник продолжения недоступен.']]]);
        } catch (ValidationException $exception) {
            return Response::structured(['ready' => false, 'errors' => $exception->errors()]);
        }
    }

    /** @param array<string, mixed> $snapshot */
    abstract protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory;

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'source_prompt_id' => $schema->integer()->min(1),
            'animatic_id' => $schema->integer()->min(1),
        ];
    }
}
