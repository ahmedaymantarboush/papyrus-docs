<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\MethodAst;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use Illuminate\Routing\Route;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

/**
 * ResponseMutationReader — what changes a response after the code that decided
 * it.
 *
 * A controller's `return` is not always what the client receives. Middleware
 * can set another status, replace the body or wrap it in an envelope, and the
 * exception handler can do the same to every error response before it leaves
 * the application. This reader follows the route's own middleware and the
 * application's handler source and reports two things:
 *
 *  - status codes those classes state in a literal, as Evidence, so they join
 *    the documented response set with the class that produces them;
 *  - mutations that change the status or body, as ResponseMutation records, so
 *    the documented body says it is rewritten instead of describing a payload
 *    the client never sees.
 *
 * Only literals are read. A status that comes from config, a database row or a
 * service call is recorded as a mutation papyrus could not resolve, never as a
 * guessed code.
 */
class ResponseMutationReader
{
    protected NodeFinder $finder;

    /** @var array<int, array{evidence: Evidence[], mutations: ResponseMutation[]}> */
    protected array $routes = [];

    /** @var array{evidence: Evidence[], mutations: ResponseMutation[]}|null */
    protected ?array $handler = null;

    public function __construct(
        protected SourceIndex $index,
        protected MiddlewareResolver $middleware,
        protected ExceptionHandlerReader $handlers,
    ) {
        $this->finder = new NodeFinder();
    }

    /**
     * Every mutation on the way out of this route.
     *
     * @return array{evidence: Evidence[], mutations: ResponseMutation[]}
     */
    public function forRoute(Route $route): array
    {
        $key = spl_object_id($route);
        if (isset($this->routes[$key])) {
            return $this->routes[$key];
        }

        $evidence = [];
        $mutations = [];

        foreach (array_keys($this->middleware->expand($route->gatherMiddleware())) as $class) {
            $found = $this->fromMiddleware((string) $class);
            array_push($evidence, ...$found['evidence']);
            array_push($mutations, ...$found['mutations']);
        }

        $handler = $this->fromHandler();
        array_push($evidence, ...$handler['evidence']);
        array_push($mutations, ...$handler['mutations']);

        return $this->routes[$key] = ['evidence' => $evidence, 'mutations' => $mutations];
    }

    /**
     * The route's own middleware classes, read from their handle() source.
     *
     * Framework middleware is not read here: its behaviour is already known by
     * name in MiddlewareResolver, and its source is not the application's.
     *
     * @return array{evidence: Evidence[], mutations: ResponseMutation[]}
     */
    protected function fromMiddleware(string $class): array
    {
        if (! $this->isApplicationClass($class)) {
            return ['evidence' => [], 'mutations' => []];
        }

        // Middleware is a handle() method, or an invokable class.
        $method = $this->index->method($class, 'handle') ?? $this->index->method($class, '__invoke');
        if ($method === null) {
            return ['evidence' => [], 'mutations' => []];
        }

        $by = class_basename($class);
        $original = $this->originalResponseVariables($method);

        return $this->scan(
            nodes: $method->node()->stmts ?? [],
            by: $by,
            file: $method->file(),
            literalReturns: true,
            originalVariables: $original,
            returns: $method->returns(),
            returnPrefix: $by . ' answers ',
        );
    }

    /**
     * The application's exception handler: respond()/respondUsing() closures
     * and handler methods that rewrite every exception response.
     *
     * @return array{evidence: Evidence[], mutations: ResponseMutation[]}
     */
    protected function fromHandler(): array
    {
        if ($this->handler !== null) {
            return $this->handler;
        }

        $evidence = [];
        $mutations = [];

        foreach ($this->handlers->handlerHooks() as $hook) {
            /** @var MethodAst $method */
            $method = $hook['method'];
            $by = $hook['by'];

            $found = $this->scan(
                nodes: $method->node()->stmts ?? [],
                by: $by,
                file: $method->file(),
                literalReturns: false,
                originalVariables: [],
                returns: [],
                returnPrefix: '',
                onErrors: true,
            );

            array_push($mutations, ...$found['mutations']);

            if ($found['mutations'] !== []) {
                array_unshift($mutations, new ResponseMutation(
                    by: $by,
                    kind: ResponseMutation::TRANSFORMER,
                    detail: $by . '::' . $method->name() . '() runs on every exception response',
                    location: $hook['location'],
                    onErrors: true,
                ));
            }
        }

        foreach ($this->handlers->responders() as $responder) {
            $found = $this->scan(
                nodes: $responder['stmts'],
                by: $responder['by'],
                file: $responder['file'],
                literalReturns: false,
                originalVariables: [],
                returns: [],
                returnPrefix: '',
                onErrors: true,
            );

            array_push($mutations, ...$found['mutations']);

            if ($found['mutations'] !== []) {
                array_unshift($mutations, new ResponseMutation(
                    by: $responder['by'],
                    kind: ResponseMutation::TRANSFORMER,
                    detail: $responder['by'] . '() rewrites every exception response',
                    location: $responder['location'],
                    onErrors: true,
                ));
            }
        }

        return $this->handler = ['evidence' => $evidence, 'mutations' => $mutations];
    }

    /**
     * Read one body of source for status literals and response mutations.
     *
     * @param  Node[]  $nodes
     * @param  array<int, string>  $originalVariables  variables assigned from $next(...)
     * @param  array<int, Node\Stmt\Return_>  $returns
     * @return array{evidence: Evidence[], mutations: ResponseMutation[]}
     */
    protected function scan(
        array $nodes,
        string $by,
        string $file,
        bool $literalReturns,
        array $originalVariables,
        array $returns,
        string $returnPrefix,
        bool $onErrors = false,
    ): array {
        $evidence = [];
        $mutations = [];

        if ($literalReturns) {
            foreach ($returns as $return) {
                if ($return->expr === null || $this->mentions($return->expr, $originalVariables)) {
                    continue;
                }

                foreach (StatusLiteral::fromCall($return->expr) as [$code, $detail]) {
                    $evidence[] = new Evidence(
                        source: 'middleware',
                        detail: $returnPrefix . $detail . ' before the controller',
                        confidence: Confidence::Literal,
                        location: basename($file) . ':' . $return->getStartLine(),
                        code: $code,
                    );
                }
            }
        }

        foreach ($this->finder->find($nodes, fn (Node $n) => $n instanceof MethodCall || $n instanceof FuncCall) as $call) {
            if (! $call instanceof MethodCall && ! $call instanceof FuncCall) {
                continue;
            }

            $name = $call->name instanceof Node\Identifier
                ? strtolower($call->name->toString())
                : null;

            if ($name === null) {
                continue;
            }

            $location = basename($file) . ':' . $call->getStartLine();

            if ($name === 'setstatuscode' || $name === 'setstatus') {
                $argument = AstValue::arg($call, 0);
                $code = $argument !== null ? AstValue::int($argument) : null;

                if ($code !== null) {
                    $evidence[] = new Evidence(
                        source: 'middleware',
                        detail: $by . ' sets the status to ' . $code . ' after the controller',
                        confidence: Confidence::Resolved,
                        location: $location,
                        code: $code,
                    );

                    $mutations[] = new ResponseMutation(
                        by: $by,
                        kind: ResponseMutation::STATUS,
                        detail: $by . ' sets the status to ' . $code . ' after the controller',
                        location: $location,
                        code: $code,
                        onErrors: $onErrors,
                    );
                } else {
                    $mutations[] = new ResponseMutation(
                        by: $by,
                        kind: ResponseMutation::STATUS,
                        detail: $by . ' sets the status from a value papyrus cannot resolve',
                        location: $location,
                        onErrors: $onErrors,
                    );
                }

                continue;
            }

            if (in_array($name, ['setdata', 'setcontent', 'setjson', 'setpayload', 'setcallback'], true)) {
                $mutations[] = new ResponseMutation(
                    by: $by,
                    kind: ResponseMutation::BODY,
                    detail: $by . ' rewrites the response body with ' . $name . '() after the controller',
                    location: $location,
                    onErrors: $onErrors,
                );

                continue;
            }

            if ($name === 'json') {
                $payload = AstValue::arg($call, 0);
                if ($payload === null || ! $this->mentions($payload, $originalVariables)) {
                    continue;
                }

                $key = $payload instanceof Array_ ? $this->envelopeKey($payload, $originalVariables) : null;

                if ($key !== null) {
                    $mutations[] = new ResponseMutation(
                        by: $by,
                        kind: ResponseMutation::ENVELOPE,
                        detail: $by . ' wraps the response body in a "' . $key . '" key after the controller',
                        location: $location,
                        envelopeKey: $key,
                        onErrors: $onErrors,
                    );
                } else {
                    $mutations[] = new ResponseMutation(
                        by: $by,
                        kind: ResponseMutation::BODY,
                        detail: $by . ' re-serializes the response body after the controller',
                        location: $location,
                        onErrors: $onErrors,
                    );
                }
            }
        }

        return ['evidence' => $evidence, 'mutations' => $mutations];
    }

    /**
     * The key that holds the original body in a wrapper array, when the array
     * has one.
     */
    protected function envelopeKey(Array_ $array, array $originalVariables): ?string
    {
        foreach ($array->items as $item) {
            if ($item === null || ! $this->mentions($item->value, $originalVariables)) {
                continue;
            }

            $key = $item->key !== null ? AstValue::string($item->key) : null;
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Whether an expression touches the response the controller returned:
     * the variable assigned from $next(...), or a call that reads it.
     *
     * @param  array<int, string>  $originalVariables
     */
    protected function mentions(Node $node, array $originalVariables): bool
    {
        if ($node instanceof Variable && is_string($node->name) && in_array($node->name, $originalVariables, true)) {
            return true;
        }

        if ($node instanceof MethodCall && $node->name instanceof Node\Identifier) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['getdata', 'getcontent', 'getoriginalcontent', 'original'], true)) {
                return true;
            }
        }

        $found = $this->finder->find([$node], function (Node $child) use ($originalVariables) {
            if ($child instanceof Variable && is_string($child->name) && in_array($child->name, $originalVariables, true)) {
                return true;
            }

            return $child instanceof MethodCall
                && $child->name instanceof Node\Identifier
                && in_array(strtolower($child->name->toString()), ['getdata', 'getcontent', 'getoriginalcontent', 'original'], true);
        });

        return $found !== [];
    }

    /**
     * Variables a middleware assigned from $next($request).
     *
     * @return array<int, string>
     */
    protected function originalResponseVariables(MethodAst $method): array
    {
        $variables = [];

        foreach ($method->findInstanceOf(Assign::class) as $assign) {
            if (! $assign instanceof Assign || ! $assign->var instanceof Variable || ! is_string($assign->var->name)) {
                continue;
            }

            $expr = $assign->expr;
            if ($expr instanceof FuncCall && $expr->name instanceof Variable && $expr->name->name === 'next') {
                $variables[] = $assign->var->name;
            }
        }

        return $variables;
    }

    /** Whether a class lives in the application rather than in vendor/. */
    protected function isApplicationClass(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        try {
            $file = (new \ReflectionClass($class))->getFileName();
        } catch (\ReflectionException $e) {
            return false;
        }

        return $file !== false && ! str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR);
    }
}
