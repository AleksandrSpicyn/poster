<?php

declare(strict_types=1);

namespace App\Http\Controllers\Episodes;

use App\Actions\Upscale\GetUpscaleInputAction;
use App\Http\Controllers\Controller;
use App\Models\VideoUpscaleOperation;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UpscaleInputController extends Controller
{
    public function __invoke(VideoUpscaleOperation $operation, string $checksum, GetUpscaleInputAction $action): BinaryFileResponse
    {
        $response = $this->privateDownload($action->run($operation, $checksum));
        $response->headers->set('Content-Type', 'video/mp4');

        return $response;
    }
}
