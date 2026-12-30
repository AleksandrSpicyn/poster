<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Dashboard\GetPublicationAnalyticsAction;
use App\Data\MetricPeriodData;
use App\Enums\ChannelType;
use App\Enums\PublicationCounter;
use App\Models\User;
use App\Repositories\DashboardCatalogRepository;
use App\Repositories\PostRepository;
use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('poster_get_dashboard')]
#[Description('Сохранённая статистика публикаций проекта. Даты UTC включительно, baseline — опорный день. change, summaries и daily — изменения, totals — последние накопительные значения. null означает нехватку данных. По умолчанию просмотры за 7 дней. Для последнего опубликованного ролика передай recent=1. В recent_publications — накопительный счётчик metric и дата замера observed_on по каждому ролику. Для монтажа серии указаны series_id, episode_id, episode_assembly_id. Не связывайте серию по названию.')]
#[IsReadOnly]
final class GetDashboard extends ScopedProjectTool
{
    public function __construct(
        private readonly DashboardCatalogRepository $catalog,
        private readonly GetPublicationAnalyticsAction $analytics,
        private readonly PostRepository $posts,
        #[Config('production.mcp_read_project_id')] private readonly ?int $allowedProject,
    ) {}

    protected function forProject(Request $request, int $project): Response|ResponseFactory
    {
        $filters = $request->all(['days', 'metric', 'platform', 'from', 'to', 'channel', 'exclude_channels', 'recent']);

        if (count($filters) + 1 !== count($request->all()) || isset($filters['from']) !== isset($filters['to'])) {
            return Response::error('invalid_arguments');
        }

        $recent = $filters['recent'] ?? null;

        if (array_key_exists('recent', $filters) && (! is_int($recent) || $recent < 1)) {
            return Response::error('invalid_arguments');
        }

        unset($filters['recent']);

        try {
            $period = MetricPeriodData::validateAndCreate(['project' => $project, ...$filters]);
        } catch (ValidationException) {
            return Response::error('invalid_arguments');
        }

        $channels = $period->exclude_channels;

        if ($period->channel !== null) {
            $channels[] = $period->channel;
        }

        $owner = $this->catalog->projectOwner($project, $channels);

        if (! $owner instanceof User) {
            return Response::error('project_access_denied');
        }

        $report = $this->analytics->run($owner, $period, includeProduction: true);

        return Response::structured([
            'project_id' => $project,
            'metric' => $period->metric->value,
            'platform' => $period->platform?->value,
            'channel' => $period->channel,
            'from' => array_key_first($report->daily),
            'to' => $report->to,
            'baseline' => $report->from,
            'updated_at' => $report->updatedAt,
            'change' => $report->change,
            'summaries' => $report->summaries,
            'totals' => $report->totals,
            'daily' => $report->daily,
            'coverage' => $report->coverage,
            'publications_count' => count($report->publications),
            ...(is_int($recent) ? ['recent_publications' => $this->posts->recentPublications($owner, $period, $report->to, $recent)] : []),
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        $project = $schema->integer()->min(1)->required();

        if ($this->allowedProject !== null) {
            $project->default($this->allowedProject);
        }

        return [
            'project_id' => $project,
            'recent' => $schema->integer()->min(1)->description('Число последних публикаций. days влияет только на сводку. Явные from и to ограничивают также дату публикации.'),
            'days' => $schema->integer()->enum(MetricPeriodData::PERIODS),
            'metric' => $schema->string()->enum(PublicationCounter::values()),
            'platform' => $schema->string()->enum(ChannelType::values()),
            'from' => $schema->string()->description('YYYY-MM-DD, вместе с to'),
            'to' => $schema->string()->description('YYYY-MM-DD, вместе с from'),
            'channel' => $schema->integer()->min(1),
            'exclude_channels' => $schema->array()->items($schema->integer()->min(1)),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->required(),
            'metric' => $schema->string()->required(),
            'platform' => $schema->string()->nullable()->required(),
            'channel' => $schema->integer()->nullable()->required(),
            'from' => $schema->string()->required(),
            'to' => $schema->string()->required(),
            'baseline' => $schema->string()->required(),
            'updated_at' => $schema->string()->nullable()->required(),
            'change' => $schema->number()->nullable()->required(),
            'summaries' => $schema->object()->required(),
            'totals' => $schema->object()->required(),
            'daily' => $schema->object()->required(),
            'coverage' => $schema->array()->items($schema->object())->required(),
            'recent_publications' => $schema->array()->items($schema->object()),
            'publications_count' => $schema->integer()->required(),
        ];
    }
}
