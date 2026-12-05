<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Docs\DocBlockParser;
use AhmedTarboush\PapyrusDocs\Responses\Confidence;
use Illuminate\Routing\Router;

/**
 * MiddlewareResolver — turn a route's middleware stack into real classes and
 * the status codes those classes are documented to produce.
 */
class MiddlewareResolver
{
    /** @var array<string, int> status codes a middleware produces by definition */
    protected const KNOWN_CODES = [
        \Illuminate\Auth\Middleware\Authenticate::class                        => 401,
        \Illuminate\Auth\Middleware\Authorize::class                           => 403,
        \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class               => 403,
        \Illuminate\Routing\Middleware\ThrottleRequests::class                 => 429,
        \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class        => 429,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class        => 419,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class          => 419,
        \Illuminate\Routing\Middleware\SubstituteBindings::class               => 404,
        \Illuminate\Auth\Middleware\RequirePassword::class                     => 423,
        'Spatie\Permission\Middleware\PermissionMiddleware'                    => 403,
        'Spatie\Permission\Middleware\RoleMiddleware'                          => 403,
    ];

    /** @var array<string, string> */
    protected array $aliases = [];

    /** @var array<string, array> */
    protected array $groups = [];

    protected DocBlockParser $docs;

    public function __construct(?Router $router = null)
    {
        // Middleware aliases and groups are registered on the router when the
        // HTTP kernel is constructed, so resolve it first: in a console
        // context (artisan export, papyrus:cache) the router is still empty.
        try {
            app(\Illuminate\Contracts\Http\Kernel::class);
        } catch (\Throwable $e) {
            // Not every container has an HTTP kernel bound; carry on.
        }

        $router ??= app('router');
        $this->aliases = $router->getMiddleware();
        $this->groups = $router->getMiddlewareGroups();
        $this->docs = new DocBlockParser();
    }

    /**
     * Expand a middleware stack to classes.
     *
     * @param  string[]  $stack
     * @return array<string, string> class => original entry
     */
    public function expand(array $stack): array
    {
        $resolved = [];
        foreach ($stack as $entry) {
            if (! is_string($entry) || $entry === '') {
                continue;
            }
            foreach ($this->resolveEntry($entry) as $class) {
                $resolved[$class] ??= $entry;
            }
        }

        return $resolved;
    }

    /**
     * @return string[]
     */
    protected function resolveEntry(string $entry, int $depth = 0): array
    {
        if ($depth > 8) {
            return [];
        }

        [$name, $parameters] = array_pad(explode(':', $entry, 2), 2, null);

        if (isset($this->groups[$name])) {
            $out = [];
            foreach ($this->groups[$name] as $child) {
                $out = array_merge($out, $this->resolveEntry((string) $child, $depth + 1));
            }

            return $out;
        }

        if (isset($this->aliases[$name])) {
            return [$this->aliases[$name]];
        }

        if (class_exists($name)) {
            return [$name];
        }

        return [];
    }

    /**
     * Status codes documented by the middleware itself.
     *
     * @param  array<string, string>  $classes
     * @return array<int, array{class: string, confidence: Confidence, detail: string}>
     */
    public function codes(array $classes, bool $hasParameters = true): array
    {
        $codes = [];

        foreach ($classes as $class => $entry) {
            // SubstituteBindings only answers 404 when there is something to bind.
            if (! $hasParameters && strcasecmp($class, \Illuminate\Routing\Middleware\SubstituteBindings::class) === 0) {
                continue;
            }

            foreach (self::KNOWN_CODES as $known => $code) {
                if (strcasecmp($known, $class) === 0) {
                    $codes[$code][] = [
                        'class'      => $class,
                        'confidence' => Confidence::Resolved,
                        'detail'     => class_basename($class) . ' (' . $entry . ') always answers ' . $code,
                    ];
                }
            }

            $doc = $this->classDoc($class);
            foreach ($doc->tags('papyrus-status') as $tag) {
                $code = (int) $tag->value;
                if ($code >= 100 && $code < 600) {
                    $codes[$code][] = [
                        'class'      => $class,
                        'confidence' => Confidence::Resolved,
                        'detail'     => class_basename($class) . ' documents @papyrus-status ' . $code,
                    ];
                }
            }

            foreach ($doc->throws as $exception => $reason) {
                $resolved = (new ExceptionStatusMap())->resolve($exception);
                if ($resolved !== null) {
                    $codes[$resolved['code']][] = [
                        'class'      => $class,
                        'confidence' => Confidence::Resolved,
                        'detail'     => class_basename($class) . ' throws ' . class_basename($exception),
                    ];
                }
            }

            // Middleware parameters that imply a status: can:..., signed, throttle:n,m
            if (str_starts_with($entry, 'can:')) {
                $codes[403][] = [
                    'class'      => $class,
                    'confidence' => Confidence::Resolved,
                    'detail'     => 'can:' . ltrim(substr($entry, 4), ':') . ' middleware denies with 403',
                ];
            }
            if ($entry === 'signed' || str_starts_with($entry, 'signed:')) {
                $codes[403][] = [
                    'class'      => $class,
                    'confidence' => Confidence::Resolved,
                    'detail'     => 'signed middleware rejects an invalid signature with 403',
                ];
            }
        }

        return $codes;
    }

    protected function classDoc(string $class): \AhmedTarboush\PapyrusDocs\Docs\ParsedDoc
    {
        try {
            $reflection = new \ReflectionClass($class);
        } catch (\ReflectionException $e) {
            return new \AhmedTarboush\PapyrusDocs\Docs\ParsedDoc();
        }

        return $this->docs->parse($reflection->getDocComment() ?: null);
    }
}
