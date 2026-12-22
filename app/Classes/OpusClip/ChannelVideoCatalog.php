<?php

declare(strict_types=1);

namespace App\Classes\OpusClip;

use App\Classes\Channels\FacebookOAuth;
use App\Data\MetricTargetData;
use App\Enums\ChannelType;
use App\Models\Channel;
use App\Support\Integrations\Payload;
use Generator;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

final readonly class ChannelVideoCatalog
{
    public function __construct(private YoutubeReadClient $youtube) {}

    /** @return Generator<int, MetricTargetData> */
    public function videos(Channel $channel, string $account): Generator
    {
        if ($channel->type === ChannelType::YOUTUBE) {
            yield from $this->uploads($channel, $account);

            return;
        }

        if (! in_array($channel->type, [ChannelType::FACEBOOK, ChannelType::INSTAGRAM], true)) {
            return;
        }

        $facebook = $channel->type === ChannelType::FACEBOOK;
        $base = $facebook ? FacebookOAuth::graph() : config()->string('services.instagram.graph_url') . '/' . config()->string('services.instagram.version');
        $http = Http::withToken(Payload::string($channel->credentials['access_token'] ?? null, 'access_token'))
            ->withoutRedirecting()->timeout(30)->baseUrl($base);
        $path = rawurlencode($account) . ($facebook ? '/video_reels' : '/media');
        $params = ['limit' => 100, 'fields' => $facebook ? 'id,description' : 'id,caption,permalink,media_type'];
        $seen = [];

        do {
            $page = $http->get($path, $params)->throw();
            $items = $page->json('data');

            if (! is_array($items)) {
                throw new UnexpectedValueException('Missing channel media.');
            }

            foreach ($items as $item) {
                if (! $facebook && data_get($item, 'media_type') !== 'VIDEO') {
                    continue;
                }

                $id = $facebook ? Payload::string(data_get($item, 'id'), 'id')
                    : VideoReference::fromUrl(ChannelType::INSTAGRAM, Payload::string(data_get($item, 'permalink'), 'permalink'));

                if ($id !== null && VideoReference::channelUrl($channel->type, $id) !== null) {
                    yield $this->target($id, data_get($item, $facebook ? 'description' : 'caption'));
                }
            }

            if (! $page->json('paging.next')) {
                return;
            }

            $cursor = Payload::string($page->json('paging.cursors.after'), 'paging.cursors.after');

            if (isset($seen[$cursor])) {
                throw new UnexpectedValueException('Repeated media cursor.');
            }

            $seen[$cursor] = true;
            $params['after'] = $cursor;
        } while (true);
    }

    /** @return Generator<int, MetricTargetData> */
    private function uploads(Channel $channel, string $account): Generator
    {
        $http = $this->youtube->forChannel($channel);
        $base = config()->string('services.youtube.api_url');
        $mine = $http->get($base . '/channels', ['part' => 'contentDetails', 'mine' => 'true'])->throw();
        $item = $mine->collect('items')->first(static fn($row): bool => data_get($row, 'id') === $account);
        $playlist = Payload::string(data_get($item, 'contentDetails.relatedPlaylists.uploads'), 'uploads');
        $params = ['playlistId' => $playlist, 'part' => 'snippet,status', 'maxResults' => 50];
        $seen = [];

        do {
            $page = $http->get($base . '/playlistItems', $params)->throw();
            $items = $page->json('items');

            if (! is_array($items)) {
                throw new UnexpectedValueException('Missing uploads.');
            }

            foreach ($items as $video) {
                $id = data_get($video, 'snippet.resourceId.videoId');

                if (data_get($video, 'status.privacyStatus') === 'public' && data_get($video, 'snippet.videoOwnerChannelId') === $account
                    && is_string($id) && VideoReference::channelUrl(ChannelType::YOUTUBE, $id) !== null) {
                    yield $this->target($id, data_get($video, 'snippet.title'));
                }
            }

            if ($page->json('nextPageToken') === null) {
                return;
            }

            $cursor = Payload::string($page->json('nextPageToken'), 'nextPageToken');

            if (isset($seen[$cursor])) {
                throw new UnexpectedValueException('Repeated uploads cursor.');
            }

            $seen[$cursor] = true;
            $params['pageToken'] = $cursor;
        } while (true);
    }

    private function target(string $id, mixed $caption): MetricTargetData
    {
        $title = is_string($caption) ? trim(explode("\n", trim($caption), 2)[0]) : '';

        return new MetricTargetData($id, $title === '' ? "Видео $id" : mb_substr($title, 0, 255), []);
    }
}
