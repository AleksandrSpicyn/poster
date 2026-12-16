<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Classes\OpusClip\YoutubeReadClient;
use App\Classes\Publishers\Youtube\YoutubeSeriesPlaylist;
use App\Enums\ChannelType;
use App\Repositories\ChannelRepository;
use App\Repositories\PublicationRequestRepository;
use App\Repositories\SeriesRepository;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SyncSeriesPlaylist extends Command
{
    protected $signature = 'publications:sync-series-playlist';
    protected $description = 'Synchronize the configured series with its public YouTube playlist';

    public function handle(SeriesRepository $seriesRepository, ChannelRepository $channels, PublicationRequestRepository $requests, YoutubeReadClient $clients, YoutubeSeriesPlaylist $playlists): int
    {
        $series = $seriesRepository->findOrFail(config()->integer('services.youtube.playlist_series'));
        $channel = $channels->findOrFail(config()->integer('services.youtube.playlist_channel'));
        $account = config()->string('services.youtube.playlist_account');

        if ($channel->type !== ChannelType::YOUTUBE || $account === '' || ($channel->credentials['channel_id'] ?? null) !== $account
            || ! $channels->readyForProject($channel->id, $series->project_id)) {
            throw new RuntimeException('Check the configured series and its connected YouTube channel.');
        }

        $key = "youtube-playlists/{$channel->id}/{$account}/{$series->id}";
        $lock = Cache::lock($key, 600);

        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            $http = $clients->forChannel($channel)->baseUrl(config()->string('services.youtube.api_url') . '/');
            $disk = Storage::disk('local');
            $id = $disk->get($key);

            if (blank($id)) {
                $id = $playlists->resolve($http, $account, config()->string('services.youtube.playlist_title') ?: $series->name);

                if (! $disk->put($key, $id)) {
                    throw new RuntimeException('Could not persist the YouTube playlist ID.');
                }
            }

            $videos = $requests->publishedSeriesVideos($series, $channel);
            $playlists->sync($http, $id, $videos);
            $this->info("https://www.youtube.com/playlist?list={$id} · " . count($videos));

            return self::SUCCESS;
        } catch (RequestException $e) {
            $reason = $e->response->json('error.errors.0.reason');
            $this->error('YouTube HTTP ' . $e->response->status() . (is_string($reason) ? ' ' . $reason : ''));

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
