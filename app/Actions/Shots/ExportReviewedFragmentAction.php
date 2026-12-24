<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Enums\TakeReviewDecision;
use App\Models\Prompt;
use App\Models\TakeReview;
use App\Models\User;
use App\Repositories\PromptRepository;
use App\Repositories\TakeReviewRepository;
use App\Tasks\Shots\ExportReviewedFragment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final readonly class ExportReviewedFragmentAction
{
    public function __construct(private PromptRepository $prompts, private TakeReviewRepository $reviews, private ExportReviewedFragment $export) {}

    public function run(Prompt $take, int $version, ?int $index, User $owner): Media
    {
        return DB::transaction(function () use ($take, $version, $index, $owner): Media {
            $take = $this->prompts->findLockedOrFail($take->id);
            $review = $this->reviews->humanVersion($take->id, $version, $owner->id);

            if (! $review instanceof TakeReview || $review->decision !== TakeReviewDecision::PARTIAL) {
                throw ValidationException::withMessages(['review' => 'Выберите частично принятый владельцем дубль.']);
            }

            return $this->export->run($take, $review, $index);
        });
    }
}
