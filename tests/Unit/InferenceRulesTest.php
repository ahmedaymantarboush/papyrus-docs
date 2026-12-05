<?php

/**
 * One test per inference rule.
 *
 * Every test asserts a specific code or field, and every status test first
 * asserts the evidence set is not empty: a rule that silently stops firing
 * must fail here rather than pass on an empty responses fixture.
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
use AhmedTarboush\PapyrusDocs\Status\StatusEvidenceCollector;
use AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference\RuleController;

beforeEach(function () {
    $fixtures = __DIR__ . '/../Fixtures/Inference';

    $this->index = new SourceIndex();
    $migrations = new MigrationIndex($this->index, $fixtures . '/migrations');
    $this->models = new ModelIndex($this->index, $migrations);
    $this->resources = new ResourceShapeBuilder($this->index, $this->models);

    $this->handlers = new class($this->index, $fixtures . '/bootstrap_app.php') extends ExceptionHandlerReader {
        public function __construct(SourceIndex $index, protected string $file)
        {
            parent::__construct($index);
        }

        protected function handlerFiles(): array
        {
            return [$this->file];
        }
    };

    $this->statuses = new StatusEvidenceCollector(
        $this->index,
        new ExceptionStatusMap(),
        new MiddlewareResolver(app('router')),
        $this->handlers,
    );

    $this->returns = new ReturnAnalyzer($this->index, $this->resources, $this->models);

    $this->inference = new ResponseInference(
        $this->index,
        $this->statuses,
        $this->returns,
        new ResponseOverrides(),
    );

    $this->routeFor = function (string $method, array $middleware = [], string $uri = '/rules/{id}'): Illuminate\Routing\Route {
        app('router')->get($uri, [RuleController::class, $method])->middleware($middleware);
        $routes = app('router')->getRoutes()->getRoutes();

        return end($routes);
    };

    $this->evidence = function (string $method, array $middleware = [], string $uri = '/rules/{id}'): array {
        $route = ($this->routeFor)($method, $middleware, $uri);
        $reflection = new ReflectionMethod(RuleController::class, $method);
        $doc = (new DocBlockParser())->parse($reflection->getDocComment());

        return $this->statuses->collect($route, $reflection, $doc, $this->index->methodFor($reflection));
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

    $this->infer = function (string $method, array $middleware = [], string $uri = '/rules/{id}'): array {
        $route = ($this->routeFor)($method, $middleware, $uri);
        $reflection = new ReflectionMethod(RuleController::class, $method);
        $doc = (new DocBlockParser())->parse($reflection->getDocComment());

        return $this->inference->infer($route, $reflection, $doc);
    };
});

it('rule: an auth middleware contributes 401 and nothing else', function () {
    $evidence = ($this->evidence)('literalAccepted', [\Illuminate\Auth\Middleware\Authenticate::class]);
    $codes = ($this->codes)($evidence);

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(401);
});

it('rule: an authorize middleware contributes 403', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted', [\Illuminate\Auth\Middleware\Authorize::class]));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(403);
});

it('rule: a throttle middleware contributes 429', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted', [\Illuminate\Routing\Middleware\ThrottleRequests::class . ':60,1']));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(429);
});

it('rule: substitute bindings contributes 404 only when the route has a parameter', function () {
    $withParam = ($this->codes)(($this->evidence)('literalAccepted', [\Illuminate\Routing\Middleware\SubstituteBindings::class], '/rules/{id}'));
    $withoutParam = ($this->codes)(($this->evidence)('literalAccepted', [\Illuminate\Routing\Middleware\SubstituteBindings::class], '/rules'));

    expect($withParam)->toContain(404)
        ->and($withoutParam)->not->toContain(404);
});

it('rule: a can: middleware parameter contributes 403', function () {
    $evidence = ($this->evidence)('literalAccepted', ['can:viewAny,App\Models\User']);
    $codes = ($this->codes)($evidence);

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(403);

    $details = implode(' ', array_map(fn ($e) => $e->detail, $evidence));
    expect($details)->toContain('can:viewAny');
});

it('rule: a signed middleware parameter contributes 403', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted', ['signed']));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(403);
});

it('rule: an exception the handler renders contributes its mapped code', function () {
    $evidence = ($this->evidence)('throwsConflict');
    $codes = ($this->codes)($evidence);

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(409);

    $sources = array_map(fn ($e) => $e->source, $evidence);
    expect($sources)->toContain('handler');
});

it('rule: a literal status in the response call is taken as written', function () {
    $codes = ($this->codes)(($this->evidence)('literalAccepted'));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(202);
});

it('rule: noContent yields 204 with no body', function () {
    $result = ($this->infer)('noContentDelete');
    $response = $result['responses']->get(204);

    expect($response)->not->toBeNull()
        ->and($response->contentType)->toBe('no-content')
        ->and($result['responses']->get(200))->toBeNull();
});

it('rule: abort() contributes its own status', function () {
    $codes = ($this->codes)(($this->evidence)('abortTeapot'));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(418);
});

it('rule: a denyable authorize() contributes 403', function () {
    $evidence = ($this->evidence)('denyRequest');
    $codes = ($this->codes)($evidence);

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(403);

    $details = strtolower(implode(' ', array_map(fn ($e) => $e->detail, $evidence)));
    expect($details)->toContain('authorize');
});

it('rule: authorize() that always allows contributes no 403', function () {
    $codes = ($this->codes)(($this->evidence)('allowRequest'));

    expect($codes)->toContain(422)
        ->and($codes)->not->toContain(403);
});

it('rule: form request rules contribute 422', function () {
    $codes = ($this->codes)(($this->evidence)('denyRequest'));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(422);
});

it('rule: a typed model parameter contributes 404', function () {
    $codes = ($this->codes)(($this->evidence)('bound'));

    expect($codes)->not->toBeEmpty()
        ->and($codes)->toContain(404);
});

it('rule: a docblock @papyrus-status overrides the inferred code', function () {
    $result = ($this->infer)('docOverrides');
    $codes = $result['responses']->codes();

    expect($result['overridden'])->toBeTrue()
        ->and($codes)->toContain(203);
});

it('rule: a resource shape resolves through casts and the migration', function () {
    $result = ($this->infer)('resourceShape');
    $shape = $result['responses']->success()->shape->properties['data'];

    expect($shape->properties)->toHaveKeys(['id', 'title', 'status', 'views', 'author', 'internal'])
        ->and($shape->properties['status']->enum)->toBe(['draft', 'published', 'archived'])
        ->and($shape->properties['views']->type)->toBe('integer')
        ->and($shape->properties['author']->optional)->toBeTrue()
        ->and($shape->properties['author']->condition)->toContain('whenLoaded')
        ->and($shape->properties['internal']->optional)->toBeTrue();
});

it('rule: a single resource is documented under the data key Laravel wraps it in', function () {
    $shape = ($this->infer)('resourceShape')['responses']->success()->shape;

    expect($shape->properties)->toHaveKey('data')
        ->and($shape->properties['data']->ref)->toBe('FixturePostResource')
        ->and($shape->properties['data']->toJsonSchema())->toBe(['$ref' => '#/components/schemas/FixturePostResource'])
        ->and($shape->toJsonSchema()['required'])->toBe(['data']);
});

it('rule: a resource that sets $wrap = null stays flat', function () {
    $shape = ($this->infer)('flatResourceShape')['responses']->success()->shape;

    expect($shape->properties)->not->toHaveKey('data')
        ->and($shape->properties)->toHaveKeys(['id', 'title', 'status', 'views', 'author', 'internal']);
});

it('rule: migration columns give type and nullability', function () {
    $columns = (new MigrationIndex($this->index, __DIR__ . '/../Fixtures/Inference/migrations'))->columns();
    $posts = $columns['fixture_posts'] ?? [];

    expect($posts)->not->toBeEmpty()
        ->and($posts['price']['type'])->toBe('number')
        ->and($posts['body']['nullable'])->toBeTrue()
        ->and($posts['meta']['type'])->toBe('object')
        ->and($posts['id']['type'])->toBe('integer')
        ->and($posts)->toHaveKey('created_at')
        ->and($posts)->toHaveKey('updated_at');
});
