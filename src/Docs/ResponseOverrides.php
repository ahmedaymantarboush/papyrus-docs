<?php

namespace AhmedTarboush\PapyrusDocs\Docs;

use AhmedTarboush\PapyrusDocs\Responses\Shape;

/**
 * ResponseOverrides — the docblock's word on a route's responses.
 *
 *   @papyrus-response 200 object id.id integer The user id
 *   @papyrus-response 200 string? nickname Optional nickname
 *   @papyrus-response 201 array data.email string
 *   @papyrus-status 202
 *
 * `@papyrus-responseParam` keeps working as an alias. A docblock response
 * replaces the inferred set for that route; the inferred set is kept for diffing.
 */
class ResponseOverrides
{
    /** @var array<string, string> */
    protected const TYPE_MAP = [
        'string'  => Shape::STRING,
        'str'     => Shape::STRING,
        'text'    => Shape::STRING,
        'int'     => Shape::INTEGER,
        'integer' => Shape::INTEGER,
        'number'  => Shape::NUMBER,
        'float'   => Shape::NUMBER,
        'double'  => Shape::NUMBER,
        'bool'    => Shape::BOOLEAN,
        'boolean' => Shape::BOOLEAN,
        'object'  => Shape::OBJECT,
        'array'   => Shape::ARRAY,
        'json'    => Shape::OBJECT,
    ];

    public function hasOverrides(ParsedDoc $doc): bool
    {
        return $doc->has('papyrus-response')
            || $doc->has('papyrus-responseparam')
            || $doc->has('papyrus-status')
            || $doc->has('papyrus-responseexample');
    }

    /**
     * @return array<int, Shape|null>  code => shape (null means "no body claim")
     */
    public function shapes(ParsedDoc $doc): array
    {
        $shapes = [];

        foreach (['papyrus-response', 'papyrus-responseparam'] as $tagName) {
            foreach ($doc->tags($tagName) as $tag) {
                $tokens = $tag->tokens();
                if ($tokens === []) {
                    continue;
                }

                $code = (int) $tokens[0];
                if ($code < 100 || $code >= 600) {
                    continue;
                }

                $type = $tokens[1] ?? 'object';
                $key = $tokens[2] ?? '';
                $description = implode(' ', array_slice($tokens, 3));

                $nullable = str_ends_with($type, '?');
                $type = rtrim($type, '?');
                $optional = str_ends_with($key, '?');
                $key = rtrim($key, '?');

                $shapes[$code] ??= Shape::object([]);
                $shapes[$code] = $this->insert($shapes[$code], $key, $type, $nullable, $optional, $description);
            }
        }

        foreach ($doc->tags('papyrus-status') as $tag) {
            $code = (int) $tag->value;
            if ($code >= 100 && $code < 600) {
                $shapes[$code] ??= null;
            }
        }

        return $shapes;
    }

    /** @return array<int, string> code => example body */
    public function examples(ParsedDoc $doc): array
    {
        $examples = [];

        foreach ($doc->tags('papyrus-responseexample') as $tag) {
            $code = (int) $tag->value;
            if ($code >= 100 && $code < 600 && $tag->body !== null) {
                $examples[$code] = trim($tag->body);
            }
        }

        return $examples;
    }

    protected function insert(Shape $root, string $key, string $type, bool $nullable, bool $optional, string $description): Shape
    {
        if ($key === '') {
            return $root;
        }

        $segments = explode('.', $key);
        $leaf = array_pop($segments);

        $node = $root;
        $path = [];

        foreach ($segments as $segment) {
            $path[] = $segment;
            $child = $node->property($segment);

            if ($child === null || ! $child->isObject()) {
                $child = Shape::object([]);
                $node->properties[$segment] = $child;
            }

            $node = $child;
        }

        $node->properties[$leaf] = $this->shapeFor($type, $nullable, $optional, $description);

        return $root;
    }

    protected function shapeFor(string $type, bool $nullable, bool $optional, string $description): Shape
    {
        $normalized = self::TYPE_MAP[strtolower($type)] ?? Shape::UNKNOWN;

        $shape = match ($normalized) {
            Shape::OBJECT => Shape::object([]),
            Shape::ARRAY  => Shape::arrayOf(Shape::unknown('item type not documented')),
            default       => Shape::scalar($normalized),
        };

        $shape->nullable = $nullable;
        $shape->optional = $optional;
        if ($description !== '') {
            $shape->description = $description;
        }
        if ($normalized === Shape::UNKNOWN) {
            $shape->reason = 'docblock type "' . $type . '" is not a known type';
        }

        return $shape;
    }
}
