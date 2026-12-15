<?php

declare(strict_types=1);

namespace App\Actions\Shots;

use App\Enums\VideoProvider;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Models\Prompt;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use App\Tasks\Shots\ApproveOpeningFrame;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

readonly class ApproveOpeningFrameAction
{
    public function __construct(private ApproveOpeningFrame $approve, private SubmitDevelopmentVideoAction $development) {}

    public function run(Series $series, Shot $shot, Prompt $take, GenerationOperation $operation, User $owner, ?int $assetId): void
    {
        if (data_get($operation->request_snapshot, 'video.provider') === VideoProvider::LOOPLING->value) {
            if (! $this->development->allows($series->project_id, $series->id, $owner->id)) {
                throw ValidationException::withMessages(['approval' => 'Для этой операции требуется согласование бюджета.']);
            }

            $this->development->run($shot, $series->project_id, $series->id, $operation->id, $assetId);

            return;
        }

        DB::transaction(function () use ($series, $take, $operation, $assetId): void {
            $next = $this->approve->run($series, $take, $operation->id, $assetId);

            if ($next instanceof GenerationOperation) {
                SubmitShotGenerationJob::dispatch($next->id)->afterCommit();
            }
        });
    }
}
