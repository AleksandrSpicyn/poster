<?php

declare(strict_types=1);

namespace App\Data\Shots;

use App\Classes\Story\Snapshot;
use App\Models\EpisodeAssembly;
use App\Models\EpisodeRevision;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Shot;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ListType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class PreparationCostReportData extends Data
{
    /** @param list<PreparationCostLineData> $lines */
    public function __construct(
        #[Regex('/\A[a-f0-9]{64}\z/')] public string $cohort_hash,
        #[Max(180)] public string $report_reference,
        #[Present, ListType, Max(1000), DataCollectionOf(PreparationCostLineData::class)] public array $lines,
    ) {}

    public static function cohortHash(EpisodeRevision $revision): string
    {
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots)->sortBy('id');
        $takes = $shots->flatMap(fn(Shot $shot) => $shot->prompts)->sortBy('id');

        return Snapshot::hash(['revision' => $revision->id, 'context' => $revision->context_hash, 'shots' => $shots->pluck('id')->values()->all(),
            'assemblies' => $revision->assemblies->sortBy('id')->map(fn(EpisodeAssembly $assembly): array => [$assembly->id, $assembly->manifest_hash, $assembly->status->value])->values()->all(),
            'takes' => $takes->map(fn(Prompt $take): array => [$take->id, $take->input_hash, $take->humanReview?->version,
                $take->generationOperations->sortBy('id')->map(fn(GenerationOperation $op): array => [$op->id, $op->stage->value, $op->status->value])->values()->all()])->values()->all()]);
    }

    /** @return array{cohort_hash:string,report_reference:string,lines:list<array{receipt_line:string,currency:string,amount_e8:int}>} */
    public function snapshot(): array
    {
        $lines = collect($this->lines)->sortBy('receipt_line', SORT_STRING);

        if ($lines->pluck('receipt_line')->duplicatesStrict()->isNotEmpty()) {
            throw ValidationException::withMessages(['receipt_line' => 'Строка квитанции повторяется.']);
        }

        return ['cohort_hash' => $this->cohort_hash, 'report_reference' => $this->report_reference,
            'lines' => array_values($lines->map(fn(PreparationCostLineData $line): array => [
                'receipt_line' => $line->receipt_line, 'amount_e8' => $line->amount_e8, 'currency' => $line->currency,
            ])->all())];
    }
}
