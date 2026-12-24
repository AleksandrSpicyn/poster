<?php

declare(strict_types=1);

namespace App\Actions\Production;

use App\Actions\Shots\PrepareShotGenerationInputSubAction;
use App\Classes\Story\TakeSelection;
use App\Data\Episodes\AssemblyManifestData;
use App\Data\Episodes\AssemblyShotData;
use App\Enums\AssemblyStatus;
use App\Enums\GenerationOperationStage;
use App\Enums\GenerationOperationStatus;
use App\Enums\ProductionStage;
use App\Enums\ProductionStatus;
use App\Enums\TransitionMode;
use App\Jobs\BuildEpisodeAssemblyJob;
use App\Jobs\SubmitShotGenerationJob;
use App\Models\GenerationOperation;
use App\Models\ProductionRun;
use App\Models\Scene;
use App\Models\User;
use App\Tasks\Episodes\SaveEpisodeAssembly;
use App\Tasks\Production\UpdateProductionRun;
use App\Tasks\Shots\AssertShotGenerationContext;
use App\Tasks\Shots\CreateShotGeneration;
use App\Tasks\Shots\InspectTakeMedia;
use Illuminate\Support\Facades\DB;
use RuntimeException;

readonly class ProduceSeriesMediaSubAction
{
    public function __construct(
        private UpdateProductionRun $update,
        private AssertShotGenerationContext $shotContext,
        private PrepareShotGenerationInputSubAction $shotInput,
        private CreateShotGeneration $createTake,
        private SaveEpisodeAssembly $saveAssembly,
        private InspectTakeMedia $media,
    ) {}

    public function run(ProductionRun $run, User $actor): void
    {
        $episode = $run->episode ?? throw new RuntimeException('The production episode is unavailable.');
        $revision = $episode->currentRevision ?? throw new RuntimeException('The production screenplay is unavailable.');
        $shots = $revision->scenes->flatMap(fn(Scene $scene) => $scene->shots)->values();
        $accepted = $episode->acceptedAssembly;
        $chosen = $accepted?->episode_revision_id === $revision->id ? array_column($accepted->selection(), null, 'shot_id') : [];
        $selections = [];
        $previousPromptId = null;

        foreach ($shots as $shot) {
            $latest = $shot->prompts->sortByDesc('take_number')->first();

            if ($latest !== null && $latest->operations->contains(fn(GenerationOperation $operation): bool => $operation->status === GenerationOperationStatus::SUBMISSION_UNKNOWN)) {
                $this->update->run($run, ProductionStatus::NEEDS_ATTENTION, message: 'A generation result is unknown. Resolve the existing provider request before another paid submission.');

                return;
            }

            $takes = $shot->prompts->where('project_id', $run->project_id)->where('generated', true);
            $clip = $chosen[$shot->id] ?? null;
            $ready = $clip !== null ? $takes->firstWhere('id', $clip['prompt_id']) : TakeSelection::preferred($takes)->sortByDesc('take_number')->first();

            if ($clip === null && $ready?->humanReview !== null && ! $this->media->matchesReview($ready, $ready->humanReview)) {
                $this->update->run($run, ProductionStatus::NEEDS_ATTENTION, message: 'Не удалось сверить видео принятого дубля. Проверьте исходный файл.');

                return;
            }

            if ($ready !== null) {
                $selections[] = new AssemblyShotData($ready->id, $clip['trim_start_ms'] ?? 0, $clip['trim_end_ms'] ?? $shot->duration_ms, $clip['dialogue_offset_ms'] ?? 0);
                $previousPromptId = $ready->id;

                continue;
            }

            if ($latest?->generated) {
                $this->update->run($run, ProductionStatus::NEEDS_ATTENTION, message: ($shot->title ?: 'План ' . $shot->position) . ' — для монтажа нужен другой дубль или пригодный фрагмент.');

                return;
            }

            if ($latest !== null) {
                $blocked = $latest->operations->contains(fn(GenerationOperation $operation): bool => in_array($operation->status, [
                    GenerationOperationStatus::FAILED,
                    GenerationOperationStatus::CANCELLED,
                    GenerationOperationStatus::ABANDONED,
                ], true));
                $this->update->run(
                    $run,
                    $blocked ? ProductionStatus::NEEDS_ATTENTION : ProductionStatus::WAITING,
                    message: $blocked ? 'A shot stopped or failed. Review the existing take before requesting another generation.' : null,
                );

                return;
            }

            $shot = $this->shotContext->run($shot);
            $source = $shot->transition_mode === TransitionMode::NEW_SCENE || $shot->source_assembly_id !== null ? null : ($shot->source_prompt_id ?? $previousPromptId);
            $snapshot = $this->shotInput->run($shot, $actor, $source);
            $take = $this->createTake->run($shot, $snapshot, 'production-' . $run->id . '-shot-' . $shot->id, false, $run);
            $operation = $take->generationOperations->first(fn(GenerationOperation $operation): bool => $operation->stage === GenerationOperationStage::IMAGE && $operation->status === GenerationOperationStatus::PLANNED);

            if ($operation !== null) {
                SubmitShotGenerationJob::dispatch($operation->id)->afterCommit();
            }

            $this->update->run($run, ProductionStatus::WAITING);

            return;
        }

        DB::transaction(function () use ($revision, $selections, $run): void {
            $assembly = $this->saveAssembly->run($revision, new AssemblyManifestData($selections));
            $this->update->run($run, ProductionStatus::WAITING, ProductionStage::MONTAGE, attributes: ['episode_assembly_id' => $assembly->id]);

            if ($assembly->status === AssemblyStatus::QUEUED) {
                BuildEpisodeAssemblyJob::dispatch($assembly->id)->afterCommit();
            }
        });
    }
}
