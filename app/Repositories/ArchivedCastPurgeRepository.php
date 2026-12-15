<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\Story\Snapshot;
use App\Models\Character;
use App\Models\CharacterRevision;
use App\Models\Series;
use DomainException;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\DefaultPathGenerator;

final readonly class ArchivedCastPurgeRepository
{
    /** @return array{characters: list<int>, revisions: list<int>, links: list<int>, media: list<int>, snapshot: string} */
    public function prepare(int $project, int $seriesId, ?string $apply): array
    {
        return DB::transaction(function () use ($project, $seriesId, $apply): array {
            $series = Series::query()->where('project_id', $project)->lockForUpdate()->findOrFail($seriesId);

            if ($series->activeProductionRun()->exists()) {
                throw new DomainException('A production run is active.');
            }

            $characters = $series->characters()->whereNotNull('archived_at')->orderBy('id')->lockForUpdate()->get();
            $ids = $characters->map(fn(Character $character): int => $character->id)->all();

            if (in_array($series->cast_settings?->lead_character_id, $ids, true)) {
                throw new DomainException('The archived cast includes the series lead.');
            }

            $revisions = CharacterRevision::query()->whereIn('character_id', $ids)->orderBy('id')->lockForUpdate()->get(['id'])->map(fn(CharacterRevision $revision): int => $revision->id)->all();
            $links = DB::table('episode_revision_characters as link')
                ->join('episode_revisions as revision', 'revision.id', '=', 'link.episode_revision_id')
                ->join('episodes', 'episodes.id', '=', 'revision.episode_id')
                ->whereIn('link.character_revision_id', $revisions)->orderBy('link.id')->lockForUpdate()
                ->get(['link.id', 'episodes.series_id']);

            $linkIds = [];

            foreach ($links as $link) {
                if ($link->series_id !== $seriesId || ! is_int($link->id)) {
                    throw new DomainException('A revision is pinned outside this series or has an invalid link.');
                }
                $linkIds[] = $link->id;
            }

            $media = Media::query()->where('model_type', new CharacterRevision()->getMorphClass())
                ->whereIn('model_id', $revisions)->orderBy('id')->lockForUpdate()->get();
            $manifest = ['characters' => array_values($ids), 'revisions' => array_values($revisions),
                'links' => $linkIds, 'media' => array_values($media->map(fn(Media $item): int => $item->id)->all())];
            $hash = Snapshot::hash([$project, $seriesId, $manifest]);

            if ($apply === null) {
                return [...$manifest, 'snapshot' => $hash];
            }

            $pending = 'archived-cast-purge-' . $apply;

            if ($series->media()->where('collection_name', $pending)->exists()) {
                return [...$manifest, 'snapshot' => $apply];
            }

            if (! hash_equals($hash, $apply)) {
                throw new DomainException('The archived cast has changed. Review a new preview.');
            }

            if (config('media-library.path_generator') !== DefaultPathGenerator::class || config('media-library.custom_path_generators') !== []
                || $media->contains(fn(Media $item): bool => $item->disk !== 'local' || ! in_array($item->conversions_disk, ['', 'local'], true))) {
                throw new DomainException('Cleanup requires private local media with ID-based paths.');
            }

            // Retain the file records until physical deletion succeeds. Their ID-based paths stay stable.
            Media::query()->whereKey($manifest['media'])->update(['model_type' => $series->getMorphClass(), 'model_id' => $seriesId, 'collection_name' => $pending]);
            DB::table('episode_revision_characters')->whereIn('id', $manifest['links'])->delete();
            $series->characters()->whereKey($ids)->update(['current_revision_id' => null]);
            CharacterRevision::query()->whereKey($revisions)->whereIn('character_id', $ids)->delete();
            $series->characters()->whereKey($ids)->whereNotNull('archived_at')->delete();

            return [...$manifest, 'snapshot' => $hash];
        });
    }

    /** @return iterable<Media> */
    public function pendingFiles(int $project, int $seriesId, string $snapshot): iterable
    {
        $series = Series::query()->where('project_id', $project)->findOrFail($seriesId);

        return $series->media()->where('collection_name', 'archived-cast-purge-' . $snapshot)->lazyById();
    }
}
