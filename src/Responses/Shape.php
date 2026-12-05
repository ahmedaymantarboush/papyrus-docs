<?php

namespace AhmedTarboush\PapyrusDocs\Responses;

/**
 * Shape — a response body shape that knows how sure it is.
 *
 * A shape is either inferred from something real (a Resource's toArray(), a
 * model's casts, a literal array in the controller) or it is explicitly
 * unknown with a reason. There is no third option: nothing here fabricates a
 * plausible body.
 */
class Shape
{
    public const OBJECT  = 'object';
    public const ARRAY   = 'array';
    public const STRING  = 'string';
    public const INTEGER = 'integer';
    public const NUMBER  = 'number';
    public const BOOLEAN = 'boolean';
    public const NULL    = 'null';
    public const UNKNOWN = 'unknown';

    /**
     * @param  array<string, Shape>  $properties
     * @param  string[]              $enum
     */
    public function __construct(
        public string $type = self::UNKNOWN,
        public array $properties = [],
        public ?Shape $items = null,
        public bool $nullable = false,
        public bool $optional = false,
        public array $enum = [],
        public ?string $format = null,
        public mixed $example = null,
        public ?string $condition = null,
        public ?string $description = null,
        public ?string $reason = null,
        public ?string $ref = null,
    ) {
    }

    public static function object(array $properties = [], array $overrides = []): self
    {
        return new self(...array_merge(['type' => self::OBJECT, 'properties' => $properties], $overrides));
    }

    public static function arrayOf(?Shape $items = null, array $overrides = []): self
    {
        return new self(...array_merge(['type' => self::ARRAY, 'items' => $items], $overrides));
    }

    public static function scalar(string $type, array $overrides = []): self
    {
        return new self(...array_merge(['type' => $type], $overrides));
    }

    public static function unknown(string $reason, array $overrides = []): self
    {
        return new self(...array_merge(['type' => self::UNKNOWN, 'reason' => $reason], $overrides));
    }

    public function isKnown(): bool
    {
        return $this->type !== self::UNKNOWN;
    }

    public function isObject(): bool
    {
        return $this->type === self::OBJECT;
    }

    public function withProperty(string $name, Shape $shape): self
    {
        $clone = clone $this;
        $clone->properties[$name] = $shape;

        return $clone;
    }

    public function property(string $name): ?Shape
    {
        return $this->properties[$name] ?? null;
    }

    /** Mark every current property optional, keeping the reason it may be absent. */
    public function optionalAll(string $condition): self
    {
        $clone = clone $this;
        foreach ($clone->properties as $name => $property) {
            $copy = clone $property;
            $copy->optional = true;
            $copy->condition ??= $condition;
            $clone->properties[$name] = $copy;
        }

        return $clone;
    }

    /** UI type used by the docs SPA. */
    public function uiType(): string
    {
        return match ($this->type) {
            self::OBJECT  => 'object',
            self::ARRAY   => 'array',
            self::INTEGER, self::NUMBER => 'number',
            self::BOOLEAN => 'boolean',
            self::NULL    => 'text',
            default       => $this->type === self::UNKNOWN ? 'unknown' : 'text',
        };
    }

    /** @return array<int, array> */
    public function childNodes(): array
    {
        $nodes = [];
        foreach ($this->properties as $name => $property) {
            $nodes[] = $property->toUiNode((string) $name);
        }

        return $nodes;
    }

    /** A UI schema node for the docs SPA. */
    public function toUiNode(string $key): array
    {
        $description = $this->description;
        if ($description === null && $this->condition !== null) {
            $description = 'Only when ' . $this->condition;
        }
        if ($description === null && $this->reason !== null) {
            $description = 'Not inferred: ' . $this->reason;
        }

        $node = [
            'key'         => $key,
            'type'        => $this->uiType(),
            'required'    => ! $this->optional,
            'nullable'    => $this->nullable,
            'description' => $description,
            'isList'      => false,
            'isPattern'   => false,
        ];

        if ($this->enum !== []) {
            $node['options'] = $this->enum;
        }

        if ($this->type === self::ARRAY) {
            $items = $this->items ?? self::unknown('item type not inferred');
            if ($items->type === self::OBJECT) {
                $node['type'] = 'object';
                $node['isList'] = true;
                $node['schema'] = $items->childNodes();
            } else {
                $node['type'] = 'array';
                $node['childType'] = $items->uiType();
            }

            return $node;
        }

        if ($this->type === self::OBJECT) {
            $node['schema'] = $this->childNodes();

            return $node;
        }

        return $node;
    }

    /** The `schema` array the SPA consumes for a whole response body. */
    public function toUiSchema(): array
    {
        if ($this->type === self::OBJECT) {
            return $this->childNodes();
        }

        if ($this->type === self::UNKNOWN) {
            return [];
        }

        return [$this->toUiNode('*')];
    }

    /** Register every named shape reachable from here into $refs. */
    public function collectRefs(array &$refs): void
    {
        if ($this->ref !== null) {
            $clone = clone $this;
            $clone->ref = null;
            $refs[$this->ref] ??= $clone->toJsonSchema();
        }

        foreach ($this->properties as $property) {
            $property->collectRefs($refs);
        }

        $this->items?->collectRefs($refs);
    }

    /** JSON Schema (OpenAPI 3.0 flavour). */
    public function toJsonSchema(): array
    {
        if ($this->ref !== null) {
            return ['$ref' => '#/components/schemas/' . $this->ref];
        }

        $schema = match ($this->type) {
            self::OBJECT  => ['type' => 'object'],
            self::ARRAY   => ['type' => 'array', 'items' => ($this->items ?? self::unknown('item type not inferred'))->toJsonSchema()],
            self::INTEGER => ['type' => 'integer'],
            self::NUMBER  => ['type' => 'number'],
            self::BOOLEAN => ['type' => 'boolean'],
            self::STRING  => ['type' => 'string'],
            self::NULL    => ['nullable' => true],
            default       => [],
        };

        if ($this->type === self::OBJECT) {
            $properties = [];
            $required = [];
            foreach ($this->properties as $name => $property) {
                $properties[(string) $name] = $property->toJsonSchema();
                if (! $property->optional) {
                    $required[] = (string) $name;
                }
            }
            if ($properties !== []) {
                $schema['properties'] = $properties;
            }
            if ($required !== []) {
                $schema['required'] = $required;
            }
        }

        if ($this->enum !== []) {
            $schema['enum'] = $this->enum;
        }

        if ($this->format !== null) {
            $schema['format'] = $this->format;
        }

        if ($this->nullable) {
            $schema['nullable'] = true;
        }

        if ($this->description !== null) {
            $schema['description'] = $this->description;
        } elseif ($this->condition !== null) {
            $schema['description'] = 'Only when ' . $this->condition;
        } elseif ($this->reason !== null) {
            $schema['description'] = 'Not inferred: ' . $this->reason;
        }

        return $schema;
    }

    /** A synthetic example derived from the shape (never presented as observed). */
    public function toExample(): mixed
    {
        if ($this->example !== null) {
            return $this->example;
        }

        return match ($this->type) {
            self::OBJECT  => array_map(fn (Shape $s) => $s->toExample(), $this->properties),
            self::ARRAY   => $this->items ? [$this->items->toExample()] : [],
            self::INTEGER, self::NUMBER => 0,
            self::BOOLEAN => false,
            self::NULL    => null,
            self::STRING  => $this->enum !== [] ? ($this->enum[0] ?? 'string') : 'string',
            default       => null,
        };
    }

    /** Short rendering used in evidence strings, e.g. object{id,name}. */
    public function describe(): string
    {
        return match ($this->type) {
            self::OBJECT => 'object{' . implode(',', array_keys($this->properties)) . '}',
            self::ARRAY  => 'array<' . ($this->items?->describe() ?? 'unknown') . '>',
            default      => $this->type,
        };
    }
}
