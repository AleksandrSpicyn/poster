<?php

declare(strict_types=1);

namespace App\Data\Shots;

use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ListType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class TakeTranscriptData extends Data
{
    /** @param list<RecognizedWordData> $words */
    public function __construct(
        #[Regex('/\A[a-f0-9]{64}\z/')] public string $media_sha256,
        #[Present, ListType, Max(2048), DataCollectionOf(RecognizedWordData::class)] public array $words,
        public bool $gaps_rechecked = false,
    ) {}

    public function assertMatches(string $mediaSha256, int $durationMs): void
    {
        if ($this->media_sha256 !== $mediaSha256) {
            throw ValidationException::withMessages(['transcript.media_sha256' => 'Расшифровка относится к другому видеофайлу.']);
        }

        $previousEnd = 0;

        foreach ($this->words as $index => $word) {
            if ($word->start_ms < $previousEnd || $word->end_ms <= $word->start_ms || $word->end_ms > $durationMs) {
                throw ValidationException::withMessages(["transcript.words.$index" => 'Слова должны идти последовательно в пределах видеодорожки.']);
            }
            $previousEnd = $word->end_ms;
        }
    }
}
