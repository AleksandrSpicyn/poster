<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Data\Episodes\ShotStateFactData;
use App\Data\Shots\PlannedShotStateData;
use App\Enums\TransitionMode;
use App\Models\Shot;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ResolvePlannedShotState
{
    public function run(Shot $shot): PlannedShotStateData
    {
        $scene = $shot->scene ?? throw new RuntimeException('Shot scene is missing.');
        $state = [];

        $preceding = $scene->shots->where('position', '<=', $shot->position)->sortBy('position');
        $boundary = $preceding->last(static fn(Shot $item): bool => $item->transition_mode === TransitionMode::NEW_SCENE);

        foreach ($preceding->where('position', '>=', $boundary->position ?? 0) as $item) {
            $direction = $item->direction();
            $before = $this->index($direction->state_before ?? []);
            $after = $this->index($direction->state_after ?? []);

            foreach ($before as $key => $fact) {
                if (isset($state[$key]) && $state[$key]->value !== $fact->value) {
                    throw ValidationException::withMessages(['continuity' => "План {$item->position}, {$fact->subject}: ожидается «{$state[$key]->value}», указано «{$fact->value}»."]);
                }
            }

            $opening = array_replace($state, $before);
            $state = array_replace($opening, $after);

            if ($item->id === $shot->id) {
                return new PlannedShotStateData(array_values($opening), array_values($state));
            }
        }

        throw new RuntimeException('Shot is missing from its scene.');
    }

    /**
     * @param list<ShotStateFactData> $facts
     * @return array<string, ShotStateFactData>
     */
    private function index(array $facts): array
    {
        $indexed = [];

        foreach ($facts as $fact) {
            $key = $fact->key();

            if (isset($indexed[$key])) {
                throw ValidationException::withMessages(['continuity' => 'Дважды задано состояние: ' . $fact->subject]);
            }

            $indexed[$key] = $fact;
        }

        return $indexed;
    }
}
