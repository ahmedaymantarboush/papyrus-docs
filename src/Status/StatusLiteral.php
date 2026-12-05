<?php

namespace AhmedTarboush\PapyrusDocs\Status;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;

/**
 * StatusLiteral — the status codes one call expression states in its own
 * arguments.
 *
 * One implementation, used by the controller-source reader and by the reader
 * that follows middleware and the exception handler, so all three agree on
 * what `response()->json(..., 202)`, `abort(418)` and `noContent()` mean.
 * A status that is not written down (a config lookup, a variable) produces no
 * code here; the caller records that it could not resolve it instead.
 */
class StatusLiteral
{
    /**
     * @return array<int, array{0: int, 1: string}> code and the detail text
     */
    public static function fromCall(Node $call): array
    {
        $found = [];

        if ($call instanceof FuncCall && $call->name instanceof Node\Name) {
            $name = strtolower($call->name->toString());

            if ($name === 'response') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'response(..., ' . $code . ')'];
                }
            }

            if ($name === 'abort') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 500, 'abort(' . ($code ?? 500) . ')'];
            }

            if ($name === 'abort_if' || $name === 'abort_unless') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, $name . '(..., ' . $code . ')'];
                }
            }

            if ($name === 'redirect' || $name === 'back') {
                $found[] = [302, $name . '() redirects'];
            }

            if ($name === 'view') {
                $found[] = [200, 'view() renders HTML'];
            }

            if ($name === 'download' || $name === 'streamdownload') {
                $found[] = [200, $call->name->toString() . '() streams a file'];
            }

            if ($name === 'response' && $call->getArgs() === []) {
                $found[] = [200, 'response() with no status defaults to 200'];
            }
        }

        if ($call instanceof MethodCall && $call->name instanceof Node\Identifier) {
            $name = strtolower($call->name->toString());

            if ($name === 'json') {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'response()->json(..., ' . $code . ')'];
                }
            }

            if ($name === 'nocontent') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 204, 'noContent() answers ' . ($code ?? 204)];
            }
        }

        if ($call instanceof StaticCall && $call->name instanceof Node\Identifier) {
            $name = strtolower($call->name->toString());
            $class = $call->class instanceof Node\Name ? AstValue::className($call->class) : null;

            if (in_array($name, ['make', 'json'], true) && $class !== null && self::isResponseClass($class)) {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, class_basename($class) . '::' . $name . '(..., ' . $code . ')'];
                }
            }

            if ($name === 'nocontent') {
                $status = AstValue::arg($call, 0);
                $code = $status !== null ? AstValue::int($status) : null;
                $found[] = [$code ?? 204, class_basename((string) $class) . '::noContent() answers ' . ($code ?? 204)];
            }

            if ($name === 'to' || $name === 'route' || $name === 'back') {
                if ($class !== null && str_contains($class, 'Redirect')) {
                    $found[] = [302, class_basename($class) . '::' . $name . '() redirects'];
                }
            }
        }

        if ($call instanceof New_) {
            $class = AstValue::className($call->class);
            if ($class !== null && self::isResponseClass($class)) {
                $status = AstValue::arg($call, 1);
                if ($status !== null && ($code = AstValue::int($status)) !== null) {
                    $found[] = [$code, 'new ' . class_basename($class) . '(..., ' . $code . ')'];
                }
            }
        }

        return $found;
    }

    public static function isResponseClass(string $class): bool
    {
        return is_a($class, \Symfony\Component\HttpFoundation\Response::class, true);
    }
}
