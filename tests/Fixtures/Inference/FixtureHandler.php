<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

/**
 * An application handler that decides exception responses itself: render()
 * maps one exception by type, prepareResponse() sets a status it computes.
 */
class FixtureHandler extends ExceptionHandler
{
    public function render($request, Throwable $e)
    {
        if ($e instanceof FixtureGoneException) {
            return response()->json(['message' => 'gone'], 410);
        }

        if ($e instanceof FixtureGuardAndException && $request->expectsJson()) {
            return response()->json(['message' => 'gated'], 428);
        }

        if ($e instanceof FixtureGuardOrException || $e instanceof FixtureGuardOrAltException) {
            return response()->json(['message' => 'unavailable'], 503);
        }

        return $e instanceof FixtureRateLimitException
            ? response()->json(['message' => 'slow down'], 429)
            : parent::render($request, $e);
    }

    protected function prepareResponse($request, Throwable $e)
    {
        $response = parent::prepareResponse($request, $e);

        return $response->setStatusCode($e instanceof FixtureQuotaException ? 402 : 500);
    }
}
