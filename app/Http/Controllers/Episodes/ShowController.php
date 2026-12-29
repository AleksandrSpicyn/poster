<?php

declare(strict_types=1);

namespace App\Http\Controllers\Episodes;

use App\Actions\Episodes\GetEpisodeAction;
use App\Data\Episodes\EpisodeWorkspaceData;
use App\Http\Resources\EpisodeAssemblyResource;
use App\Http\Resources\EpisodeResource;
use App\Http\Resources\PublicationRequestResource;
use App\Models\Episode;
use App\Models\EpisodeRevision;
use App\Models\Prompt;
use App\Models\Series;
use App\Repositories\EpisodeRepository;
use Inertia\Inertia;
use Inertia\Response;

class ShowController
{
    /**
     * Эпизод, кадры, дубли, версии и публикации
     *
     * Требуются сессия, подтверждённый email и CSRF для изменений.
     * Вложенные версии, сцены, планы и сборки ограничены родителями.
     *
     * @group Кабинет
     * @subgroup Эпизоды
     * @authenticated
     * @urlParam series integer required ID сериала. Example: 1
     * @urlParam episode integer required ID эпизода. Example: 1
     * @response 200
     * @response 401 {"message":"Unauthenticated."}
     * @response 403 {"message":"Your email address is not verified."}
     * @response 404
     * @response 422
     */
    public function __invoke(Series $series, Episode $episode, GetEpisodeAction $action, EpisodeRepository $episodes, ?EpisodeRevision $revision = null): Response
    {
        $details = fn(): EpisodeWorkspaceData => once(fn(): EpisodeWorkspaceData => $action->run($episode, $revision));

        return inertia('Episodes/Show', [
            'series' => $series->only(['id', 'name']),
            'project' => ['id' => $series->project_id],
            'previousTakes' => Inertia::optional(function () use ($action, $episode, $series): array {
                $page = $action->previousTakes($episode, $series->project_id);

                return [
                    'items' => $page->getCollection()->map(static fn(Prompt $take): array => [
                        'id' => $take->id,
                        'revision' => $take->shot?->scene?->episodeRevision?->number,
                        'scene' => $take->shot?->scene?->position,
                        'shot' => $take->shot?->position,
                        'take' => $take->take_number,
                        'url' => route('episodes.media.preview', ['media' => $take->media->firstOrFail()->id]),
                    ])->values()->all(),
                    'next' => $page->nextPageUrl(),
                    'previous' => $page->previousPageUrl(),
                ];
            }),
            'navigation' => fn(): array => $episodes->navigation($episode),
            'episode' => fn(): array => EpisodeResource::make($details()->episode)->resolve(),
            'assemblies' => fn(): array => EpisodeAssemblyResource::collection($details()->assemblies)->resolve(),
            'publications' => fn(): array => PublicationRequestResource::collection($details()->publications)->resolve(),
        ]);
    }
}
