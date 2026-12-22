<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\Channels\GetChannelListData;
use App\Data\Episodes\PublishEpisodeData;
use App\Data\PublishVideoData;
use App\Enums\ChannelType;
use App\Enums\SortDirection;
use App\Models\Channel;
use App\Models\Project;
use App\Models\Prompt;
use App\Models\PublicationRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;

/** @extends EloquentRepository<Channel> */
readonly class ChannelRepository extends EloquentRepository
{
    protected function model(): string
    {
        return Channel::class;
    }

    /** @return LazyCollection<int, Channel> */
    public function connectedInstagramChannels(): LazyCollection
    {
        return Channel::query()->where('type', ChannelType::INSTAGRAM)->where('is_active', true)
            ->whereNotNull('owner_id')->whereNotNull('credentials->access_token')->lazyById();
    }

    /** @param array{access_token: string, expires_at: string} $renewed */
    public function saveInstagramToken(Channel $original, array $renewed): bool
    {
        return DB::transaction(static function () use ($original, $renewed): bool {
            $current = Channel::query()->where('owner_id', $original->owner_id)->where('type', ChannelType::INSTAGRAM)
                ->where('is_active', true)->lockForUpdate()->find($original->id);

            if ($current === null || $current->credentials !== $original->credentials || $current->credentials === null) {
                return false;
            }

            $current->credentials = $renewed + $current->credentials;

            return $current->save();
        });
    }

    /** @return LengthAwarePaginator<int, Channel> */
    public function paginate(User $owner, GetChannelListData $filters): LengthAwarePaginator
    {
        return Channel::query()->where('owner_id', $owner->id)->with(['projects' => fn($query) => $query->where('projects.owner_id', $owner->id)->select('projects.id', 'name', 'content_mode')])->withCount('posts', 'publicationRequests')
            ->when(filled($filters->search), fn(Builder $query) => $query->whereLike('name', '%' . $filters->search . '%'))
            ->when($filters->active !== null, fn(Builder $query) => $query->where('is_active', $filters->active))
            ->when(
                $filters->sort,
                fn(Builder $query, SortDirection $sort) => $query->orderBy('created_at', $sort->value),
                fn(Builder $query) => $query->orderBy('name'),
            )
            ->orderBy('id')->paginate($filters->perPage, page: $filters->page)->withQueryString();
    }

    /** @return Collection<int, Channel> */
    public function forSelection(User $owner, bool $withProjects = false): Collection
    {
        return Channel::query()->where('owner_id', $owner->id)
            ->when($withProjects, fn(Builder $query) => $query->with(['projects' => fn($projects) => $projects
                ->where('projects.owner_id', $owner->id)->select('projects.id', 'name', 'content_mode')->orderBy('name')]))
            ->orderBy('name')->orderBy('id')->get();
    }

    public function forManagement(Channel $channel): Channel
    {
        return $channel->load(['projects' => fn($query) => $query->where('projects.owner_id', $channel->owner_id)->select('projects.id', 'name', 'content_mode')])->loadCount('posts', 'publicationRequests');
    }

    /** @param list<int> $ids */
    public function syncProject(Project $project, array $ids): void
    {
        $ownedIds = Channel::query()->whereNotNull('owner_id')->where('owner_id', $project->owner_id)
            ->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');

        if ($ownedIds->count() !== count($ids)) {
            throw ValidationException::withMessages(['channel_ids' => 'Select channels from your workspace.']);
        }

        $this->assignToProject($project, $ids, replace: true);
    }

    /** @param list<int> $ids */
    public function assignToProject(Project $project, array $ids, bool $replace = false): void
    {
        $relation = $project->channels();
        /** @var list<int> $existing */
        $existing = $relation->newPivotQuery()
            ->when(! $replace, fn($query) => $query->whereIntegerInRaw('channel_id', $ids))
            ->pluck('channel_id')->all();

        if ($replace) {
            $relation->detach(array_values(array_diff($existing, $ids)));
        }

        $missing = array_diff(array_unique($ids), $existing);

        foreach (array_chunk($missing, 400) as $batch) {
            $relation->attach($batch);
        }
    }

    /** @return list<int> */
    public function selectedIds(Project $project): array
    {
        return array_values($project->channels()->where('channels.owner_id', $project->owner_id)->get(['channels.id'])->map(fn(Channel $channel): int => $channel->id)->all());
    }

    public function belongsToClippingWorkspace(Channel $channel): bool
    {
        return $channel->projects()->where('clipping_workspace', Project::OPUS_CLIP_WORKSPACE)->exists();
    }

    public function belongsToProject(Channel $channel, int $projectId): bool
    {
        return $channel->projects()->whereKey($projectId)->exists();
    }

    public function readyForProject(int $channelId, int $projectId, bool $production = false, bool $manualEpisode = false): bool
    {
        $query = Channel::query()->whereKey($channelId)->where('is_active', true)->whereNotNull('credentials->access_token')
            ->whereHas('projects', fn(Builder $query) => $query->whereKey($projectId)->whereColumn('projects.owner_id', 'channels.owner_id'));

        $channel = $query->first();

        if (! $channel instanceof Channel) {
            return false;
        }

        if ($production) {
            return $channel->canReceiveProduction();
        }

        if ($manualEpisode) {
            return $channel->canReceiveManualEpisode();
        }

        return ! in_array($channel->type, [ChannelType::FACEBOOK, ChannelType::VK], true);
    }

    public function hasDependencies(Channel $channel): bool
    {
        return $this->hasHistory($channel) || $channel->projects()->exists();
    }

    public function hasHistory(Channel $channel): bool
    {
        return $channel->posts()->exists() || PublicationRequest::query()->where('channel_id', $channel->id)->exists();
    }

    /** @return Collection<int, Channel> */
    public function selectedPublishingChannels(int $projectId, PublishEpisodeData $data, bool $direct = false, bool $manualEpisode = false): Collection
    {
        return Channel::query()->whereHas('projects', fn(Builder $query) => $query->whereKey($projectId)->whereColumn('projects.owner_id', 'channels.owner_id'))
            ->whereIn('id', $data->channel_ids)->where('is_active', true)->whereNotNull('credentials->access_token')
            ->get()->filter(static fn(Channel $channel): bool => $direct
                ? $channel->canDirectPostTiktok()
                : ($manualEpisode ? $channel->canReceiveManualEpisode() : $channel->canReceiveProduction()))->values();
    }

    public function forPublication(PublicationRequest $request): Channel
    {
        return $request->channel()->firstOrFail();
    }

    public function isProjectActive(Channel $channel, Prompt|PublishVideoData $source): bool
    {
        return Channel::query()->whereKey($channel->id)->where('is_active', true)->whereNotNull('credentials->access_token')
            ->whereHas('projects', function (Builder $query) use ($source): void {
                $query->where('is_active', true)->whereColumn('projects.owner_id', 'channels.owner_id');

                if ($source instanceof Prompt || $source->short instanceof Prompt) {
                    $query->whereKey($source instanceof Prompt ? $source->project_id : $source->short->project_id);

                    return;
                }

                if ($source->seriesAssemblyId !== null) {
                    $query->whereHas('series.finalAssembly', fn(Builder $query) => $query->whereKey($source->seriesAssemblyId));

                    return;
                }

                $query->whereHas('series.episodes.revisions.assemblies', fn(Builder $query) => $query->whereKey($source->episodeAssemblyId));
            })->exists();
    }
}
