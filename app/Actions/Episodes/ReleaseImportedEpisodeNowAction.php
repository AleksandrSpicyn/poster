<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Enums\AssemblyStatus;
use App\Enums\ChannelType;
use App\Enums\EpisodeValidity;
use App\Enums\PublicationStatus;
use App\Enums\SeriesOutputMode;
use App\Models\Episode;
use App\Models\EpisodeAssembly;
use App\Models\User;
use App\Repositories\ChannelRepository;
use App\Repositories\MediaRepository;
use App\Repositories\PublicationRequestRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final readonly class ReleaseImportedEpisodeNowAction
{
    public function __construct(private PublicationRequestRepository $publications, private ChannelRepository $channels, private MediaRepository $media) {}

    public function run(int $requestId, int $seriesId, int $channelId, int $mediaId, string $checksum, Carbon $expectedSlot, User $actor): Carbon
    {
        $lock = Cache::lock("imported-episode-release-now:{$channelId}", 60);

        if (! $lock->get()) {
            throw new RuntimeException('Another release decision is in progress.');
        }

        try {
            $now = DB::transaction(function () use ($requestId, $seriesId, $channelId, $mediaId, $checksum, $expectedSlot, $actor): Carbon {
                $request = $this->publications->findOrFail($requestId);
                $this->require($request->episode_assembly_id !== null && $request->series_assembly_id === null && $request->prompt_id === null, 'Only imported episodes can be released.');
                $context = $this->publications->lockClaimContext($request);

                if ($context === null) {
                    throw new RuntimeException('The source changed.');
                }
                $request = $context->request;
                $series = $context->series;
                $episode = $context->episode;
                $assembly = $context->assembly;
                $project = $context->project;

                Gate::forUser($actor)->authorize('manageSeries', $series);

                $this->require($actor->hasVerifiedEmail() && $context->user?->id === $actor->id && $project->owner_id === $actor->id
                    && $project->is_active && $series->id === $seriesId && $series->archived_at === null && $series->cycle_paused_at === null
                    && $series->output_mode === SeriesOutputMode::EPISODES && ! $series->automation_enabled
                    && $request->channel_id === $channelId && $request->production_run_id === null && $request->status === PublicationStatus::PLANNED
                    && $request->submitted_at === null && $request->published_at === null && $request->provider_phase === null && $request->container_id === null
                    && $request->error_message === null && $request->finish_requested_at === null && $request->post === null
                    && $request->scheduled_at?->equalTo($expectedSlot) === true && $request->scheduled_at->isFuture(), 'The exact future request is no longer eligible.');

                $channel = $this->channels->forPublication($request);
                $this->require($channel->type === ChannelType::YOUTUBE && $channel->owner_id === $actor->id
                    && $this->channels->readyForProject($channelId, $project->id, manualEpisode: true), 'The YouTube channel is not available for this project.');

                if (! $episode instanceof Episode || ! $assembly instanceof EpisodeAssembly) {
                    throw new RuntimeException('Invalid imported episode source.');
                }

                $number = $episode->number;
                $this->require($request->part_number === 1 && $request->release_key === "import:{$seriesId}:{$number}:1"
                    && $episode->validity === EpisodeValidity::CURRENT && $episode->accepted_assembly_id === $assembly->id && $assembly->status === AssemblyStatus::ACCEPTED
                    && preg_match('/^[a-f0-9]{64}$/D', $checksum) === 1 && ($assembly->manifest['import_sha256'] ?? null) === $checksum
                    && ($request->payload['sha256'] ?? null) === $checksum && ($request->payload['media_id'] ?? null) === $mediaId, 'The imported release fingerprint changed.');

                $media = $this->media->episodeExport($assembly, $mediaId, $checksum);
                $this->require($media !== null && $media->disk === 's3' && $media->collection_name === EpisodeAssembly::VIDEO, 'The verified imported video is unavailable.');

                $prevId = $request->payload['previous_request_id'] ?? null;

                if ($number === 1) {
                    $this->require($prevId === null, 'Unexpected predecessor.');
                } else {
                    $previous = is_int($prevId) ? $this->publications->find($prevId) : null;
                    $previousNumber = $number - 1;

                    if ($previous === null) {
                        throw new RuntimeException('The preceding episode has not been published.');
                    }
                    $this->require($previous->channel_id === $channelId
                        && $previous->created_by === $actor->id && $previous->status === PublicationStatus::PUBLISHED && $previous->published_at !== null && $previous->release_key === "import:{$seriesId}:{$previousNumber}:1", 'The preceding episode has not been published.');
                    $receipt = $previous->post;
                    $this->require($receipt !== null && $receipt->channel_id === $channelId && $receipt->episode_assembly_id === $previous->episode_assembly_id
                        && is_string($receipt->external_id) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $receipt->external_id) === 1, 'The preceding episode has no matching YouTube receipt.');
                }

                // Avoid making a second imported request due while any other channel
                // request is already due or has a potentially ambiguous external effect.
                $this->require(! $this->publications->hasOtherReadyOrUnconfirmed($request), 'The channel already has ready or unconfirmed work.');

                $now = now();
                $this->require($this->publications->update($request, ['scheduled_at' => $now]), 'Could not move this release slot.');

                return $now;
            });

            Log::info('Imported episode release accelerated.', [
                'actor' => $actor->id, 'request' => $requestId, 'series' => $seriesId, 'channel' => $channelId,
                'media' => $mediaId, 'previous_slot' => $expectedSlot->toIso8601String(), 'slot' => $now->toIso8601String(),
            ]);

            return $now;
        } finally {
            $lock->release();
        }
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
