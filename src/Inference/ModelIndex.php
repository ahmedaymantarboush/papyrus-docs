<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Responses\Shape;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;

/**
 * ModelIndex — what an Eloquent model actually exposes.
 *
 * Casts, hidden/visible/appends, relations, and the migration columns behind
 * them. Used to type `$this->attribute` inside API Resources instead of
 * guessing from attribute names.
 */
class ModelIndex
{
    protected NodeFinder $finder;

    /** @var array<string, array> */
    protected array $cache = [];

    public function __construct(protected SourceIndex $index, protected MigrationIndex $migrations)
    {
        $this->finder = new NodeFinder();
    }

    public function table(string $model): ?string
    {
        return $this->facts($model)['table'];
    }

    /**
     * Cast map: attribute => Shape.
     *
     * @return array<string, Shape>
     */
    public function casts(string $model): array
    {
        return $this->facts($model)['casts'];
    }

    /** @return string[] */
    public function hidden(string $model): array
    {
        return $this->facts($model)['hidden'];
    }

    /** @return string[] */
    public function visible(string $model): array
    {
        return $this->facts($model)['visible'];
    }

    /** @return string[] */
    public function appends(string $model): array
    {
        return $this->facts($model)['appends'];
    }

    /** @return array<string, array{type: string, target: string}> */
    public function relations(string $model): array
    {
        return $this->facts($model)['relations'];
    }

    /** The shape of one attribute, or null when nothing is known about it. */
    public function attribute(string $model, string $attribute): ?Shape
    {
        $facts = $this->facts($model);

        if (isset($facts['casts'][$attribute])) {
            return $facts['casts'][$attribute];
        }

        $columns = $this->migrations->columns()[$facts['table'] ?? ''] ?? [];
        if (isset($columns[$attribute])) {
            $column = $columns[$attribute];

            return new Shape(
                type: $column['type'],
                nullable: $column['nullable'],
                enum: $column['enum'],
                format: $column['format'],
                description: $column['description'],
            );
        }

        if (isset($facts['relations'][$attribute])) {
            $relation = $facts['relations'][$attribute];
            $target = $this->shape($relation['target']);
            $shape = in_array($relation['type'], ['belongsTo', 'hasOne', 'morphOne', 'morphTo'], true)
                ? $target
                : Shape::arrayOf($target);

            return new Shape(
                type: $shape->type,
                properties: $shape->properties,
                items: $shape->items,
                optional: true,
                condition: 'the ' . $attribute . ' relation is loaded',
                description: $relation['type'] . '(' . class_basename($relation['target']) . ')',
            );
        }

        return null;
    }

    /** The whole model as a response object (attributes only). */
    public function shape(string $model): Shape
    {
        $facts = $this->facts($model);
        $columns = $this->migrations->columns()[$facts['table'] ?? ''] ?? [];

        $properties = [];

        foreach ($columns as $name => $column) {
            if (in_array($name, $facts['hidden'], true)) {
                continue;
            }
            if ($facts['visible'] !== [] && ! in_array($name, $facts['visible'], true)) {
                continue;
            }

            $properties[$name] = $facts['casts'][$name] ?? new Shape(
                type: $column['type'],
                nullable: $column['nullable'],
                enum: $column['enum'],
                format: $column['format'],
                description: $column['description'],
            );
        }

        foreach ($facts['casts'] as $name => $shape) {
            if (isset($properties[$name]) || in_array($name, $facts['hidden'], true)) {
                continue;
            }
            $properties[$name] = $shape;
        }

        if ($properties === []) {
            return Shape::unknown('no casts, no visible columns and no migrations found for ' . class_basename($model));
        }

        $shape = Shape::object($properties);
        $shape->ref = class_basename($model);

        return $shape;
    }

    /**
     * @return array{table: ?string, casts: array<string, Shape>, hidden: string[], visible: string[], appends: string[], relations: array<string, array{type: string, target: string}>}
     */
    protected function facts(string $model): array
    {
        $model = ltrim($model, '\\');

        if (isset($this->cache[$model])) {
            return $this->cache[$model];
        }

        $facts = [
            'table'     => $this->resolveTable($model),
            'casts'     => [],
            'hidden'    => [],
            'visible'   => [],
            'appends'   => [],
            'relations' => [],
        ];

        if (! class_exists($model)) {
            return $this->cache[$model] = $facts;
        }

        try {
            $reflection = new \ReflectionClass($model);
        } catch (\ReflectionException $e) {
            return $this->cache[$model] = $facts;
        }

        $facts['hidden'] = $this->stringProperty($reflection, 'hidden');
        $facts['visible'] = $this->stringProperty($reflection, 'visible');
        $facts['appends'] = $this->stringProperty($reflection, 'appends');

        foreach ($this->castArray($reflection) as $attribute => $cast) {
            $shape = $this->shapeForCast($cast);
            if ($shape !== null) {
                $facts['casts'][$attribute] = $shape;
            }
        }

        $facts['relations'] = $this->relationsOf($reflection);

        return $this->cache[$model] = $facts;
    }

    protected function resolveTable(string $model): ?string
    {
        if (! class_exists($model)) {
            return null;
        }

        try {
            $reflection = new \ReflectionClass($model);
        } catch (\ReflectionException $e) {
            return null;
        }

        $defaults = $reflection->getDefaultProperties();
        if (isset($defaults['table']) && is_string($defaults['table']) && $defaults['table'] !== '') {
            return $defaults['table'];
        }

        try {
            $instance = $reflection->newInstanceWithoutConstructor();

            return $instance->getTable();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Raw cast declarations from `$casts` or `casts()`.
     *
     * @return array<string, string>
     */
    protected function castArray(\ReflectionClass $reflection): array
    {
        $classNode = $this->index->classNode($reflection->getName());
        if ($classNode === null) {
            return [];
        }

        foreach ($classNode->stmts as $stmt) {
            if ($stmt instanceof Property && $this->propertyName($stmt) === 'casts') {
                $value = $stmt->props[0]->default ?? null;
                $array = $value !== null ? AstValue::array($value) : null;

                return $array !== null ? $this->normalizeCastArray($array) : [];
            }
        }

        $method = $this->index->methodNode($classNode, 'casts');
        if ($method !== null) {
            foreach ($this->finder->findInstanceOf($method->stmts ?? [], Node\Stmt\Return_::class) as $return) {
                if ($return->expr === null) {
                    continue;
                }
                $array = AstValue::array($return->expr);
                if ($array !== null) {
                    return $this->normalizeCastArray($array);
                }
            }
        }

        return [];
    }

    /**
     * @param  array<int|string, mixed>  $array
     * @return array<string, string>
     */
    protected function normalizeCastArray(array $array): array
    {
        $out = [];
        foreach ($array as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @return string[] */
    protected function stringProperty(\ReflectionClass $reflection, string $property): array
    {
        $classNode = $this->index->classNode($reflection->getName());
        if ($classNode === null) {
            return [];
        }

        foreach ($classNode->stmts as $stmt) {
            if ($stmt instanceof Property && $this->propertyName($stmt) === $property) {
                $value = $stmt->props[0]->default ?? null;
                $array = $value !== null ? AstValue::array($value) : null;

                return $array !== null ? array_values(array_filter($array, 'is_string')) : [];
            }
        }

        return [];
    }

    protected function propertyName(Property $property): ?string
    {
        return $property->props[0]->name->toString() ?? null;
    }

    /** @return array<string, array{type: string, target: string}> */
    protected function relationsOf(\ReflectionClass $reflection): array
    {
        $classNode = $this->index->classNode($reflection->getName());
        if ($classNode === null) {
            return [];
        }

        $relations = [];
        $names = ['hasMany', 'hasOne', 'belongsTo', 'belongsToMany', 'morphMany', 'morphOne', 'morphTo', 'morphToMany', 'hasManyThrough', 'hasOneThrough'];

        foreach ($classNode->getMethods() as $method) {
            if ($method->isStatic() || $method->isAbstract()) {
                continue;
            }

            foreach ($this->finder->findInstanceOf($method->stmts ?? [], MethodCall::class) as $call) {
                if (! $call->name instanceof Node\Identifier) {
                    continue;
                }

                $relationType = $call->name->toString();
                if (! in_array($relationType, $names, true)) {
                    continue;
                }

                $targetArg = AstValue::arg($call, 0);
                $target = $targetArg !== null ? AstValue::className($targetArg) : null;
                if ($target === null) {
                    continue;
                }

                $relations[$method->name->toString()] = [
                    'type'   => $relationType,
                    'target' => $target,
                ];
                break;
            }
        }

        return $relations;
    }

    protected function shapeForCast(string $cast): ?Shape
    {
        $lower = strtolower($cast);
        $base = explode(':', $lower)[0];

        return match ($base) {
            'int', 'integer'                      => Shape::scalar(Shape::INTEGER),
            'real', 'float', 'double', 'decimal'  => Shape::scalar(Shape::NUMBER),
            'bool', 'boolean'                     => Shape::scalar(Shape::BOOLEAN),
            'string'                              => Shape::scalar(Shape::STRING),
            'date', 'immutable_date'              => Shape::scalar(Shape::STRING, ['format' => 'date']),
            'datetime', 'immutable_datetime', 'custom_datetime' => Shape::scalar(Shape::STRING, ['format' => 'date-time']),
            'timestamp'                           => Shape::scalar(Shape::STRING, ['format' => 'date-time']),
            'array', 'json', 'object', 'asarrayobject' => Shape::arrayOf(Shape::unknown('untyped array cast')),
            'collection', 'ascollection'          => Shape::arrayOf(Shape::unknown('untyped collection cast')),
            'hashed'                              => Shape::scalar(Shape::STRING, ['description' => 'hashed']),
            'encrypted'                           => Shape::scalar(Shape::STRING),
            default                               => $this->shapeForEnumCast($cast),
        };
    }

    protected function shapeForEnumCast(string $cast): ?Shape
    {
        if (! class_exists($cast)) {
            return null;
        }

        if (! is_subclass_of($cast, \BackedEnum::class) && ! is_subclass_of($cast, \UnitEnum::class)) {
            return null;
        }

        $values = [];
        foreach ((new \ReflectionEnum($cast))->getCases() as $case) {
            $values[] = $case instanceof \ReflectionEnumBackedCase ? $case->getBackingValue() : $case->getName();
        }

        return Shape::scalar(Shape::STRING, [
            'enum'        => $values,
            'description' => 'enum ' . class_basename($cast),
        ]);
    }
}
