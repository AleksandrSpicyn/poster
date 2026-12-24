<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Media\ReadableMediaFile;
use App\Classes\Story\TakeSelection;
use App\Data\Shots\PinnedReferenceData;
use App\Data\Shots\ShotContinuationData;
use App\Enums\AssemblyStatus;
use App\Enums\AssetUsageRights;
use App\Enums\SeriesOutputMode;
use App\Enums\TransitionMode;
use App\Models\EpisodeAssembly;
use App\Models\Prompt;
use App\Models\Scene;
use App\Models\Shot;
use App\Repositories\EpisodeAssemblyRepository;
use App\Repositories\PromptRepository;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class PrepareShotContinuation
{
    public function __construct(private PromptRepository $prompts, private EpisodeAssemblyRepository $assemblies, private ReadableMediaFile $files) {}

    public function run(Shot $shot, ?int $sourcePromptId): ShotContinuationData
    {
        $scene = $shot->scene ?? throw new RuntimeException('Shot scene is missing.');
        $revision = $scene->episodeRevision ?? throw new RuntimeException('Shot screenplay is missing.');
        $episode = $revision->episode ?? throw new RuntimeException('Shot episode is missing.');
        $series = $episode->series ?? throw new RuntimeException('Shot series is missing.');
        $sourceMediaId = null;
        $lastFrame = null;
        $trimEndMs = null;
        $sourceChecksum = null;
        $selectedReview = null;
        $locationWarning = null;

        if ($sourcePromptId !== null && $shot->transition_mode === TransitionMode::NEW_SCENE) {
            throw ValidationException::withMessages(['source_prompt_id' => 'Для новой сцены источник продолжения не используется.']);
        }

        $sourcePromptId ??= $shot->source_prompt_id;
        $sourceAssemblyId = $shot->source_assembly_id ?? $revision->source_assembly_id;

        $accepted = $episode->accepted_assembly_id !== null && $shot->transition_mode !== TransitionMode::NEW_SCENE
            ? $this->assemblies->forContinuation($episode->accepted_assembly_id) : null;
        $selection = $accepted?->episode_revision_id === $revision->id && $accepted->status === AssemblyStatus::ACCEPTED
            ? array_column($accepted->selection(), null, 'shot_id') : [];

        if ($sourcePromptId === null && $shot->source_assembly_id === null && $shot->transition_mode !== TransitionMode::NEW_SCENE) {
            $previous = $scene->shots->where('position', '<', $shot->position)->sortByDesc('position')->first();

            if ($previous !== null) {
                $sourceAssemblyId = null;
                $sourcePromptId = $selection[$previous->id]['prompt_id'] ?? null;

                if ($sourcePromptId === null) {
                    $candidate = $this->automaticSource($previous, $series->project_id);
                    $sourcePromptId = $candidate?->id;
                    $selectedReview = $candidate?->humanReview;
                }

                if ($sourcePromptId !== null && $shot->transition_mode === TransitionMode::NEW_SHOT) {
                    $locationWarning = $this->locationWarning($scene, $previous, $shot);
                }
            }
        }

        if ($shot->transition_mode !== TransitionMode::NEW_SCENE) {
            $media = null;

            if ($sourcePromptId !== null) {
                $source = $this->prompts->forContinuation($sourcePromptId, $series->project_id, $episode->id)
                    ?? throw ValidationException::withMessages(['source_prompt_id' => 'Выберите готовый дубль из предыдущих планов этой серии.']);
                $sourceShot = $source->shot;
                $sourceScene = $sourceShot?->scene;

                if (! $source->generated || $source->project_id !== $series->project_id || $sourceShot === null || $sourceScene === null
                    || $sourceScene->episodeRevision?->episode_id !== $episode->id
                    || $sourceScene->position > $scene->position
                    || ($sourceScene->position === $scene->position && $sourceShot->position >= $shot->position)) {
                    throw ValidationException::withMessages(['source_prompt_id' => 'Выберите готовый дубль из предыдущих планов этой серии.']);
                }

                if ($shot->transition_mode === TransitionMode::CONTINUE_SCENE && $sourceScene->id !== $scene->id && $sourceScene->is_closed) {
                    throw ValidationException::withMessages(['source_prompt_id' => 'The preceding scene is closed. Use a new scene or revise its closure explicitly.']);
                }

                $clip = $selection[$sourceShot->id] ?? null;

                if ($clip !== null && $clip['prompt_id'] === $sourcePromptId && $clip['trim_end_ms'] < $sourceShot->duration_ms && ($shot->source_anchor['time_ms'] ?? 0) === 0) {
                    $trimEndMs = $clip['trim_end_ms'];
                }

                $media = $source->getFirstMedia(Prompt::SHOT_VIDEO);
                $native = $source->getFirstMedia(Prompt::SHOT_LAST_FRAME);

                if ($media instanceof Media && $native instanceof Media && $trimEndMs === null && ($shot->source_anchor['time_ms'] ?? 0) === 0) {
                    $checksum = $native->getCustomProperty('checksum');

                    if (AssetUsageRights::prohibitsUse($native->getCustomProperty('rights'))) {
                        throw ValidationException::withMessages(['rights' => 'Использование исходного кадра ограничено.']);
                    }

                    if (! is_string($checksum) || $this->checksum($native) !== $checksum) {
                        throw ValidationException::withMessages(['source' => 'Финальный кадр исходного дубля изменился.']);
                    }

                    $lastFrame = new PinnedReferenceData($native->id, $checksum);
                }
            } elseif ($sourceAssemblyId !== null) {
                $source = $this->assemblies->forContinuation($sourceAssemblyId);

                if ($source->status !== AssemblyStatus::ACCEPTED || $source->id !== $revision->source_assembly_id
                    || $source->episodeRevision?->episode?->series_id !== $series->id) {
                    throw ValidationException::withMessages(['source_assembly_id' => 'Select the accepted predecessor assembly pinned by this screenplay.']);
                }

                if ($shot->transition_mode === TransitionMode::CONTINUE_SCENE && ($source->continuity_snapshot['scene_closed'] ?? null) === true
                    && (data_get($revision->context_snapshot, 'cycle.part.transition_mode') !== TransitionMode::CONTINUE_SCENE->value || $series->output_mode !== SeriesOutputMode::SINGLE_VIDEO)) {
                    throw ValidationException::withMessages(['source_assembly_id' => 'The accepted preceding scene is closed. Start a new scene.']);
                }

                $media = $source->getFirstMedia(EpisodeAssembly::VIDEO);
            }

            if ($shot->transition_mode === TransitionMode::CONTINUE_SCENE && ! $media instanceof Media) {
                throw ValidationException::withMessages(['source_prompt_id' => 'Для продолжения нужен готовый дубль. Создайте его в предыдущем плане или выберите источник в настройках генерации.']);
            }

            if ($media instanceof Media) {
                if (AssetUsageRights::prohibitsUse($media->getCustomProperty('rights'))) {
                    throw ValidationException::withMessages(['rights' => 'Использование исходного видео ограничено.']);
                }

                $sourceMediaId = $media->id;
                $sourceChecksum = $this->checksum($media);

                if ($selectedReview !== null && ($selectedReview->media_id !== $media->id || $selectedReview->media_sha256 !== $sourceChecksum)) {
                    throw ValidationException::withMessages(['source_prompt_id' => 'Видео принятого дубля изменилось. Выберите источник в настройках генерации.']);
                }

                $recorded = $media->getCustomProperty('checksum');

                if ($recorded !== null && $sourceChecksum !== $recorded) {
                    throw ValidationException::withMessages(['source' => 'Исходный файл продолжения изменился.']);
                }

                if ($sourceChecksum === false) {
                    throw ValidationException::withMessages(['source' => 'The continuation source file is missing.']);
                }
            }
        }

        return new ShotContinuationData($sourceMediaId, $sourceChecksum, $sourcePromptId, $sourceAssemblyId, $lastFrame, $trimEndMs, $sourceMediaId === null ? null : $locationWarning);
    }

    private function automaticSource(Shot $previous, int $projectId): ?Prompt
    {
        $candidates = TakeSelection::preferred($this->prompts->readyContinuationTakes($previous, $projectId));

        if ($candidates->count() > 1) {
            throw ValidationException::withMessages(['source_prompt_id' => 'Подходят несколько дублей. В настройках генерации выберите, откуда начать.']);
        }

        return $candidates->first();
    }

    private function checksum(Media $media): string|false
    {
        if (! in_array($media->disk, ['local', 's3'], true)) {
            return false;
        }

        try {
            return $this->files->checksum($media);
        } catch (RuntimeException) {
            return false;
        }
    }

    private function locationWarning(Scene $scene, Shot $previous, Shot $current): ?string
    {
        $from = $scene->settingFor($previous->direction())['location'] ?? null;
        $to = $scene->settingFor($current->direction())['location'] ?? null;

        if (! is_string($from) || ! is_string($to) || trim($from) === '' || trim($to) === '' || mb_strtolower(trim($from)) === mb_strtolower(trim($to))) {
            return null;
        }

        return "К плану в локации «{$to}» автоматически прикреплён кадр из «{$from}». Проверьте, нужен ли он для нового ракурса. Для смены места без кадра продолжения выберите new_scene.";
    }
}
