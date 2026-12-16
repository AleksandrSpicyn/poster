<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\AssemblyStatus;
use App\Enums\PublicationStatus;
use App\Enums\RevisionStatus;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\PublicationRequest;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Carbon;
use RuntimeException;

final readonly class ImportedReleaseRepository
{
    public function __construct(private EpisodeRepository $episodes) {}

    public function assembly(Series $series, User $owner, int $number, string $title, string $caption, int $duration, string $hash): EpisodeAssembly
    {
        $existing = $series->episodes()->where('number', $number)->first();

        if ($existing !== null) {
            $assembly = $existing->acceptedAssembly;

            if ($assembly === null || ($assembly->manifest['import_sha256'] ?? null) !== $hash) {
                throw new RuntimeException('An episode with different media already occupies this number.');
            }

            return $assembly;
        }

        $previous = $this->episodes->latestForSeries($series);

        if (($previous->number ?? 0) + 1 !== $number || ($previous instanceof Episode && $previous->accepted_assembly_id === null)) {
            throw new RuntimeException('Import episodes in order after their accepted predecessor.');
        }

        $episode = $this->episodes->createNext($series, $previous, $title, $caption);
        $revision = $episode->revisions()->create([
            'number' => 1, 'status' => RevisionStatus::APPROVED, 'title' => $title, 'objective' => $caption,
            'public_caption' => $caption, 'context_snapshot' => ['specification_version' => $series->specification_version],
            'source_assembly_id' => $previous?->accepted_assembly_id, 'base_continuity_version' => $series->continuity_version,
            'approved_by' => $owner->id, 'approved_at' => now(),
        ]);
        $this->episodes->update($episode, ['current_revision_id' => $revision->id]);

        return $revision->assemblies()->create([
            'number' => 1, 'status' => AssemblyStatus::READY, 'duration_ms' => $duration,
            'manifest' => ['import_sha256' => $hash], 'continuity_snapshot' => [], 'completed_at' => now(),
        ])->refresh();
    }

    /** @param list<string> $tags */
    public function schedule(EpisodeAssembly $assembly, int $channelId, int $ownerId, int $part, int $seriesId, int $number, string $title, string $caption, array $tags, int $mediaId, string $hash, Carbon $at): PublicationRequest
    {
        $key = "import:{$seriesId}:{$number}:{$part}";
        $existing = $assembly->publications()->where('channel_id', $channelId)->where('part_number', $part)->first();

        if ($existing !== null) {
            if ($existing->release_key !== $key || ($existing->payload['sha256'] ?? null) !== $hash || ! $existing->scheduled_at?->equalTo($at)) {
                throw new RuntimeException('Existing publication differs from this import.');
            }

            return $existing;
        }

        $previous = PublicationRequest::query()->where('channel_id', $channelId)->where('release_key', 'like', "import:{$seriesId}:%")
            ->orderByDesc('id')->first();

        $expectedPreviousKey = $part > 1 ? sprintf('import:%d:%d:%d', $seriesId, $number, $part - 1) : null;

        if (($expectedPreviousKey !== null && $previous?->release_key !== $expectedPreviousKey)
            || ($part === 1 && $number > 1 && ! str_starts_with($previous->release_key ?? '', sprintf('import:%d:%d:', $seriesId, $number - 1)))
            || ($previous !== null && $previous->scheduled_at?->greaterThanOrEqualTo($at))) {
            throw new RuntimeException('The next part must follow the preceding publication.');
        }

        return $assembly->publications()->create([
            'part_number' => $part, 'release_key' => $key, 'channel_id' => $channelId, 'created_by' => $ownerId,
            'status' => PublicationStatus::PLANNED, 'scheduled_at' => $at,
            'payload' => ['title' => $title, 'description' => $caption, 'tags' => $tags, 'use_public_description' => true,
                'made_for_kids' => false, 'media_id' => $mediaId, 'sha256' => $hash, 'previous_request_id' => $previous?->id],
        ]);
    }
}
