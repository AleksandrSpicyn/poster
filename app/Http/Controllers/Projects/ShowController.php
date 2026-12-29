<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Projects\GetProjectAction;
use App\Data\GetPromptsListData;
use App\Enums\ProjectContentMode;
use App\Enums\SortDirection;
use App\Http\Resources\OpusClipResource;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;

class ShowController
{
    /**
     * Библиотека клипов и переход со старого адреса проекта.
     *
     * @group Кабинет
     * @subgroup Проекты
     * @authenticated
     * @urlParam project integer required ID проекта. Example: 1
     * @queryParam section string Раздел старой ссылки. Example: materials
     * @queryParam active boolean Только клипы с публикациями. Example: 1
     * @queryParam perPage integer Размер страницы от 1 до 100. Example: 10
     * @queryParam page integer Номер страницы. Example: 1
     * @response 302
     * @response 404
     */
    public function __invoke(Request $request, Project $project, GetPromptsListData $filters, GetProjectAction $action): Response|RedirectResponse
    {
        $section = $request->query('section');

        if ($section === 'management') {
            return to_route('projects.edit', $project);
        }

        if (! $project->isClippingProject()) {
            if (Gate::allows('manageSeries')) {
                $series = $action->run($project)->seriesDefinition;

                if ($series !== null) {
                    return to_route('series.show', [
                        'project' => $project,
                        'series' => $series,
                        'section' => in_array($section, ['production', 'materials'], true) ? $section : null,
                    ]);
                }

                if ($project->content_mode === ProjectContentMode::SERIES) {
                    return to_route('projects.edit', $project);
                }
            }

            return to_route('prompts', ['project' => $project->id]);
        }

        Gate::authorize('manageChannels');

        return inertia('Projects/Show', [
            'project' => fn(): array => ProjectResource::make($action->run($project))->resolve(),
            'gamingTrends' => fn(): array => $action->trends($project),
            'opusClips' => fn(): AnonymousResourceCollection => OpusClipResource::collection($action->clips($project, $filters)),
            'sortDirections' => SortDirection::labels(),
            'filters' => ['active' => $filters->active, 'sort' => ($filters->sort instanceof SortDirection ? $filters->sort : SortDirection::DESC)->value],
        ]);
    }
}
