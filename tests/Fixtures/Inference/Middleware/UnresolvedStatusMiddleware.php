<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Sets a status from configuration, so papyrus cannot know the number.
 */
class UnresolvedStatusMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        $response->setStatusCode((int) config('api.accepted_status'));

        return $response;
    }
}
