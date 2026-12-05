<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Docs\DocBlockParser;
use AhmedTarboush\PapyrusDocs\Responses\Shape;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Return_;

/**
 * ResourceShapeBuilder — what an API Resource's toArray() really returns.
 *
 * Walks the array literal in toArray(): literal keys, `$this->attribute` typed
 * from the model's casts and migrations, conditionals (whenLoaded / whenHas /
 * when / mergeWhen) kept as optional fields with the condition named, nested
 * resources, and `parent::toArray()` spreads. A cycle between resources stops
 * at the repeat and says so.
 */
class ResourceShapeBuilder
{
    protected DocBlockParser $docs;

    public function __construct(protected SourceIndex $index, protected ModelIndex $models)
    {
        $this->docs = new DocBlockParser();
    }

    public function build(string $resourceClass, ?string $modelHint = null, array $stack = []): Shape
    {
        $resourceClass = ltrim($resourceClass, '\\');

        if (in_array($resourceClass, $stack, true)) {
            return Shape::unknown('resource cycle: ' . implode(' -> ', array_merge($stack, [$resourceClass])));
        }

        $stack[] = $resourceClass;

        $method = $this->index->method($resourceClass, 'toArray');
        if ($method === null) {
            return Shape::unknown('no toArray() method found on ' . class_basename($resourceClass));
        }

        $model = $modelHint ?? $this->modelFor($resourceClass);
        $context = ['model' => $model, 'resource' => $resourceClass, 'stack' => $stack];

        $returns = $method->returns();
        if ($returns === []) {
            return Shape::unknown('toArray() on ' . class_basename($resourceClass) . ' has no return statement');
        }

        $shapes = [];
        foreach ($returns as $return) {
            $shape = $this->returnShape($return, $context);
            if ($shape !== null) {
                $shapes[] = $shape;
            }
        }

        if ($shapes === []) {
            return Shape::unknown('toArray() on ' . class_basename($resourceClass) . ' returns a value this scan cannot read');
        }

        $merged = array_shift($shapes);
        foreach ($shapes as $shape) {
            foreach ($shape->properties as $name => $property) {
                $merged->properties[$name] ??= $property;
            }
        }

        if ($merged->type === Shape::OBJECT) {
            $merged->ref = class_basename($resourceClass);
        }

        return $merged;
    }

    protected function returnShape(Return_ $return, array $context): ?Shape
    {
        if ($return->expr === null) {
            return null;
        }

        $expr = $return->expr;

        if ($this->isParentToArray($expr)) {
            return $this->modelShape($context);
        }

        if ($expr instanceof Expr\MethodCall && $this->methodName($expr) === 'merge') {
            $base = $this->arrayShape($expr->var, $context);
            $extra = AstValue::arg($expr, 0);

            return $extra instanceof Expr\Array_ ? $this->mergeShape($base, $this->arrayShape($extra, $context)) : $base;
        }

        return $this->valueShape($expr, $context);
    }

    protected function isParentToArray(Node $expr): bool
    {
        return $expr instanceof Expr\StaticCall
            && $expr->class instanceof Node\Name
            && strtolower($expr->class->toString()) === 'parent'
            && $expr->name instanceof Node\Identifier
            && $expr->name->toString() === 'toArray';
    }

    protected function modelShape(array $context): Shape
    {
        $model = $context['model'] ?? null;

        return $model !== null
            ? $this->models->shape($model)
            : Shape::unknown('parent::toArray() used but the wrapped model could not be resolved');
    }

    /**
     * Shape for an array literal, including merges and spreads.
     */
    protected function arrayShape(Node $expr, array $context): Shape
    {
        if (! $expr instanceof Expr\Array_) {
            return Shape::unknown('expected an array literal');
        }

        $properties = [];

        foreach ($expr->items as $item) {
            if ($item === null) {
                continue;
            }

            // ...$spread or ...parent::toArray($request)
            if ($item->unpack) {
                $spread = $this->valueShape($item->value, $context);
                if ($spread !== null) {
                    foreach ($spread->properties as $name => $property) {
                        $properties[$name] = $property;
                    }
                }
                continue;
            }

            // $this->mergeWhen($cond, [...]) merges keys that may be absent.
            if ($item->key === null && $this->isMergeWhen($item->value)) {
                /** @var Expr\MethodCall $call */
                $call = $item->value;
                $inner = AstValue::arg($call, 1);
                $condition = AstValue::arg($call, 0);
                $merged = $inner instanceof Expr\Array_ ? $this->arrayShape($inner, $context) : null;
                if ($merged !== null) {
                    foreach ($merged->properties as $name => $property) {
                        $property = clone $property;
                        $property->optional = true;
                        $property->condition = $condition !== null
                            ? $this->describe($condition)
                            : 'mergeWhen condition is true';
                        $properties[$name] = $property;
                    }
                }
                continue;
            }

            $key = $item->key !== null ? AstValue::resolve($item->key) : ['known' => false, 'value' => null];
            $name = $key['known'] ? (string) $key['value'] : null;

            $shape = $this->valueShape($item->value, $context);
            if ($shape === null) {
                continue;
            }

            if ($name === null) {
                // Unkeyed value that expanded to an object: merge it in.
                foreach ($shape->properties as $childName => $childShape) {
                    $properties[$childName] = $childShape;
                }
                continue;
            }

            $properties[$name] = $shape;
        }

        return Shape::object($properties);
    }

    protected function mergeShape(Shape $base, Shape $extra): Shape
    {
        foreach ($extra->properties as $name => $property) {
            $base->properties[$name] ??= $property;
        }

        return $base;
    }

    /**
     * The shape of a single value expression inside toArray().
     */
    protected function valueShape(Node $expr, array $context): ?Shape
    {
        // Conditional helpers
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $name = $expr->name->toString();

            if (in_array($name, ['whenLoaded', 'whenHas', 'whenNotNull', 'when'], true)) {
                return $this->conditionalShape($expr, $context, $name);
            }

            if ($name === 'merge' || $name === 'mergeWhen') {
                $inner = AstValue::arg($expr, $name === 'mergeWhen' ? 1 : 0);
                if ($inner instanceof Expr\Array_) {
                    return $this->arrayShape($inner, $context);
                }
            }

            // $this->created_at->toIso8601String() and friends
            if ($expr->var instanceof Expr\PropertyFetch) {
                $base = $this->valueShape($expr->var, $context);

                return $base !== null && $base->type === Shape::STRING
                    ? $base
                    : Shape::scalar(Shape::STRING, ['description' => 'formatted by ' . $name . '()']);
            }
        }

        if ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this') {
            return $this->thisPropertyShape($expr, $context);
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name) {
            $class = AstValue::className($expr->class);
            $method = $expr->name instanceof Node\Identifier ? $expr->name->toString() : null;

            if ($class !== null && $method !== null && $this->isResource($class)) {
                $argument = AstValue::arg($expr, 0);

                if ($method === 'collection') {
                    return $this->withCondition(
                        Shape::arrayOf($this->build($class, null, $context['stack'] ?? [])),
                        $argument,
                    );
                }
                if (in_array($method, ['make', 'toArray'], true)) {
                    return $this->withCondition($this->build($class, null, $context['stack'] ?? []), $argument);
                }
            }
        }

        if ($expr instanceof Expr\New_) {
            $class = AstValue::className($expr->class);
            if ($class !== null && $this->isResource($class)) {
                return $this->withCondition(
                    $this->build($class, null, $context['stack'] ?? []),
                    AstValue::arg($expr, 0),
                );
            }
            if ($class !== null && class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                return $this->models->shape($class);
            }
        }

        if ($expr instanceof Expr\Array_) {
            return $this->arrayShape($expr, $context);
        }

        if ($expr instanceof Expr\Cast) {
            $inner = $this->valueShape($expr->expr, $context);
            $type = match (get_class($expr)) {
                Expr\Cast\Int_::class, Expr\Cast\Double::class => Shape::NUMBER,
                Expr\Cast\Bool_::class => Shape::BOOLEAN,
                Expr\Cast\String_::class => Shape::STRING,
                default => null,
            };

            if ($type !== null) {
                return Shape::scalar($type, $inner !== null ? ['nullable' => $inner->nullable] : []);
            }
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $left = $this->valueShape($expr->left, $context);
            if ($left !== null) {
                $copy = clone $left;
                $copy->nullable = true;

                return $copy;
            }
        }

        if ($expr instanceof Expr\Ternary) {
            $shape = $expr->if !== null
                ? $this->valueShape($expr->if, $context)
                : $this->valueShape($expr->cond, $context);

            return $shape !== null ? clone $shape : null;
        }

        $resolved = AstValue::resolve($expr);
        if ($resolved['known']) {
            return $this->shapeForValue($resolved['value']);
        }

        return null;
    }

    /**
     * A nested resource is only present when its own argument is present, e.g.
     * `new UserResource($this->whenLoaded('user'))`.
     */
    protected function withCondition(Shape $shape, ?Node $argument): Shape
    {
        if ($argument === null || ! $argument instanceof Expr\MethodCall || ! $argument->name instanceof Node\Identifier) {
            return $shape;
        }

        $helperName = $argument->name->toString();
        $helper = strtolower($helperName);
        if (! in_array($helper, ['whenloaded', 'whenhas', 'when', 'whennotnull'], true)) {
            return $shape;
        }

        $value = AstValue::arg($argument, 0);
        $shape = clone $shape;
        $shape->optional = true;
        $shape->condition = $helperName . '(' . ($value !== null ? $this->describe($value) : '?') . ')';

        return $shape;
    }

    protected function conditionalShape(Expr\MethodCall $call, array $context, string $helper): Shape
    {
        $argument = AstValue::arg($call, 0);
        $condition = $call->name->toString() . '(' . ($argument !== null ? $this->describe($argument) : '?') . ')';

        $value = match ($helper) {
            'whenLoaded', 'whenHas' => AstValue::arg($call, 1),
            'when'                  => AstValue::arg($call, 1),
            'whenNotNull'           => $argument,
            default                 => null,
        };

        if ($value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction) {
            $returned = $this->closureReturn($value);
            $shape = $returned !== null ? $this->valueShape($returned, $context) : null;
        } elseif ($value !== null) {
            $shape = $this->valueShape($value, $context);
        } else {
            $shape = null;
        }

        if ($shape === null && ($helper === 'whenLoaded' || $helper === 'whenHas')) {
            $attribute = $argument !== null ? AstValue::string($argument) : null;
            $model = $context['model'] ?? null;
            $shape = $attribute !== null && $model !== null ? $this->models->attribute($model, $attribute) : null;
        }

        $shape ??= Shape::unknown('value behind ' . $condition . ' could not be read');
        $shape = clone $shape;
        $shape->optional = true;
        $shape->condition = $condition;

        return $shape;
    }

    protected function closureReturn(Expr\Closure|Expr\ArrowFunction $closure): ?Node
    {
        if ($closure instanceof Expr\ArrowFunction) {
            return $closure->expr;
        }

        $finder = new \PhpParser\NodeFinder();
        $returns = $finder->findInstanceOf($closure->stmts ?? [], Return_::class);

        return $returns[0]->expr ?? null;
    }

    protected function thisPropertyShape(Expr\PropertyFetch $fetch, array $context): Shape
    {
        $property = $fetch->name instanceof Node\Identifier ? $fetch->name->toString() : null;
        if ($property === null) {
            return Shape::unknown('dynamic property on $this');
        }

        if ($property === 'collection') {
            $model = $context['model'] ?? null;

            return $model !== null
                ? Shape::arrayOf($this->models->shape($model))
                : Shape::unknown('$this->collection used but the wrapped model could not be resolved');
        }

        if ($property === 'resource') {
            return $this->modelShape($context);
        }

        $model = $context['model'] ?? null;
        if ($model === null) {
            return Shape::unknown('model for ' . class_basename($context['resource'] ?? 'resource') . ' not resolved, so $this->' . $property . ' is untyped');
        }

        $shape = $this->models->attribute($model, $property);
        if ($shape !== null) {
            return $shape;
        }

        return Shape::unknown('$this->' . $property . ' is not a column, cast or relation of ' . class_basename($model));
    }

    protected function shapeForValue(mixed $value): Shape
    {
        return match (true) {
            is_bool($value)  => Shape::scalar(Shape::BOOLEAN, ['example' => $value]),
            is_int($value)   => Shape::scalar(Shape::INTEGER, ['example' => $value]),
            is_float($value) => Shape::scalar(Shape::NUMBER, ['example' => $value]),
            is_string($value) => Shape::scalar(Shape::STRING, ['example' => $value]),
            $value === null  => new Shape(type: Shape::NULL, nullable: true),
            is_array($value) => Shape::arrayOf(Shape::unknown('literal array contents')),
            default          => Shape::unknown('literal value of type ' . get_debug_type($value)),
        };
    }

    protected function isMergeWhen(Node $expr): bool
    {
        return $expr instanceof Expr\MethodCall && $this->methodName($expr) === 'mergeWhen';
    }

    protected function methodName(Expr\MethodCall $call): ?string
    {
        return $call->name instanceof Node\Identifier ? $call->name->toString() : null;
    }

    protected function isResource(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, \Illuminate\Http\Resources\Json\JsonResource::class);
    }

    /** The model a resource wraps: @mixin, then the usual naming convention. */
    public function modelFor(string $resourceClass): ?string
    {
        try {
            $reflection = new \ReflectionClass($resourceClass);
        } catch (\ReflectionException $e) {
            return null;
        }

        $doc = $this->docs->parse($reflection->getDocComment() ?: null);
        $mixin = $doc->tag('mixin');
        if ($mixin !== null && $mixin->value !== '') {
            $class = ltrim($mixin->value, '\\');
            if (class_exists($class)) {
                return $class;
            }
        }

        $base = str_ends_with($resourceClass, 'Resource')
            ? substr($resourceClass, 0, -strlen('Resource'))
            : $resourceClass;
        $base = class_basename($base);

        foreach (['App\\Models\\' . $base, 'App\\' . $base] as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, \Illuminate\Database\Eloquent\Model::class)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function describe(Node $node): string
    {
        $printer = new \PhpParser\PrettyPrinter\Standard();
        $text = $node instanceof Node\Expr ? $printer->prettyPrintExpr($node) : '';
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return strlen($text) > 60 ? substr($text, 0, 57) . '...' : $text;
    }
}
