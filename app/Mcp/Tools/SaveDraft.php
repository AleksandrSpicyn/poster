<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Episodes\SaveProductionDraftAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('poster_save_draft')]
#[Description('Сохранить версию без запуска генерации. Один UUID на одну версию. series: project_id подключения, payload {name,premise,language?,visual_style?}. episode: project_id и series_id, payload {title,objective?}. Далее нужны episode_id и expected_version. script: {text}. storyboard: {script} в формате EpisodeScriptData. prompt: shot_id и {text} для direction.notes. video_prompt: shot_id и {text,direction?,frame_source_shot_id?} для видео без изменения действия или запроса изображения. direction задаёт постановку, референсы и звук с сохранением выбранного кадра. frame_source_shot_id только для переноса кадра через одну правку prompt. frame: shot_id и {base64,sha256} оригинала PNG/JPEG/WebP меньше 5 МиБ. Только сохранение кадра и оценка без запуска.')]
final class SaveDraft extends Tool
{
    public function handle(Request $request, SaveProductionDraftAction $save, #[Config('production.mcp_read_project_id')] ?int $anchor): Response|ResponseFactory
    {
        if ($anchor === null || ! request()->attributes->getBoolean('poster_mcp_draft_only')) {
            return Response::error('draft_write_denied');
        }

        try {
            return Response::structured($save->run($request->all(), $anchor));
        } catch (AuthorizationException) {
            return Response::error('project_access_denied');
        } catch (ModelNotFoundException) {
            return Response::error('draft_target_not_found');
        } catch (ValidationException $exception) {
            $field = array_key_first($exception->errors());

            return Response::error(match ($field) {
                'request_id' => $exception->validator->errors()->first() === 'request_conflict' ? 'request_conflict' : 'invalid_arguments',
                'frame_source_shot_id' => 'frame_mismatch',
                'expected_version', 'lock_version' => 'version_conflict',
                default => 'invalid_draft:' . $field,
            });
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->string()->required(),
            'kind' => $schema->string()->enum(['series', 'episode', 'script', 'storyboard', 'prompt', 'frame', 'video_prompt'])->required(),
            'project_id' => $schema->integer()->min(1)->required(),
            'series_id' => $schema->integer()->min(1),
            'episode_id' => $schema->integer()->min(1),
            'shot_id' => $schema->integer()->min(1),
            'expected_version' => $schema->integer()->min(0),
            'payload' => $schema->object()->required(),
        ];
    }
}
