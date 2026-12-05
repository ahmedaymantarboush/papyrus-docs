<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Rewrites the status after the controller has already built the response.
 */
class StatusRewritingMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        if ($request->header('Prefer') === 'respond-async') {
            $response->setStatusCode(203);
        }

        return $response;
    }
}
