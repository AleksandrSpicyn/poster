<?php

declare(strict_types=1);

namespace App\Classes\OpusClip;

use App\Classes\Channels\FacebookOAuth;
use Generator;
use Illuminate\Http\Client\PendingRequest;

final readonly class FacebookMetrics
{
    /**
     * @param list<string> $references
     * @return Generator<string, array<string, int|float>>
     */
    public function read(PendingRequest $http, string $pageId, array $references, bool $insights): Generator
    {
        $http->baseUrl(FacebookOAuth::graph())->withoutRedirecting()->timeout(30);

        foreach ($references as $id) {
            if (! ctype_digit($id)) {
                continue;
            }

            $video = $http->get($id, ['fields' => 'id,from,likes.limit(0).summary(true),comments.limit(0).summary(true)']);

            if ($video->json('error.code') === 100 && $video->json('error.error_subcode') === 33) {
                continue;
            }

            if ($video->throw()->json('id') !== $id || $video->json('from.id') !== $pageId) {
                continue;
            }

            $metrics = array_filter([
                'likes' => $video->json('likes.summary.total_count'),
                'comments' => $video->json('comments.summary.total_count'),
            ], is_int(...));

            if ($insights) {
                $report = $http->get($id . '/video_insights', [
                    'metric' => 'fb_reels_total_plays,post_impressions_unique,post_video_avg_time_watched,post_video_view_time,post_video_social_actions',
                    'period' => 'lifetime',
                ]);

                if ($report->failed() && $metrics !== []) {
                    yield $id => $metrics;
                }

                foreach ($report->throw()->collect('data') as $row) {
                    $value = data_get($row, 'values.0.value');
                    $name = data_get($row, 'name');

                    if ($name === 'post_video_social_actions') {
                        $metrics += array_filter(['shares' => data_get($value, 'SHARE'), 'comments' => data_get($value, 'COMMENT')], is_int(...));
                    } elseif (is_int($value) || is_float($value)) {
                        $metrics += match ($name) {
                            'fb_reels_total_plays' => ['views' => $value],
                            'post_impressions_unique' => ['reach' => $value],
                            'post_video_avg_time_watched' => ['averageViewDuration' => $value / 1000],
                            'post_video_view_time' => ['estimatedMinutesWatched' => $value / 60000],
                            default => [],
                        };
                    }
                }
            }

            if ($metrics !== []) {
                yield $id => $metrics;
            }
        }
    }
}
