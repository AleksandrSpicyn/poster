<?php

declare(strict_types=1);

namespace App\Http\Controllers\Prompts;

use App\Actions\Prompts\GetPromptMediaAction;
use App\Http\Controllers\Controller;
use App\Models\Prompt;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MediaController extends Controller
{
    public function __invoke(Prompt $prompt, Media $media, GetPromptMediaAction $action, Request $request): BinaryFileResponse
    {
        return $this->privateDownload($action->run($prompt, $media, $request->has('checksum') ? $request->string('checksum')->toString() : null));
    }
}
