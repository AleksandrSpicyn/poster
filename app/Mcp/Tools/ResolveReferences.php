<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Data\Episodes\IntermediateFrameData;
use App\Enums\TransitionMode;
use App\Models\Shot;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_resolve_references')]
#[Description('Возвращает закреплённые изображения для подготовки первого кадра и дополнительные визуальные референсы видео в порядке использования.')]
#[IsReadOnly]
final class ResolveReferences extends PreparedShotTool
{
    /** @param array<string, mixed> $snapshot */
    protected function prepared(Request $request, Shot $shot, int $project, array $snapshot): ResponseFactory
    {
        /** @var list<array{id: int, character_id:int, references: list<array{media_id: int, sha256: string}>}> $characters */
        $characters = $snapshot['characters'];
        /** @var array<int, array{checksum: string, kind: string}> $assets */
        $assets = $snapshot['series_assets'] ?? [];
        /** @var list<int> $openingIds */
        $openingIds = $snapshot['reference_media_ids'];
        $selected = [];
        $direction = $shot->direction();
        $manual = $direction->reference_ids ?? [];
        $intermediate = $direction?->intermediate_frame;

        if ($intermediate instanceof IntermediateFrameData) {
            $manual[] = $intermediate->media_id;
        }
        $requirements = collect($direction->reference_requirements ?? [])->keyBy('character_id');
        $references = [];

        foreach ($characters as $character) {
            foreach ($character['references'] as $ref) {
                $references[$ref['media_id']] = [
                    'media_id' => $ref['media_id'],
                    'sha256' => $ref['sha256'],
                    'character_revision_id' => $character['id'],
                    'character_id' => $character['character_id'],
                    'required_attributes' => $requirements->get($character['character_id'])?->criteria() ?? [],
                ];
            }
        }

        foreach ($assets as $id => $asset) {
            $references[$id] = ['media_id' => $id, 'sha256' => $asset['checksum'], 'kind' => $asset['kind']];
        }

        $continued = $shot->transition_mode === TransitionMode::CONTINUE_SCENE;

        $openingPositions = $continued ? [] : array_flip($openingIds);
        $sourcePosition = $snapshot['source_reference_position'];

        foreach ($references as $id => $reference) {
            $override = in_array($id, $manual, true);
            $position = $openingPositions[$id] ?? null;

            if ($position !== null && is_int($sourcePosition) && $position >= $sourcePosition) {
                $position++;
            }
            $reference['opening_image_number'] = $position === null ? null : $position + 1;
            $reference['selection'] = $override ? 'manual' : 'automatic';
            $reference['reason'] = match (true) {
                $override => 'manual_override',
                ($reference['required_attributes'] ?? []) !== [] => 'matches_character_requirements',
                default => 'pinned_character_appearance',
            };
            $references[$id] = $reference;
        }

        foreach (array_keys($openingPositions) as $id) {
            $selected[] = $references[$id];
        }

        /** @var list<array{media_id:int,sha256:string,label:string}> $videoPins */
        $videoPins = $snapshot['video_references'] ?? [];
        $videoReferences = [];

        foreach ($videoPins as $index => $pin) {
            $videoReferences[] = [...$references[$pin['media_id']], ...$pin, 'video_image_number' => $index + 2,
                ...($pin['media_id'] === $intermediate?->media_id ? ['intermediate_time_ms' => $intermediate->time_ms] : [])];
        }

        return Response::structured([
            'ready' => true,
            'opening_references' => $selected,
            'requirements' => $shot->direction()?->snapshot()['reference_requirements'] ?? [],
            'rights' => (object) ($snapshot['asset_rights'] ?? []),
            'last_frame' => $snapshot['last_frame'] ?? null,
            'uses_previous_frame' => $continued,
            'source_frame_role' => match (true) {
                $continued => 'opening_frame',
                is_int($sourcePosition) => 'opening_reference',
                default => null,
            },
            'source_opening_image_number' => is_int($sourcePosition) ? $sourcePosition + 1 : null,
            'source_media_id' => $snapshot['source_media_id'],
            'source_reference_position' => $snapshot['source_reference_position'],
            'source_sha256' => $snapshot['source_sha256'],
            'native_last_frame' => $snapshot['source_last_frame'] ?? null,
            'video_references' => $videoReferences,
        ]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'ready' => $schema->boolean()->required(),
            'errors' => $schema->object(),
            'requirements' => $schema->array()->items($schema->object()),
            'rights' => $schema->object(),
            'last_frame' => $schema->object()->nullable(),
            'opening_references' => $schema->array()->items($schema->object()),
            'uses_previous_frame' => $schema->boolean(),
            'source_frame_role' => $schema->string()->nullable(),
            'source_opening_image_number' => $schema->integer()->min(1)->nullable(),
            'source_media_id' => $schema->integer()->nullable(),
            'source_reference_position' => $schema->integer()->nullable(),
            'source_sha256' => $schema->string()->nullable(),
            'native_last_frame' => $schema->object()->nullable(),
            'video_references' => $schema->array()->items($schema->object()),
        ];
    }
}
