<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Answers before the controller for one kind of request.
 */
class BlockingMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user() === null) {
            return response()->json(['message' => 'Blocked'], 451);
        }

        return $next($request);
    }
}
