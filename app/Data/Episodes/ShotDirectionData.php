<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use App\Support\DistinctModelIdRule;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

class ShotDirectionData extends Data
{
    /**
     * @param list<int>|null $visible_character_ids
     * @param list<int> $reference_ids
     * @param list<int> $video_only_reference_ids
     * @param list<ShotCueData> $cues
     */
    public function __construct(
        #[Max(10)] public ?array $visible_character_ids = null,
        #[Max(10)] public array $reference_ids = [],
        #[DataCollectionOf(ShotCueData::class), Max(20)] public array $cues = [],
        public bool $review_frame = false,
        #[Max(3000)] public ?string $notes = null,
        public bool $use_video_references = false,
        #[Max(3000)] public ?string $opening_frame = null,
        #[Max(10)] public array $video_only_reference_ids = [],
    ) {}

    /** @return array<string, DistinctModelIdRule|list<string>> */
    public static function rules(): array
    {
        return ['reference_ids' => ['sometimes', 'array', 'max:10'], 'visible_character_ids.*' => new DistinctModelIdRule(), 'reference_ids.*' => new DistinctModelIdRule(), 'video_only_reference_ids.*' => new DistinctModelIdRule()];
    }

    public function validateVideoOnlyReferences(): void
    {
        if ($this->video_only_reference_ids !== [] && (! $this->use_video_references || trim((string) $this->opening_frame) === '' || array_diff($this->video_only_reference_ids, $this->reference_ids) !== [])) {
            throw ValidationException::withMessages(['references' => 'Для вложений только в видео выберите референсы, включите передачу в видео и опишите первый кадр.']);
        }
    }
}
