<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class IndexController
{
    /** Прежний адрес списка проектов. */
    public function __invoke(): RedirectResponse
    {
        return to_route(Gate::allows('manageSeries') ? 'series.index' : 'prompts');
    }
}
