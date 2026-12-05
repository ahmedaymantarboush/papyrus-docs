<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\MethodAst;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use AhmedTarboush\PapyrusDocs\Responses\Evidence;
use AhmedTarboush\PapyrusDocs\Responses\Shape;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Return_;

/**
 * ReturnAnalyzer — what a controller method returns, read from its source.
 *
 * Every return statement becomes a ReturnFact: the response kind, the body
 * shape, the status the code literally sets (when it does), and the evidence
 * behind it. When a return cannot be read, the fact says so instead of
 * inventing a body.
 */
class ReturnAnalyzer
{
    public function __construct(
        protected SourceIndex $index,
        protected ResourceShapeBuilder $resources,
        protected ModelIndex $models,
    ) {
    }

    /**
     * @return ReturnFact[]
     */
    public function facts(\ReflectionMethod $reflection): array
    {
        $method = $this->index->methodFor($reflection);
        if ($method === null) {
            return [ReturnFact::unknown('source for ' . $reflection->getName() . '() could not be parsed')];
        }

        $variables = $this->variables($method, $reflection);
        $facts = [];

        foreach ($method->returns() as $return) {
            if ($return->expr === null) {
                $facts[] = new ReturnFact(
                    kind: 'empty',
                    shape: new Shape(type: Shape::NULL, nullable: true),
                    code: 200,
                    confidence: Confidence::Assumed,
                    evidence: [new Evidence('source', 'return; sends an empty 200', Confidence::Assumed, $method->location($return))],
                    location: $method->location($return),
                );
                continue;
            }

            $facts[] = $this->analyze($return->expr, $variables, $method, $return);
        }

        if ($facts === []) {
            $facts[] = ReturnFact::unknown('no return statement in ' . $reflection->getName() . '()');
        }

        return $facts;
    }

    /**
     * @return array<string, array{kind: string, class?: ?string, pagination?: string}>
     */
    protected function variables(MethodAst $method, \ReflectionMethod $reflection): array
    {
        $variables = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $class = $type->getName();
            if (is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                $variables[$parameter->getName()] = ['kind' => 'model', 'class' => $class];
            }
        }

        foreach ($method->findInstanceOf(Expr\Assign::class) as $assign) {
            if (! $assign->var instanceof Expr\Variable || ! is_string($assign->var->name)) {
                continue;
            }

            $variables[$assign->var->name] = $this->classify($assign->expr);
        }

        return $variables;
    }

    /**
     * @return array{kind: string, class?: ?string, pagination?: string}
     */
    protected function classify(Node $expr): array
    {
        if ($expr instanceof Expr\New_ || $expr instanceof Expr\StaticCall || $expr instanceof Expr\MethodCall) {
            $pagination = $this->paginatorType($expr);
            if ($pagination !== null) {
                return ['kind' => 'paginator', 'class' => $this->modelClassOf($expr), 'pagination' => $pagination];
            }
        }

        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $class = AstValue::className($expr->class);
            $name = strtolower($expr->name->toString());

            if ($class !== null && $this->isResource($class) && $name === 'collection') {
                return ['kind' => 'collection', 'class' => $class];
            }

            if ($class !== null && $this->isModel($class)) {
                return ['kind' => 'model', 'class' => $class];
            }
        }

        if ($expr instanceof Expr\New_) {
            $class = AstValue::className($expr->class);
            if ($class !== null && $this->isResource($class)) {
                return ['kind' => 'resource', 'class' => $class];
            }
            if ($class !== null && $this->isModel($class)) {
                return ['kind' => 'model', 'class' => $class];
            }
        }

        return ['kind' => 'unknown'];
    }

    protected function analyze(Node $expr, array $variables, MethodAst $method, Return_ $return): ReturnFact
    {
        $location = $method->location($return);

        // (new UserResource($user))->response()
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier && $expr->name->toString() === 'response') {
            return $this->analyze($expr->var, $variables, $method, $return);
        }

        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());

            if ($name === 'json') {
                $data = AstValue::arg($expr, 0);
                $status = AstValue::arg($expr, 1);
                $code = $status !== null ? AstValue::int($status) : null;

                return $this->jsonFact($data, $code ?? 200, $code !== null, $variables, 'response()->json(...)', $location);
            }

            if ($name === 'nocontent') {
                $status = AstValue::arg($expr, 0);
                $code = $status !== null ? AstValue::int($status) : 204;

                return new ReturnFact(
                    kind: 'noContent',
                    shape: new Shape(type: Shape::NULL, nullable: true),
                    code: $code ?? 204,
                    contentType: 'no-content',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', 'noContent() returns ' . ($code ?? 204) . ' with no body', Confidence::Literal, $location)],
                    location: $location,
                );
            }

            if ($name === 'download') {
                return new ReturnFact(
                    kind: 'file',
                    shape: Shape::unknown('binary file contents'),
                    code: 200,
                    contentType: 'application/octet-stream',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', 'download() streams a file', Confidence::Literal, $location)],
                    location: $location,
                );
            }
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $name = strtolower($expr->name->toString());

            if ($name === 'response') {
                $data = AstValue::arg($expr, 0);
                $status = AstValue::arg($expr, 1);
                $code = $status !== null ? AstValue::int($status) : null;

                if ($data === null) {
                    return new ReturnFact(
                        kind: 'empty',
                        shape: new Shape(type: Shape::NULL, nullable: true),
                        code: $code ?? 200,
                        confidence: Confidence::Assumed,
                        evidence: [new Evidence('source', 'response() with no body', Confidence::Assumed, $location)],
                        location: $location,
                    );
                }

                return $this->jsonFact($data, $code ?? 200, $code !== null, $variables, 'response(...)', $location);
            }

            if ($name === 'view') {
                return new ReturnFact(
                    kind: 'view',
                    shape: Shape::unknown('HTML rendered by a Blade view'),
                    code: 200,
                    contentType: 'text/html',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', 'view() renders HTML', Confidence::Literal, $location)],
                    location: $location,
                );
            }

            if ($name === 'redirect' || $name === 'back') {
                return new ReturnFact(
                    kind: 'redirect',
                    shape: new Shape(type: Shape::NULL, nullable: true),
                    code: 302,
                    contentType: 'redirect',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', $name . '() redirects', Confidence::Literal, $location)],
                    location: $location,
                );
            }

            if ($name === 'download' || $name === 'streamdownload') {
                return new ReturnFact(
                    kind: 'file',
                    shape: Shape::unknown('binary file contents'),
                    code: 200,
                    contentType: 'application/octet-stream',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', $name . '() streams a file', Confidence::Literal, $location)],
                    location: $location,
                );
            }
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
            $class = AstValue::className($expr->class);
            $name = strtolower($expr->name->toString());

            if ($class !== null && $this->isResponseClass($class)) {
                if ($name === 'nocontent') {
                    return new ReturnFact(
                        kind: 'noContent',
                        shape: new Shape(type: Shape::NULL, nullable: true),
                        code: 204,
                        contentType: 'no-content',
                        confidence: Confidence::Literal,
                        evidence: [new Evidence('source', class_basename($class) . '::noContent()', Confidence::Literal, $location)],
                        location: $location,
                    );
                }

                $data = AstValue::arg($expr, 0);
                $status = AstValue::arg($expr, 1);
                $code = $status !== null ? AstValue::int($status) : null;

                return $this->jsonFact($data, $code ?? 200, $code !== null, $variables, class_basename($class) . '::' . $name . '(...)', $location);
            }

            if ($class !== null && str_contains($class, 'Redirect')) {
                return new ReturnFact(
                    kind: 'redirect',
                    shape: new Shape(type: Shape::NULL, nullable: true),
                    code: 302,
                    contentType: 'redirect',
                    confidence: Confidence::Literal,
                    evidence: [new Evidence('source', class_basename($class) . '::' . $name . '()', Confidence::Literal, $location)],
                    location: $location,
                );
            }
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            $class = AstValue::className($expr->class);

            if ($class !== null && $this->isResponseClass($class)) {
                $data = AstValue::arg($expr, 0);
                $status = AstValue::arg($expr, 1);
                $code = $status !== null ? AstValue::int($status) : null;

                return $this->jsonFact($data, $code ?? 200, $code !== null, $variables, 'new ' . class_basename($class) . '(...)', $location);
            }
        }

        // Bare resource / collection / paginator / model returns
        $shape = $this->dataShape($expr, $variables);

        if ($shape !== null && $shape->isKnown()) {
            return new ReturnFact(
                kind: $this->kindFor($expr),
                shape: $this->wrappedShape($expr, $variables, $shape),
                code: null,
                contentType: 'application/json',
                confidence: Confidence::Resolved,
                evidence: [new Evidence('source', 'return ' . $this->describe($expr), Confidence::Resolved, $location)],
                location: $location,
            );
        }

        return new ReturnFact(
            kind: 'unknown',
            shape: Shape::unknown('return expression ' . $this->describe($expr) . ' could not be read'),
            code: null,
            contentType: 'application/json',
            confidence: Confidence::Assumed,
            evidence: [new Evidence('source', 'unread return expression', Confidence::Assumed, $location)],
            reason: 'return expression could not be read',
            location: $location,
        );
    }

    protected function jsonFact(?Node $data, int $code, bool $literal, array $variables, string $what, string $location): ReturnFact
    {
        $shape = $data !== null ? $this->dataShape($data, $variables) : null;

        return new ReturnFact(
            kind: 'json',
            shape: $shape ?? Shape::unknown('no data argument'),
            code: $code,
            contentType: 'application/json',
            confidence: $literal ? Confidence::Literal : Confidence::Convention,
            evidence: [new Evidence('source', $what . ($literal ? ' sets status ' . $code : ' defaults to 200'), $literal ? Confidence::Literal : Confidence::Convention, $location)],
            location: $location,
        );
    }

    /** Shape of a data expression, or null when it cannot be read. */
    public function dataShape(Node $expr, array $variables = []): ?Shape
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $variable = $variables[$expr->name] ?? null;
            if ($variable === null) {
                return null;
            }

            return $this->shapeForClass($variable['kind'], $variable['class'] ?? null, $variable['pagination'] ?? PaginatorShape::LENGTH_AWARE);
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
            $class = AstValue::className($expr->class);
            $name = strtolower($expr->name->toString());

            if ($class !== null && $this->isResource($class)) {
                if ($name === 'collection') {
                    $argument = AstValue::arg($expr, 0);
                    $item = $this->resources->build($class);

                    if ($argument !== null && ($pagination = $this->paginatorType($argument)) !== null) {
                        return PaginatorShape::for($item, $pagination);
                    }

                    return Shape::object(['data' => Shape::arrayOf($item)]);
                }

                if (in_array($name, ['make', 'toarray'], true)) {
                    $argument = AstValue::arg($expr, 0);

                    return $this->resources->build($class, $this->modelHint($argument));
                }
            }

            if ($class !== null && $this->isModel($class)) {
                return $this->models->shape($class);
            }
        }

        if ($expr instanceof Expr\New_) {
            $class = AstValue::className($expr->class);

            if ($class !== null && $this->isResource($class)) {
                return $this->resources->build($class, $this->modelHint(AstValue::arg($expr, 0)));
            }

            if ($class !== null && $this->isModel($class)) {
                return $this->models->shape($class);
            }
        }

        if (($pagination = $this->paginatorType($expr)) !== null) {
            $class = $this->modelClassOf($expr);
            $item = $class !== null && $this->isModel($class)
                ? $this->models->shape($class)
                : Shape::unknown('paginated item type not resolved');

            return PaginatorShape::for($item, $pagination);
        }

        if ($expr instanceof Expr\Array_) {
            return $this->literalShape($expr);
        }

        $resolved = AstValue::resolve($expr);
        if ($resolved['known']) {
            return $this->literalShapeForValue($resolved['value']);
        }

        return null;
    }

    /**
     * Laravel wraps a JsonResource on the way out, in the key JsonResource::$wrap
     * names (data by default), and a resource that sets $wrap = null stays flat.
     * A collection or a paginator is already documented with its data key.
     */
    protected function wrappedShape(Node $expr, array $variables, Shape $shape): Shape
    {
        $class = $this->returnedResourceClass($expr, $variables);
        if ($class === null) {
            return $shape;
        }

        $key = $this->wrapKey($class);

        return $key === null ? $shape : Shape::object([$key => $shape]);
    }

    /** The JsonResource class a bare return hands to Laravel, when it hands one. */
    protected function returnedResourceClass(Node $expr, array $variables): ?string
    {
        if ($expr instanceof Expr\New_) {
            $class = AstValue::className($expr->class);

            return $class !== null && $this->isResource($class) ? $class : null;
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
            $class = AstValue::className($expr->class);
            $name = strtolower($expr->name->toString());

            if ($class !== null && $this->isResource($class) && in_array($name, ['make', 'toarray'], true)) {
                return $class;
            }
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $variable = $variables[$expr->name] ?? null;

            if (($variable['kind'] ?? null) === 'resource') {
                return $variable['class'] ?? null;
            }
        }

        return null;
    }

    /** The key Laravel wraps the resource in, or null when the resource sets $wrap = null. */
    protected function wrapKey(string $class): ?string
    {
        try {
            $reflection = new \ReflectionClass($class);
            if (! $reflection->hasProperty('wrap')) {
                return 'data';
            }

            $wrap = $reflection->getStaticPropertyValue('wrap');
        } catch (\ReflectionException) {
            return 'data';
        }

        return is_string($wrap) ? $wrap : null;
    }

    protected function shapeForClass(string $kind, ?string $class, string $pagination): ?Shape
    {
        if ($class === null) {
            return null;
        }

        return match ($kind) {
            'model'     => $this->models->shape($class),
            'resource'  => $this->resources->build($class),
            'collection' => Shape::object(['data' => Shape::arrayOf($this->resources->build($class))]),
            'paginator' => PaginatorShape::for($this->models->shape($class), $pagination),
            default     => null,
        };
    }

    protected function literalShape(Expr\Array_ $array): Shape
    {
        $value = AstValue::array($array);
        if ($value !== null) {
            return $this->literalShapeForValue($value);
        }

        $properties = [];
        foreach ($array->items as $item) {
            if ($item === null || $item->key === null) {
                continue;
            }
            $key = AstValue::resolve($item->key);
            if (! $key['known']) {
                continue;
            }
            $child = $this->dataShape($item->value);
            if ($child !== null) {
                $properties[(string) $key['value']] = $child;
            }
        }

        return $properties === []
            ? Shape::unknown('array literal with unresolvable values')
            : Shape::object($properties);
    }

    protected function literalShapeForValue(mixed $value): Shape
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $first = $value[0] ?? null;

                return Shape::arrayOf($first !== null ? $this->literalShapeForValue($first) : Shape::unknown('empty list'));
            }

            $properties = [];
            foreach ($value as $key => $child) {
                $properties[(string) $key] = $this->literalShapeForValue($child);
            }

            return Shape::object($properties);
        }

        return match (true) {
            is_bool($value)   => Shape::scalar(Shape::BOOLEAN, ['example' => $value]),
            is_int($value)    => Shape::scalar(Shape::INTEGER, ['example' => $value]),
            is_float($value)  => Shape::scalar(Shape::NUMBER, ['example' => $value]),
            is_string($value) => Shape::scalar(Shape::STRING, ['example' => $value]),
            $value === null   => new Shape(type: Shape::NULL, nullable: true),
            default           => Shape::unknown('literal of type ' . get_debug_type($value)),
        };
    }

    /** Detect paginate()/simplePaginate()/cursorPaginate() anywhere in the expression. */
    protected function paginatorType(Node $expr): ?string
    {
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());

            return match ($name) {
                'paginate'       => PaginatorShape::LENGTH_AWARE,
                'simplepaginate' => PaginatorShape::SIMPLE,
                'cursorpaginate' => PaginatorShape::CURSOR,
                default          => $expr->var instanceof Node ? $this->paginatorType($expr->var) : null,
            };
        }

        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());

            return match ($name) {
                'paginate'       => PaginatorShape::LENGTH_AWARE,
                'simplepaginate' => PaginatorShape::SIMPLE,
                'cursorpaginate' => PaginatorShape::CURSOR,
                default          => null,
            };
        }

        return null;
    }

    /** The model class a query expression starts from. */
    protected function modelClassOf(Node $expr): ?string
    {
        $node = $expr;

        while ($node instanceof Expr\MethodCall) {
            $node = $node->var;
        }

        if ($node instanceof Expr\StaticCall) {
            $class = AstValue::className($node->class);

            return $class !== null && $this->isModel($class) ? $class : null;
        }

        if ($node instanceof Expr\New_) {
            $class = AstValue::className($node->class);

            return $class !== null && $this->isModel($class) ? $class : null;
        }

        return null;
    }

    protected function modelHint(?Node $expr): ?string
    {
        if ($expr === null) {
            return null;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return null;
        }

        if ($expr instanceof Expr\StaticCall || $expr instanceof Expr\MethodCall) {
            return $this->modelClassOf($expr);
        }

        if ($expr instanceof Expr\New_) {
            $class = AstValue::className($expr->class);

            return $class !== null && $this->isModel($class) ? $class : null;
        }

        return null;
    }

    protected function kindFor(Node $expr): string
    {
        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier && strtolower($expr->name->toString()) === 'collection') {
            return 'collection';
        }

        if ($this->paginatorType($expr) !== null) {
            return 'paginator';
        }

        if ($expr instanceof Expr\New_) {
            return 'resource';
        }

        return 'model';
    }

    protected function isModel(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class);
    }

    protected function isResource(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, \Illuminate\Http\Resources\Json\JsonResource::class);
    }

    protected function isResponseClass(string $class): bool
    {
        return is_a($class, \Symfony\Component\HttpFoundation\Response::class, true);
    }

    protected function describe(Node $expr): string
    {
        $printer = new \PhpParser\PrettyPrinter\Standard();
        $text = preg_replace('/\s+/', ' ', $printer->prettyPrintExpr($expr)) ?? '';

        return strlen($text) > 80 ? substr($text, 0, 77) . '...' : $text;
    }
}
