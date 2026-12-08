<?php

declare(strict_types=1);

namespace App\Classes\Billing;

use App\Enums\VideoModel;
use InvalidArgumentException;

final class LooplingQuote
{
    /** Standard PAYG in ten-thousandths of a US dollar per second. */
    public const array RATES = [
        VideoModel::LOOPLING_SEEDANCE_2->value => ['480p' => [604, 371], '720p' => [1300, 798], '1080p' => [3218, 1964]],
        VideoModel::LOOPLING_FLASH->value => ['480p' => [578, 355], '720p' => [1300, 798]],
        VideoModel::LOOPLING_MAGI->value => ['1080p' => [688]],
    ];

    /** @return array{currency:string,rate_e4:int,input_ms:?int,output_seconds:int,billable_seconds:int,estimated_cents:int} */
    public static function forClip(string $model, string $resolution, int $seconds, ?int $inputMs): array
    {
        $rate = self::RATES[$model][$resolution][$inputMs === null ? 0 : 1] ?? throw new InvalidArgumentException('Нет тарифа Loopling для выбранного режима.');
        $billable = $seconds;

        if ($inputMs !== null) {
            $billable += max(intdiv($inputMs + 999, 1000), intdiv(2 * $seconds + 2, 3));
        }

        return ['currency' => 'USD', 'rate_e4' => $rate, 'input_ms' => $inputMs, 'output_seconds' => $seconds, 'billable_seconds' => $billable, 'estimated_cents' => intdiv($billable * $rate + 99, 100)];
    }
}
