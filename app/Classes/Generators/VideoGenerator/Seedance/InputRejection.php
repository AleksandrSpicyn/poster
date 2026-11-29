<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Seedance;

use Illuminate\Http\Client\Response;

final class InputRejection
{
    public static function providerError(Response $response): string
    {
        $code = $response->json('error.code');
        $safe = is_string($code) && preg_match('/\A[A-Za-z0-9_.-]{1,100}\z/', $code) ? $code : '';
        $detail = implode(' ', array_filter([$response->json('error.param'), $response->json('error.message')], is_string(...)));
        preg_match_all('/\bcontent\[(\d{1,3})\]/', $detail, $matches);

        $indexes = array_unique($matches[1]);
        $slots = implode(', ', array_unique($matches[0]));

        // Preserve every possible shot attachment within the error_code column (255 characters).
        if (strlen($safe . $slots) > 240) {
            $slots = 'slots=' . implode(',', array_slice($indexes, 0, 35));
        }

        return trim($safe . ' ' . $slots);
    }

    /** @return list<string> */
    public static function indexes(string $summary): array
    {
        if (preg_match('/\bslots=(\d+(?:,\d+)*)$/', $summary, $compact)) {
            return explode(',', $compact[1]);
        }

        preg_match_all('/\bcontent\[(\d{1,3})\]/', $summary, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $result
     * @return list<string>
     */
    public static function labels(string $error, array $snapshot, array $result): array
    {
        $image = preg_match('/\bInputImage[A-Za-z0-9_.-]*/', $error) === 1;
        $audio = preg_match('/\bInputAudio[A-Za-z0-9_.-]*/', $error) === 1;
        $indexes = self::indexes($error);

        if (! $image && ! $audio && ! ($indexes !== [] && preg_match('/\b(?:InvalidParameter|InvalidArgument|InputSensitiveContentDetected)\b|^HTTP (400|422) (?:content\[|slots=)/', $error))) {
            return [];
        }

        $opening = $result['approved_frame_id'] ?? $result['image_media_id'] ?? null;
        $images = [1 => 'Стартовый кадр' . (is_int($opening) ? ' №' . $opening : '')];
        $pins = $snapshot['video_references'] ?? [];

        foreach (is_array($pins) ? $pins : [] as $pin) {
            $images[] = self::label('Изображение', data_get($pin, 'label'), data_get($pin, 'media_id'));
        }

        $voices = [];
        $cast = $snapshot['characters'] ?? [];

        foreach (is_array($cast) ? $cast : [] as $character) {
            $id = data_get($character, 'voice_sample.media_id');

            if (is_int($id)) {
                $voices[] = self::label('Образец голоса', data_get($character, 'name'), $id);
            }
        }

        $labels = [];

        foreach ($indexes as $match) {
            $slot = (int) $match;
            $label = ($audio ? null : ($images[$slot] ?? null)) ?? ($image ? null : ($voices[$slot - count($images) - 1] ?? null));

            if ($label !== null) {
                $labels[] = $label;
            }
        }

        if ($labels === [] && ($image || $audio)) {
            $labels[] = $audio ? 'Образец голоса. Провайдер не указал файл.' : 'Изображение. Провайдер не указал файл.';
        }

        return $labels;
    }

    private static function label(string $type, mixed $name, mixed $id): string
    {
        return $type . (is_string($name) && $name !== '' ? ' «' . $name . '»' : '') . (is_int($id) ? ' №' . $id : '');
    }
}
