<?php

declare(strict_types=1);

namespace App\Tasks\Shots;

use App\Classes\Generators\VideoGenerator\Seedance\Enums\Model;
use App\Classes\Generators\VideoGenerator\Seedance\ReferenceImage;
use App\Classes\Generators\VoiceSample;
use App\Classes\Media\ReadableMediaFile;
use App\Data\Episodes\DialogueLineData;
use App\Data\Episodes\IntermediateFrameData;
use App\Data\Episodes\ShotCueData;
use App\Data\Episodes\ShotDirectionData;
use App\Data\Shots\PinnedCharacterData;
use App\Data\Shots\PinnedReferenceData;
use App\Data\Shots\PinnedVoiceSampleData;
use App\Data\Shots\ShotContinuationData;
use App\Data\Shots\ShotVideoSettingsData;
use App\Enums\AssetUsageRights;
use App\Enums\SeriesAudioMode;
use App\Enums\ShotCueKind;
use App\Enums\TransitionMode;
use App\Enums\VideoModel;
use App\Models\Series;
use App\Models\Shot;
use App\Models\User;
use App\Repositories\GenerationOperationRepository;
use App\Repositories\MediaRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

readonly class PrepareShotGenerationInput
{
    public function __construct(private MediaRepository $media, private GenerationOperationRepository $operations, private ReadableMediaFile $files) {}

    /**
     * @param list<PinnedCharacterData> $characters
     * @return array<string, mixed>
     */
    public function run(Shot $shot, ?User $actor, ShotVideoSettingsData $settings, array $characters, ShotContinuationData $continuation): array
    {
        $scene = $shot->scene ?? throw new RuntimeException('Shot scene is missing.');
        $revision = $scene->episodeRevision ?? throw new RuntimeException('Shot screenplay is missing.');
        $episode = $revision->episode ?? throw new RuntimeException('Shot episode is missing.');
        $series = $episode->series ?? throw new RuntimeException('Shot series is missing.');
        $duration = $settings->duration;
        $audioMode = $settings->audioMode;
        $hasDialogue = $shot->dialogue !== [];
        $sourceMediaId = $continuation->sourceMediaId;
        $sourceChecksum = $continuation->sourceChecksum;
        $sourcePromptId = $continuation->sourcePromptId;
        $sourceAssemblyId = $continuation->sourceAssemblyId;

        $direction = $shot->direction();
        $direction?->validateVideoOnlyReferences();
        $direction?->validateIntermediateFrame($shot->duration_ms);
        $intermediate = $direction?->intermediate_frame;
        $useVideoReferences = $intermediate instanceof IntermediateFrameData || ($direction->use_video_references ?? false);
        $visible = $direction?->visible_character_ids;
        $visualCast = $visible === null ? collect($characters) : collect($characters)->whereIn('character_id', $visible);
        $primaryReferences = $visualCast->map(fn(PinnedCharacterData $character): int => $character->references[0]->media_id)->all();
        $secondaryReferences = $visualCast->flatMap(fn(PinnedCharacterData $character): array => array_slice($character->references, 1))
            ->map(fn(PinnedReferenceData $reference): int => $reference->media_id)->all();

        $sourceReferencePosition = $sourceMediaId !== null && $shot->transition_mode === TransitionMode::NEW_SHOT ? count($primaryReferences) : null;
        $availableReferences = $sourceReferencePosition === null ? 10 : 9;

        if (($direction->reference_ids ?? []) === [] && count($primaryReferences) > $availableReferences) {
            throw ValidationException::withMessages(['characters' => 'A continuity reference leaves room for at most nine character identities.']);
        }

        $referenceMediaIds = [...$primaryReferences, ...array_slice($secondaryReferences, 0, $availableReferences - count($primaryReferences))];
        $selected = $direction->reference_ids ?? [];
        $rejected = $useVideoReferences ? $this->operations->rejectedImageHashes($series->id, $settings->capabilities->model) : [];

        if ($direction?->use_video_references && ($visible !== null || $selected === [])) {
            $successful = $this->operations->successfulReferenceHashes($series->id, $settings->capabilities->model);
            $candidates = $this->media->byIds([...$primaryReferences, ...$secondaryReferences]);

            foreach ($visualCast as $member) {
                if (array_intersect($selected, array_column($member->references, 'media_id')) === []) {
                    $portrait = collect($member->references)
                        ->reject(fn(PinnedReferenceData $ref): bool => in_array($ref->sha256, $rejected, true))
                        ->sortByDesc(fn(PinnedReferenceData $ref): bool => in_array($ref->sha256, $successful, true))
                        ->first(function (PinnedReferenceData $ref) use ($candidates): bool {
                            $media = $candidates->get($ref->media_id);

                            return $media !== null && in_array($media->disk, ['local', 's3'], true) && $this->supportedMime($media) !== null;
                        });

                    if ($portrait === null) {
                        throw ValidationException::withMessages(['references' => 'Для персонажа ' . $member->name . ' нужен новый утверждённый референс.']);
                    }

                    $selected[] = $portrait->media_id;
                }
            }
        }

        $openingSelection = $selected;
        $videoIds = $direction?->use_video_references ? $selected : [];

        if ($intermediate instanceof IntermediateFrameData && ! in_array($intermediate->media_id, $videoIds, true)) {
            $videoIds[] = $intermediate->media_id;
        }

        if ($intermediate instanceof IntermediateFrameData && ! in_array($intermediate->media_id, $selected, true)) {
            $selected[] = $intermediate->media_id;
        }

        $videoReferences = [];

        if ($useVideoReferences && ($videoIds === [] || count($videoIds) + 1 > $settings->capabilities->maxReferenceImages)) {
            throw ValidationException::withMessages(['references' => 'Выберите референсы в пределах лимита видеомодели, учитывая стартовый кадр.']);
        }

        $assetIds = [...array_filter([$direction?->last_frame_asset_id, $direction?->dialogue_track_asset_id]), ...$selected, ...array_filter(array_map(static fn(ShotCueData $cue): ?int => $cue->asset_id, $direction->cues ?? []))];
        $assets = [];

        if ($assetIds !== []) {
            foreach ($series->getMedia(Series::ASSETS)->whereIn('id', $assetIds) as $asset) {
                if (! str_starts_with($asset->mime_type ?? '', 'image/') && $asset->getCustomProperty('kind') !== 'sound') {
                    throw ValidationException::withMessages(['references' => 'Для постановки кадра доступны изображения и звук.']);
                }

                $checksum = $asset->getCustomProperty('checksum');

                if (! is_string($checksum) || ! $this->matchesChecksum($asset, $checksum)) {
                    throw ValidationException::withMessages(['references' => 'Файл материала изменился.']);
                }

                $assets[$asset->id] = ['kind' => $asset->getCustomProperty('kind'), 'label' => $asset->name, 'checksum' => $checksum];
            }

            foreach ($direction->cues ?? [] as $cue) {
                if ($cue->asset_id !== null && ($assets[$cue->asset_id]['kind'] ?? null) !== $cue->kind->value) {
                    throw ValidationException::withMessages(['cues' => 'Выберите звук или готовую вставку этого сериала.']);
                }
            }
        }

        if ($selected !== []) {
            $allowedImages = [...$primaryReferences, ...$secondaryReferences, ...array_keys(array_filter($assets, static fn(array $asset): bool => in_array($asset['kind'], ['location','ensemble','prop','wardrobe','insert'], true)))];

            if (array_diff($selected, $allowedImages) !== [] || count($openingSelection) > $availableReferences || ($shot->transition_mode === TransitionMode::CONTINUE_SCENE && ! $useVideoReferences)) {
                throw ValidationException::withMessages(['references' => 'Проверьте выбранные изображения, лимит вложений и режим нового ракурса.']);
            }

            if ($useVideoReferences) {
                $pins = [];

                foreach ($visualCast as $person) {
                    foreach ($person->references as $ref) {
                        $pins[$ref->media_id] = ['media_id' => $ref->media_id, 'revision_id' => $person->id, 'sha256' => $ref->sha256, 'label' => $person->name];
                    }
                }

                $records = $this->media->byIds($videoIds);

                foreach ($videoIds as $id) {
                    $record = $records->get($id);

                    if ($record === null || ! in_array($record->disk, ['local', 's3'], true)) {
                        throw ValidationException::withMessages(['references' => 'Изображение недоступно.']);
                    }

                    try {
                        $this->files->withPath($record, ReferenceImage::mime(...), 30_000_000);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['references' => $exception->getMessage()]);
                    } catch (RuntimeException) {
                        throw ValidationException::withMessages(['references' => 'Изображение недоступно.']);
                    }

                    $pin = $pins[$id] ?? ['media_id' => $id, 'sha256' => $assets[$id]['checksum'], 'label' => $assets[$id]['label']];

                    if (in_array($pin['sha256'], $rejected, true)) {
                        throw ValidationException::withMessages(['references' => 'Видеомодель ранее отклонила изображение ' . $pin['label'] . '. Выберите другой файл.']);
                    }

                    $videoReferences[] = $pin;
                }
            }

            if ($openingSelection !== []) {
                $referenceMediaIds = $openingSelection;
                $sourceReferencePosition = $sourceReferencePosition === null ? null : count($openingSelection);
            }

            if ($intermediate instanceof IntermediateFrameData) {
                $position = array_search($intermediate->media_id, $referenceMediaIds, true);

                if ($position !== false && $sourceReferencePosition !== null && $position < $sourceReferencePosition) {
                    $sourceReferencePosition--;
                }
                $referenceMediaIds = array_values(array_diff($referenceMediaIds, [$intermediate->media_id]));
            }
        }

        $brief = $revision->effectiveSpecification($series->specification);
        $renderBrief = collect($brief)->except(['story_outline', 'video_model', 'video_resolution', 'shot_duration_seconds', 'episode_duration_seconds']);

        if (trim($direction->notes ?? '') !== '' || trim($direction->constraints ?? '') !== '') {
            $renderBrief->forget('narrative_rules');
        }

        $specification = json_encode($renderBrief->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $characterPrompt = json_encode($visualCast->values()->map(fn(PinnedCharacterData $character): array => [
            'id' => $character->id,
            'character_id' => $character->character_id,
            'description' => $character->description,
            'name' => $character->name,
            'appearance' => array_filter($character->appearance, static fn(mixed $value): bool => $value !== null && $value !== ''),
            'voice' => array_filter($character->voice, static fn(mixed $value): bool => $value !== null && $value !== ''),
        ])->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $setting = json_encode($scene->settingFor($direction), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $cameraSettings = $shot->camera;
        unset($cameraSettings['direction']);

        if ($visible !== null) {
            $cameraSettings['visible_character_ids'] = $visible;
        }

        if ($shot->plan_type !== null) {
            $cameraSettings['plan_type'] = $shot->plan_type;
        }

        $camera = json_encode($cameraSettings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $videoCamera = $camera . match ($direction?->continuous_take) {
            true => "\nOne continuous take from the opening frame to the end. Carry the scripted camera and subject motion through every beat without cuts or angle resets.",
            false => "\nCuts are allowed where the staging calls for them.",
            null => '',
        };
        $shotSetting = $setting;
        $sceneNotes = $revision->context_snapshot['scene_notes'] ?? null;

        if (is_string($sceneNotes) && $sceneNotes !== '') {
            $setting .= "\nEpisode continuity notes (episode-relative timing; depict only this shot): " . $sceneNotes;
        }

        $initialState = json_encode($scene->initial_state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $finalState = $shot->position === $scene->shots->max('position')
            ? 'This is the last shot of the scene. Reach this visible state by the end: ' . json_encode($scene->expected_final_state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : 'This is an intermediate shot. Perform only its scripted action; do not skip forward to the scene resolution.';
        $language = $brief['language'] ?? 'en';
        $spokenLanguage = is_string($language) && trim($language) !== '' ? $language : 'en';
        $compactPrompt = in_array($settings->capabilities->model, [Model::V2_5->value, Model::V2_5_FLASH->value, VideoModel::LOOPLING_SEEDANCE_2->value, VideoModel::LOOPLING_FLASH->value, VideoModel::LOOPLING_MAGI->value, VideoModel::LOOPLING_HAPPYWAN->value], true);

        $cast = collect($characters)->keyBy('character_id');
        $scheduledLines = [];
        $timedLineEnds = [];
        $spokenLines = $shot->dialogue;
        $deliveryNotes = [];
        $missingDeliveryLines = [];

        foreach ($shot->dialogue as $index => $entry) {
            $line = DialogueLineData::from($entry);
            $speaker = $cast->get($line->character_id) ?? throw new RuntimeException('Missing dialogue speaker.');
            $number = $index + 1;

            $timed = $line->start_ms !== null && $line->end_ms !== null;

            if ($timed) {
                $timedLineEnds[] = $line->end_ms;
            }

            if ($compactPrompt) {
                $timing = $timed ? $line->start_ms . '–' . $line->end_ms . ' ms ' : '';
                $scheduledLines[] = "Line $number: " . $timing . $speaker->name . ' (' . $spokenLanguage . '): {' . $line->text . '}';
            } else {
                unset($spokenLines[$index]['delivery']);
            }

            if ($direction?->dialogue_track_asset_id !== null) {
                continue;
            }

            $delivery = trim($line->delivery ?? '');

            if ($delivery === '') {
                $missingDeliveryLines[] = $number;
            } else {
                $deliveryNotes[] = "Line $number ($speaker->name): " . $this->deliveryByWordPosition($delivery, $line->text);
            }
        }

        $dialogue = $compactPrompt ? implode("\n", $scheduledLines) : json_encode($spokenLines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $track = null;

        if ($direction?->dialogue_track_asset_id !== null) {
            $id = $direction->dialogue_track_asset_id;
            $record = $series->getMedia(Series::ASSETS)->firstWhere('id', $id);

            if (! $hasDialogue || $audioMode === SeriesAudioMode::SILENT || ($assets[$id]['kind'] ?? null) !== 'sound' || $record === null) {
                throw ValidationException::withMessages(['dialogue_track_asset_id' => 'Выберите запись реплик этого сериала для кадра с диалогом.']);
            }

            try {
                $recordedMs = $this->files->withPath($record, fn(string $path): int => VoiceSample::fromUpload(File::get($path), 'audio/wav', 10)->durationMs, 30_000_000);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['dialogue_track_asset_id' => $exception->validator->errors()->first()]);
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['dialogue_track_asset_id' => 'Запись реплик недоступна.']);
            }

            if ($recordedMs > $shot->duration_ms || $recordedMs < max([0, ...array_column($shot->dialogue, 'end_ms')])) {
                throw ValidationException::withMessages(['dialogue_track_asset_id' => 'Длительность записи должна покрывать реплики и помещаться в план.']);
            }
            $track = ['media_id' => $id, 'sha256' => $assets[$id]['checksum'], 'duration_ms' => $recordedMs];
        }

        $dialogueClock = '';

        if ($track === null && $audioMode === SeriesAudioMode::NATIVE && $timedLineEnds !== []) {
            $dialogueClock = 'Dialogue clock from the first video frame (0 ms). Start speaking on each cue and finish by its end. Play the action and camera movement through the lines.';

            if (count($timedLineEnds) === count($shot->dialogue)) {
                $dialogueClock .= ' Outside the dialogue windows, let the action continue without speech.';
                $lastEnd = max($timedLineEnds);

                if ($lastEnd < $shot->duration_ms) {
                    $dialogueClock .= " Speech ends by {$lastEnd} ms; continue the shot through {$shot->duration_ms} ms.";
                }
            }

            $dialogueClock .= "\nSpoken language: $spokenLanguage. Say each line once, in order, at its cue:\n$dialogue\n";
        }

        $sound = match (true) {
            $track !== null => "Perform the scheduled dialogue with matching lip movements, timing and pauses: $dialogue. The approved dialogue soundtrack will be applied in the edit.",
            $audioMode === SeriesAudioMode::SILENT => 'Completely silent video. No speech, narration, music, singing, sound effects or any other audio.',
            $dialogueClock !== '' => "Use each character's pinned voice blueprint and delivery for the scheduled lines. Keep voices distinct and consistent. Do not narrate the production instructions.",
            $hasDialogue => "Spoken language: $spokenLanguage. Speak each scripted line once at its cue, using each character's pinned voice blueprint and delivery: $dialogue. Keep voices distinct and consistent. Do not narrate the production instructions.",
            default => 'No speech, narration, commentary, singing or intelligible vocals. Use natural ambience and sounds of the actions in this shot. Include music only if explicitly requested for this shot.',
        };

        if ($deliveryNotes !== []) {
            $sound .= "\nVocal delivery for the numbered lines in script order (unspoken acting directions):\n" . implode("\n", $deliveryNotes);
        }

        foreach ($characters as $speaker) {
            if ($visible !== null && ! in_array($speaker->character_id, $visible, true)) {
                $voice = json_encode($speaker->voice, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $sound .= "\nOff-screen speaker {$speaker->name} (character_id {$speaker->character_id}), voice: $voice. Keep this speaker outside the frame.";
            }
        }

        if ($direction instanceof ShotDirectionData) {
            foreach ($direction->cues as $cue) {
                if ($cue->kind === ShotCueKind::SOUND && $cue->asset_id === null) {
                    $sound .= "\nAt {$cue->start_ms}–{$cue->end_ms} ms: {$cue->text}.";
                }
            }
        }

        $slots = [];

        foreach ($videoReferences as $index => $reference) {
            $slots['Image'][$reference['media_id']] = ['number' => $index + 2, 'label' => $reference['label']];
        }

        $sampleDurations = [];
        $voiceDirections = [];

        foreach ($characters as $character) {
            if ($character->voice_sample !== null) {
                $sampleDurations[] = $character->voice_sample->duration_ms;
                $slots['Audio'][$character->character_id] = ['number' => count($sampleDurations), 'label' => $character->name];
                $voiceDirections[] = 'Audio ' . count($sampleDurations) . ' is the voice of ' . $character->name . ' (character_id ' . $character->character_id . ').';
            }
        }

        $authoredVideo = trim($direction->video_prompt ?? '');
        $imageAction = $this->resolveReferences($shot->action, $slots, false);
        $videoAction = $this->resolveReferences($shot->action, $slots, true);
        $imageNotes = $this->resolveReferences($direction->notes ?? '', $slots, false);

        if ($authoredVideo === '' && $direction?->notes !== null) {
            $sound .= "\nShot direction (staging, performance and timing; speak exclusively the scheduled dialogue; text overlays are added in editing): "
                . $this->resolveReferences($direction->notes, $slots, true);
        }

        $seriesVoice = $revision->context_snapshot['series_voice'] ?? null;
        $lead = $revision->context_snapshot['lead_character_id'] ?? null;

        if ($audioMode !== SeriesAudioMode::SILENT && $hasDialogue && is_string($seriesVoice) && $seriesVoice !== '') {
            if ($lead === null) {
                $sound .= "\nSeries voice direction for the scripted lines: $seriesVoice.";
            } elseif (is_int($lead) && in_array($lead, array_column($shot->dialogue, 'character_id'), true)) {
                $sound .= "\nFor character $lead, apply the series voice direction: $seriesVoice. Keep other characters' individual voice blueprints.";
            }
        }

        try {
            $settings->capabilities->audioExcerptDurations($sampleDurations);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['voice' => $exception->getMessage()]);
        }

        if ($voiceDirections !== []) {
            $sound .= "\nUse Image 1 as the opening composition. Use these samples for speaker timbre only. Do not repeat the sample words or background sounds. " . implode(' ', $voiceDirections);
        }

        $style = is_string($brief['visual_style'] ?? null) ? $brief['visual_style'] : '';
        $sceneContext = $compactPrompt
            ? ($shot->position === 1 ? "Scene opening state: $initialState" : 'Use the physical state at the start of this shot.')
            : "Scene objective: {$scene->objective}\nScene opening state: $initialState";
        $imagePrompt = <<<TEXT
Create the opening frame of this scripted shot using the supplied character references.
Series world, style and constraints (not additional events to depict): $specification
Pinned character appearance and voice versions: $characterPrompt
Scene setting: $setting
$sceneContext
Camera: $camera
Shot direction (depict its opening instant only): $imageNotes
Action to start, not its completed outcome: $imageAction
Stage only the first instant of this action with the composition, relationships and tension specified by the shot. If a physical goal or obstacle is scripted, make it readable and leave space for the required movement; do not invent physical obstacles or props for a dialogue-driven or contemplative scene. Do not combine successive beats into one image or show a later result already achieved. A supplied previous-scene frame is the current physical state and takes precedence over the scene opening state when continuing or changing camera.
Use the series visual style, including animation when specified. Keep each referenced character recognisable. Character references define identity, not a requirement to repeat their pose, background or previous activity. Preserve the number and attachment of permanent accessories unless a change is explicitly required at this instant; do not accidentally turn a worn detail into a second loose prop. Include only props and characters needed by this shot, without adding activities from the series premise or personality description. Output one portrait 9:16 frame, with no text, captions, logos or watermark.
TEXT;

        $authoredOpening = trim($direction->opening_frame ?? '');
        $videoOpening = 'Follow the supplied opening composition.';

        if ($authoredOpening !== '') {
            $videoOnly = $direction->video_only_reference_ids ?? [];
            $referenceMediaIds = array_values(array_diff($referenceMediaIds, $videoOnly));
            $sourceReferencePosition = $sourceReferencePosition === null ? null : count($referenceMediaIds);
            $openingSlots = [];
            $referenceLabels = array_column($videoReferences, 'label', 'media_id');
            $openingLabels = [];

            foreach ($referenceMediaIds as $index => $id) {
                $label = 'Image ' . ($index + 1);
                $openingSlots['Image'][$id] = ['number' => $index + 1, 'label' => $label];

                if (isset($referenceLabels[$id])) {
                    $openingLabels[] = $label . ' = ' . $referenceLabels[$id];
                }
            }

            $opening = $this->resolveReferences($authoredOpening, $openingSlots, false);

            if ($compactPrompt && ! str_starts_with($videoAction, $opening)) {
                // Opening-art references and video inputs have different numbering. Image 1 in the video is the composed opening.
                $staging = preg_replace_callback('/@?\bImage ([1-9][0-9]*)\b/i', static function (array $match) use ($referenceMediaIds, $slots): string {
                    $id = $referenceMediaIds[(int) $match[1] - 1] ?? null;
                    $number = $slots['Image'][$id]['number'] ?? null;

                    return $number === null ? 'the supplied opening frame' : '@Image ' . $number;
                }, $opening) ?? throw new RuntimeException('Could not map opening composition references.');
                $videoOpening = 'Starting pose and composition at 0 seconds: ' . $staging;
            }
            $imagePrompt = "Create one vertical 9:16 opening frame. $opening\nSetting: $shotSetting\nVisual style: $style\nUse the supplied references for the specified identities and geography. Leave the frame free of captions and watermarks.";

            if ($openingLabels !== []) {
                $imagePrompt .= "\nOpening reference order: " . implode('; ', $openingLabels) . '.';
            }
        }

        if ($authoredVideo !== '') {
            $staging = $this->resolveReferences($authoredVideo, $slots, true);
            $castNames = $visualCast->pluck('name')->implode(', ');
            $continuity = $direction?->continuous_take === true ? ' One continuous take.' : '';
            $videoPrompt = <<<TEXT
{$dialogueClock}$duration seconds.$continuity Preserve the supplied opening composition and character identities: $castNames.
$staging
$sound
TEXT;
        } elseif ($compactPrompt) {
            if ($authoredOpening !== '' && $videoReferences !== [] && $visible !== null) {
                $speakers = array_column($shot->dialogue, 'character_id');
                $characterPrompt = collect($characters)->map(static function (PinnedCharacterData $person) use ($visible, $speakers): string {
                    if (! in_array($person->character_id, $speakers, true)) {
                        return $person->name . ' (on screen, silent)';
                    }

                    $role = in_array($person->character_id, $visible, true) ? 'on screen' : 'voice only';
                    $voice = $person->voice_sample instanceof PinnedVoiceSampleData ? ('') : $person->voice['description'] ?? '';

                    return trim($person->name . ' (' . $role . ') ' . (is_string($voice) ? $voice : ''));
                })->implode(', ');
            }

            $videoSetting = $authoredOpening === '' ? $setting : $shotSetting;
            $rules = $renderBrief->get('narrative_rules');
            $seriesContext = is_string($rules) && trim($rules) !== '' ? "\nSeries narrative context (only depict the scripted shot): $rules" : '';
            $videoPrompt = <<<TEXT
{$dialogueClock}$duration seconds. $videoAction
Setting: $videoSetting
$sceneContext
$videoOpening
Style: $style
Camera: $videoCamera
{$finalState}{$seriesContext}
Cast: $characterPrompt
$sound
No extra speech, subtitles, logos or watermark.
TEXT;
        } else {
            $videoPrompt = <<<TEXT
{$dialogueClock}Produce this scripted {$duration}-second shot.
Series world, style and constraints (not additional events to enact): $specification
Pinned character versions: $characterPrompt
Scene: $setting
Scene objective: {$scene->objective}
Scene opening state (background context): $initialState
Camera: $videoCamera
Action: $videoAction
Shot endpoint: $finalState
Transition: {$shot->transition_mode->value}. Begin directly from the supplied first frame; its visible state takes precedence over an earlier scene opening state. Preserve appearance, clothing, object positions and coherent motion except for the changes explicitly scripted. Execute the beats in the intended order so each develops the action, relationship, knowledge or tension required by the scene. Dialogue and stillness can carry the progression; do not replace them with an invented physical gag. Allocate time for the specified result and hold it long enough to read. Do not add an unplanned gesture loop, reset, reversal or mystery, or substitute staring and smiling for required events. Respect a deliberate story loop, ambiguous ending or cliffhanger when explicitly scripted; do not impose a resolution on an unfinished scene.
Preserve the identity and number of props except where the action explicitly calls for a transformation, duplication, disappearance, destruction, consumption or teleportation. Show such changes as part of the intended causal action, not as unexplained continuity errors. Permanent accessories stay attached unless the script requires otherwise. The series premise and character descriptions guide style and identity; they do not authorize extra events or recurring props absent from this shot.
Sound: $sound
No extra dialogue, printed captions, logos or watermark. Do not replace the series style with an unrelated style.
TEXT;
        }

        if ($videoReferences !== []) {
            $videoPrompt .= match (true) {
                $settings->capabilities->model === VideoModel::LOOPLING_MAGI->value => "\nUse @Image 1 as the visual reference for the opening composition.",
                $compactPrompt => "\nUse @Image 1 as the first frame.",
                default => "\nImage 1 sets the opening composition.",
            };

            foreach ($videoReferences as $index => $reference) {
                $number = $index + 2;
                $videoPrompt .= ($compactPrompt ? ' @Image ' : ' Image ') . $number . ' is the visual reference for ' . $reference['label'] . '.';

                if ($intermediate instanceof IntermediateFrameData && $reference['media_id'] === $intermediate->media_id) {
                    $videoPrompt .= "\nAt {$intermediate->time_ms} ms, match the composition in @Image $number. Allow the action to progress into and out of this moment.";
                }
            }
        }

        foreach (['Performance purpose' => $direction?->dramatic_purpose, 'Shot constraints' => $direction?->constraints] as $label => $instruction) {
            if ($instruction !== null && trim($instruction) !== '') {
                $imagePrompt .= "\n$label (opening instant): " . $this->resolveReferences($instruction, $openingSlots ?? $slots, false);
                $videoPrompt .= "\n$label: " . $this->resolveReferences($instruction, $slots, true);
            }
        }

        $reflection = trim($direction->reflection ?? '');
        $sceneDirections = implode("\n", [$videoAction, $authoredOpening, $camera, $direction->constraints ?? '', $direction->notes ?? '']);

        // Older scripts may describe a visible reflection only in their free-text staging.
        $describesReflection = preg_match('/\breflected (?:face|hand|figure|image)\b|\b(?:in|from) (?:the|a) mirror\b|отражени[ея] (?:лица|руки|героя)|в зеркале/iu', $sceneDirections) === 1
            || (preg_match('/\breflection\b|отражени[ея]/iu', $sceneDirections) === 1
                && preg_match('/\b(?:glass|mirror|blade|steel|window|water|plate|screen|polished)\b|стекл|стали|клинк|лезви|воде|окне/iu', $sceneDirections) === 1);

        if ($reflection !== '' || $describesReflection) {
            $imagePrompt .= "\nReflection at the opening instant: compose the scripted surface, its subject and the visible reflected features at a plausible angle. Keep room for the later gesture.";
            $videoPrompt .= "\nReflection continuity: frame the source gesture and its image together when the reflection carries the action. For a synchronous reflection, match the source pose, visible hand contact and mouth shape, including while someone else speaks. For an independently acting double, preserve its scripted divergence and cue.";

            if ($reflection !== '') {
                $imagePrompt .= ' Depict only the initial state of this staging: ' . $this->resolveReferences($reflection, $openingSlots ?? $slots, false);
                $videoPrompt .= ' ' . $this->resolveReferences($reflection, $slots, true);
            }
        }

        $lastFrame = null;

        if ($direction?->last_frame_asset_id !== null) {
            $id = $direction->last_frame_asset_id;
            $record = $series->getMedia(Series::ASSETS)->firstWhere('id', $id);

            if (! $settings->capabilities->allowsLastFrame($settings->resolution) || $videoReferences !== [] || $voiceDirections !== []
                || ! isset($assets[$id]) || $record === null || $record->size >= 5 * 1024 * 1024
                || ! in_array($record->disk, ['local', 's3'], true)
                || $this->supportedMime($record) === null) {
                throw ValidationException::withMessages(['last_frame_asset_id' => 'Для конечного кадра выберите изображение этого сериала и совместимый режим первого и последнего кадров.']);
            }
            $lastFrame = ['media_id' => $id, 'sha256' => $assets[$id]['checksum']];
        }

        $consumedIds = array_values(array_unique([...$referenceMediaIds, ...array_column($videoReferences, 'media_id'), ...array_keys($assets),
            ...array_filter(array_map(static fn(PinnedCharacterData $character): ?int => $character->voice_sample?->media_id, $characters))]));
        $rights = [];

        foreach ($this->media->byIds($consumedIds) as $material) {
            $status = $material->getCustomProperty('rights', 'unknown');

            if (AssetUsageRights::prohibitsUse($status)) {
                throw ValidationException::withMessages(['rights' => 'Использование материала №' . $material->id . ' ограничено.']);
            }

            $rights[$material->id] = $status;
        }

        $castIds = array_column($characters, 'id');
        $newRevisions = $revision->characterRevisions->whereIn('id', $castIds)->filter(static fn($member): bool => $member->character?->current_revision_id !== null && $member->character->current_revision_id !== $member->id)
            ->map(static fn($member): array => ['pinned' => $member->id, 'current' => $member->character?->current_revision_id])->values()->all();

        return [
            'schema_version' => 1,
            ...($newRevisions === [] ? [] : ['newer_character_revisions' => $newRevisions]),
            ...($track === null ? [] : ['dialogue_track' => $track]),
            ...($missingDeliveryLines === [] ? [] : ['missing_dialogue_delivery_lines' => $missingDeliveryLines]),
            ...($lastFrame === null ? [] : ['last_frame' => $lastFrame]),
            'asset_rights' => $rights,
            ...($actor instanceof User ? ['actor_id' => $actor->id] : []),
            'series_id' => $series->id,
            'episode_revision_id' => $revision->id,
            'specification_version' => $series->specification_version,
            'continuity_version' => $series->continuity_version,
            'context_hash' => $revision->context_hash,
            'characters' => collect($characters)->map(fn(PinnedCharacterData $character): array => array_filter($character->toArray(), static fn(mixed $value, string $key): bool => $key !== 'voice_sample' || $value !== null, ARRAY_FILTER_USE_BOTH))->all(),
            'transition_mode' => $shot->transition_mode->value,
            'audio_mode' => $audioMode->value,
            ...($audioMode === SeriesAudioMode::NATIVE && $hasDialogue ? ['dialogue' => $shot->dialogue] : []),
            'reference_media_ids' => $referenceMediaIds,
            ...($videoReferences === [] ? [] : ['video_references' => $videoReferences]),
            ...($direction instanceof ShotDirectionData ? ['direction' => $direction->snapshot(), 'series_assets' => $assets] : []),
            'source_reference_position' => $sourceReferencePosition,
            ...($continuation->sourceLocationWarning === null ? [] : ['source_location_warning' => $continuation->sourceLocationWarning]),
            'source_media_id' => $sourceMediaId,
            ...($continuation->lastFrame instanceof PinnedReferenceData ? ['source_last_frame' => $continuation->lastFrame->toArray()] : []),
            'source_sha256' => $sourceChecksum,
            'source_prompt_id' => $sourcePromptId,
            'source_assembly_id' => $sourceAssemblyId,
            ...($continuation->trimEndMs === null ? [] : ['source_trim_end_ms' => $continuation->trimEndMs]),
            'source_time_ms' => $shot->source_anchor['time_ms'] ?? null,
            'image_prompt' => $imagePrompt,
            'video_prompt' => $videoPrompt,
            'video' => $voiceDirections === [] && $videoReferences === [] ? $settings->videoSnapshot() : [...$settings->videoSnapshot(), 'aspect_ratio' => '9:16'],
        ];
    }

    private function supportedMime(Media $media): ?string
    {
        try {
            return $this->files->withPath($media, ReferenceImage::supportedMime(...), 30_000_000);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function matchesChecksum(Media $media, string $checksum): bool
    {
        try {
            return $this->files->withPath($media, fn(string $path): bool => hash_file('sha256', $path) === $checksum, 30_000_000);
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Keep quoted words in an acting note from doubling as additional dialogue in the model prompt. */
    private function deliveryByWordPosition(string $delivery, string $line): string
    {
        $tokens = static function (string $value): array {
            preg_match_all("/[\p{L}\p{M}\p{N}]+(?:'[\p{L}\p{M}\p{N}]+)*/u", mb_strtolower(str_replace('’', "'", $value)), $matches);

            return $matches[0];
        };
        $words = $tokens($line);

        return preg_replace_callback('/(?|"([^"\n]+)"|“([^”\n]+)”|«([^»\n]+)»|‘([^\n]+?)’(?![\p{L}\p{N}])|(?<![\p{L}\p{N}])\'([^\n]+?)\'(?![\p{L}\p{N}]))/u', static function (array $match) use ($words, $tokens): string {
            $quoted = $tokens($match[1]);

            if ($quoted === []) {
                return $match[0];
            }

            $position = null;

            foreach (array_keys($words, $quoted[0], true) as $offset) {
                if (array_slice($words, $offset, count($quoted)) !== $quoted) {
                    continue;
                }

                if ($position !== null) {
                    return $match[0];
                }
                $position = $offset + 1;
            }

            if ($position === null) {
                return $match[0];
            }

            return count($quoted) === 1 ? "word $position" : 'words ' . $position . '–' . ($position + count($quoted) - 1);
        }, $delivery) ?? throw new RuntimeException('Could not format dialogue delivery.');
    }

    /**
     * Image bindings use media IDs. Audio bindings use the speaking character's ID.
     *
     * @param array<string, array<int, array{number: int, label: string}>> $slots
     */
    private function resolveReferences(string $text, array $slots, bool $video): string
    {
        return preg_replace_callback(
            '/@(Image|Audio) [1-9][0-9]* \(ref #([1-9][0-9]*)\)/',
            static function (array $match) use ($slots, $video): string {
                $slot = $slots[$match[1]][(int) $match[2]] ?? throw ValidationException::withMessages([
                    'references' => 'Missing prompt reference ' . $match[0] . '. Update the shot direction or restore the attachment.',
                ]);

                return $video ? '@' . $match[1] . ' ' . $slot['number'] : $slot['label'];
            },
            $text,
        ) ?? throw new RuntimeException('Could not resolve shot prompt references.');
    }
}
