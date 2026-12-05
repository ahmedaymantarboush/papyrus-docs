<?php

use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\FixtureConflictException;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\FixtureQuotaException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Response;
use Throwable;

return Application::configure(basePath: __DIR__)
    ->withExceptions(function ($exceptions) {
        $exceptions->map(FixtureQuotaException::class, 402);

        $exceptions->respond(function (Response $response, Throwable $e) {
            if ($e instanceof FixtureConflictException) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return $response;
        });
    })->create();
