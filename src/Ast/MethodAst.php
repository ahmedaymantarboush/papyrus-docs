<?php

namespace AhmedTarboush\PapyrusDocs\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * MethodAst — a parsed class method plus the queries the inference layer needs.
 */
class MethodAst
{
    protected NodeFinder $finder;

    /** @var Node[]|null */
    protected ?array $allNodes = null;

    public function __construct(
        protected SourceIndex $index,
        protected string $class,
        protected ClassMethod $node,
        protected string $file,
    ) {
        $this->finder = new NodeFinder();
    }

    public function node(): ClassMethod
    {
        return $this->node;
    }

    public function name(): string
    {
        return $this->node->name->toString();
    }

    public function file(): string
    {
        return $this->file;
    }

    public function className(): string
    {
        return $this->class;
    }

    public function index(): SourceIndex
    {
        return $this->index;
    }

    /** "file:line" for evidence records. */
    public function location(?Node $node = null): string
    {
        $line = $node?->getStartLine() ?? $this->node->getStartLine();

        return basename($this->file) . ':' . $line;
    }

    /** Every node inside the method, in document order. */
    public function allNodes(): array
    {
        if ($this->allNodes === null) {
            $this->allNodes = $this->finder->find($this->node->stmts ?? [], fn (Node $n) => true);
        }

        return $this->allNodes;
    }

    /** @return Node[] */
    public function findInstanceOf(string $nodeClass): array
    {
        return $this->finder->findInstanceOf($this->node->stmts ?? [], $nodeClass);
    }

    /**
     * Return statements that belong to the method body itself, ignoring the
     * bodies of nested closures and arrow functions.
     *
     * @return Return_[]
     */
    public function returns(): array
    {
        $found = [];
        $this->collectReturns($this->node->stmts ?? [], $found);

        return $found;
    }

    protected function collectReturns(array $nodes, array &$found): void
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node) {
                continue;
            }

            if ($node instanceof Closure || $node instanceof ArrowFunction) {
                continue;
            }

            if ($node instanceof Return_) {
                $found[] = $node;
                continue;
            }

            foreach ($node->getSubNodeNames() as $name) {
                $value = $node->{$name};
                if (is_array($value) && $value !== [] && ($value[0] ?? null) instanceof Node) {
                    $this->collectReturns($value, $found);
                } elseif ($value instanceof Node) {
                    $this->collectReturns([$value], $found);
                }
            }
        }
    }

    /**
     * Throw expressions (throw is an expression since PHP 8).
     *
     * @return Node\Expr\Throw_[]
     */
    public function throws(): array
    {
        return $this->findInstanceOf(Node\Expr\Throw_::class);
    }

    /** All call expressions in the method. */
    public function calls(): array
    {
        return $this->finder->find($this->node->stmts ?? [], function (Node $n) {
            return $n instanceof FuncCall || $n instanceof MethodCall || $n instanceof StaticCall || $n instanceof New_;
        });
    }

    /** Calls whose method name matches one of the given names. */
    public function methodCalls(string ...$names): array
    {
        $wanted = array_map('strtolower', $names);

        return array_values(array_filter($this->calls(), function (Node $call) use ($wanted) {
            if (! $call instanceof MethodCall && ! $call instanceof StaticCall) {
                return false;
            }
            if (! $call->name instanceof Node\Identifier) {
                return false;
            }

            return in_array(strtolower($call->name->toString()), $wanted, true);
        }));
    }

    /** Free function calls with one of the given names. */
    public function funcCalls(string ...$names): array
    {
        $wanted = array_map('strtolower', $names);

        return array_values(array_filter($this->calls(), function (Node $call) use ($wanted) {
            return $call instanceof FuncCall
                && $call->name instanceof Node\Name
                && in_array(strtolower($call->name->toString()), $wanted, true);
        }));
    }

    /** The class name of a static call target, when known. */
    public function staticCallClass(StaticCall $call): ?string
    {
        return AstValue::className($call->class);
    }

    /** A short human-readable rendering of an expression, for evidence text. */
    public function describe(Node $node): string
    {
        $printer = new \PhpParser\PrettyPrinter\Standard();
        $expr = $node instanceof Node\Expr ? $node : new Node\Expr\ConstFetch(new Node\Name('null'));
        $text = preg_replace('/\s+/', ' ', $printer->prettyPrintExpr($expr)) ?? '';

        return strlen($text) > 120 ? substr($text, 0, 117) . '...' : $text;
    }
}
