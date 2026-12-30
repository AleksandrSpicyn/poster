<?php

declare(strict_types=1);

namespace App\Actions\Episodes;

use App\Actions\Projects\SaveProjectAction;
use App\Actions\Shots\SaveOpeningFrameDraftAction;
use App\Actions\Shots\UpdateShotDraftAction;
use App\Classes\Story\Snapshot;
use App\Data\Episodes\CreateEpisodeData;
use App\Data\Episodes\SaveEpisodeScriptData;
use App\Data\ProjectData;
use App\Enums\ProjectContentMode;
use App\Models\Shot;
use App\Models\User;
use App\Repositories\DraftReceiptRepository;
use App\Repositories\EpisodeRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SeriesRepository;
use App\Repositories\ShotRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** @phpstan-type Draft array{request_id: string, kind: string, project_id: int, series_id?: int, episode_id?: int, shot_id?: int, expected_version?: int, payload: array<string, mixed>&array{text?:string,direction?:array<string,mixed>,frame_source_shot_id?:int,name?:string,premise?:string,base64?:string,sha256?:string}} */
final readonly class SaveProductionDraftAction
{
    public function __construct(
        private ProjectRepository $projects,
        private SeriesRepository $series,
        private EpisodeRepository $episodes,
        private ShotRepository $shots,
        private DraftReceiptRepository $receipts,
        private SaveProjectAction $createSeries,
        private CreateEpisodeAction $createEpisode,
        private SaveEpisodeScriptAction $saveScript,
        private UpdateShotDraftAction $updateShot,
        private SaveOpeningFrameDraftAction $saveFrame,
    ) {}

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function run(array $args, int $anchor): array
    {
        $kind = $args['kind'] ?? null;
        $payload = match ($kind) {
            'series' => 'name,premise,language,visual_style',
            'episode' => 'title,objective',
            'storyboard' => 'script',
            'frame' => 'base64,sha256',
            'script', 'prompt' => 'text',
            'video_prompt' => 'text,frame_source_shot_id,direction',
            default => throw ValidationException::withMessages(['kind' => 'invalid_arguments']),
        };
        $edit = ! in_array($kind, ['series', 'episode'], true);
        validator($args, [
            'request_id' => 'required|uuid', 'project_id' => 'required|integer:strict|min:1',
            'series_id' => $kind === 'series' ? 'missing' : 'required|integer:strict|min:1',
            'episode_id' => $edit ? 'required|integer:strict|min:1' : 'missing',
            'expected_version' => $edit ? 'required|integer:strict|min:0' : 'missing',
            'shot_id' => in_array($kind, ['prompt', 'frame', 'video_prompt'], true) ? 'required|integer:strict|min:1' : 'missing',
            'payload' => 'required|array:' . $payload,
            'payload.text' => in_array($kind, ['script', 'prompt', 'video_prompt'], true) ? 'required|string' : 'missing',
            'payload.direction' => $kind === 'video_prompt'
                ? 'sometimes|array:use_video_references,reference_ids,video_only_reference_ids,visible_character_ids,continuous_take,opening_frame,dramatic_purpose,constraints,cues'
                : 'missing',
            'payload.frame_source_shot_id' => $kind === 'video_prompt' ? 'sometimes|integer:strict|min:1' : 'missing',
            'payload.base64' => $kind === 'frame' ? 'required|string|max:6990508' : 'missing',
            'payload.sha256' => $kind === 'frame' ? 'required|string|regex:/^[0-9a-f]{64}$/D' : 'missing',
            'payload.script' => $kind === 'storyboard' ? 'required|array' : 'missing',
        ])->validate();

        /** @var Draft $args */
        return DB::transaction(function () use ($args, $anchor, $kind): array {
            $owner = $this->projects->findLockedOrFail($anchor)->owner;
            $project = $args['project_id'];

            if (! $owner instanceof User || ($kind === 'series' && $project !== $anchor)
                || $this->projects->findLocked($project)?->owner_id !== $owner->id) {
                throw new AuthorizationException();
            }

            Gate::forUser($owner)->authorize('manageSeries');
            $identity = $args;

            if ($kind === 'frame') {
                $identity['payload']['base64'] = hash('sha256', $args['payload']['base64'] ?? '');
            }

            $hash = Snapshot::hash($identity);
            $previous = $this->receipts->replay($owner->id, $args['request_id'], $hash);

            if ($previous !== null) {
                return $previous;
            }

            $receipt = ['request_id' => $args['request_id'], 'kind' => $kind, ...$this->save($args, $owner)];
            $this->receipts->record($owner->id, $hash, $receipt, $kind === 'script' ? ($args['payload']['text'] ?? null) : null);

            return $receipt;
        });
    }

    /**
     * @param Draft $args
     * @return array<string, mixed>
     */
    private function save(array $args, User $owner): array
    {
        $kind = $args['kind'];
        $input = $args['payload'];

        if ($kind === 'series') {
            $project = $this->createSeries->run(ProjectData::validateAndCreate([
                'name' => $input['name'] ?? null, 'prompt' => $input['premise'] ?? null,
                'content_mode' => ProjectContentMode::SERIES->value, 'series_specification' => $input,
                'automation_enabled' => false, 'auto_publish' => false,
            ]), actor: $owner);

            return ['project_id' => $project->id, 'series_id' => $project->seriesDefinition()->firstOrFail()->id];
        }

        $series = $this->series->lockedForProject($args['project_id'], $args['series_id'] ?? 0);

        if ($series->archived_at !== null) {
            throw ValidationException::withMessages(['series' => 'archived']);
        }

        $result = ['project_id' => $series->project_id, 'series_id' => $series->id];

        if ($kind === 'episode') {
            $episode = $this->createEpisode->run($series, CreateEpisodeData::validateAndCreate($input));

            return [...$result, 'episode_id' => $episode->id, 'expected_version' => $episode->lock_version];
        }

        $episode = $this->episodes->findLockedOrFail($args['episode_id'] ?? 0);

        if ($episode->series_id !== $series->id) {
            throw new ModelNotFoundException();
        }

        $version = $args['expected_version'] ?? -1;

        if ($episode->lock_version !== $version) {
            throw ValidationException::withMessages(['expected_version' => 'version_conflict']);
        }

        $result += ['episode_id' => $episode->id, 'expected_version' => $version + 1];

        if ($kind === 'script') {
            $this->episodes->update($episode, ['lock_version' => $version + 1]);

            return $result;
        }

        if (in_array($kind, ['prompt', 'frame', 'video_prompt'], true)) {
            $shot = $this->shots->forSeriesProject($args['shot_id'] ?? 0, $series->id, $series->project_id);

            if (! $shot instanceof Shot || $episode->current_revision_id === null || $shot->scene?->episode_revision_id !== $episode->current_revision_id) {
                throw new ModelNotFoundException();
            }

            if ($kind === 'frame') {
                $receipt = $this->saveFrame->run($shot, $series, $owner, $input['base64'] ?? '', $input['sha256'] ?? '');
                $this->episodes->update($episode, ['lock_version' => $version + 1]);

                return [...$result, 'revision_id' => $episode->current_revision_id, 'shot_id' => $shot->id, ...$receipt];
            }

            $frame = null;

            if ($kind === 'video_prompt') {
                $frame = $this->receipts->frameForShot($owner->id, $series->project_id, $episode->id, $shot->id);

                if (isset($input['frame_source_shot_id'])) {
                    if ($frame !== null) {
                        throw ValidationException::withMessages(['frame_source_shot_id' => 'frame_mismatch']);
                    }
                    $frame = $this->frameBeforePrompt($owner->id, $series->project_id, $series->id, $episode->id, $version, $shot, $input['frame_source_shot_id']);
                    $result['frame_source_shot_id'] = $input['frame_source_shot_id'];
                }

                if ($frame === null) {
                    throw ValidationException::withMessages(['frame_source_shot_id' => 'frame_mismatch']);
                }
            }

            $field = $kind === 'video_prompt' ? 'video_prompt' : 'notes';
            $revision = $this->updateShot->run($shot, $version, ['direction' => [...($input['direction'] ?? []), $field => $input['text'] ?? null]]);

            if ($kind === 'video_prompt') {
                $updated = $this->shots->revisedShot($shot, $revision);

                $preview = $this->saveFrame->preview($updated, $series, $owner, $frame);

                if (isset($input['direction']) && ! isset($preview['payload_hash'])) {
                    throw ValidationException::withMessages(['direction' => 'Не удалось собрать запрос с выбранной постановкой.']);
                }

                return [...$result, 'revision_id' => $revision->id, 'source_shot_id' => $shot->id, 'shot_id' => $updated->id, ...$preview];
            }
        } else {
            $revision = $this->saveScript->run($episode, SaveEpisodeScriptData::validateAndCreate([...$input, 'lock_version' => $version]));
        }

        return [...$result, 'revision_id' => $revision->id];
    }

    /** @return array<string, mixed> */
    private function frameBeforePrompt(int $owner, int $project, int $series, int $episode, int $version, Shot $shot, int $sourceId): array
    {
        $source = $this->shots->forSeriesProject($sourceId, $series, $project);
        $before = $source?->scene?->episodeRevision;
        $current = $shot->scene?->episodeRevision;
        $frame = $this->receipts->frameForShot($owner, $project, $episode, $sourceId);
        $prompt = $this->receipts->promptForRevision($owner, $project, $episode, $current->id ?? 0, $version);

        // Older prompt receipts omitted shot_id. The saved request hash proves which shot was edited.
        if ($before === null || $current === null || $before->episode_id !== $episode || $current->number !== $before->number + 1
            || $shot->origin_shot_id !== ($source->origin_shot_id ?? $sourceId)
            || ($frame['revision_id'] ?? null) !== $before->id || ($frame['expected_version'] ?? null) !== $version - 1
            || $prompt === null || $prompt['input_hash'] !== Snapshot::hash([
                'request_id' => $prompt['request_id'], 'kind' => 'prompt', 'project_id' => $project, 'series_id' => $series,
                'episode_id' => $episode, 'shot_id' => $sourceId, 'expected_version' => $version - 1,
                'payload' => ['text' => $shot->direction()?->notes],
            ])) {
            throw ValidationException::withMessages(['frame_source_shot_id' => 'frame_mismatch']);
        }

        return $frame;
    }
}
