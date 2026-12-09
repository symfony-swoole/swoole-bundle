<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder;

use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyClosure;
use Symfony\Component\DependencyInjection\Argument\LazyClosure;

/**
 * Rewrites the lazy closures in generated container code to {@see CoroutineSafeLazyClosure}.
 *
 * Symfony's LazyClosure::getCode() generates each of them as one anonymous class:
 *
 *     new class(fn () => ...) extends \Symfony\...\LazyClosure implements \Iface {
 *         public function m(...) { return $this->service->m(...); }
 *     }
 *
 * or, for a lazy closure that is not an adapter, the same without `implements` and with `->m(...)` after it.
 * The class has exactly one method and its body is the first `$this->service->` after the `extends`, so
 * each match below covers one generated class and nothing outside it.
 */
final class LazyClosureCodeRewriter
{
    public static function rewrite(string $code): string
    {
        if (!str_contains($code, LazyClosure::class)) {
            return $code;
        }

        $pattern = '/' . preg_quote('extends \\' . LazyClosure::class, '/') . '\b(.*?)'
            . preg_quote('$this->service->', '/') . '/s';

        $rewritten = preg_replace_callback(
            $pattern,
            static fn(array $match): string => 'extends \\' . CoroutineSafeLazyClosure::class . $match[1]
                . '$this->coroutineSafeService()->',
            $code,
        );

        if ($rewritten === null) {
            throw new RuntimeException(sprintf('Could not rewrite lazy closures: %s', preg_last_error_msg()));
        }

        return $rewritten;
    }
}
