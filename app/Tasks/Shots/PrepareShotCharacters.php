<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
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
    public function __construct(private ReadableMediaFile $files) {}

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
            $references = $candidates->map(function (Media $media) use ($manual, $direction): ?PinnedReferenceData {
                $checksum = $this->checksum($media);
                $expected = $media->getCustomProperty('checksum');

                if ($checksum === false && ! in_array($media->id, $manual, true) && $media->id !== $direction?->intermediate_frame?->media_id) {
                    return null;
                }

                if ($checksum === false || ($expected !== null && $checksum !== $expected)) {
                    throw ValidationException::withMessages(['references' => 'Файл утверждённого референса недоступен или изменён.']);
                }

                return new PinnedReferenceData($media->id, $checksum);
            })->filter()->values()->all();

            if ($onScreen && $references === []) {
                if ($candidates->isNotEmpty()) {
                    throw ValidationException::withMessages(['references' => 'Для персонажа «' . $character->character->name . '» не удалось открыть ни одного подходящего изображения.']);
                }

                throw ValidationException::withMessages(['characters' => $criteria === [] ? 'Добавьте референс внешности персонажа «' . $character->character->name . '».' : 'Нет утверждённого референса под выбранные требования.']);
            }

            $voiceSample = null;

            if ($direction?->dialogue_track_asset_id === null && in_array($character->character_id, $speakers, true)) {
                $media = $character->getFirstMedia(CharacterRevision::VOICE_SAMPLE);

                if ($media instanceof Media) {
                    $checksum = $media->getCustomProperty('checksum');
                    $duration = $media->getCustomProperty('duration_ms');

                    if (! is_int($duration) || ! is_string($checksum) || $this->checksum($media) !== $checksum) {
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

    private function checksum(Media $media): string|false
    {
        try {
            return $this->files->withPath($media, fn(string $path): string|false => hash_file('sha256', $path), 30_000_000);
        } catch (RuntimeException) {
            return false;
        }
    }
}
