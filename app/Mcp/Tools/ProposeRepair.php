<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Classes\Media\ReadableMediaFile;
use App\Enums\ShotDefectKind;
use App\Enums\TakeRepairMethod;
use App\Enums\TakeReviewDecision;
use App\Models\Prompt;
use App\Models\Shot;
use App\Models\TakeReview;
use App\Repositories\PromptRepository;
use App\Repositories\TakeReviewRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

#[Name('poster_propose_repair')]
#[Description('Предлагает ремонт по последнему решению владельца или предварительной оценке дубля с привязкой к исходному файлу и интервалам.')]
#[IsReadOnly]
final class ProposeRepair extends ScopedShotTool
{
    public function __construct(private readonly TakeReviewRepository $reviews, private readonly PromptRepository $prompts, private readonly ReadableMediaFile $files) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        $id = $request->get('take_id');

        if (! is_int($id) || $id < 1) {
            return Response::error('invalid_arguments');
        }

        $review = $this->reviews->preferredForRepair($project, $shot->id, $id);

        if (! $review instanceof TakeReview) {
            return Response::error('review_not_found');
        }

        $take = $this->prompts->find($id);
        $source = $take?->getFirstMedia(Prompt::SHOT_VIDEO);

        try {
            if ($take?->project_id !== $project || $take->shot_id !== $shot->id || $source === null
                || $source->id !== $review->media_id || $this->files->checksum($source) !== $review->media_sha256) {
                return Response::error('review_source_changed');
            }
        } catch (RuntimeException) {
            return Response::error('review_source_unavailable');
        }

        $defects = array_values(array_unique(array_column($review->observations['defects'], 'kind')));
        $methods = array_unique(array_map(static fn(string $kind): string => TakeRepairMethod::forDefect(ShotDefectKind::tryFrom($kind) ?? ShotDefectKind::OTHER)->value, $defects));
        $method = match ($review->decision) {
            TakeReviewDecision::ACCEPTED => TakeRepairMethod::USE_ORIGINAL,
            TakeReviewDecision::PARTIAL => count($review->observations['usable_intervals']) > 1 ? TakeRepairMethod::TRIM_AND_SPLICE : TakeRepairMethod::TRIM,
            TakeReviewDecision::REJECTED => count($methods) === 1 ? TakeRepairMethod::from($methods[0]) : TakeRepairMethod::REVIEW_LOCAL_REPAIR,
        };

        $output = ['source' => $review->user_id === null ? 'recommendation' : 'human', 'method' => $method->value, 'review_version' => $review->version, 'source_sha256' => $review->media_sha256,
            'defects' => $defects, 'intervals' => $review->observations['usable_intervals'], 'repair_regions' => $review->observations['defects']];

        if ($review->user_id !== null && $review->decision === TakeReviewDecision::PARTIAL) {
            $output['export_interval'] = 'all';
        }

        if ($method === TakeRepairMethod::MASKED_INPAINT) {
            $output['workflow_template'] = File::json(resource_path('assets/shot-frame-inpaint.json'), JSON_THROW_ON_ERROR);
        }

        return Response::structured($output);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'take_id' => $schema->integer()->min(1)->required()];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['source' => $schema->string()->required(), 'method' => $schema->string()->required(), 'review_version' => $schema->integer()->required(), 'source_sha256' => $schema->string()->required(),
            'export_interval' => $schema->string(), 'repair_regions' => $schema->array()->items($schema->object())->required(), 'workflow_template' => $schema->object(),
            'defects' => $schema->array()->items($schema->string())->required(), 'intervals' => $schema->array()->items($schema->object())->required()];
    }
}
