<?php

declare(strict_types=1);

namespace App\Data\Episodes;

use App\Enums\VideoModel;
use App\Enums\VideoResolution;
use App\Support\DistinctModelIdRule;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

class ShotDirectionData extends Data
{
    /**
     * @param list<int>|null $visible_character_ids
     * @param list<int> $reference_ids
     * @param list<int> $video_only_reference_ids
     * @param list<ShotReferenceRequirementData> $reference_requirements
     * @param list<ShotStateFactData> $state_before
     * @param list<ShotStateFactData> $state_after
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
        #[DataCollectionOf(ShotStateFactData::class), Max(40)] public array $state_before = [],
        #[DataCollectionOf(ShotStateFactData::class), Max(40)] public array $state_after = [],
        #[DataCollectionOf(ShotReferenceRequirementData::class), Max(10)] public array $reference_requirements = [],
        #[Min(1)] public ?int $dialogue_track_asset_id = null,
        #[Min(1)] public ?int $last_frame_asset_id = null,
        public ?VideoModel $video_model = null,
        public ?VideoResolution $video_resolution = null,
        #[Max(1500)] public ?string $dramatic_purpose = null,
        #[Max(3000)] public ?string $constraints = null,
        public ?IntermediateFrameData $intermediate_frame = null,
        #[Min(1), Max(1000)] public ?string $location = null,
        #[Min(1), Max(255)] public ?string $time = null,
        #[Max(1500)] public ?string $reflection = null,
        public ?bool $continuous_take = null,
        #[Min(1)] public ?string $video_prompt = null,
    ) {}

    /** @return array<string, DistinctModelIdRule|list<string>> */
    public static function rules(): array
    {
        return ['reference_ids' => ['sometimes', 'array', 'max:10'], 'video_only_reference_ids' => ['sometimes', 'array', 'max:10'], 'visible_character_ids.*' => new DistinctModelIdRule(), 'reference_ids.*' => new DistinctModelIdRule(), 'video_only_reference_ids.*' => new DistinctModelIdRule()];
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->toArray();

        foreach (['state_before', 'state_after', 'reference_requirements'] as $key) {
            if ($data[$key] === []) {
                unset($data[$key]);
            }
        }

        foreach (['dialogue_track_asset_id', 'last_frame_asset_id', 'video_model', 'video_resolution', 'dramatic_purpose', 'constraints', 'intermediate_frame', 'location', 'time', 'reflection', 'continuous_take', 'video_prompt'] as $key) {
            if ($data[$key] === null) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    public function validateIntermediateFrame(int $durationMs): void
    {
        $frame = $this->intermediate_frame;

        if ($frame instanceof IntermediateFrameData && ($frame->time_ms < 1 || $frame->time_ms >= $durationMs)) {
            throw ValidationException::withMessages(['intermediate_frame' => 'Укажите момент промежуточного кадра между началом и концом плана.']);
        }
    }

    public function validateVideoOnlyReferences(): void
    {
        if ($this->video_only_reference_ids !== [] && (! $this->use_video_references || trim((string) $this->opening_frame) === '' || array_diff($this->video_only_reference_ids, $this->reference_ids) !== [])) {
            throw ValidationException::withMessages(['references' => 'Для вложений только в видео выберите референсы, включите передачу в видео и опишите первый кадр.']);
        }
    }
}
