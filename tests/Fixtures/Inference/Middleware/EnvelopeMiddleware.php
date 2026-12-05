<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Wraps whatever the controller returned in a JSON envelope.
 */
class EnvelopeMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        return response()->json([
            'data' => $response->getData(true),
            'meta' => ['api_version' => 2],
        ], $response->getStatusCode());
    }
}
