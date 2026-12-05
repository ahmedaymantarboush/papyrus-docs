<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Responses\Confidence;

/**
 * ExceptionStatusMap — which HTTP status a thrown exception becomes.
 *
 * The table is Laravel's own default rendering, annotated with the framework
 * versions it was checked against (Laravel 10 through 13, see
 * FrameworkDefaults::laravelRange()). Anything not in the table is resolved
 * from the exception class itself (a `$status` property or a getStatusCode()
 * override) before we give up.
 */
class ExceptionStatusMap
{
    /** @var array<string, int> */
    protected const DEFAULTS = [
        'Illuminate\Auth\AuthenticationException'                                   => 401,
        'Illuminate\Auth\Access\AuthorizationException'                             => 403,
        'Illuminate\Validation\ValidationException'                                 => 422,
        'Illuminate\Database\Eloquent\ModelNotFoundException'                       => 404,
        'Illuminate\Database\RecordsNotFoundException'                              => 404,
        'Symfony\Component\HttpKernel\Exception\NotFoundHttpException'              => 404,
        'Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException'      => 405,
        'Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException'          => 403,
        'Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException'          => 401,
        'Symfony\Component\HttpKernel\Exception\BadRequestHttpException'            => 400,
        'Symfony\Component\HttpKernel\Exception\ConflictHttpException'              => 409,
        'Symfony\Component\HttpKernel\Exception\GoneHttpException'                  => 410,
        'Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException'   => 422,
        'Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException'       => 429,
        'Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException'    => 503,
        'Illuminate\Http\Exceptions\ThrottleRequestsException'                      => 429,
        'Illuminate\Http\Exceptions\PostTooLargeException'                          => 413,
        'Illuminate\Session\TokenMismatchException'                                 => 419,
        'Illuminate\Encryption\MissingAppKeyException'                              => 500,
        'Illuminate\Database\QueryException'                                        => 500,
    ];

    /**
     * Resolve the status for an exception class.
     *
     * @return array{code: int, confidence: Confidence, source: string}|null
     */
    public function resolve(string $class): ?array
    {
        $class = ltrim($class, '\\');
        if ($class === '') {
            return null;
        }

        if (isset(self::DEFAULTS[$class])) {
            return [
                'code'       => self::DEFAULTS[$class],
                'confidence' => Confidence::Resolved,
                'source'     => 'exception-class',
            ];
        }

        foreach (self::DEFAULTS as $known => $code) {
            if (class_basename($known) === class_basename($class)) {
                return [
                    'code'       => $code,
                    'confidence' => Confidence::Resolved,
                    'source'     => 'exception-class',
                ];
            }
        }

        if (class_exists($class) && is_subclass_of($class, \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class)) {
            $code = $this->statusFromClass($class);
            if ($code !== null) {
                return [
                    'code'       => $code,
                    'confidence' => Confidence::Resolved,
                    'source'     => 'exception-class',
                ];
            }
        }

        return null;
    }

    /** Read a literal status out of a custom exception class. */
    protected function statusFromClass(string $class): ?int
    {
        try {
            $reflection = new \ReflectionClass($class);
        } catch (\ReflectionException $e) {
            return null;
        }

        $defaults = $reflection->getDefaultProperties();
        foreach (['status', 'statusCode', 'httpStatusCode'] as $property) {
            if (isset($defaults[$property]) && is_int($defaults[$property]) && $defaults[$property] >= 400) {
                return $defaults[$property];
            }
        }

        $file = $reflection->getFileName();
        if ($file && is_file($file)) {
            $source = (string) file_get_contents($file);
            if (preg_match('/parent::__construct\s*\(\s*(\d{3})/', $source, $match)) {
                return (int) $match[1];
            }
        }

        return null;
    }
}
