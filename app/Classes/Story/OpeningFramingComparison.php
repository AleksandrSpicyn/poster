<?php

declare(strict_types=1);

namespace App\Classes\Story;

use Illuminate\Support\Facades\Process;
use Laravel\Ai\Files\LocalImage;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final readonly class OpeningFramingComparison
{
    private const int SIDE = 192;
    private const int TILE = 16;

    private function __construct(public float $meanDifference, public float $maxTileDifference, public int $peakDifference) {}

    public static function measure(LocalImage $frame, LocalImage $reference): ?self
    {
        $a = @getimagesize($frame->path);
        $b = @getimagesize($reference->path);

        if ($a === false || $b === false || min($a[0], $a[1], $b[0], $b[1]) < 1
            || abs($a[0] * $b[1] / ($b[0] * $a[1]) - 1) > 0.005) {
            return null;
        }

        $actual = self::pixels($frame);
        $expected = self::pixels($reference);

        if ($actual === null || $expected === null) {
            return null;
        }

        $tilesPerRow = intdiv(self::SIDE, self::TILE);
        $tiles = array_fill(0, $tilesPerRow ** 2, 0);
        $peak = 0;

        for ($y = 0; $y < self::SIDE; $y++) {
            $row = intdiv($y, self::TILE) * $tilesPerRow;

            for ($x = 0; $x < self::SIDE; $x++) {
                $offset = ($y * self::SIDE + $x) * 3;
                $tile = $row + intdiv($x, self::TILE);

                for ($channel = 0; $channel < 3; $channel++) {
                    $index = $offset + $channel;
                    $difference = abs(ord($actual[$index]) - ord($expected[$index]));
                    $tiles[$tile] += $difference;
                    $peak = max($peak, $difference);
                }
            }
        }

        return new self(array_sum($tiles) / (3 * self::SIDE ** 2), max($tiles) / (3 * self::TILE ** 2), $peak);
    }

    public function nearMatch(): bool
    {
        return $this->meanDifference <= 3 && $this->maxTileDifference <= 6 && $this->peakDifference <= 32;
    }

    private static function pixels(LocalImage $image): ?string
    {
        try {
            $result = Process::timeout(15)->run([
                'ffmpeg', '-v', 'error', '-nostdin', '-protocol_whitelist', 'file,pipe', '-i', $image->path,
                '-map', '0:v:0', '-frames:v', '1', '-vf', 'scale=' . self::SIDE . ':' . self::SIDE . ':flags=area,format=rgb24',
                '-threads', '1', '-f', 'rawvideo', 'pipe:1',
            ]);
        } catch (ProcessTimedOutException) {
            return null;
        }

        $pixels = $result->output();

        return $result->successful() && strlen($pixels) === 3 * self::SIDE ** 2 ? $pixels : null;
    }
}
