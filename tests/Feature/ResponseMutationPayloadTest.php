<?php

/**
 * The mutation has to survive the whole path: scan → payload → exporters.
 * A rule that only exists in the inference unit is not in the docs.
 */

use AhmedTarboush\PapyrusDocs\Exporters\OpenApiGenerator;
use AhmedTarboush\PapyrusDocs\PapyrusGenerator;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\EnvelopeMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\StatusRewritingMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\RuleController;
use Illuminate\Support\Facades\Route;

it('carries a wrapped body into the payload the UI and exporters read', function () {
    Route::middleware(EnvelopeMiddleware::class)->get('/mutating', [RuleController::class, 'literalAccepted']);

    $schema = app(PapyrusGenerator::class)->scan(true);

    $route = collect($schema)
        ->flatMap(fn ($group) => $group['routes'])
        ->first(fn ($route) => $route->uri === 'mutating');

    expect($route)->not->toBeNull()
        ->and($route->responseMutations)->not->toBeEmpty();

    $mutation = $route->responseMutations[0];
    expect($mutation['by'])->toBe('EnvelopeMiddleware')
        ->and($mutation['kind'])->toBe('envelope')
        ->and($mutation['envelopeKey'])->toBe('data');

    $success = $route->responses['202'];
    expect($success['envelope'])->toBe(['key' => 'data', 'by' => 'EnvelopeMiddleware'])
        ->and($success['mutatedBy'])->toContain('EnvelopeMiddleware');

    $spec = (new OpenApiGenerator())->generate($schema);
    $description = $spec['paths']['/mutating']['get']['responses']['202']['description'];

    expect($description)->toContain('wrapped in a "data" key by EnvelopeMiddleware');
});

it('documents the status a middleware sets after the controller', function () {
    Route::middleware(StatusRewritingMiddleware::class)->get('/rewritten', [RuleController::class, 'literalAccepted']);

    $schema = app(PapyrusGenerator::class)->scan(true);

    $route = collect($schema)
        ->flatMap(fn ($group) => $group['routes'])
        ->first(fn ($route) => $route->uri === 'rewritten');

    expect($route)->not->toBeNull()
        ->and(array_keys($route->responses))->toContain(203);

    $evidence = $route->responses['203']['evidence'];
    expect(implode(' ', array_column($evidence, 'detail')))->toContain('StatusRewritingMiddleware');
});
