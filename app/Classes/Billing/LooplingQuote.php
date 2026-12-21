<?php

declare(strict_types=1);

namespace App\Classes\Billing;

use App\Classes\Story\Snapshot;
use App\Enums\VideoModel;
use App\Enums\VideoProvider;
use InvalidArgumentException;

final class LooplingQuote
{
    /** Standard PAYG in ten-thousandths of a US dollar per second. */
    public const array RATES = [
        VideoModel::LOOPLING_SEEDANCE_2->value => ['480p' => [590, 362], '720p' => [1270, 780], '1080p' => [3143, 1918]],
        VideoModel::LOOPLING_FLASH->value => ['480p' => [564, 347], '720p' => [1270, 780]],
        VideoModel::LOOPLING_HAPPYWAN->value => ['480p' => [385, 385], '720p' => [770, 770], '1080p' => [1540, 1540]],
        VideoModel::LOOPLING_MAGI->value => ['1080p' => [616]],
    ];

    /** @return array{currency:string,rate_e4:int,input_ms:?int,output_seconds:int,billable_seconds:int,estimated_cents:int} */
    public static function forClip(string $model, string $resolution, int $seconds, ?int $inputMs): array
    {
        $rate = self::RATES[$model][$resolution][$inputMs === null ? 0 : 1] ?? throw new InvalidArgumentException('Нет тарифа Loopling для выбранного режима.');
        $billable = $seconds;

        if ($inputMs !== null) {
            $inputSeconds = intdiv($inputMs + 999, 1000);
            $billable += $model === VideoModel::LOOPLING_HAPPYWAN->value ? $inputSeconds : max($inputSeconds, intdiv(2 * $seconds + 2, 3));
        }

        return ['currency' => 'USD', 'rate_e4' => $rate, 'input_ms' => $inputMs, 'output_seconds' => $seconds, 'billable_seconds' => $billable, 'estimated_cents' => intdiv($billable * $rate + 99, 100)];
    }
    /**
     * @param array<string, mixed> $snapshot
     * @return array{currency:string,rate_e4:int,input_ms:?int,output_seconds:int,billable_seconds:int,estimated_cents:int}|null
     */
    public static function withinSnapshot(array $snapshot): ?array
    {
        $video = $snapshot['video'] ?? null;
        $quote = $snapshot['loopling_quote'] ?? null;
        $inputMs = data_get($snapshot, 'animatic.duration_ms');

        if (! is_array($video) || ($video['provider'] ?? null) !== VideoProvider::LOOPLING->value
            || ! is_string($video['model'] ?? null) || ! is_string($video['resolution'] ?? null)
            || ! is_int($video['duration'] ?? null) || $video['duration'] < 1
            || ($inputMs !== null && (! is_int($inputMs) || $inputMs < 1)) || ! is_array($quote) || ! is_int($quote['rate_e4'] ?? null)) {
            return null;
        }

        try {
            $current = self::forClip($video['model'], $video['resolution'], $video['duration'], $inputMs);
        } catch (InvalidArgumentException) {
            return null;
        }

        $previousRate = $quote['rate_e4'];

        if ($previousRate < $current['rate_e4'] || $previousRate > intdiv(PHP_INT_MAX - 99, $current['billable_seconds'])) {
            return null;
        }

        $previous = [...$current, 'rate_e4' => $previousRate, 'estimated_cents' => intdiv($previousRate * $current['billable_seconds'] + 99, 100)];

        return Snapshot::hash($previous) === Snapshot::hash($quote) ? $current : null;
    }
}
