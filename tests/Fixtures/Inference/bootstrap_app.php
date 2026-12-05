<?php

use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\FixtureConflictException;
use Illuminate\Foundation\Application;

return Application::configure(basePath: __DIR__)
    ->withExceptions(function ($exceptions) {
        $exceptions->renderable(function (FixtureConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        });
    })->create();
