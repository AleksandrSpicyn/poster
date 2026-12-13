<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Actions\Episodes\SaveEpisodeScriptAction;
use App\Data\Episodes\EpisodeScriptData;
use App\Data\Episodes\SaveEpisodeScriptData;
use App\Data\Episodes\ShotData;
use App\Models\EpisodeRevision;
use App\Models\Shot;
use App\Repositories\ShotRepository;
use Illuminate\Validation\ValidationException;

final readonly class UpdateShotDraftAction
{
    public function __construct(private ShotRepository $shots, private SaveEpisodeScriptAction $save) {}

    /** @param array<array-key, mixed> $patch */
    public function run(Shot $shot, int $expectedVersion, array $patch): EpisodeRevision
    {
        $shot = $this->shots->forDraft($shot);
        $scene = $shot->scene;
        $revision = $scene?->episodeRevision;
        $episode = $revision?->episode;

        if ($episode === null || $episode->current_revision_id !== $revision->id || $episode->lock_version !== $expectedVersion) {
            throw ValidationException::withMessages(['expected_version' => 'version_conflict']);
        }

        $script = EpisodeScriptData::fromRevision($revision);
        $sceneIndex = $revision->scenes->values()->search(fn($item): bool => $item->id === $scene->id);
        $shotIndex = $scene->shots->values()->search(fn($item): bool => $item->id === $shot->id);

        if ($sceneIndex === false || $shotIndex === false) {
            throw ValidationException::withMessages(['shot' => 'shot_not_found']);
        }

        $draft = $script->scenes[$sceneIndex]->shots[$shotIndex]->toArray();

        if ($patch === [] || array_key_exists('previous_shot_id', $patch) || array_diff_key($patch, $draft) !== []) {
            throw ValidationException::withMessages(['patch' => 'invalid_arguments']);
        }

        if (is_array($patch['direction'] ?? null) && is_array($draft['direction'] ?? null)) {
            $patch['direction'] = array_replace($draft['direction'], $patch['direction']);
        }

        $updated = $script->scenes[$sceneIndex]->shots;
        $updated[$shotIndex] = ShotData::validateAndCreate(array_replace($draft, $patch));
        $script->scenes[$sceneIndex]->shots = array_values($updated);

        return $this->save->run($episode, new SaveEpisodeScriptData($script, $expectedVersion));
    }
}
