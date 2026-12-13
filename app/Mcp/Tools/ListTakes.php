<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\Prompt;
use App\Models\Shot;
use App\Repositories\PromptRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_list_takes')]
#[Description('Дубли плана в порядке ID с операциями и закреплёнными параметрами генерации.')]
#[IsReadOnly]
final class ListTakes extends ScopedShotTool
{
    public function __construct(private readonly PromptRepository $prompts) {}

    protected function read(Request $request, Shot $shot, int $project, int $series): Response|ResponseFactory
    {
        $after = $request->get('after_id', 0);

        if (! is_int($after) || $after < 0) {
            return Response::error('invalid_arguments');
        }

        $page = $this->prompts->takeHistory($shot, $project, $after);
        $takes = $page->take(20)->map(static fn(Prompt $take): array => [
            'id' => $take->id, 'number' => $take->take_number, 'generated' => $take->generated, 'input_hash' => $take->input_hash,
            'model' => data_get($take->input_snapshot, 'video.model'),
            'human_decision' => $take->humanReview?->decision->value,
            'review_version' => $take->latestReview->version ?? 0,
            'defects' => ($take->humanReview ?? $take->latestReview)?->observations['defects'] ?? [],
            'defects_review_version' => ($take->humanReview ?? $take->latestReview)?->version,
            'human_review_version' => $take->humanReview?->version,
            'usable_intervals' => $take->humanReview?->observations['usable_intervals'] ?? [],
            'observed_state' => $take->humanReview?->observations['observed_state'] ?? [],
            'continuity_differences' => $take->humanReview?->observations['continuity_differences'] ?? [],
            'usable_ms' => $take->humanReview?->usable_ms,
            'receipts' => $take->receipts->map(static fn($row): array => ['provider' => $row->provider,
                'charge_e8' => $row->charge_e8, 'currency' => $row->currency])->values()->all(),
            'operations' => $take->generationOperations->map(static fn($operation): array => [
                'id' => $operation->id, 'stage' => $operation->stage->value, 'status' => $operation->status->value,
            ])->values()->all(),
        ])->values();

        return Response::structured(['takes' => $takes->all(), 'next_after_id' => $page->count() > 20 ? $page->get(19)?->id : null]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [...parent::schema($schema), 'after_id' => $schema->integer()->min(0)];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['takes' => $schema->array()->items($schema->object())->required(), 'next_after_id' => $schema->integer()->nullable()->required()];
    }
}
