<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Data\Episodes\ShotReferenceRequirementData;
use App\Data\Shots\PinnedCharacterData;
use App\Data\Shots\PinnedReferenceData;
use App\Data\Shots\PinnedVoiceSampleData;
use App\Enums\AssetUsageRights;
use App\Enums\RevisionStatus;
use App\Models\CharacterRevision;
use App\Models\Shot;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class PrepareShotCharacters
{
    /** @return list<PinnedCharacterData> */
    public function run(Shot $shot): array
    {
        $scene = $shot->scene ?? throw new RuntimeException('Shot scene is missing.');
        $revision = $scene->episodeRevision ?? throw new RuntimeException('Shot screenplay is missing.');
        $episode = $revision->episode ?? throw new RuntimeException('Shot episode is missing.');
        $series = $episode->series ?? throw new RuntimeException('Shot series is missing.');
        $speakers = array_column($shot->dialogue, 'character_id');
        $visible = $shot->direction()?->visible_character_ids;
        $cast = $visible === null ? $revision->characterRevisions : $revision->characterRevisions->whereIn('character_id', [...$visible, ...$speakers]);
        $direction = $shot->direction();
        $requirements = collect($direction->reference_requirements ?? []);

        if ($requirements->pluck('character_id')->unique()->count() !== $requirements->count()
            || $requirements->pluck('character_id')->diff($visible ?? $cast->pluck('character_id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['reference_requirements' => 'Укажите одно требование для каждого выбранного персонажа этого плана.']);
        }

        $characters = $cast->map(function (CharacterRevision $character) use ($series, $speakers, $requirements, $direction, $visible): PinnedCharacterData {
            if ($character->status !== RevisionStatus::APPROVED || $character->character?->series_id !== $series->id) {
                throw ValidationException::withMessages(['characters' => 'Every character must have an approved version from this series.']);
            }

            $requirement = $requirements->first(fn(ShotReferenceRequirementData $item): bool => $item->character_id === $character->character_id);
            $criteria = $requirement?->criteria() ?? [];
            $manual = $direction->reference_ids ?? [];
            $onScreen = $visible === null || in_array($character->character_id, $visible, true);
            $candidates = $character->getMedia(CharacterRevision::REFERENCES)->filter(function (Media $media) use ($criteria, $manual, $onScreen): bool {
                if (! $onScreen || AssetUsageRights::prohibitsUse($media->getCustomProperty('rights'))) {
                    return false;
                }

                if (in_array($media->id, $manual, true)) {
                    return true;
                }

                foreach ($criteria as $key => $value) {
                    if ($media->getCustomProperty($key) !== $value) {
                        return false;
                    }
                }

                return true;
            });
            $references = $candidates->map(function (Media $media): PinnedReferenceData {
                $path = $media->getPath();
                $checksum = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;
                $expected = $media->getCustomProperty('checksum');

                if ($checksum === false || ($expected !== null && $checksum !== $expected)) {
                    throw ValidationException::withMessages(['references' => 'Файл утверждённого референса недоступен или изменён.']);
                }

                return new PinnedReferenceData($media->id, $checksum);
            })->values()->all();

            if ($onScreen && $references === []) {
                throw ValidationException::withMessages(['characters' => $criteria === [] ? 'Upload approved appearance references before generation.' : 'Нет утверждённого референса под выбранные требования.']);
            }

            $voiceSample = null;

            if ($direction?->dialogue_track_asset_id === null && in_array($character->character_id, $speakers, true)) {
                $media = $character->getFirstMedia(CharacterRevision::VOICE_SAMPLE);

                if ($media instanceof Media) {
                    $checksum = $media->getCustomProperty('checksum');
                    $duration = $media->getCustomProperty('duration_ms');

                    if (! is_int($duration) || ! is_string($checksum) || ! is_file($media->getPath()) || hash_file('sha256', $media->getPath()) !== $checksum) {
                        throw ValidationException::withMessages(['voice' => 'Утверждённый образец голоса недоступен или изменён.']);
                    }

                    $voiceSample = new PinnedVoiceSampleData($media->id, $checksum, $duration);
                }
            }

            return new PinnedCharacterData($character->id, $character->character_id, $character->character->name, $character->description, $character->appearance, $character->voice, array_values($references), $voiceSample);
        })->values()->all();

        if (($characters === [] && $visible !== []) || count($characters) > 10) {
            throw ValidationException::withMessages(['characters' => 'A shot requires between one and ten pinned characters.']);
        }

        return array_values($characters);
    }
}
