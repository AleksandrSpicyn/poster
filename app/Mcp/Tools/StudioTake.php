<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\SubmitTakePreviewAction;
use App\Data\Shots\IssueVideoApprovalData;
use App\Enums\GenerationOperationStatus;
use App\Models\Prompt;
use App\Models\Shot;
use App\Tasks\Episodes\GetEpisodeMedia;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('poster_studio_take')]
#[Description('Статус или запуск одного подтверждённого дубля из студии владельца.')]
final class StudioTake extends ScopedShotTool
{
    public function __construct(private readonly SubmitTakePreviewAction $submit, private readonly GetEpisodeMedia $media) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        if (! request()->attributes->getBoolean('poster_mcp_studio_only')) {
            return Response::error('project_access_denied');
        }
        $revision = $shot->scene?->episodeRevision;
        $episode = $revision?->episode;
        $owner = $episode?->series?->project?->owner;
        $version = $request->get('expected_version');
        $action = $request->get('action');

        if ($owner === null || $episode->series_id !== $series
            || $episode->id !== $request->get('episode_id') || $revision->id !== $request->get('revision_id')
            || ! is_int($version) || $version < 0 || ! in_array($action, ['status', 'submit'], true)) {
            return Response::error('invalid_arguments');
        }

        try {
            $approval = IssueVideoApprovalData::validateAndCreate(\Illuminate\Support\Arr::only($request->all(), ['input_hash','frame_sha256','payload_hash','max_usd_cents','asset_id','acknowledged_warnings_hash']));

            if ($approval->asset_id === null) {
                return Response::error('invalid_arguments');
            }
            $args = [$project, $series, $episode->id, $revision->id, $shot->id, $version, $approval];
            $job = $action === 'status' ? $this->submit->find(...$args) : $this->submit->run($owner, ...$args);

            $result = ['job_id' => $job?->id, 'status' => $job?->status->value ?? 'idle'];

            if ($action === 'status' && $job?->status === GenerationOperationStatus::SUCCEEDED) {
                $take = $job->prompt()->where('shot_id', $shot->id)->firstOrFail();
                $video = $take->getFirstMedia(Prompt::SHOT_VIDEO);

                if ($video?->disk === 's3') {
                    $result['video_url'] = $this->media->run($video);
                }
            }

            return Response::structured($result);
        } catch (AuthorizationException|ModelNotFoundException) {
            return Response::error('project_access_denied');
        } catch (ValidationException $e) {
            return Response::error('studio_preview_changed');
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema),
            'action' => $schema->string()->enum(['status','submit'])->required(),
            'episode_id' => $schema->integer()->min(1)->required(),
            'revision_id' => $schema->integer()->min(1)->required(),
            'expected_version' => $schema->integer()->min(0)->required(),
            'asset_id' => $schema->integer()->min(1)->required(),
            'max_usd_cents' => $schema->integer()->min(1)->required(),
            'input_hash' => $schema->string()->required(),
            'frame_sha256' => $schema->string()->required(),
            'payload_hash' => $schema->string()->required(),
            'acknowledged_warnings_hash' => $schema->string()->nullable(),
        ];
    }
}
