<?php

namespace AhmedTarboush\PapyrusDocs;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use AhmedTarboush\PapyrusDocs\Docs\DocBlockParser;
use AhmedTarboush\PapyrusDocs\Docs\ParsedDoc;
use AhmedTarboush\PapyrusDocs\Docs\ResponseOverrides;
use AhmedTarboush\PapyrusDocs\Inference\MigrationIndex;
use AhmedTarboush\PapyrusDocs\Inference\ModelIndex;
use AhmedTarboush\PapyrusDocs\Inference\ResourceShapeBuilder;
use AhmedTarboush\PapyrusDocs\Inference\ResponseInference;
use AhmedTarboush\PapyrusDocs\Inference\ReturnAnalyzer;
use AhmedTarboush\PapyrusDocs\Status\ExceptionHandlerReader;
use AhmedTarboush\PapyrusDocs\Status\ExceptionStatusMap;
use AhmedTarboush\PapyrusDocs\Status\MiddlewareResolver;
use AhmedTarboush\PapyrusDocs\Status\ResponseMutationReader;
use AhmedTarboush\PapyrusDocs\Status\StatusEvidenceCollector;
use AhmedTarboush\PapyrusDocs\Validation\ValidationParser;
use Illuminate\Support\Facades\Route;
use PhpParser\Node;

/**
 * PapyrusGenerator — scans application routes and produces the structured
 * schema the docs UI and the exporters consume.
 *
 * The scan collects routes, filters them with the config rules, reads each
 * controller's docblock once, resolves its request shape, and then asks the
 * inference layer for the responses: status codes from evidence, body shapes
 * from API Resources, models and migrations, with docblock overrides on top.
 * Nothing in the response path is regex-based any more; source facts come from
 * one AST parse per file (SourceIndex).
 */
class PapyrusGenerator
{
    protected ValidationParser $parser;

    protected ?SourceIndex $sourceIndex = null;

    protected ?MigrationIndex $migrations = null;

    protected ?ModelIndex $models = null;

    protected ?ResourceShapeBuilder $resources = null;

    protected ?ReturnAnalyzer $returns = null;

    protected ?ResponseInference $responses = null;

    protected ?StatusEvidenceCollector $statuses = null;

    protected DocBlockParser $docParser;

    /** @var array<string, ParsedDoc> */
    protected array $docs = [];

    public function __construct()
    {
        $this->parser = new ValidationParser();
        $this->docParser = new DocBlockParser();
    }

    /**
     * Build the inference graph once per generator instance.
     */
    protected function boot(): void
    {
        if ($this->responses !== null) {
            return;
        }

        $this->sourceIndex = new SourceIndex();
        $this->migrations = new MigrationIndex($this->sourceIndex);
        $this->models = new ModelIndex($this->sourceIndex, $this->migrations);
        $this->resources = new ResourceShapeBuilder($this->sourceIndex, $this->models);
        $this->returns = new ReturnAnalyzer($this->sourceIndex, $this->resources, $this->models);
        $handlers = new ExceptionHandlerReader($this->sourceIndex);
        $middleware = new MiddlewareResolver();
        $mutations = new ResponseMutationReader($this->sourceIndex, $middleware, $handlers);

        $this->statuses = new StatusEvidenceCollector(
            $this->sourceIndex,
            new ExceptionStatusMap(),
            $middleware,
            $handlers,
            $mutations,
        );
        $this->responses = new ResponseInference(
            $this->sourceIndex,
            $this->statuses,
            $this->returns,
            new ResponseOverrides(),
            $mutations,
        );
    }

    /** The source index, building the inference graph on first use. */
    protected function sourceIndex(): SourceIndex
    {
        $this->boot();

        return $this->sourceIndex;
    }

    /**
     * Process a single route: docblock, request shape, responses.
     *
     * @param  \Illuminate\Routing\Route  $route
     * @return object|null
     */
    protected function processRoute($route)
    {
        $action = $route->getActionName();

        if ($action === 'Closure') {
            return null;
        }

        if (! str_contains($action, '@')) {
            if (class_exists($action) && method_exists($action, '__invoke')) {
                $controller = $action;
                $method = '__invoke';
            } else {
                return null;
            }
        } else {
            [$controller, $method] = array_pad(explode('@', $action), 2, null);
        }

        try {
            $reflection = new \ReflectionMethod($controller, $method);
        } catch (\ReflectionException $e) {
            return null;
        }

        $this->boot();

        $doc = $this->doc($reflection);

        // Request shape: docblock directives win over the FormRequest rules.
        $manualBodyParams = $this->docBodyParams($doc);
        $bodyParams = ! empty($manualBodyParams)
            ? $this->buildManualSchema($manualBodyParams)
            : $this->getNestedSchema($this->extractRawRules($reflection));

        $queryParams = $this->buildManualSchema($this->docQueryParams($doc));
        $headers = $this->docHeaders($doc);
        $description = $this->docDescription($doc) ?: $doc->description;

        // Response inference: status codes from evidence, shapes from code.
        $inference = $this->responses->infer($route, $reflection, $doc, $this->bodyFieldNames($bodyParams));

        $payload = (object) [
            'uri'                 => $route->uri(),
            'methods'             => $route->methods(),
            'title'               => $doc->summary !== '' ? $doc->summary : $method,
            'description'         => $description,
            'group'               => $doc->group() ?? class_basename($controller),
            'routeName'           => $route->getName(),
            'controllerName'      => class_basename($controller),
            'controllerNamespace' => $controller,
            'bodyParams'          => $bodyParams,
            'queryParams'         => $queryParams,
            'headers'             => $headers,
            'pathParams'          => $this->pathParameters($route, $reflection),
            'responses'           => $inference['responses']->toArray(),
            'components'          => $inference['responses']->components(),
            'responseMutations'   => $inference['mutations'] ?? [],
            'docSource'           => $doc->source,
            'doxygenAliases'      => $doc->source === 'doxygen'
                ? app(\AhmedTarboush\PapyrusDocs\Docs\DoxygenSource::class)->aliasesSnippet()
                : null,
        ];

        if ($inference['overridden']) {
            $payload->responsesOverridden = true;
            $payload->responsesInferred = $inference['inferred']->toArray();
        }

        return $payload;
    }

    /** Whether a class lives in vendor/ (framework or package code). */
    protected function isVendorClass(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        try {
            $file = (new \ReflectionClass($class))->getFileName();
        } catch (\ReflectionException $e) {
            return false;
        }

        return $file !== false && str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR);
    }

    /**
     * Path parameters with a real type instead of always "string".
     *
     * A parameter bound to a model takes the type of that model's route key
     * column (an integer id, a uuid, a slug string); a scalar type hint wins
     * next; otherwise the name is all we have and we say so by leaving the
     * format out.
     *
     * @return array<int, array{name: string, type: string, format: ?string, required: bool}>
     */
    protected function pathParameters($route, \ReflectionMethod $reflection): array
    {
        $parameters = [];
        $methodParams = [];

        foreach ($reflection->getParameters() as $parameter) {
            $methodParams[$parameter->getName()] = $parameter;
        }

        foreach ($route->parameterNames() as $name) {
            $required = ! str_contains((string) $route->uri(), '{' . $name . '?}');
            $type = 'string';
            $format = null;

            $parameter = $methodParams[$name] ?? null;
            $hinted = $parameter?->getType();

            if ($hinted instanceof \ReflectionNamedType && ! $hinted->isBuiltin()) {
                $class = $hinted->getName();

                if (is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                    try {
                        $instance = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                        $key = $instance->getRouteKeyName();
                    } catch (\Throwable $e) {
                        $key = 'id';
                    }

                    $attribute = $this->models?->attribute($class, $key);
                    if ($attribute !== null) {
                        $type = $attribute->type === 'integer' ? 'integer' : 'string';
                        $format = $attribute->format;
                    }
                }
            } elseif ($hinted instanceof \ReflectionNamedType && in_array($hinted->getName(), ['int', 'float'], true)) {
                $type = $hinted->getName() === 'int' ? 'integer' : 'number';
            } elseif (str_ends_with($name, '_id') || $name === 'id') {
                $type = 'integer';
            } elseif (str_contains($name, 'uuid')) {
                $format = 'uuid';
            }

            $parameters[] = [
                'name'     => $name,
                'type'     => $type,
                'format'   => $format,
                'required' => $required,
            ];
        }

        return $parameters;
    }

    /** The parsed docblock for a method, cached for the scan. */
    protected function doc(\ReflectionMethod $reflection): ParsedDoc
    {
        $key = $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName();

        if (isset($this->docs[$key])) {
            return $this->docs[$key];
        }

        $doc = $this->docParser->parse($reflection->getDocComment() ?: null);

        // Doxygen is a second source: it fills in when the method has no
        // docblock of its own. A real docblock always wins.
        if ($doc->isEmpty()) {
            $doxygen = app(\AhmedTarboush\PapyrusDocs\Docs\DoxygenSource::class);
            if ($doxygen->enabled()) {
                $doc = $doxygen->for($reflection->getDeclaringClass()->getName(), $reflection->getName()) ?? $doc;
            }
        }

        return $this->docs[$key] = $doc;
    }

    /**
     * @return array<int, array{type: string, key: string, description: string}>
     */
    protected function docBodyParams(ParsedDoc $doc): array
    {
        return $this->directives($doc, 'papyrus-bodyparam');
    }

    /**
     * @return array<int, array{type: string, key: string, description: string}>
     */
    protected function docQueryParams(ParsedDoc $doc): array
    {
        return $this->directives($doc, 'papyrus-queryparam');
    }

    /**
     * @return array<int, array{type: string, key: string, description: string}>
     */
    protected function directives(ParsedDoc $doc, string $tagName): array
    {
        $params = [];

        foreach ($doc->tags($tagName) as $tag) {
            $tokens = $tag->tokens();
            if (count($tokens) < 2) {
                continue;
            }

            $params[] = [
                'type'        => strtolower($tokens[0]),
                'key'         => $tokens[1],
                'description' => implode(' ', array_slice($tokens, 2)),
            ];
        }

        return $params;
    }

    /**
     * @return array<int, array{key: string, description: string}>
     */
    protected function docHeaders(ParsedDoc $doc): array
    {
        $headers = [];

        foreach ($doc->tags('papyrus-header') as $tag) {
            if ($tag->value === '') {
                continue;
            }

            $headers[] = [
                'key'         => $tag->value,
                'description' => $tag->description,
            ];
        }

        return $headers;
    }

    /**
     * @papyrus-responseExample-start blocks, keyed by status code.
     *
     * Kept as a named method for backwards compatibility with callers (and
     * tests) that read examples directly; the parser behind it is the shared
     * ParsedDoc.
     *
     * @return array<string, string>
     */
    protected function extractDocBlockResponseExamples(\ReflectionMethod $reflection): array
    {
        $examples = [];

        foreach ($this->doc($reflection)->tags('papyrus-responseexample') as $tag) {
            $code = (int) $tag->value;
            if ($code >= 100 && $code < 600 && $tag->body !== null) {
                $examples[(string) $code] = trim($tag->body);
            }
        }

        return $examples;
    }

    /** The @papyrus-description-start block, when present. */
    protected function docDescription(ParsedDoc $doc): ?string
    {
        return $doc->body('papyrus-description');
    }

    /**
     * Field names used to shape a 422 body.
     *
     * @param  array  $bodyParams
     * @return string[]
     */
    protected function bodyFieldNames(array $bodyParams): array
    {
        $names = [];

        $walk = function (array $nodes, string $prefix = '') use (&$walk, &$names): void {
            foreach ($nodes as $node) {
                $node = (array) $node;
                $key = $node['key'] ?? null;
                if (! is_string($key) || $key === '*') {
                    continue;
                }

                $full = $prefix === '' ? $key : $prefix . '.' . $key;
                $names[] = $full;

                if (! empty($node['schema'])) {
                    $walk((array) $node['schema'], $full);
                }
            }
        };

        $walk($bodyParams);

        return array_values(array_unique($names));
    }

    /**
     * Raw rules for every FormRequest parameter.
     *
     * Rules are read from the source. The rules() method is never executed:
     * a scan must not run application code (constructors, $this->route(),
     * DB lookups) just because someone opened the docs.
     *
     * @return array
     */
    protected function extractRawRules(\ReflectionMethod $reflection): array
    {
        $params = [];
        $methods = config('papyrus.rules_methods', ['rules']);

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $className = $type->getName();
            if (! is_subclass_of($className, \Illuminate\Foundation\Http\FormRequest::class)) {
                continue;
            }

            foreach ($methods as $method) {
                if (! method_exists($className, $method)) {
                    continue;
                }

                $params = array_merge($params, $this->parseRulesStatically($className, $method));
            }
        }

        return $params;
    }

    /**
     * Read a rules() array from the AST.
     *
     * @return array<string, array|string>
     */
    protected function parseRulesStatically(string $className, string $methodName): array
    {
        $method = $this->sourceIndex()->method($className, $methodName);
        if ($method === null) {
            return [];
        }

        $rules = [];

        foreach ($method->findInstanceOf(\PhpParser\Node\Stmt\Return_::class) as $return) {
            if (! $return->expr instanceof \PhpParser\Node\Expr\Array_) {
                continue;
            }

            foreach ($return->expr->items as $item) {
                if ($item === null || $item->key === null) {
                    continue;
                }

                $key = AstValue::string($item->key);
                if ($key === null) {
                    continue;
                }

                $value = $this->ruleValue($item->value);
                if ($value !== null) {
                    $rules[$key] = $value;
                }
            }
        }

        return $rules;
    }

    /**
     * One rule entry: a literal, a list of literals, or Rule::in([...]).
     *
     * @return array|string|null
     */
    protected function ruleValue(Node $expr)
    {
        $literal = AstValue::resolve($expr);
        if ($literal['known']) {
            return is_array($literal['value'])
                ? array_values(array_map('strval', $literal['value']))
                : (string) $literal['value'];
        }

        if ($expr instanceof \PhpParser\Node\Expr\Array_) {
            $rules = [];
            foreach ($expr->items as $item) {
                if ($item === null) {
                    continue;
                }
                $rule = $this->ruleValue($item->value);
                if (is_string($rule)) {
                    $rules[] = $rule;
                } elseif (is_array($rule)) {
                    $rules = array_merge($rules, $rule);
                }
            }

            return $rules;
        }

        if ($expr instanceof \PhpParser\Node\Expr\StaticCall
            && $expr->class instanceof \PhpParser\Node\Name
            && $expr->name instanceof \PhpParser\Node\Identifier) {
            $class = AstValue::className($expr->class);
            $name = strtolower($expr->name->toString());
            $argument = AstValue::arg($expr, 0);

            if ($class !== null && $argument !== null && str_contains($class, 'Rule')) {
                if ($name === 'enum') {
                    $enumClass = AstValue::className($argument);
                    if ($enumClass !== null && enum_exists($enumClass)) {
                        return $enumClass;
                    }
                }

                $values = AstValue::array($argument);
                if ($values !== null) {
                    return $name . ':' . implode(',', array_map('strval', $values));
                }
            }
        }

        return null;
    }

    /**
     * Scan all application routes and return a grouped, structured schema.
     *
     * @return \Illuminate\Support\Collection
     */
    public function scan(bool $fresh = false)
    {
        if (! $fresh && ($cached = app(\AhmedTarboush\PapyrusDocs\Support\ScanCache::class)->read()) !== null) {
            // The cache holds JSON, so rebuild the same shape a fresh scan
            // returns: a collection of groups whose routes are objects.
            return collect($cached)->map(fn ($group) => [
                'name'   => $group['name'] ?? '',
                'routes' => array_map(fn ($route) => (object) $route, $group['routes'] ?? []),
            ])->values();
        }

        $prefix          = config('papyrus.only_route_uri_start_with', '');
        $hidePatterns    = config('papyrus.hide_matching', []);
        $visiblePatterns = config('papyrus.visible_matching', []);
        $docPath         = config('papyrus.url', config('papyrus.path', 'papyrus-docs'));

        $routes = collect(Route::getRoutes())->map(function ($route) {
            return $this->processRoute($route);
        })->filter(function ($route) use ($prefix, $hidePatterns, $visiblePatterns, $docPath) {
            if (! $route) return false;

            $uri = $route->uri;

            // Framework and package routes are not the application's API.
            if (! config('papyrus.include_vendor_routes', false)
                && ! empty($route->controllerNamespace)
                && $this->isVendorClass($route->controllerNamespace)) {
                return false;
            }

            // Prefix filter: only include routes starting with the configured prefix
            if ($prefix && ! str_starts_with($uri, $prefix)) return false;

            // Always hide our own documentation routes
            if (str_starts_with($uri, $docPath)) return false;

            // If visible_matching is defined, the route MUST match at least one pattern
            if (! empty($visiblePatterns)) {
                $isVisible = false;
                foreach ($visiblePatterns as $pattern) {
                    try {
                        if (preg_match($pattern, $uri)) {
                            $isVisible = true;
                            break;
                        }
                    } catch (\Throwable $e) {
                        continue;
                    }
                }
                if (! $isVisible) return false;
            }

            // Dynamic regex exclusions from config
            foreach ($hidePatterns as $pattern) {
                try {
                    if (preg_match($pattern, $uri)) return false;
                } catch (\Throwable $e) {
                    // Invalid regex pattern in config — skip silently
                    continue;
                }
            }

            return true;
        })->values();

        $grouped = $this->groupRoutes($routes);

        // Keep the cache in step with what the app just served.
        app(\AhmedTarboush\PapyrusDocs\Support\ScanCache::class)->write($grouped->toArray());

        return $grouped;
    }

    /**
     * Group the mapped routes by their group names.
     *
     * @param  \Illuminate\Support\Collection  $routes
     * @return \Illuminate\Support\Collection
     */
    protected function groupRoutes($routes)
    {
        return $routes->groupBy('group')->map(function ($items, $groupName) {
            return [
                'name'   => $groupName,
                'routes' => $items,
            ];
        })
            ->sortKeys()
            ->values();
    }

    /**
     * Build a nested schema from manually defined @papyrus-bodyParam directives.
     *
     * Produces the EXACT SAME schema structure as getNestedSchema() so the
     * React frontend works identically regardless of source.
     *
     * Handles dot-notation nesting:
     *   'user.address.street' → user (object) → address (object) → street (string)
     *
     * @param  array  $manualParams  Array of ['type', 'key', 'description'] from DocBlock
     * @return array  Nested schema tree
     */
    protected function buildManualSchema(array $manualParams): array
    {
        // Type normalization map: DocBlock type → schema type
        $typeMap = [
            'string'  => 'text',
            'str'     => 'text',
            'text'    => 'text',
            'int'     => 'number',
            'integer' => 'number',
            'float'   => 'number',
            'double'  => 'number',
            'numeric' => 'number',
            'number'  => 'number',
            'bool'    => 'boolean',
            'boolean' => 'boolean',
            'file'    => 'file',
            'image'   => 'file',
            'date'    => 'date',
            'datetime' => 'date',
            'email'   => 'email',
            'url'     => 'url',
            'json'    => 'json',
            'array'   => 'array',
            'object'  => 'object',
            'password' => 'password',
            'color'   => 'color',
            'select'  => 'select',
        ];

        // Build flat enriched array, then nest it the same way as getNestedSchema
        $tree = [];

        foreach ($manualParams as $param) {
            $parts   = explode('.', $param['key']);
            $current = &$tree;
            $schemaType = $typeMap[$param['type']] ?? $param['type']; // Dynamic discovery fallback

            // Check if this key contains a wildcard for an array
            $isWildcardArray = in_array('*', $parts, true);
            $parsedParts = [];

            // Pre-process parts to handle '*'. E.g. 'users.*.name' -> ['users', 'name'] with isList on 'users'.
            foreach ($parts as $part) {
                if ($part === '*') {
                    if (!empty($parsedParts)) {
                        $parsedParts[count($parsedParts) - 1]['isList'] = true;
                    }
                    continue;
                }
                $parsedParts[] = [
                    'key' => $part,
                    'isPattern' => str_ends_with($part, '*'),
                    'isList' => false,
                ];
            }

            foreach ($parsedParts as $i => $partData) {
                $isLast = ($i === count($parsedParts) - 1);
                $part = $partData['key'];

                if (! isset($current[$part])) { // @phpstan-ignore isset.offset
                    $current[$part] = [
                        'key'      => $part,
                        'type'     => $isLast ? $schemaType : 'object',
                        'isList'   => false,
                        'children' => [],
                    ];
                }

                // If this part was marked as a list by a subsequent '*', update it
                if ($partData['isList']) {
                    $current[$part]['type'] = 'object'; // Arrays of objects are 'object' + 'isList'
                    $current[$part]['isList'] = true;
                    if ($isLast && $schemaType !== 'object') {
                        // If it's a list of scalars (e.g. users.* => string), it's type=array, childType=scalar
                        $current[$part]['type'] = 'array';
                        $current[$part]['isList'] = false; // It's an array of scalars, not an array of objects
                        $current[$part]['childType'] = $schemaType;
                    }
                }

                if ($partData['isPattern']) {
                    $current[$part]['isPattern'] = true;
                }

                if ($isLast) {
                    // Populate with the same shape as ValidationParser output
                    $current[$part] = array_merge($current[$part], [
                        'key'          => $part,
                        'type'         => $current[$part]['type'], // Keep the type computed above
                        'required'     => str_contains(strtolower($param['description']), 'required'),
                        'nullable'     => str_contains(strtolower($param['description']), 'nullable'),
                        'description'  => $param['description'],
                    ]);
                }

                $current = &$current[$part]['children'];
            }
        }

        return $this->formatSchemaNodes($tree);
    }

    /**
     * Parse raw rules into a deeply nested schema tree.
     *
     * Transforms flat dot-notation keys (e.g., 'meta.tags.*') into
     * a hierarchical tree structure with enriched validation metadata
     * at each leaf node.
     *
     * @param  array  $rawRules  Flat associative array of field => rules
     * @return array  Nested schema tree
     */
    protected function getNestedSchema(array $rawRules): array
    {
        // Step 1: Enrich each field using the ValidationParser
        $enriched = [];
        foreach ($rawRules as $key => $rules) {
            $enriched[$key] = $this->parser->parse($key, $rules);
        }

        // Step 2: Build tree from dot-notation keys
        $tree = [];
        foreach ($enriched as $key => $meta) {
            $parts   = explode('.', $key);
            $current = &$tree;

            foreach ($parts as $i => $part) {
                $isLast = ($i === count($parts) - 1);

                if (! isset($current[$part])) {
                    $current[$part] = [
                        'key'      => $part,
                        'type'     => $isLast ? $meta['type'] : 'object',
                        'children' => [],
                    ];
                }

                if ($isLast) {
                    // Merge all enriched metadata into the leaf node
                    $current[$part] = array_merge($current[$part], $meta);
                }

                $current = &$current[$part]['children'];
            }
        }

        return $this->formatSchemaNodes($tree);
    }

    /**
     * Determine the structural type of a node whose children contain the wildcard key `*`.
     *
     * In Laravel validation rules, the asterisk (`*`) is not a literal field key; it is a
     * wildcard that represents "every element" of the parent collection. The parent node's
     * true type depends on the structure of the `*` entry and its siblings:
     *
     * ┌──────────────────────────────────────────┬──────────────────────┬─────────────────────────────────────────────┐
     * │ Rule key example                         │ `*` has children?    │ Resolved type                               │
     * ├──────────────────────────────────────────┼──────────────────────┼─────────────────────────────────────────────┤
     * │ tags.*                                   │ No                   │ array  — flat list of scalars               │
     * │ instructors_id.* (integer|exists:…)      │ No                   │ array  — flat list, child rules preserved   │
     * │ items.*.name + items.*.qty               │ Yes (name, qty)      │ object — list of keyed objects (isList)     │
     * │ roles.*.id  (single deep child)          │ Yes (id)             │ object — list of keyed objects (isList)     │
     * │ meta.*  (key contains "meta")            │ Either               │ object — open key-value bag                 │
     * └──────────────────────────────────────────┴──────────────────────┴─────────────────────────────────────────────┘
     *
     * Decision algorithm
     * ─────────────────
     * 1. Meta heuristic (highest priority):
     *    If the parent key contains the substring "meta", always resolve as an open
     *    key-value **object** (`isList = false`, empty schema).
     *
     * 2. Case B — list of keyed objects:
     *    If the `*` node itself has named children (e.g. `items.*.name`), or if
     *    explicit sibling keys exist alongside `*` in the children map, the parent
     *    is a list of structured objects. Resolve as **object** with `isList = true`
     *    and a `schema` built from those children.
     *
     * 3. Case A — flat list of scalars (default):
     *    The `*` is the only child and has no children of its own. The parent is a
     *    plain array (e.g. `tags.*`, `instructors_id.*`).
     *    - `type`      = 'array'
     *    - `childType` = the `*` node's resolved type (e.g. 'number', 'text')
     *    - `schema`    = [ wildcardNode ] — the full `*` metadata is preserved here
     *                    (including `rules`, `min`, `max`, `required`, etc.) so the
     *                    frontend can render per-item validation badges. The `*` node's
     *                    `children` key is stripped before placement.
     *
     * @param  array  $node  The parent node being classified. Must contain a `children`
     *                       key that includes at least one `*` entry.
     * @return array  The mutated node. `children` is always removed. The node gains
     *                `type`, `isList`, and one or more of: `childType`, `schema`.
     */
    protected function resolveWildcardNodeType(array $node): array
    {
        $wildcard = $node['children']['*'];

        // Collect any named siblings that live alongside `*` in the children map.
        // These are real field definitions, not the wildcard placeholder itself.
        // Numeric-only keys (e.g. `courses.0`) are positional indices, not named
        // properties, and should not force the parent into object/list mode.
        $namedSiblings = array_filter(
            $node['children'],
            fn(mixed $_, string $key) => $key !== '*' && ! ctype_digit($key),
            ARRAY_FILTER_USE_BOTH
        );

        $wildcardHasChildren  = ! empty($wildcard['children']);
        $hasNamedSiblings     = ! empty($namedSiblings);
        $isMeta               = str_contains(strtolower((string) $node['key']), 'meta');

        if ($isMeta) {
            // ── Special case: 'meta'-named fields are always open key-value objects ──
            $node['type']   = 'object';
            $node['schema'] = [];
            $node['isList'] = false;

        } elseif ($wildcardHasChildren || $hasNamedSiblings) {
            // ── Case B: array of keyed objects ─────────────────────────────────────
            //
            // The wildcard carries named sub-fields (items.*.name, items.*.price),
            // or explicit sibling keys sit alongside `*`. Each array element is itself
            // a structured object — render as an object list.
            $childNodes = array_merge(
                $wildcard['children'],
                $namedSiblings
            );

            $node['type']   = 'object';
            $node['schema'] = $this->formatSchemaNodes($childNodes);
            $node['isList'] = true;

        } else {
            // ── Case A: flat array of scalars ───────────────────────────────────────
            //
            // `*` is the only child and carries no children of its own.
            // The parent is a plain array of uniform scalar values.
            //
            // IMPORTANT: We cannot simply discard the wildcard node — it contains rich
            // validation metadata (rules, min/max, exists constraints, etc.) that the
            // frontend needs to render per-item validation badges. We preserve it as
            // a single-element `schema` array after stripping its empty `children` key.
            $wildcardMeta = $wildcard;
            unset($wildcardMeta['children']);

            $node['type']      = 'array';
            $node['childType'] = $wildcard['type'] ?? 'string';
            $node['isList']    = false;
            $node['schema']    = [$wildcardMeta];
        }

        unset($node['children']);
        return $node;
    }

    /**
     * Format the raw tree into a clean, frontend-consumable schema.
     *
     * Handles four structural patterns:
     *   1. Wildcard nodes  (`*` key present) — delegated to resolveWildcardNodeType()
     *   2. Pre-flagged lists (isList = true)  — array of objects from buildManualSchema
     *   3. Named children only               — plain nested object
     *   4. Leaf nodes (no children)          — scalar field
     *
     * @param  array  $nodes  Raw tree nodes
     * @return array  Formatted schema array
     */
    protected function formatSchemaNodes(array $nodes): array
    {
        $result = [];

        foreach ($nodes as $node) {
            // Mark pattern keys (e.g. `field_*`) but leave `*` itself unmarked
            // because it is handled as a structural signal, not a real key.
            $isPattern = str_contains((string) $node['key'], '*') && $node['key'] !== '*';
            if ($isPattern) {
                $node['isPattern'] = true;
            }

            // ── 1. Wildcard `*` child present ────────────────────────────────────
            if (isset($node['children']['*'])) {
                $node = $this->resolveWildcardNodeType($node);
            }
            // ── 2. Pre-configured list (isList flagged by buildManualSchema) ──────
            elseif ($node['isList'] ?? false) {
                $node['type']   = 'object';
                $node['schema'] = $this->formatSchemaNodes($node['children'] ?? []);
                unset($node['children']);
            }
            // ── 3. Named children → nested object ────────────────────────────────
            elseif (! empty($node['children'])) {
                $node['type']   = 'object';
                $node['schema'] = $this->formatSchemaNodes($node['children']);
                $node['isList'] = false;
                unset($node['children']);
            }
            // ── 4. Leaf node (scalar field, no children) ──────────────────────────
            else {
                unset($node['children']);
                // Normalise: ensure isList is always present for the UI
                if (isset($node['isList']) && $node['isList'] !== true) {
                    $node['isList'] = false;
                }
            }

            $result[] = $node;
        }

        return $result;
    }

    /**
     * Recursively auto-generate a schema tree from a decoded JSON payload array.
     * 
     * @param array $data Decoded JSON
     * @return array Nested schema tree matching the output format of ValidationParser
     */
    protected function buildSchemaFromJson(array $data): array
    {
        $schema = [];

        // Check if the current payload is a sequential array (a list/collection)
        $isList = array_is_list($data);

        // If it's a list, we analyze the first item to define the array schema
        if ($isList) {
            if (empty($data)) {
                return []; // Can't determine schema of empty list
            }

            $firstItem = $data[0];
            $type = gettype($firstItem);

            if ($type === 'array') {
                return $this->buildSchemaFromJson($firstItem);
            }

            return []; // Primitives directly at root list level not fully supported as nodes yet, usually wrapped
        }

        // Iterate over associative array properties
        foreach ($data as $key => $value) {
            $type = gettype($value);

            // Map PHP types to UI schema types
            $uiType = match ($type) {
                'integer', 'double' => 'number',
                'boolean'           => 'boolean',
                'array'             => 'object',
                'NULL'              => 'text', // Fallback
                default             => 'text',
            };

            $node = [
                'key'          => (string) $key,
                'type'         => $uiType,
                'required'     => $type !== 'NULL',
                'nullable'     => $type === 'NULL',
                'description'  => null,
                'children'     => [],
                'isList'       => false,
                'isPattern'    => false,
            ];

            if ($type === 'array') {
                if (array_is_list($value)) {
                    // For lists (sequential arrays), we need to determine if it's a list of objects or a list of scalars
                    $node['isList'] = true;
                    if (!empty($value)) {
                        $firstChild = $value[0];
                        if (is_array($firstChild)) {
                            // Array of objects
                            $node['type'] = 'object';
                            $node['children'] = $this->buildSchemaFromJson($firstChild);
                        } else {
                            // Array of scalars
                            $node['type'] = 'array';
                            $node['isList'] = false; // The parent type is 'array' holding scalars, not 'object' holding multiple copies
                            $node['childType'] = match (gettype($firstChild)) {
                                'integer', 'double' => 'number',
                                'boolean'           => 'boolean',
                                default             => 'text',
                            };
                        }
                    } else {
                        // Empty list: the item type is genuinely unknown, so say so
                        // instead of claiming a list of strings.
                        $node['type'] = 'array';
                        $node['isList'] = false;
                        $node['childType'] = 'unknown';
                    }
                } else {
                    // Associative array (object)
                    $node['type'] = 'object';
                    $node['children'] = $this->buildSchemaFromJson($value);
                }
            }

            $schema[] = $node;
        }

        // Must run through formatSchemaNodes to convert 'children' arrays into UI 'schema' format!
        return $this->formatSchemaNodes($schema);
    }

    /**
     * Build a realistic 422 validation error structure from the actual body parameters.
     *
     * Takes the user's configured error shape and replaces the placeholder 'errors'
     * object with real field names from the endpoint's body params.
     *
     * @param  array  $structure  The base 422 structure from config
     * @param  array  $bodyParams  Parsed body parameter schema nodes
     * @return array
     */
    protected function build422FromBodyParams(array $structure, array $bodyParams): array
    {
        $errors = [];

        // Collect top-level field keys from the body params schema
        $fieldKeys = $this->collectFieldKeys($bodyParams);

        foreach ($fieldKeys as $fieldKey) {
            $errors[$fieldKey] = [
                'The ' . str_replace('_', ' ', $fieldKey) . ' field is required.',
            ];
        }

        if (! empty($errors)) {
            $structure['errors'] = $errors;
        }

        return $structure;
    }

    /**
     * Recursively collect field keys from a schema tree for validation error generation.
     *
     * @param  array  $nodes
     * @param  string  $prefix
     * @param  int  $maxDepth
     * @return array
     */
    protected function collectFieldKeys(array $nodes, string $prefix = '', int $maxDepth = 2): array
    {
        if ($maxDepth <= 0) return [];

        $keys = [];

        foreach ($nodes as $node) {
            $key = $node['key'] ?? null;
            if (! $key) continue;

            $fullKey = $prefix ? "{$prefix}.{$key}" : $key;
            $type = $node['type'] ?? 'text';
            $children = $node['schema'] ?? $node['children'] ?? [];

            if (($type === 'object' || ($node['isList'] ?? false)) && ! empty($children)) {
                // Recurse into nested objects
                $keys = array_merge($keys, $this->collectFieldKeys($children, $fullKey, $maxDepth - 1));
            } else {
                $keys[] = $fullKey;
            }
        }

        return $keys;
    }
}
