<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use App\Models\CharacterRevision;
use App\Models\EpisodeRevision;
use App\Models\Scene;
use App\Models\Shot;
use App\Support\DistinctModelIdRule;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

class EpisodeScriptData extends Data
{
    /**
     * @param list<int> $character_revision_ids
     * @param list<SceneData> $scenes
     */
    public function __construct(
        #[Min(1), Max(255)] public string $title,
        #[Min(1), Max(5000)] public string $objective,
        #[Min(1), Max(10)] public array $character_revision_ids,
        #[DataCollectionOf(SceneData::class), Min(1), Max(20)] public array $scenes,
        #[Max(1000)] public ?string $public_caption = null,
        #[Min(4), Max(300)] public ?int $target_duration_seconds = null,
        #[Max(4000)] public ?string $scene_notes = null,
    ) {}

    public static function fromRevision(EpisodeRevision $revision): self
    {
        return new self(
            $revision->title,
            $revision->objective,
            array_values($revision->characterRevisions->map(fn(CharacterRevision $character): int => $character->id)->all()),
            array_values($revision->scenes->map(fn(Scene $scene): SceneData => new SceneData(
                $scene->title,
                is_string($scene->setting['location'] ?? null) ? $scene->setting['location'] : '',
                is_string($scene->setting['time'] ?? null) ? $scene->setting['time'] : '',
                $scene->objective,
                is_string($scene->initial_state['description'] ?? null) ? $scene->initial_state['description'] : '',
                is_string($scene->expected_final_state['description'] ?? null) ? $scene->expected_final_state['description'] : '',
                $scene->is_closed,
                array_values($scene->shots->map(fn(Shot $shot): ShotData => new ShotData(
                    $shot->duration_ms,
                    $shot->action,
                    is_string($shot->camera['description'] ?? null) ? $shot->camera['description'] : '',
                    $shot->transition_mode,
                    array_values(collect($shot->dialogue)->map(fn(array $line): DialogueLineData => DialogueLineData::from($line))->all()),
                    $shot->source_prompt_id,
                    $shot->source_assembly_id,
                    is_int($shot->source_anchor['time_ms'] ?? null) ? $shot->source_anchor['time_ms'] : 0,
                    $shot->title,
                    $shot->plan_type,
                    isset($shot->camera['direction']) ? ShotDirectionData::from($shot->camera['direction']) : null,
                    $shot->id,
                ))->all()),
            ))->all()),
            $revision->public_caption,
            is_int($revision->context_snapshot['target_duration_seconds'] ?? null) ? $revision->context_snapshot['target_duration_seconds'] : null,
            is_string($revision->context_snapshot['scene_notes'] ?? null) ? $revision->context_snapshot['scene_notes'] : null,
        );
    }

    /** @return array<string, DistinctModelIdRule> */
    public static function rules(): array
    {
        return ['character_revision_ids.*' => new DistinctModelIdRule()];
    }
}
