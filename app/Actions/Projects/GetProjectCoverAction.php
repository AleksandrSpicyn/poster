<?php

declare(strict_types=1);

namespace App\Actions\Projects;

use App\Models\Project;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class GetProjectCoverAction
{
    public function run(Project $project): Media
    {
        $file = $project->coverImage();
        abort_unless($file instanceof Media && in_array($file->disk, ['local', 'public', 's3'], true)
            && ($file->disk === 's3' || is_file($file->getPath())), 404);

        return $file;
    }
}
