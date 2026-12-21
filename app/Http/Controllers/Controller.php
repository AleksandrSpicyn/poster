<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Data\PrivateMediaFileData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

abstract class Controller
{
    protected function privateFile(string $path): BinaryFileResponse
    {
        return response()->file($path, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    protected function privateDownload(PrivateMediaFileData $file): BinaryFileResponse
    {
        try {
            return $this->privateFile($file->path)->deleteFileAfterSend($file->temporary);
        } catch (Throwable $exception) {
            if ($file->temporary) {
                File::delete($file->path);
            }

            throw $exception;
        }
    }

    protected function privateMedia(string $source, bool $remote): BinaryFileResponse|RedirectResponse
    {
        return $remote
            ? redirect()->away($source, 302, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'])
            : $this->privateFile($source);
    }

    /** @param array<string, string|int> $parameters */
    protected function intendedDashboard(array $parameters = []): RedirectResponse
    {
        return redirect()->intended(route('dashboard', $parameters, absolute: false));
    }

    protected function withStatus(RedirectResponse $redirect, string $status): RedirectResponse
    {
        return $redirect->with('status', $status);
    }
}
