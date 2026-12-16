<?php

declare(strict_types=1);

namespace App\Classes\Publishers\Youtube;

use App\Support\Integrations\Payload;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

final class YoutubeSeriesPlaylist
{
    public function resolve(PendingRequest $http, string $account, string $title): string
    {
        $description = "{$title}. Все серии с русскими субтитрами в порядке просмотра, включая продолжения разделённых эпизодов.";
        $matches = [];

        foreach ($this->items($http, 'playlists', ['mine' => 'true']) as $item) {
            if (data_get($item, 'snippet.channelId') === $account && data_get($item, 'snippet.description') === $description) {
                $matches[] = Payload::string($item['id'], 'playlist.id');
            }
        }

        if (count($matches) > 1) {
            throw new RuntimeException('Multiple YouTube playlists match the configured series.');
        }

        if ($matches !== []) {
            return $matches[0];
        }

        $response = $http->post('playlists?part=snippet,status', [
            'snippet' => ['title' => $title, 'description' => $description],
            'status' => ['privacyStatus' => 'public'],
        ])->throw();

        return Payload::string($response->json('id'), 'playlist.id');
    }

    /** @param list<string> $videos */
    public function sync(PendingRequest $http, string $playlist, array $videos): void
    {
        if ($videos === []) {
            return;
        }
        $ordered = [];
        $items = [];

        foreach ($this->items($http, 'playlistItems', ['playlistId' => $playlist]) as $item) {
            $video = Payload::string(data_get($item, 'snippet.resourceId.videoId'), 'video.id');
            $items[$video] = Payload::string($item['id'], 'item.id');
            $ordered[] = $video;
        }

        foreach ($videos as $position => $video) {
            if (($ordered[$position] ?? null) === $video) {
                continue;
            }
            $snippet = ['playlistId' => $playlist, 'resourceId' => ['kind' => 'youtube#video', 'videoId' => $video]];
            $current = array_search($video, $ordered, true);

            if ($current === false) {
                if ($position < count($ordered)) {
                    $snippet['position'] = $position;
                }
                $http->post('playlistItems?part=snippet', ['snippet' => $snippet])->throw();
            } else {
                $snippet['position'] = $position;
                $http->put('playlistItems?part=snippet', ['id' => $items[$video], 'snippet' => $snippet])->throw();
                array_splice($ordered, $current, 1);
            }
            array_splice($ordered, $position, 0, [$video]);
        }
    }

    /** @param array<string,string> $filters
     * @return Generator<int,array<array-key,mixed>>
     */
    private function items(PendingRequest $http, string $resource, array $filters): Generator
    {
        $query = ['part' => 'snippet', 'maxResults' => 50, ...$filters];
        $seen = [];
        do {
            $page = $http->get($resource, $query)->throw();
            $items = $page->json('items');

            if (! is_array($items)) {
                throw new RuntimeException('YouTube returned an incomplete list.');
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw new RuntimeException('YouTube returned an invalid playlist item.');
                }
                yield $item;
            }
            $token = $page->json('nextPageToken');

            if (is_string($token) && $token !== '') {
                if (isset($seen[$token])) {
                    throw new RuntimeException('YouTube repeated a page token.');
                }
                $seen[$token] = true;
                $query['pageToken'] = $token;
            }
        } while (is_string($token) && $token !== '');
    }
}
