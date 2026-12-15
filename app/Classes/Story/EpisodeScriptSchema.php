<?php

declare(strict_types=1);

namespace App\Classes\Story;

use App\Data\Episodes\DialogueLineData;
use App\Enums\TransitionMode;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

class EpisodeScriptSchema
{
    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        $dialogue = $schema->object([
            'character_id' => $schema->integer()->min(1)->required(),
            'text' => $schema->string()->max(2000)->required(),
            'delivery' => $schema->string()->min(1)->max(DialogueLineData::MAX_DELIVERY_LENGTH)->required(),
            'start_ms' => $schema->integer()->min(0)->required(),
            'end_ms' => $schema->integer()->min(1)->required(),
        ]);
        $shot = $schema->object([
            'title' => $schema->string()->max(255)->required(),
            'plan_type' => $schema->string()->max(255)->required(),
            'duration_ms' => $schema->integer()->min(4000)->max(30000)->required(),
            'action' => $schema->string()->required(),
            'camera' => $schema->string()->required(),
            'transition_mode' => $schema->string()->enum(TransitionMode::values())->required(),
            'direction' => $schema->object([
                'visible_character_ids' => $schema->array()->items($schema->integer()->min(1))->max(10)->required(),
                'reference_ids' => $schema->array()->items($schema->integer()->min(1))->max(10)->required(),
                'notes' => $schema->string()->max(3000)->required(),
                'reflection' => $schema->string()->min(1)->max(1500)->nullable()->required(),
                'continuous_take' => $schema->boolean()->nullable()->required(),
                'location' => $schema->string()->min(1)->max(1000)->nullable()->required(),
                'time' => $schema->string()->min(1)->max(255)->nullable()->required(),
            ])->required(),
            'dialogue' => $schema->array()->items($dialogue)->required(),
        ]);
        $scene = $schema->object([
            'title' => $schema->string()->required(),
            'location' => $schema->string()->required(),
            'time' => $schema->string()->required(),
            'objective' => $schema->string()->required(),
            'initial_state' => $schema->string()->required(),
            'expected_final_state' => $schema->string()->required(),
            'is_closed' => $schema->boolean()->required(),
            'shots' => $schema->array()->items($shot)->min(1)->max(30)->required(),
        ]);

        return [
            'public_caption' => $schema->string()->max(1000)->required(),
            'title' => $schema->string()->required(),
            'objective' => $schema->string()->required(),
            'character_revision_ids' => $schema->array()->items($schema->integer())->min(1)->max(10)->required(),
            'scenes' => $schema->array()->items($scene)->min(1)->max(20)->required(),
        ];
    }
}
