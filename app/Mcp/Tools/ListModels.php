<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Classes\Generators\VideoGenerator\VideoGeneratorFactory;
use App\Enums\VideoModel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_list_models')]
#[Description('Возвращает модели сериалов и локальные ограничения адаптеров Poster.')]
#[IsReadOnly]
final class ListModels extends Tool
{
    public function handle(VideoGeneratorFactory $generators): ResponseFactory
    {
        $models = [];

        foreach (VideoModel::cases() as $model) {
            $models[] = [
                'provider' => $model->provider()->value,
                ...$generators->seriesCapabilities($model)->toArray(),
            ];
        }

        return Response::structured(['models' => $models]);
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        $model = $schema->object([
            'provider' => $schema->string()->required(),
            'model' => $schema->string()->required(),
            'modes' => $schema->array()->items($schema->string())->required(),
            'minDuration' => $schema->integer()->required(),
            'maxDuration' => $schema->integer()->required(),
            'resolutions' => $schema->array()->items($schema->string())->required(),
            'defaultResolution' => $schema->string()->required(),
            'defaultAspectRatio' => $schema->string()->required(),
            'aspectRatios' => $schema->array()->items($schema->string())->required(),
            'maxReferenceImages' => $schema->integer()->required(),
            'durationLimits' => $schema->array()->items($schema->object(['resolution' => $schema->string()->required(), 'maxSeconds' => $schema->integer()->required()]))->required(),
            'lastFrameResolutions' => $schema->array()->items($schema->string())->required(),
            'supportsLastFrame' => $schema->boolean()->required(),
            'supportsReturnLastFrame' => $schema->boolean()->required(),
            'supportsAudioGeneration' => $schema->boolean()->required(),
            'durations' => $schema->array()->items($schema->integer())->required(),
            'maxAudioReferences' => $schema->integer()->required(),
            'maxReferenceAudioMs' => $schema->integer()->required(),
            'maxReferenceVideoSeconds' => $schema->integer()->required(),
            'maxReferenceVideos' => $schema->integer()->required(),
            'requiresAudio' => $schema->boolean()->required(),
        ]);

        return ['models' => $schema->array()->items($model)->required()];
    }
}
