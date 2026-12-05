<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Invokable middleware: there is no handle() to read, only __invoke().
 */
class InvokableStatusMiddleware
{
    public function __invoke(Request $request, Closure $next)
    {
        $response = $next($request);

        $response->setStatusCode(206);

        return $response;
    }
}
