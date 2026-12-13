<?php

declare(strict_types=1);

namespace App\Classes\Generators\VideoGenerator\Seedance;

use App\Data\VideoGenerationRequestData;
use InvalidArgumentException;

final class ReferenceImage
{
    public const string REJECTED = 'Ранее отклонённое изображение. Замените референс или стартовый кадр.';

    /**
     * @param list<string> $indexes
     * @return list<string>
     */
    public static function rejectedHashes(VideoGenerationRequestData $request, array $indexes): array
    {
        $images = $request->firstFrameUrl === null ? $request->referenceImageUrls : [$request->firstFrameUrl, $request->lastFrameUrl];
        $rejected = [];

        foreach ($indexes as $index) {
            // The text occupies content[0]; images precede audio in the Seedance request.
            $url = $images[(int) $index - 1] ?? null;

            if (is_string($url) && str_starts_with($url, 'data:image/')) {
                $bytes = base64_decode(substr($url, (int) strpos($url, ',') + 1), true);

                if ($bytes !== false) {
                    $rejected[] = hash('sha256', $bytes);
                }
            }
        }

        return array_values(array_unique($rejected));
    }

    public static function mime(string $path): string
    {
        return self::supportedMime($path) ?? throw new InvalidArgumentException('Нужно изображение JPEG, PNG или WebP площадью от 90 000 пикселей и размером меньше 30 МБ.');
    }

    public static function supportedMime(string $path): ?string
    {
        $size = is_file($path) ? filesize($path) : false;
        $image = $size && $size < 30_000_000 ? @getimagesize($path) : false;

        if ($image === false || $image[0] * $image[1] < 90_000 || ! in_array($image['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }

        return $image['mime'];
    }
}
