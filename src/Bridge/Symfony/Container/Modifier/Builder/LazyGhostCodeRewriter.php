<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder;

use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyGhost;

/**
 * Rewrites the native lazy ghosts in generated container code to {@see CoroutineSafeLazyGhost}.
 *
 * On PHP 8.4 Symfony generates the factory of a lazy service as
 *
 *     new \ReflectionClass('Foo')->newLazyGhost(static function ($proxy) use ($container) { ... })
 *
 * and the rewrite keeps the initializer as it is, handing it to the bundle's ghost instead. A lazy service
 * built by a factory is generated as newLazyProxy() and is left alone: what its factory returns may be
 * shared with others, or of another class, and cannot be moved into a ghost.
 */
final class LazyGhostCodeRewriter
{
    public static function rewrite(string $code): string
    {
        if (!str_contains($code, '->newLazyGhost(')) {
            return $code;
        }

        $rewritten = preg_replace_callback(
            '/\(?new \\\\ReflectionClass\((\'(?:[^\'\\\\]|\\\\.)+\')\)\)?->newLazyGhost\(/',
            static fn(array $match): string => '\\' . CoroutineSafeLazyGhost::class . '::create(' . $match[1] . ', ',
            $code,
        );

        if ($rewritten === null) {
            throw new RuntimeException(sprintf('Could not rewrite lazy ghosts: %s', preg_last_error_msg()));
        }

        return $rewritten;
    }

    public static function isRewritten(string $code): bool
    {
        return str_contains($code, '\\' . CoroutineSafeLazyGhost::class . '::create(');
    }
}
