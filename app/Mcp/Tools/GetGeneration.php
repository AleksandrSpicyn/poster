<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Classes\Story\Snapshot;
use App\Enums\GenerationOperationStage;
use App\Models\GenerationOperation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_generation')]
#[Description('Параметры сохранённой попытки, версия сценария и контрольная сумма входов.')]
#[IsReadOnly]
final class GetGeneration extends GetJobStatus
{
    /** @return array<string, mixed> */
    protected function fields(GenerationOperation $job): array
    {
        $s = $job->request_snapshot;

        return [...parent::fields($job),
            'submission_payload' => $job->stage === GenerationOperationStage::VIDEO ? ($job->result_snapshot['submission_payload'] ?? null) : null,
            'submission_audio_inputs' => $job->result_snapshot['submission_audio_inputs'] ?? null,
            'opening_frame_sha256' => $job->result_snapshot['opening_frame_sha256'] ?? null,
            'input_hash' => Snapshot::hash($s), 'episode_revision_id' => $s['episode_revision_id'] ?? null,
            'provider' => data_get($s, 'video.provider'), 'model' => data_get($s, 'video.model'),
            'resolution' => data_get($s, 'video.resolution'), 'duration' => data_get($s, 'video.duration'),
            'video_prompt' => $s['video_prompt'] ?? null, 'reference_media_ids' => $s['reference_media_ids'] ?? [],
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [...parent::outputSchema($schema), 'submission_audio_inputs' => $schema->array()->items($schema->object([
            'media_id' => $schema->integer()->required(), 'sha256' => $schema->string()->required(), 'duration_ms' => $schema->integer()->required(),
        ]))->nullable(), 'opening_frame_sha256' => $schema->string()->nullable(), 'submission_payload' => $schema->object()->nullable(), 'input_hash' => $schema->string()->required(),
            'episode_revision_id' => $schema->integer()->nullable(), 'provider' => $schema->string()->nullable(),
            'model' => $schema->string()->nullable(), 'resolution' => $schema->string()->nullable(), 'duration' => $schema->integer()->nullable(),
            'video_prompt' => $schema->string()->nullable(), 'reference_media_ids' => $schema->array()->items($schema->integer())];
    }
}
