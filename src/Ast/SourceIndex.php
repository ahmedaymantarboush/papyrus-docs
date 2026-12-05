<?php

namespace AhmedTarboush\PapyrusDocs\Ast;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * SourceIndex — one AST parse per file per scan.
 *
 * Every inference path (status codes, content types, response shapes,
 * resource prediction) asks this index instead of running its own regex
 * over the source, so a scan touches each file exactly once.
 */
class SourceIndex
{
    protected Parser $parser;

    protected NodeFinder $finder;

    /** @var array<string, array{stmts: Node\Stmt[], classes: array<string, ClassLike>, mtime: int}> */
    protected array $files = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->finder = new NodeFinder();
    }

    /**
     * Parsed, name-resolved statements for a file.
     *
     * @return Node\Stmt[]
     */
    public function statements(string $path): array
    {
        return $this->load($path)['stmts'];
    }

    /** The class-like node for a fully qualified class name. */
    public function classNode(string $class): ?ClassLike
    {
        $class = ltrim($class, '\\');

        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
            return null;
        }

        try {
            $reflection = new \ReflectionClass($class);
        } catch (\ReflectionException $e) {
            return null;
        }

        $file = $reflection->getFileName();
        if (! $file || ! is_file($file)) {
            return null;
        }

        return $this->load($file)['classes'][strtolower($class)] ?? null;
    }

    /** The AST for a class method, or null when the method cannot be located. */
    public function method(string $class, string $method): ?MethodAst
    {
        $class = ltrim($class, '\\');

        try {
            $reflection = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException $e) {
            return null;
        }

        return $this->methodFor($reflection);
    }

    /** The AST for a reflected method, or null when the method cannot be located. */
    public function methodFor(\ReflectionMethod $reflection): ?MethodAst
    {
        $file = $reflection->getFileName();
        if (! $file || ! is_file($file)) {
            return null;
        }

        $classNode = $this->classNode($reflection->getDeclaringClass()->getName());
        if (! $classNode) {
            return null;
        }

        $startLine = $reflection->getStartLine();
        $byName = null;

        foreach ($classNode->getMethods() as $methodNode) {
            if ($methodNode->name->toString() !== $reflection->getName()) {
                continue;
            }

            if ($methodNode->getStartLine() === $startLine) {
                return new MethodAst($this, $reflection->getDeclaringClass()->getName(), $methodNode, $file);
            }

            $byName ??= $methodNode;
        }

        if ($byName !== null) {
            return new MethodAst($this, $reflection->getDeclaringClass()->getName(), $byName, $file);
        }

        return null;
    }

    /**
     * Parse and index a file (cached by path and mtime).
     *
     * @return array{stmts: Node\Stmt[], classes: array<string, ClassLike>, mtime: int}
     */
    protected function load(string $path): array
    {
        $real = realpath($path) ?: $path;
        $mtime = @filemtime($real) ?: 0;

        if (isset($this->files[$real]) && $this->files[$real]['mtime'] === $mtime) {
            return $this->files[$real];
        }

        $stmts = [];
        $code = @file_get_contents($real);
        if ($code !== false) {
            try {
                $stmts = $this->parser->parse($code) ?? [];
            } catch (\Throwable $e) {
                $stmts = [];
            }
        }

        if ($stmts !== []) {
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());
            $stmts = $traverser->traverse($stmts);
        }

        $classes = [];
        foreach ($this->finder->findInstanceOf($stmts, ClassLike::class) as $classNode) {
            $name = $classNode->namespacedName?->toString();
            if ($name) {
                $classes[strtolower($name)] = $classNode;
            }
        }

        return $this->files[$real] = [
            'stmts'   => $stmts,
            'classes' => $classes,
            'mtime'   => $mtime,
        ];
    }

    /** Number of files parsed in this scan (used by tests and the debug payload). */
    public function parsedFileCount(): int
    {
        return count($this->files);
    }

    public function flush(): void
    {
        $this->files = [];
    }

    /** All class-like nodes in a file, keyed by lowercased FQCN. */
    public function classesIn(string $path): array
    {
        return $this->load($path)['classes'];
    }

    /** The ClassMethod node inside an already-resolved ClassLike. */
    public function methodNode(ClassLike $classNode, string $method): ?ClassMethod
    {
        foreach ($classNode->getMethods() as $methodNode) {
            if ($methodNode->name->toString() === $method) {
                return $methodNode;
            }
        }

        return null;
    }
}
