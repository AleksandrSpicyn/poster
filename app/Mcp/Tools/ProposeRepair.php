<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\TakeReviewDecision;
use App\Models\Shot;
use App\Models\TakeReview;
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

#[Name('poster_propose_repair')]
#[Description('Предлагает ремонт по последнему решению владельца или предварительной оценке дубля с привязкой к исходному файлу и интервалам.')]
#[IsReadOnly]
final class ProposeRepair extends ScopedShotTool
{
    public function __construct(private readonly TakeReviewRepository $reviews) {}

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

        $defects = array_values(array_unique(array_column($review->observations['defects'], 'kind')));
        $method = match (true) {
            $review->decision === TakeReviewDecision::ACCEPTED => 'use_original',
            $review->decision === TakeReviewDecision::PARTIAL => count($review->observations['usable_intervals']) > 1 ? 'trim_and_splice' : 'trim',
            $defects === ['audio'] => 'replace_audio',
            $defects === ['articulation'] => 'lip_sync',
            $defects !== [] && array_diff($defects, ['anatomy', 'identity']) === [] => 'masked_inpaint',
            default => 'review_local_repair',
        };

        $output = ['source' => $review->user_id === null ? 'recommendation' : 'human', 'method' => $method, 'review_version' => $review->version, 'source_sha256' => $review->media_sha256,
            'defects' => $defects, 'intervals' => $review->observations['usable_intervals'], 'repair_regions' => $review->observations['defects']];

        if ($method === 'masked_inpaint') {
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
            'repair_regions' => $schema->array()->items($schema->object())->required(), 'workflow_template' => $schema->object(),
            'defects' => $schema->array()->items($schema->string())->required(), 'intervals' => $schema->array()->items($schema->object())->required()];
    }
}
