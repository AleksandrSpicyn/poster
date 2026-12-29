<?php

declare(strict_types=1);

namespace App\Http\Controllers\Series;

use App\Actions\Series\GetSeriesListAction;
use App\Data\PageData;
use App\Http\Resources\PromptResource;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Inertia\Response;

class ArchiveIndexController
{
    /**
     * Архив коротких проектов
     *
     * @group Кабинет
     * @subgroup Сериалы и персонажи
     * @authenticated
     * @queryParam page integer Номер страницы от 1. Example: 1
     * @response 200
     * @response 401 {"message":"Unauthenticated."}
     * @response 403 {"message":"Forbidden."}
     * @response 422
     */
    public function __invoke(#[CurrentUser] User $owner, PageData $data, GetSeriesListAction $action): Response
    {
        return inertia('Series/Archive', [
            'prompts' => PromptResource::collection($action->archivePage($owner, $data->page)),
        ]);
    }
}
