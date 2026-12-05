<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Removes a field from the body after the controller produced it.
 */
class BodyRewritingMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $payload = $response->getData(true);
        unset($payload['internal_id']);

        $response->setData($payload);

        return $response;
    }
}
