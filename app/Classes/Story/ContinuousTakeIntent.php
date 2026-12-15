<?php

declare(strict_types=1);

namespace App\Classes\Story;

final class ContinuousTakeIntent
{
    /** @param array<array-key,mixed> $snapshot */
    public static function fromSnapshot(array $snapshot): ?bool
    {
        $direction = $snapshot['direction'] ?? null;
        $direction = is_array($direction) ? $direction : [];

        if (is_bool($direction['continuous_take'] ?? null)) {
            return $direction['continuous_take'];
        }

        $authored = [$direction['notes'] ?? null, $direction['constraints'] ?? null];
        $prompt = $snapshot['video_prompt'] ?? null;

        if (is_string($prompt) && preg_match('/^Camera: (\{[^\n]+\})$/m', $prompt, $match) === 1) {
            $camera = json_decode($match[1], true);
            $authored[] = is_array($camera) ? ($camera['description'] ?? null) : null;
        }

        // Only accept an explicit, standalone author instruction. Shot size or a camera hold is ambiguous.
        $uncut = false;

        foreach ($authored as $instruction) {
            if (! is_string($instruction)) {
                continue;
            }

            if (preg_match('/\A\s*(?:no cuts|(?:one|single|a single) (?:continuous|uninterrupted|unbroken) (?:shot|take)|без склеек|одним непрерывным планом)[.!]?\s*\z/iu', $instruction) === 1) {
                $uncut = true;
            } elseif (preg_match('/\b(?:cut|cuts|montage|intercut|edit|switch angles)\b|склейк|монтаж|смен[а-я]* ракурс/iu', $instruction) === 1) {
                return null;
            }
        }

        return $uncut ? true : null;
    }
}
