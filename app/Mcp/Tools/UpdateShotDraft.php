<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\UpdateShotDraftAction;
use App\Enums\TransitionMode;
use App\Models\Shot;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('poster_update_shot_draft')]
#[Description('Сохраняет изменённые поля плана в новой черновой редакции текущего сценария.')]
final class UpdateShotDraft extends ScopedShotTool
{
    public function __construct(private readonly UpdateShotDraftAction $record, #[Config('production.mcp_draft_enabled')] private readonly bool $enabled) {}

    public function shouldRegister(): bool
    {
        return $this->enabled && ! request()->attributes->getBoolean('poster_mcp_read_only');
    }

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        if (! $this->shouldRegister()) {
            return Response::error('draft_write_denied');
        }

        $version = $request->get('expected_version');
        $patch = $request->get('patch');

        if (! is_int($version) || $version < 0 || ! is_array($patch)) {
            return Response::error('invalid_arguments');
        }

        try {
            $revision = $this->record->run($shot, $version, $patch);
        } catch (ValidationException $exception) {
            return Response::error($exception->validator->errors()->has('lock_version') ? 'version_conflict' : $exception->validator->errors()->first());
        } catch (ModelNotFoundException) {
            return Response::error('shot_not_found');
        }

        return Response::structured(['revision_id' => $revision->id, 'expected_version' => $version + 1]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'expected_version' => $schema->integer()->min(0)->required(), 'patch' => $schema->object(['action' => $schema->string()->max(5000), 'camera' => $schema->string()->max(2000),
            'title' => $schema->string()->max(255)->nullable(), 'plan_type' => $schema->string()->max(255)->nullable(),
            'duration_ms' => $schema->integer()->min(4000)->max(30000), 'transition_mode' => $schema->string()->enum(TransitionMode::values()),
            'source_prompt_id' => $schema->integer()->nullable(), 'source_assembly_id' => $schema->integer()->nullable(), 'source_time_ms' => $schema->integer()->min(0),
            'direction' => $schema->object(['location' => $schema->string()->min(1)->max(1000)->nullable(), 'time' => $schema->string()->min(1)->max(255)->nullable(),
                'reflection' => $schema->string()->max(1500)->nullable(),
                'continuous_take' => $schema->boolean()->nullable(),
                'intermediate_frame' => $schema->object(['media_id' => $schema->integer()->min(1)->required(), 'time_ms' => $schema->integer()->min(1)->required()])->nullable(), 'dramatic_purpose' => $schema->string()->max(1500)->nullable(), 'constraints' => $schema->string()->max(3000)->nullable()]), 'dialogue' => $this->dialogueSchema($schema)])->withoutAdditionalProperties()->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['revision_id' => $schema->integer()->required(), 'expected_version' => $schema->integer()->required()];
    }
}
