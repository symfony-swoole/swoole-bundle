<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder;

use RuntimeException;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyProxy;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyGhost;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeVarExporterLazyProxy;

/**
 * Rewrites the lazy objects in generated container code to the bundle's, which are safe to initialize on
 * first use under coroutines.
 *
 * Symfony generates the factory of a lazy service in one of four ways. Since PHP 8.4, as a native lazy
 * object - a ghost, or a proxy when the service is built by a factory of its own:
 *
 *     new \ReflectionClass('Foo')->newLazyGhost(static function ($proxy) use ($container) { ... })
 *     new \ReflectionClass('Foo')->newLazyProxy(static fn () => ...)
 *
 * Before PHP 8.4, and on every version for a service proxied by its interfaces, as an object of a class
 * var-exporter generated:
 *
 *     \FooGhost1a2b3c4::createLazyGhost(static fn ($proxy) => ...)
 *     \FooProxy1a2b3c4::createLazyProxy(static fn () => ...)
 *
 * The rewrite keeps the closure as it is and hands it to the bundle's counterpart instead, with the class.
 */
final class LazyObjectCodeRewriter
{
    private const array NATIVE = [
        'newLazyGhost' => CoroutineSafeLazyGhost::class,
        'newLazyProxy' => CoroutineSafeLazyProxy::class,
    ];

    private const array VAR_EXPORTER = [
        'createLazyGhost' => CoroutineSafeVarExporterLazyGhost::class,
        'createLazyProxy' => CoroutineSafeVarExporterLazyProxy::class,
    ];

    public static function rewrite(string $code): string
    {
        foreach (self::NATIVE as $method => $replacement) {
            $code = self::replace(
                $code,
                '->' . $method . '(',
                '/\(?new \\\\ReflectionClass\((\'(?:[^\'\\\\]|\\\\.)+\')\)\)?->' . $method . '\(/',
                static fn(array $match): string => '\\' . $replacement . '::create(' . $match[1] . ', ',
            );
        }

        foreach (self::VAR_EXPORTER as $method => $replacement) {
            $code = self::replace(
                $code,
                '::' . $method . '(',
                '/\\\\([A-Za-z_][\w\\\\]*)::' . $method . '\(/',
                static fn(array $match): string => '\\' . $replacement . "::create('" . $match[1] . "', ",
            );
        }

        return $code;
    }

    /**
     * Whether the code makes a lazy object, and every one it makes is the bundle's.
     */
    public static function makesOnlySafeLazyObjects(string $code): bool
    {
        $rewritten = self::rewrite($code);
        $safe = 0;

        foreach ([...self::NATIVE, ...self::VAR_EXPORTER] as $replacement) {
            $safe += substr_count($rewritten, '\\' . $replacement . '::create(');
        }

        return $safe > 0 && !self::makesOtherLazyObjects($rewritten);
    }

    /**
     * @param callable(array<int, string>): string $replacement
     */
    private static function replace(string $code, string $marker, string $pattern, callable $replacement): string
    {
        if (!str_contains($code, $marker)) {
            return $code;
        }

        return preg_replace_callback($pattern, $replacement, $code)
            ?? throw new RuntimeException(sprintf('Could not rewrite lazy objects: %s', preg_last_error_msg()));
    }

    /**
     * Whether a lazy object of Symfony's is left in the code, in a form the rewrite does not know.
     */
    private static function makesOtherLazyObjects(string $code): bool
    {
        foreach ([...array_keys(self::NATIVE), ...array_keys(self::VAR_EXPORTER)] as $method) {
            if (str_contains($code, $method . '(')) {
                return true;
            }
        }

        return false;
    }
}
