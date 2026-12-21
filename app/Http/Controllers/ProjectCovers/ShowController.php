<?php

declare(strict_types=1);

namespace App\Http\Controllers\ProjectCovers;

use App\Actions\Projects\GetProjectCoverAction;
use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ShowController extends Controller
{
    /** Получить приватную обложку своего проекта. */
    public function __invoke(Project $project, GetProjectCoverAction $action): BinaryFileResponse|RedirectResponse
    {
        $media = $action->run($project);
        $remote = $media->disk === 's3';
        $source = $remote ? Storage::disk('s3')->temporaryUrl($media->getPathRelativeToRoot(), now()->addMinutes(5)) : $media->getPath();

        return $this->privateMedia($source, $remote);
    }
}
