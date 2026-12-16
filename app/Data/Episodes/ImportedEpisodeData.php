<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

final class ImportedEpisodeData extends Data
{
    /** @param list<string> $tags
     * @param list<string> $parts
     */
    public function __construct(
        #[Min(1)] public int $number,
        #[Max(90)] public string $title,
        #[Max(1000)] public string $caption,
        #[Min(1)] public int $duration_ms,
        public string $source,
        public array $tags,
        #[Min(1), Max(20)] public array $parts,
    ) {}
}
