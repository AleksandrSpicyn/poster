<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthenticatePosterMcp
{
    public function __construct(
        #[Config('production.mcp_token_sha256')] private ?string $tokenHash,
        #[Config('production.mcp_read_token_sha256')] private ?string $readTokenHash,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure() || (($this->tokenHash ?? '') === '' && ($this->readTokenHash ?? '') === '')) {
            abort(404);
        }

        $bearer = $request->bearerToken();

        $hash = hash('sha256', $bearer ?? '');
        $readOnly = hash_equals($this->readTokenHash ?? '', $hash);

        if ($bearer === null || $bearer === '' || (! $readOnly && ! hash_equals($this->tokenHash ?? '', $hash))) {
            return response()->json(['error' => 'unauthenticated'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $request->attributes->set('poster_mcp_read_only', $readOnly);
        $request->attributes->set('poster_mcp_actor', 'poster-mcp:' . substr($hash, 0, 12));

        return $next($request);
    }
}
