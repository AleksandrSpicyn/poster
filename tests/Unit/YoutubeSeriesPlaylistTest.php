<?php

declare(strict_types=1);

use App\Classes\Publishers\Youtube\YoutubeSeriesPlaylist;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

test('добавляет пропущенную часть на её место и учитывает следующую страницу YouTube', function (): void {
    $item = static fn(string $video): array => ['id' => 'item-' . $video, 'snippet' => ['resourceId' => ['videoId' => $video]]];
    Http::fakeSequence()
        ->push(['items' => [$item('a')], 'nextPageToken' => 'next'])
        ->push(['items' => [$item('c')]])
        ->push(['id' => 'new-b']);
    $playlist = new YoutubeSeriesPlaylist();

    $playlist->sync(Http::baseUrl('https://youtube.test/'), 'series', ['a', 'b', 'c']);

    Http::assertSentCount(3);
    Http::assertSent(fn(Request $r): bool => $r->method() === 'POST' && $r['snippet']['position'] === 1 && $r['snippet']['resourceId']['videoId'] === 'b');
});

test('повторная синхронизация сохраняет готовый порядок без повторного добавления', function (): void {
    Http::fakeSequence()->push(['items' => [['id' => 'item-a', 'snippet' => ['resourceId' => ['videoId' => 'a']]]]]);
    $playlist = new YoutubeSeriesPlaylist();

    $playlist->sync(Http::baseUrl('https://youtube.test/'), 'series', ['a']);

    Http::assertSentCount(1);
    Http::assertSent(fn(Request $request): bool => $request->method() === 'GET');
});
