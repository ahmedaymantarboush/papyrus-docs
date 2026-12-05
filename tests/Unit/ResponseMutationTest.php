<?php

/**
 * Responses the application changes after the code that decided them.
 *
 * Every test names the class that does the changing, so a rule that stops
 * firing fails here instead of quietly documenting a body the client never
 * receives.
 */

use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Docs\DocBlockParser;
use AhmedTarboush\PapyrusDocs\Docs\ResponseOverrides;
use AhmedTarboush\PapyrusDocs\Inference\MigrationIndex;
use AhmedTarboush\PapyrusDocs\Inference\ModelIndex;
use AhmedTarboush\PapyrusDocs\Inference\ResourceShapeBuilder;
use AhmedTarboush\PapyrusDocs\Inference\ResponseInference;
use AhmedTarboush\PapyrusDocs\Inference\ReturnAnalyzer;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use AhmedTarboush\PapyrusDocs\Status\ExceptionHandlerReader;
use AhmedTarboush\PapyrusDocs\Status\ExceptionStatusMap;
use AhmedTarboush\PapyrusDocs\Status\MiddlewareResolver;
use AhmedTarboush\PapyrusDocs\Status\ResponseMutation;
use AhmedTarboush\PapyrusDocs\Status\ResponseMutationReader;
use AhmedTarboush\PapyrusDocs\Status\StatusEvidenceCollector;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\BlockingMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\BodyRewritingMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\EnvelopeMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\InvokableStatusMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\StatusRewritingMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\Middleware\UnresolvedStatusMiddleware;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\RuleController;

beforeEach(function () {
    $fixtures = __DIR__ . '/../Fixtures/Inference';

    $this->index = new SourceIndex();
    $migrations = new MigrationIndex($this->index, $fixtures . '/migrations');
    $models = new ModelIndex($this->index, $migrations);
    $resources = new ResourceShapeBuilder($this->index, $models);

    $this->handlers = new class($this->index, [
        $fixtures . '/handler_app.php',
        $fixtures . '/FixtureHandler.php',
    ]) extends ExceptionHandlerReader {
        public function __construct(SourceIndex $index, protected array $files)
        {
            parent::__construct($index);
        }

        protected function handlerFiles(): array
        {
            return $this->files;
        }
    };

    $this->middleware = new MiddlewareResolver(app('router'));
    $this->mutations = new ResponseMutationReader($this->index, $this->middleware, $this->handlers);

    $this->statuses = new StatusEvidenceCollector(
        $this->index,
        new ExceptionStatusMap(),
        $this->middleware,
        $this->handlers,
        $this->mutations,
    );

    $this->returns = new ReturnAnalyzer($this->index, $resources, $models);

    $this->inference = new ResponseInference(
        $this->index,
        $this->statuses,
        $this->returns,
        new ResponseOverrides(),
        $this->mutations,
    );

    $this->routeFor = function (string $method, array $middleware = [], string $uri = '/mutations/{id}'): Illuminate\Routing\Route {
        app('router')->get($uri, [RuleController::class, $method])->middleware($middleware);
        $routes = app('router')->getRoutes()->getRoutes();

        return end($routes);
    };

    $this->evidence = function (string $method, array $middleware = [], string $uri = '/mutations/{id}'): array {
        $route = ($this->routeFor)($method, $middleware, $uri);
        $reflection = new ReflectionMethod(RuleController::class, $method);
        $doc = (new DocBlockParser())->parse($reflection->getDocComment());

        return $this->statuses->collect($route, $reflection, $doc, $this->index->methodFor($reflection));
    };

    $this->infer = function (string $method, array $middleware = [], string $uri = '/mutations/{id}'): array {
        $route = ($this->routeFor)($method, $middleware, $uri);
        $reflection = new ReflectionMethod(RuleController::class, $method);
        $doc = (new DocBlockParser())->parse($reflection->getDocComment());

        return $this->inference->infer($route, $reflection, $doc);
    };

    $this->codes = function (array $evidence): array {
        $codes = [];
        foreach ($evidence as $item) {
            if ($item instanceof Evidence && $item->code !== null) {
                $codes[] = $item->code;
            }
        }

        return array_values(array_unique($codes));
    };
});

it('rule: a middleware that sets a status after the controller contributes that code', function () {
    $evidence = ($this->evidence)('literalAccepted', [StatusRewritingMiddleware::class]);
    $codes = ($this->codes)($evidence);

    expect($codes)->toContain(203);

    $details = implode(' ', array_map(fn ($e) => $e->detail, $evidence));
    expect($details)->toContain('StatusRewritingMiddleware sets the status to 203');

    $sources = array_map(fn ($e) => $e->source, $evidence);
    expect($sources)->toContain('middleware');
});

it('rule: a middleware that answers before the controller contributes its literal code', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted', [BlockingMiddleware::class]));

    expect($codes)->toContain(451);
});

it('rule: a middleware that wraps the body records the envelope and its key', function () {
    $result = ($this->infer)('literalAccepted', [EnvelopeMiddleware::class]);

    $success = $result['responses']->success();
    expect($success)->not->toBeNull()
        ->and($success->envelope)->toBe(['key' => 'data', 'by' => 'EnvelopeMiddleware']);

    $kinds = array_column($result['mutations'], 'kind');
    expect($kinds)->toContain(ResponseMutation::ENVELOPE);

    $envelope = array_values(array_filter($result['mutations'], fn ($m) => $m['kind'] === ResponseMutation::ENVELOPE))[0];
    expect($envelope['envelopeKey'])->toBe('data');
});

it('rule: a middleware that rewrites the body marks the response as rewritten', function () {
    $result = ($this->infer)('literalAccepted', [BodyRewritingMiddleware::class]);

    $success = $result['responses']->success();
    expect($success)->not->toBeNull()
        ->and(array_map(fn ($m) => $m->by, $success->mutations))->toContain('BodyRewritingMiddleware')
        ->and($success->envelope)->toBeNull();
});

it('rule: a status papyrus cannot resolve is recorded without inventing a code', function () {
    $evidence = ($this->evidence)('literalAccepted', [UnresolvedStatusMiddleware::class]);
    $codes = ($this->codes)($evidence);

    expect($codes)->toBe([202]);

    $result = ($this->infer)('literalAccepted', [UnresolvedStatusMiddleware::class]);
    $unresolved = array_values(array_filter(
        $result['mutations'],
        fn ($m) => $m['kind'] === ResponseMutation::STATUS && ! isset($m['code']),
    ));

    expect($unresolved)->not->toBeEmpty()
        ->and($unresolved[0]['detail'])->toContain('cannot resolve');
});

it('rule: map(Exception::class, 402) in the exception handler contributes 402', function () {
    $evidence = ($this->evidence)('throwsQuota');
    $codes = ($this->codes)($evidence);

    expect($codes)->toContain(402);

    $handlerEvidence = array_values(array_filter($evidence, fn ($e) => $e->source === 'handler'));
    expect($handlerEvidence)->not->toBeEmpty()
        ->and($handlerEvidence[0]->detail)->toContain('FixtureQuotaException');
});

it('rule: a Handler render() override contributes the status of its instanceof branch', function () {
    $evidence = ($this->evidence)('throwsGone');
    $codes = ($this->codes)($evidence);

    expect($codes)->toContain(410);

    $handlerEvidence = array_values(array_filter($evidence, fn ($e) => $e->source === 'handler'));
    expect($handlerEvidence)->not->toBeEmpty()
        ->and($handlerEvidence[0]->detail)->toContain('FixtureGoneException');
});

it('rule: an invokable middleware is read through __invoke()', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted', [InvokableStatusMiddleware::class]));

    expect($codes)->toContain(206);
});

it('rule: a ternary in the Handler render() override contributes its branch code', function () {
    $codes = ($this->codes)(($this->evidence)('throwsRateLimited'));

    expect($codes)->toContain(429);
});

it('rule: a render() branch guarded by a conjunction (A && B) still contributes its code', function () {
    $evidence = ($this->evidence)('throwsGuardAnd');

    expect(($this->codes)($evidence))->toContain(428);

    $details = implode(' ', array_map(fn ($e) => $e->detail, $evidence));
    expect($details)->toContain('FixtureGuardAndException');
});

it('rule: a render() branch guarded by a disjunction (A || B) still contributes its code', function () {
    $evidence = ($this->evidence)('throwsGuardOr');

    expect(($this->codes)($evidence))->toContain(503);

    $details = implode(' ', array_map(fn ($e) => $e->detail, $evidence));
    expect($details)->toContain('FixtureGuardOrException');
});

it('rule: a respond() closure branch contributes the code it answers with', function () {
    $codes = ($this->codes)(($this->evidence)('throwsConflict'));

    expect($codes)->toContain(409);
});

it('rule: a handler hook that transforms every exception response is reported on error responses only', function () {
    $withErrors = ($this->infer)('throwsQuota');
    $withoutErrors = ($this->infer)('literalAccepted');

    $transformer = array_values(array_filter(
        $withErrors['mutations'],
        fn ($m) => $m['kind'] === ResponseMutation::TRANSFORMER,
    ));

    expect($transformer)->not->toBeEmpty()
        ->and($transformer[0]['by'])->toBe('FixtureHandler')
        ->and($transformer[0]['detail'])->toContain('prepareResponse');

    expect(array_filter(
        $withoutErrors['mutations'],
        fn ($m) => $m['kind'] === ResponseMutation::TRANSFORMER,
    ))->toBe([]);

    $error = $withErrors['responses']->get(402);
    expect($error)->not->toBeNull()
        ->and(array_map(fn ($m) => $m->kind, $error->mutations))->toContain(ResponseMutation::TRANSFORMER);
});

it('rule: a route with nothing that rewrites its response carries no mutations', function () {
    $result = ($this->infer)('literalAccepted');

    expect($result['mutations'])->toBe([]);

    $success = $result['responses']->success();
    expect($success->mutations)->toBe([])
        ->and($success->envelope)->toBeNull();
});

it('rule: the payload the UI and exporters read carries the mutation', function () {
    $result = ($this->infer)('literalAccepted', [EnvelopeMiddleware::class]);
    $payload = $result['responses']->toArray();

    $success = $payload[(string) $result['responses']->success()->code];

    expect($success['envelope'])->toBe(['key' => 'data', 'by' => 'EnvelopeMiddleware'])
        ->and($success['mutatedBy'])->toContain('EnvelopeMiddleware');
});
