<?php

namespace AhmedTarboush\PapyrusDocs\Ast;

use PhpParser\Node;

/**
 * AstValue — static evaluation helpers for AST expressions.
 *
 * Only values that are provably constant at parse time are resolved here.
 * Anything dynamic returns known=false so callers can stay honest instead
 * of guessing.
 */
class AstValue
{
    /**
     * Try to resolve an expression to a PHP value.
     *
     * @return array{known: bool, value: mixed}
     */
    public static function resolve(Node $expr): array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return ['known' => true, 'value' => $expr->value];
        }

        if ($expr instanceof Node\Scalar\Int_) {
            return ['known' => true, 'value' => $expr->value];
        }

        if ($expr instanceof Node\Scalar\Float_) {
            return ['known' => true, 'value' => $expr->value];
        }

        if ($expr instanceof Node\Expr\UnaryMinus) {
            $inner = self::resolve($expr->expr);
            if ($inner['known'] && is_numeric($inner['value'])) {
                return ['known' => true, 'value' => -$inner['value']];
            }
            return ['known' => false, 'value' => null];
        }

        if ($expr instanceof Node\Expr\ConstFetch) {
            $name = strtolower($expr->name->toString());
            return match ($name) {
                'true'  => ['known' => true, 'value' => true],
                'false' => ['known' => true, 'value' => false],
                'null'  => ['known' => true, 'value' => null],
                default => ['known' => false, 'value' => null],
            };
        }

        if ($expr instanceof Node\Expr\Array_) {
            $out = [];
            foreach ($expr->items as $item) {
                if ($item === null || $item->key === null) {
                    $value = self::resolve($item->value);
                    if (! $value['known']) {
                        return ['known' => false, 'value' => null];
                    }
                    $out[] = $value['value'];
                    continue;
                }

                $key = self::resolve($item->key);
                $value = self::resolve($item->value);
                if (! $key['known'] || ! $value['known']) {
                    return ['known' => false, 'value' => null];
                }
                $out[$key['value']] = $value['value'];
            }

            return ['known' => true, 'value' => $out];
        }

        if ($expr instanceof Node\Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier) {
            $class = self::className($expr->class);
            $const = $expr->name->toString();

            // Foo::class is a string, which keeps cast maps and Rule::enum()
            // readable.
            if ($const === 'class' && $class !== null) {
                return ['known' => true, 'value' => $class];
            }
            if ($class && defined($class . '::' . $const)) {
                return ['known' => true, 'value' => constant($class . '::' . $const)];
            }
        }

        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            $left = self::resolve($expr->left);
            $right = self::resolve($expr->right);
            if ($left['known'] && $right['known']) {
                return ['known' => true, 'value' => (string) $left['value'] . (string) $right['value']];
            }
        }

        return ['known' => false, 'value' => null];
    }

    /** Resolve a node to an integer if it is statically known. */
    public static function int(Node $expr): ?int
    {
        $resolved = self::resolve($expr);

        return $resolved['known'] && is_int($resolved['value']) ? $resolved['value'] : null;
    }

    /** Resolve a node to a string if it is statically known. */
    public static function string(Node $expr): ?string
    {
        $resolved = self::resolve($expr);

        return $resolved['known'] && is_string($resolved['value']) ? $resolved['value'] : null;
    }

    /** Resolve a node to an array if it is statically known. */
    public static function array(Node $expr): ?array
    {
        $resolved = self::resolve($expr);

        return $resolved['known'] && is_array($resolved['value']) ? $resolved['value'] : null;
    }

    /** Resolve a class reference node to a fully qualified class name. */
    public static function className(Node $node): ?string
    {
        if ($node instanceof Node\Name) {
            $resolved = $node->getAttribute('resolvedName');
            if ($resolved instanceof Node\Name) {
                return $resolved->toString();
            }

            return $node->toString();
        }

        if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name) {
            $name = self::className($node->class);
            if ($node->name instanceof Node\Identifier && $node->name->toString() === 'class') {
                return $name;
            }
        }

        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
            return self::className($node->class);
        }

        return null;
    }

    /** Read an argument at an index, or null when absent. */
    public static function arg(Node\Expr\CallLike $call, int $index): ?Node
    {
        $args = $call->getArgs();
        if (! isset($args[$index])) {
            return null;
        }

        return $args[$index]->value;
    }

    /** Named-argument aware argument lookup: returns the positional arg or the named one. */
    public static function namedArg(Node\Expr\CallLike $call, string $name, int $position): ?Node
    {
        foreach ($call->getArgs() as $arg) {
            if ($arg->name !== null && $arg->name->toString() === $name) {
                return $arg->value;
            }
        }

        return self::arg($call, $position);
    }
}
