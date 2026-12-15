<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\PrepareShotGenerationInputSubAction;
use App\Classes\Story\Snapshot;
use App\Models\Shot;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\AssessShotQuality;
use App\Tasks\Shots\CompileShotPreview;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_preflight')]
#[Description('Проверяет готовность входов для создания дубля с выбранным или автоматическим источником. Возвращает ошибки подготовки либо снимок до создания первого кадра.')]
#[IsReadOnly]
final class PreflightShot extends PreparedShotTool
{
    public function __construct(
        AssertShotGenerationContext $context,
        PrepareShotGenerationInputSubAction $prepare,
        CompileShotPreview $compiler,
        private readonly AssessShotQuality $assess,
        #[Config('production.mcp_semantic_review')] private readonly bool $semanticReview,
    ) {
        parent::__construct($context, $prepare, $compiler);
    }

    /** @param array<string, mixed> $snapshot */
    protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory
    {
        $this->compiler->run($snapshot);

        $semantic = $request->get('semantic_review', false);

        if (! is_bool($semantic) || ($semantic && ! $this->semanticReview)) {
            throw ValidationException::withMessages(['semantic_review' => 'Проверка моделью недоступна.']);
        }

        return Response::structured([
            'semantic_findings' => $semantic ? $this->assess->run(['action' => $shot->action, 'dialogue' => $shot->dialogue,
                'duration_ms' => $shot->duration_ms, 'video_prompt' => $snapshot['video_prompt'], 'state' => $snapshot['planned_state'] ?? null]) : null,
            'ready' => true,
            'preparation_hash' => Snapshot::hash(['project_id' => $project, 'shot_id' => $shot->id, 'snapshot' => $snapshot]),
            'video' => $snapshot['video'],
            'newer_character_revisions' => $snapshot['newer_character_revisions'] ?? [],
            'unverified_rights_ids' => array_keys(array_filter((array) ($snapshot['asset_rights'] ?? []), static fn($status): bool => $status === 'unknown')),
            'missing_dialogue_delivery_lines' => $snapshot['missing_dialogue_delivery_lines'] ?? [],
            'dialogue_track' => $snapshot['dialogue_track'] ?? null,
            'planned_state' => $snapshot['planned_state'] ?? null,
            'transition_mode' => $snapshot['transition_mode'],
            'source_prompt_id' => $snapshot['source_prompt_id'],
            'source_assembly_id' => $snapshot['source_assembly_id'],
            'source_location_warning' => $snapshot['source_location_warning'] ?? null,
            'source_media_id' => $snapshot['source_media_id'],
            'source_sha256' => $snapshot['source_sha256'],
            'source_last_frame' => $snapshot['source_last_frame'] ?? null,
            'source_reference_position' => $snapshot['source_reference_position'],
            'source_time_ms' => $snapshot['source_time_ms'],
            'source_trim_end_ms' => $snapshot['source_trim_end_ms'] ?? null,
            'animatic' => $snapshot['animatic'] ?? null,
            'image_prompt' => $snapshot['image_prompt'],
            'video_prompt' => $snapshot['video_prompt'],
            'reference_media_ids' => $snapshot['reference_media_ids'],
            'video_references' => $snapshot['video_references'] ?? [],
            'estimate' => $snapshot['loopling_quote'] ?? null,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'semantic_review' => $schema->boolean()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'semantic_findings' => $schema->array()->items($schema->object())->nullable(),
            'ready' => $schema->boolean()->required(),
            'errors' => $schema->object(),
            'preparation_hash' => $schema->string(),
            'video' => $schema->object(),
            'newer_character_revisions' => $schema->array()->items($schema->object()),
            'unverified_rights_ids' => $schema->array()->items($schema->integer()),
            'missing_dialogue_delivery_lines' => $schema->array()->items($schema->integer()),
            'dialogue_track' => $schema->object()->nullable(),
            'planned_state' => $schema->object()->nullable(),
            'transition_mode' => $schema->string(),
            'source_prompt_id' => $schema->integer()->nullable(),
            'source_assembly_id' => $schema->integer()->nullable(),
            'source_location_warning' => $schema->string()->nullable(),
            'source_media_id' => $schema->integer()->nullable(),
            'source_sha256' => $schema->string()->nullable(),
            'source_last_frame' => $schema->object()->nullable(),
            'source_reference_position' => $schema->integer()->nullable(),
            'source_time_ms' => $schema->integer()->nullable(),
            'source_trim_end_ms' => $schema->integer()->nullable(),
            'animatic' => $schema->object()->nullable(),
            'image_prompt' => $schema->string(),
            'video_prompt' => $schema->string(),
            'reference_media_ids' => $schema->array()->items($schema->integer()),
            'video_references' => $schema->array()->items($schema->object()),
            'estimate' => $schema->object()->nullable(),
        ];
    }
}
