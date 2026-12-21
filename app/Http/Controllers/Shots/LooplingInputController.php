<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shots;

use App\Http\Controllers\Controller;
use App\Models\GenerationOperation;
use App\Tasks\Shots\ReadLooplingInput;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class LooplingInputController extends Controller
{
    public function __invoke(GenerationOperation $operation, string $binding, ReadLooplingInput $input): BinaryFileResponse
    {
        $path = $input->run($operation, $binding);

        try {
            return $this->privateFile($path)->deleteFileAfterSend();
        } catch (Throwable $exception) {
            File::delete($path);

            throw $exception;
        }
    }
}
