<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\NodeFinder;

/**
 * ExceptionHandlerReader — what the application's exception handler maps to
 * which status code.
 *
 * Reads bootstrap/app.php (Laravel 11+) withExceptions(renderable|map|respond|
 * render) closures and the legacy app/Exceptions/Handler.php. The result is a
 * global map: a code the handler produces for an exception can come out of any
 * route that throws that exception.
 */
class ExceptionHandlerReader
{
    protected NodeFinder $finder;

    /** @var array<string, array{code: int, confidence: Confidence, location: string}>|null */
    protected ?array $cache = null;

    public function __construct(protected SourceIndex $index)
    {
        $this->finder = new NodeFinder();
    }

    /**
     * @return array<string, array{code: int, confidence: Confidence, location: string}>
     */
    public function mappings(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $mappings = [];

        foreach ($this->handlerFiles() as $file) {
            if (! is_file($file)) {
                continue;
            }

            $stmts = $this->index->statements($file);
            foreach ($this->handlerCalls($stmts) as $call) {
                $mapping = $this->readCall($call, basename($file));
                if ($mapping !== null) {
                    $mappings[$mapping['class']] = [
                        'code'       => $mapping['code'],
                        'confidence' => Confidence::Resolved,
                        'location'   => $mapping['location'],
                    ];
                }
            }
        }

        return $this->cache = $mappings;
    }

    /** @return string[] */
    protected function handlerFiles(): array
    {
        $files = [];

        if (function_exists('base_path')) {
            $files[] = base_path('bootstrap/app.php');
            $files[] = base_path('app/Exceptions/Handler.php');
        }

        return array_values(array_unique($files));
    }

    /**
     * Calls inside the handler that register an exception mapping.
     *
     * @param  Node[]  $stmts
     * @return MethodCall[]
     */
    protected function handlerCalls(array $stmts): array
    {
        $calls = $this->finder->find($stmts, function (Node $node) {
            return $node instanceof MethodCall
                && $node->name instanceof Node\Identifier
                && in_array($node->name->toString(), ['renderable', 'map', 'respond', 'render'], true);
        });

        $result = [];
        foreach ($calls as $call) {
            $result[] = $call;

            // withExceptions(fn (Exceptions $e) => $e->render(...)) bodies
            foreach ($call->getArgs() as $arg) {
                if ($arg->value instanceof Closure || $arg->value instanceof ArrowFunction) {
                    continue;
                }
            }
        }

        // Also look inside withExceptions closures for nested calls.
        foreach ($this->finder->find($stmts, function (Node $node) {
            return $node instanceof MethodCall
                && $node->name instanceof Node\Identifier
                && $node->name->toString() === 'withExceptions';
        }) as $withExceptions) {
            $closure = $withExceptions->getArgs()[0]->value ?? null;
            if (! $closure instanceof Closure) {
                continue;
            }

            foreach ($this->finder->findInstanceOf($closure->stmts ?? [], MethodCall::class) as $inner) {
                if ($inner->name instanceof Node\Identifier
                    && in_array($inner->name->toString(), ['renderable', 'map', 'respond', 'render'], true)) {
                    $result[] = $inner;
                }
            }
        }

        return $result;
    }

    /**
     * @return array{class: string, code: int, location: string}|null
     */
    protected function readCall(MethodCall $call, string $file): ?array
    {
        $args = $call->getArgs();
        if ($args === []) {
            return null;
        }

        $exceptionClass = null;
        $handlerNode = null;

        if ($args[0]->value instanceof Node\Scalar\String_) {
            $exceptionClass = $args[0]->value->value;
            $handlerNode = $args[1]->value ?? null;
        } else {
            $handlerNode = $args[0]->value;
            $exceptionClass = $this->closureParamType($handlerNode);
        }

        if ($exceptionClass === null || $handlerNode === null) {
            return null;
        }

        $code = $this->statusInNode($handlerNode);
        if ($code === null) {
            return null;
        }

        return [
            'class'    => ltrim($exceptionClass, '\\'),
            'code'     => $code,
            'location' => $file . ':' . $call->getStartLine(),
        ];
    }

    protected function closureParamType(?Node $node): ?string
    {
        if (! $node instanceof Closure && ! $node instanceof ArrowFunction) {
            return null;
        }

        foreach ($node->getParams() as $param) {
            if ($param->type instanceof Node\Name) {
                return AstValue::className($param->type);
            }
            if ($param->type instanceof Node\NullableType && $param->type->type instanceof Node\Name) {
                return AstValue::className($param->type->type);
            }
        }

        return null;
    }

    /** Find a literal status code inside a handler closure. */
    protected function statusInNode(Node $node): ?int
    {
        $candidates = [];

        if ($node instanceof Closure || $node instanceof ArrowFunction) {
            $candidates = $this->finder->find($node->stmts ?? [], fn (Node $n) => true);
            foreach ($node->getParams() as $param) {
                // nothing
            }
        } elseif ($node instanceof Node\Expr) {
            $candidates = [$node];
        }

        foreach ($candidates as $candidate) {
            $code = $this->statusFromCall($candidate);
            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }

    protected function statusFromCall(Node $node): ?int
    {
        if ($node instanceof FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower($node->name->toString());
            if ($name === 'response') {
                $status = AstValue::arg($node, 1);
                if ($status !== null) {
                    return AstValue::int($status);
                }
            }
            if ($name === 'abort') {
                $status = AstValue::arg($node, 0);
                if ($status !== null) {
                    return AstValue::int($status);
                }
            }
        }

        if ($node instanceof MethodCall && $node->name instanceof Node\Identifier) {
            $name = strtolower($node->name->toString());
            if ($name === 'json') {
                $status = AstValue::arg($node, 1);
                if ($status !== null) {
                    return AstValue::int($status);
                }
            }
            if ($name === 'response') {
                return null;
            }
        }

        if ($node instanceof StaticCall && $node->name instanceof Node\Identifier) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['make', 'json', 'to', 'view'], true)) {
                $status = AstValue::arg($node, 1);
                if ($status !== null) {
                    return AstValue::int($status);
                }
            }
        }

        if ($node instanceof New_) {
            $class = AstValue::className($node->class);
            if ($class !== null) {
                $status = AstValue::arg($node, 1);
                if ($status !== null && $this->isResponseClass($class)) {
                    return AstValue::int($status);
                }
            }
        }

        return null;
    }

    protected function isResponseClass(string $class): bool
    {
        return is_a($class, \Symfony\Component\HttpFoundation\Response::class, true)
            || is_a($class, \Symfony\Component\HttpKernel\Exception\HttpException::class, true);
    }
}
