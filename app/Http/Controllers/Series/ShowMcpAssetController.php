<?php

declare(strict_types=1);

namespace App\Http\Controllers\Series;

use App\Actions\Series\GetMcpAssetAction;
use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ShowMcpAssetController extends Controller
{
    public function __invoke(int $project, int $series, int $id, string $sha256, GetMcpAssetAction $action): BinaryFileResponse
    {
        return $this->privateDownload($action->run($project, $series, $id, $sha256))->setContentDisposition('attachment');
    }
}
