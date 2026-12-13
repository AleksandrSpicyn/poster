<?php

declare(strict_types=1);

use AleksandrSpicyn\ScribeMcp\Servers\ApiDocumentationServer;
use App\Http\Middleware\AuthenticatePosterMcp;
use App\Mcp\Servers\PosterServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::local('scribe', ApiDocumentationServer::class);
Mcp::local('poster', PosterServer::class);

Mcp::web('/mcp/production', PosterServer::class)
    ->middleware([AuthenticatePosterMcp::class, 'throttle:60,1'])->name('mcp.production');
