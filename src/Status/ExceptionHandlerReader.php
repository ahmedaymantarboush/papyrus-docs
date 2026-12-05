<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\MethodAst;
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
 * Reads bootstrap/app.php (Laravel 11+) withExceptions(renderable|map|render|
 * respond) closures, an application Handler subclass that overrides render()
 * with per-exception branches, and the legacy app/Exceptions/Handler.php. The
 * result is a global map: a code the handler produces for an exception can
 * come out of any route that throws that exception.
 *
 * respond()/respondUsing() and a Handler's respond()/prepareResponse() are not
 * mappings: they transform a response that already exists, so they are exposed
 * through responders()/handlerHooks() for ResponseMutationReader instead of
 * being read as an exception class.
 */
class ExceptionHandlerReader
{
    protected NodeFinder $finder;

    /** @var array<string, array{code: int, confidence: Confidence, location: string}>|null */
    protected ?array $cache = null;

    /** @var array<int, array{by: string, location: string, method: MethodAst}>|null */
    protected ?array $hooks = null;

    /** @var array<int, array{by: string, location: string, file: string, stmts: array}>|null */
    protected ?array $responders = null;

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

        foreach ($this->handlerHooks() as $hook) {
            /** @var MethodAst $method */
            $method = $hook['method'];
            foreach ($this->branchesIn($method->node()->stmts ?? [], $method->file()) as $branch) {
                $mappings[$branch['class']] ??= [
                    'code'       => $branch['code'],
                    'confidence' => Confidence::Resolved,
                    'location'   => $branch['location'],
                ];
            }
        }

        foreach ($this->responders() as $responder) {
            foreach ($this->branchesIn($responder['stmts'], $responder['file']) as $branch) {
                $mappings[$branch['class']] ??= [
                    'code'       => $branch['code'],
                    'confidence' => Confidence::Resolved,
                    'location'   => $branch['location'],
                ];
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
                && in_array($node->name->toString(), ['renderable', 'map', 'render'], true);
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
                    && in_array($inner->name->toString(), ['renderable', 'map', 'render'], true)) {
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

        // The class arrives as a string, Foo::class, or the closure's own
        // parameter type when the call takes a closure alone.
        $exceptionClass = AstValue::string($args[0]->value);
        if ($exceptionClass !== null) {
            $handlerNode = $args[1]->value ?? null;
        } else {
            $handlerNode = $args[0]->value;
            $exceptionClass = $this->closureParamType($handlerNode);
        }

        if ($exceptionClass === null || $handlerNode === null) {
            return null;
        }

        // map(FooException::class, 402) states the status as a bare value.
        $code = AstValue::int($handlerNode) ?? $this->statusInNode($handlerNode);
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

    /**
     * Handler methods that see every exception response: an application
     * Handler subclass overriding respond(), prepareResponse() or render().
     *
     * @return array<int, array{by: string, location: string, method: MethodAst}>
     */
    public function handlerHooks(): array
    {
        if ($this->hooks !== null) {
            return $this->hooks;
        }

        $hooks = [];

        foreach ($this->handlerFiles() as $file) {
            if (! is_file($file)) {
                continue;
            }

            foreach ($this->index->classesIn($file) as $classNode) {
                // The declared name, not the index key: class_exists() needs
                // the case the file was written with.
                $class = $classNode->namespacedName?->toString();
                if ($class === null || ! class_exists($class)) {
                    continue;
                }

                if (! is_subclass_of($class, \Illuminate\Foundation\Exceptions\Handler::class)) {
                    continue;
                }

                foreach (['respond', 'prepareResponse', 'render'] as $name) {
                    $method = $this->index->method($class, $name);
                    if ($method === null) {
                        continue;
                    }

                    // Only overrides declared by the application class: the
                    // framework's own render() is not the app's behaviour.
                    if (strcasecmp($method->className(), $class) !== 0) {
                        continue;
                    }

                    $hooks[] = [
                        'by'       => class_basename($class),
                        'location' => basename($file) . ':' . $method->node()->getStartLine(),
                        'method'   => $method,
                    ];
                }
            }
        }

        return $this->hooks = $hooks;
    }

    /**
     * respond()/respondUsing() closures registered on withExceptions(). They
     * transform an existing response rather than mapping an exception.
     *
     * @return array<int, array{by: string, location: string, file: string, stmts: array}>
     */
    public function responders(): array
    {
        if ($this->responders !== null) {
            return $this->responders;
        }

        $found = [];

        foreach ($this->handlerFiles() as $file) {
            if (! is_file($file)) {
                continue;
            }

            foreach ($this->finder->findInstanceOf($this->index->statements($file), MethodCall::class) as $call) {
                if (! $call->name instanceof Node\Identifier) {
                    continue;
                }

                $name = strtolower($call->name->toString());
                if (! in_array($name, ['respond', 'respondusing'], true)) {
                    continue;
                }

                $argument = $call->getArgs()[0]->value ?? null;
                if (! $argument instanceof Closure && ! $argument instanceof ArrowFunction) {
                    continue;
                }

                $found[] = [
                    'by'       => 'withExceptions()->' . $name . '()',
                    'location' => basename($file) . ':' . $call->getStartLine(),
                    'file'     => $file,
                    'stmts'    => $argument instanceof ArrowFunction
                        ? [new Node\Stmt\Return_($argument->expr)]
                        : ($argument->stmts ?? []),
                ];
            }
        }

        return $this->responders = $found;
    }

    /**
     * Per-exception branches inside a handler body: `if ($e instanceof Foo)`
     * and `match (true) { $e instanceof Foo => ... }`, each with the status
     * literal that branch answers with.
     *
     * @param  Node[]  $nodes
     * @return array<int, array{class: string, code: int, location: string}>
     */
    protected function branchesIn(array $nodes, string $file): array
    {
        $found = [];

        foreach ($this->finder->findInstanceOf($nodes, Node\Stmt\If_::class) as $if) {
            $class = $this->instanceofClass($if->cond);
            if ($class === null) {
                continue;
            }

            $code = $this->statusInNodes($if->stmts);
            if ($code === null) {
                continue;
            }

            $found[] = [
                'class'    => $class,
                'code'     => $code,
                'location' => basename($file) . ':' . $if->getStartLine(),
            ];
        }

        foreach ($this->finder->findInstanceOf($nodes, Node\Expr\Ternary::class) as $ternary) {
            $class = $this->instanceofClass($ternary->cond);
            if ($class === null) {
                continue;
            }

            $code = $this->statusInNode($ternary->if);
            if ($code === null) {
                continue;
            }

            $found[] = [
                'class'    => $class,
                'code'     => $code,
                'location' => basename($file) . ':' . $ternary->getStartLine(),
            ];
        }

        foreach ($this->finder->findInstanceOf($nodes, Node\Expr\Match_::class) as $match) {
            foreach ($match->arms as $arm) {
                foreach ($arm->conds ?? [] as $cond) {
                    $class = $this->instanceofClass($cond);
                    if ($class === null) {
                        continue;
                    }

                    $code = $this->statusInNode($arm->body);
                    if ($code === null) {
                        continue;
                    }

                    $found[] = [
                        'class'    => $class,
                        'code'     => $code,
                        'location' => basename($file) . ':' . $arm->getStartLine(),
                    ];
                }
            }
        }

        return $found;
    }

    /** The exception class an instanceof condition names, if it names one. */
    protected function instanceofClass(Node $cond): ?string
    {
        if ($cond instanceof Node\Expr\Instanceof_ && $cond->class instanceof Node\Name) {
            return AstValue::className($cond->class);
        }

        if ($cond instanceof Node\Expr\BinaryOp\BooleanAnd
            || $cond instanceof Node\Expr\BinaryOp\BooleanOr
            || $cond instanceof Node\Expr\BinaryOp\LogicalAnd
            || $cond instanceof Node\Expr\BinaryOp\LogicalOr) {
            return $this->instanceofClass($cond->left) ?? $this->instanceofClass($cond->right);
        }

        if ($cond instanceof Node\Expr\BooleanNot) {
            return $this->instanceofClass($cond->expr);
        }

        return null;
    }

    /** @param Node[] $nodes */
    protected function statusInNodes(array $nodes): ?int
    {
        foreach ($this->finder->find($nodes, fn (Node $node) => true) as $node) {
            $code = $this->statusFromCall($node);
            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }
}
