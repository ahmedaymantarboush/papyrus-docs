<?php

use AhmedTarboush\PapyrusDocs\Docs\DoxygenSource;
use AhmedTarboush\PapyrusDocs\PapyrusGenerator;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\RuleController;

beforeEach(function () {
    $this->doxygenPath = __DIR__ . '/../Fixtures/Inference/doxygen';
    config()->set('papyrus.doxygen.path', $this->doxygenPath);
});

it('reads a member into the same ParsedDoc the docblock parser produces', function () {
    $doc = (new DoxygenSource())->for(RuleController::class, 'doxygenOnly');

    expect($doc)->not->toBeNull()
        ->and($doc->source)->toBe('doxygen')
        ->and($doc->summary)->toContain('C++ core')
        ->and($doc->tag('papyrus-status')->value)->toBe('202')
        ->and($doc->tag('papyrus-description')->value)->toContain('accepted by the core');
});

it('is disabled when no path is configured', function () {
    config()->set('papyrus.doxygen.path', null);

    $source = new DoxygenSource();

    expect($source->enabled())->toBeFalse()
        ->and($source->docs())->toBe([])
        ->and($source->for(RuleController::class, 'doxygenOnly'))->toBeNull();
});

it('documents the ALIASES a Doxyfile needs', function () {
    $snippet = (new DoxygenSource())->aliasesSnippet();

    expect($snippet)->toContain('ALIASES += papyrus-status')
        ->and($snippet)->toContain('ALIASES += papyrus-response')
        ->and($snippet)->toContain('ALIASES += papyrus-bodyParam');
});

it('lets a method with no docblock take its documentation from Doxygen', function () {
    app('router')->get('/doxygen-only', [RuleController::class, 'doxygenOnly']);

    $schema = (new PapyrusGenerator())->scan(fresh: true);
    $route = collect($schema)->flatMap(fn ($group) => $group['routes'])
        ->first(fn ($route) => $route->uri === 'doxygen-only');

    expect($route)->not->toBeNull()
        ->and(array_keys($route->responses))->toContain(202)
        ->and($route->docSource)->toBe('doxygen')
        ->and($route->doxygenAliases)->toContain('ALIASES += papyrus-status');
});

it('marks a docblock-documented route as coming from the docblock', function () {
    app('router')->get('/docblock-source', [RuleController::class, 'docOverrides']);

    $schema = (new PapyrusGenerator())->scan(fresh: true);
    $route = collect($schema)->flatMap(fn ($group) => $group['routes'])
        ->first(fn ($route) => $route->uri === 'docblock-source');

    expect($route)->not->toBeNull()
        ->and($route->docSource)->toBe('docblock')
        ->and($route->doxygenAliases)->toBeNull();
});

it('never lets Doxygen override a real docblock', function () {
    app('router')->get('/doxygen-override', [RuleController::class, 'docOverrides']);

    $schema = (new PapyrusGenerator())->scan(fresh: true);
    $route = collect($schema)->flatMap(fn ($group) => $group['routes'])
        ->first(fn ($route) => $route->uri === 'doxygen-override');

    expect($route)->not->toBeNull()
        ->and(array_keys($route->responses))->toContain(203);
});
