<?php

declare(strict_types=1);

namespace App\Classes\Story;

use App\Enums\TakeReviewDecision;
use App\Models\Prompt;
use Illuminate\Support\Collection;

final class TakeSelection
{
    /**
     * @param Collection<int, Prompt> $ready
     * @return Collection<int, Prompt>
     */
    public static function preferred(Collection $ready): Collection
    {
        $accepted = $ready->filter(fn(Prompt $take): bool => $take->humanReview?->decision === TakeReviewDecision::ACCEPTED);

        return $accepted->isNotEmpty() ? $accepted : $ready->filter(fn(Prompt $take): bool => $take->humanReview === null);
    }
}
