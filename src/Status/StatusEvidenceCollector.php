<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\MethodAst;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Docs\ParsedDoc;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use Illuminate\Routing\Route;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;


/**
 * StatusEvidenceCollector — every status code a route can answer with, and the
 * reason we believe it.
 *
 * Nothing is added because of the HTTP method, the route shape, or the
 * presence of a form request on its own. Each code comes from a literal in the
 * source, a resolved middleware class, the exception handler, a @throws tag, or
 * a framework convention named as such.
 */
class StatusEvidenceCollector
{
    public function __construct(
        protected SourceIndex $index,
        protected ExceptionStatusMap $exceptions,
        protected MiddlewareResolver $middleware,
        protected ExceptionHandlerReader $handlers,
    ) {
    }

    /**
     * @return Evidence[]
     */
    public function collect(Route $route, \ReflectionMethod $reflection, ParsedDoc $doc, ?MethodAst $ast): array
    {
        return array_merge(
            $ast ? $this->fromSource($ast) : [],
            $this->fromMiddleware($route),
            $this->fromHandler($ast),
            $this->fromDocBlock($doc),
            $this->fromRequestShape($route, $reflection),
        );
    }

    /**
     * Status codes written in the controller's own source.
     *
     * @return Evidence[]
     */
    protected function fromSource(MethodAst $ast): array
    {
        $evidence = [];

        // `response()->json(...)` — the inner response() is not a response of
        // its own, so it must not contribute a 200.
        $consumed = [];
        foreach ($ast->methodCalls('json', 'noContent', 'download', 'streamDownload', 'file') as $call) {
            if ($call instanceof MethodCall && $call->var instanceof FuncCall) {
                $consumed[spl_object_id($call->var)] = true;
            }
        }

        foreach ($ast->calls() as $call) {
            if (isset($consumed[spl_object_id($call)])) {
                continue;
            }

            $found = $this->statusesFromCall($call);
            foreach ($found as [$code, $detail]) {
                $evidence[] = new Evidence(
                    source: 'source',
                    detail: $detail,
                    confidence: Confidence::Literal,
                    location: $ast->location($call),
                    code: $code,
                );
            }
        }

        foreach ($ast->throws() as $throw) {
            $class = $this->thrownClass($throw);
            if ($class === null) {
                continue;
            }

            $resolved = $this->exceptions->resolve($class);
            if ($resolved === null) {
                continue;
            }

            $evidence[] = new Evidence(
                source: 'throw',
                detail: 'throws ' . class_basename($class),
                confidence: $resolved['confidence'],
                location: $ast->location($throw),
                code: $resolved['code'],
            );
        }

        // findOrFail / firstOrFail / sole() → 404 by framework convention
        foreach ($ast->methodCalls('findOrFail', 'firstOrFail', 'sole') as $call) {
            $evidence[] = new Evidence(
                source: 'source',
                detail: $call->name->toString() . '() throws ModelNotFoundException',
                confidence: Confidence::Convention,
                location: $ast->location($call),
                code: 404,
            );
        }

        // Explicit authorization calls
        foreach ($ast->methodCalls('authorize') as $call) {
            $evidence[] = new Evidence(
                source: 'source',
                detail: 'authorize() throws AuthorizationException',
                confidence: Confidence::Resolved,
                location: $ast->location($call),
                code: 403,
            );
        }

        foreach ($ast->methodCalls('validate', 'validateWithBag') as $call) {
            $evidence[] = new Evidence(
                source: 'source',
                detail: $call->name->toString() . '() throws ValidationException',
                confidence: Confidence::Resolved,
                location: $ast->location($call),
                code: 422,
            );
        }

        return $evidence;
    }

    /**
     * @return array<int, array{0: int, 1: string}>
     */
    protected function statusesFromCall(Node $call): array
    {
        $found = [];

        if ($call instanceof FuncCall && $call->name instanceof Node\Name) {
            $name = strtolower($call->name->toString());

            if ($name === 'response') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'response(..., ' . $code . ')'];
                }
            }

            if ($name === 'abort') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 500, 'abort(' . ($code ?? 500) . ')'];
            }

            if ($name === 'abort_if' || $name === 'abort_unless') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, $name . '(..., ' . $code . ')'];
                }
            }

            if ($name === 'redirect' || $name === 'back') {
                $found[] = [302, $name . '() redirects'];
            }

            if ($name === 'view') {
                $found[] = [200, 'view() renders HTML'];
            }

            if ($name === 'download' || $name === 'streamDownload') {
                $found[] = [200, $name . '() streams a file'];
            }

            if ($name === 'response' && $call->getArgs() === []) {
                $found[] = [200, 'response() with no status defaults to 200'];
            }
        }

        if ($call instanceof MethodCall && $call->name instanceof Node\Identifier) {
            $name = strtolower($call->name->toString());

            if ($name === 'json') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'response()->json(..., ' . $code . ')'];
                }
            }

            if ($name === 'nocontent') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 204, 'noContent() answers ' . ($code ?? 204)];
            }
        }

        if ($call instanceof StaticCall && $call->name instanceof Node\Identifier) {
            $name = strtolower($call->name->toString());
            $class = $call->class instanceof Node\Name ? AstValue::className($call->class) : null;

            if (in_array($name, ['make', 'json'], true) && $class !== null && $this->isResponseClass($class)) {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, class_basename($class) . '::' . $name . '(..., ' . $code . ')'];
                }
            }

            if ($name === 'nocontent') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 204, class_basename((string) $class) . '::noContent() answers ' . ($code ?? 204)];
            }

            if ($name === 'to' || $name === 'route' || $name === 'back') {
                if ($class !== null && is_a($class, \Illuminate\Support\Facades\Redirect::class, true) === false) {
                    // Redirect::to() and friends
                }
                if ($class !== null && str_contains($class, 'Redirect')) {
                    $found[] = [302, class_basename($class) . '::' . $name . '() redirects'];
                }
            }
        }

        if ($call instanceof New_) {
            $class = AstValue::className($call->class);
            if ($class !== null && is_a($class, \Symfony\Component\HttpFoundation\Response::class, true)) {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'new ' . class_basename($class) . '(..., ' . $code . ')'];
                }
            }
        }

        return $found;
    }

    protected function isResponseClass(string $class): bool
    {
        return is_a($class, \Symfony\Component\HttpFoundation\Response::class, true);
    }

    protected function thrownClass(Node $throw): ?string
    {
        if (! $throw instanceof \PhpParser\Node\Expr\Throw_) {
            return null;
        }

        $expr = $throw->expr;
        if ($expr instanceof New_) {
            return AstValue::className($expr->class);
        }

        return null;
    }

    /**
     * Codes produced by the resolved middleware stack.
     *
     * @return Evidence[]
     */
    protected function fromMiddleware(Route $route): array
    {
        $classes = $this->middleware->expand($route->gatherMiddleware());
        $evidence = [];

        foreach ($this->middleware->codes($classes, $route->parameterNames() !== []) as $code => $entries) {
            foreach ($entries as $entry) {
                $evidence[] = new Evidence(
                    source: 'middleware',
                    detail: $entry['detail'],
                    confidence: $entry['confidence'],
                    location: class_basename($entry['class']),
                    code: $code,
                );
            }
        }

        return $evidence;
    }

    /**
     * Codes the application's exception handler produces, for the exceptions
     * this route can actually raise. A handler mapping is not evidence that
     * every route in the app answers with that code.
     *
     * @return Evidence[]
     */
    protected function fromHandler(?MethodAst $ast): array
    {
        $evidence = [];

        if ($ast === null) {
            return $evidence;
        }

        foreach ($this->handlers->mappings() as $exception => $mapping) {
            if (! $this->canRaise($ast, $exception)) {
                continue;
            }

            $evidence[] = new Evidence(
                source: 'handler',
                detail: class_basename($exception) . ' is rendered as ' . $mapping['code'] . ' by the exception handler',
                confidence: $mapping['confidence'],
                location: $mapping['location'],
                code: $mapping['code'],
            );
        }

        return $evidence;
    }

    /**
     * Whether this method can raise an exception the handler maps.
     *
     * Direct throws count, and so does one hop into an application class the
     * method calls (a service that throws the exception).
     */
    protected function canRaise(MethodAst $ast, string $exceptionClass): bool
    {
        foreach ($ast->throws() as $throw) {
            $class = $this->thrownClass($throw);
            if ($class !== null && $this->isSameOrSubclass($class, $exceptionClass)) {
                return true;
            }
        }

        foreach ($ast->calls() as $call) {
            $class = $this->calledClass($call);
            if ($class === null || ! $this->isApplicationClass($class)) {
                continue;
            }

            $method = $call instanceof \PhpParser\Node\Expr\MethodCall || $call instanceof \PhpParser\Node\Expr\StaticCall
                ? ($call->name instanceof Node\Identifier ? $call->name->toString() : null)
                : '__construct';

            if ($method === null) {
                continue;
            }

            $callee = $this->index->method($class, $method);
            if ($callee === null) {
                continue;
            }

            foreach ($callee->throws() as $throw) {
                $thrown = $this->thrownClass($throw);
                if ($thrown !== null && $this->isSameOrSubclass($thrown, $exceptionClass)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function calledClass(Node $call): ?string
    {
        if ($call instanceof StaticCall) {
            return AstValue::className($call->class);
        }

        if ($call instanceof New_) {
            return AstValue::className($call->class);
        }

        return null;
    }

    protected function isSameOrSubclass(string $class, string $parent): bool
    {
        if (class_exists($class) && class_exists($parent)) {
            return is_a($class, $parent, true);
        }

        return class_basename($class) === class_basename($parent);
    }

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

    /**
     * Codes declared with @throws.
     *
     * @return Evidence[]
     */
    protected function fromDocBlock(ParsedDoc $doc): array
    {
        $evidence = [];

        foreach ($doc->throws as $exception => $reason) {
            $resolved = $this->exceptions->resolve($exception);
            if ($resolved === null) {
                continue;
            }

            $evidence[] = new Evidence(
                source: 'docblock',
                detail: '@throws ' . class_basename($exception),
                confidence: $resolved['confidence'],
                location: 'docblock',
                code: $resolved['code'],
            );
        }

        return $evidence;
    }

    /**
     * Framework conventions that follow from the request shape: validation
     * failures from a FormRequest, authorization failures when authorize() is
     * not a literal true, and 404 from implicit model binding.
     *
     * @return Evidence[]
     */
    protected function fromRequestShape(Route $route, \ReflectionMethod $reflection): array
    {
        $evidence = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $class = $type->getName();

            if (is_subclass_of($class, \Illuminate\Foundation\Http\FormRequest::class)) {
                $evidence[] = new Evidence(
                    source: 'formrequest',
                    detail: class_basename($class) . ' rejects invalid input with 422',
                    confidence: Confidence::Convention,
                    location: class_basename($class),
                    code: 422,
                );

                $authorize = $this->authorizeOutcome($class);
                if ($authorize === 'denies') {
                    $evidence[] = new Evidence(
                        source: 'formrequest',
                        detail: class_basename($class) . '::authorize() returns false',
                        confidence: Confidence::Literal,
                        location: class_basename($class),
                        code: 403,
                    );
                } elseif ($authorize === 'conditional') {
                    $evidence[] = new Evidence(
                        source: 'formrequest',
                        detail: class_basename($class) . '::authorize() can deny',
                        confidence: Confidence::Convention,
                        location: class_basename($class),
                        code: 403,
                    );
                }
            }

            if ($this->isModel($class)) {
                $evidence[] = new Evidence(
                    source: 'binding',
                    detail: class_basename($class) . ' binding answers 404 when the record is missing',
                    confidence: Confidence::Convention,
                    location: class_basename($class),
                    code: 404,
                );
            }
        }

        return $evidence;
    }

    /** @return 'allows'|'denies'|'conditional' */
    protected function authorizeOutcome(string $formRequest): string
    {
        $ast = $this->index->method($formRequest, 'authorize');
        if ($ast === null) {
            return 'allows';
        }

        foreach ($ast->returns() as $return) {
            if ($return->expr === null) {
                return 'conditional';
            }

            $resolved = AstValue::resolve($return->expr);
            if ($resolved['known']) {
                return $resolved['value'] === true ? 'allows' : 'denies';
            }

            return 'conditional';
        }

        return 'conditional';
    }

    protected function isModel(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class);
    }
}
