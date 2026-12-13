<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Shots\RecordTakeReviewAction;
use App\Data\Shots\TakeReviewData;
use App\Enums\ContinuityAspect;
use App\Enums\ShotDefectKind;
use App\Enums\TakeReviewDecision;
use App\Models\Shot;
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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('poster_record_review')]
#[Description('Записывает рекомендацию по дублю с версией, таймкодами и доказательствами. Окончательное решение принимает владелец.')]
#[IsIdempotent]
final class RecordReview extends ScopedShotTool
{
    public function __construct(private readonly RecordTakeReviewAction $record, #[Config('production.mcp_review_enabled')] private readonly bool $enabled) {}

    public function shouldRegister(): bool
    {
        return $this->enabled && ! request()->attributes->getBoolean('poster_mcp_read_only');
    }

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        if (! $this->shouldRegister()) {
            return Response::error('review_write_denied');
        }

        $id = $request->get('take_id');
        $review = $request->get('review');

        if (! is_int($id) || $id < 1 || ! is_array($review)) {
            return Response::error('invalid_arguments');
        }

        try {
            $saved = $this->record->run($project, $shot->id, $id, TakeReviewData::validateAndCreate($review), null);
        } catch (ValidationException $exception) {
            return Response::error($exception->validator->errors()->first());
        } catch (ModelNotFoundException) {
            return Response::error('take_not_found');
        }

        return Response::structured(['id' => $saved->id, 'version' => $saved->version, 'source' => 'recommendation']);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        $interval = ['start_ms' => $schema->integer()->min(0)->required(), 'end_ms' => $schema->integer()->min(1)->required()];

        return [...parent::schema($schema), 'take_id' => $schema->integer()->min(1)->required(),
            'review' => $schema->object([
                'request_id' => $schema->string()->required(), 'expected_version' => $schema->integer()->min(0)->required(),
                'decision' => $schema->string()->enum(TakeReviewDecision::values())->required(),
                'defects' => $schema->array()->items($schema->object([...$interval, 'kind' => $schema->string()->enum(ShotDefectKind::values())->required(),
                    'confidence' => $schema->number()->min(0)->max(1)->required(), 'evidence' => $schema->string()->max(1000)->required()])),
                'usable_intervals' => $schema->array()->items($schema->object($interval)),
                'observed_state' => $schema->array()->description('Наблюдаемые факты в финале дубля.')->items($schema->object(['aspect' => $schema->string()->enum(ContinuityAspect::values())->required(),
                    'subject' => $schema->string()->max(120)->required(), 'value' => $schema->string()->max(300)->required()])),
            ])->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->required(), 'version' => $schema->integer()->required(), 'source' => $schema->string()->required()];
    }
}
