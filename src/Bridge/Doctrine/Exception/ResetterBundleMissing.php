<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Doctrine\Exception;

use LogicException;

/**
 * DoctrineBundle with coroutines on, and the resetter bundle missing.
 *
 * The pooled connections are kept alive through the resetter bundle's alive keepers, so without it the
 * container cannot be compiled. This says so, where Symfony would only report a service it cannot find.
 */
final class ResetterBundleMissing extends LogicException
{
    public static function forCoroutines(): self
    {
        return new self(
            'Doctrine with swoole.platform.coroutines.enabled needs the resetter bundle, which keeps the pooled '
            . 'DBAL connections alive. Run "composer require swoole-bundle/resetter-bundle" and register '
            . 'SwooleBundle\ResetterBundle\SwooleBundleResetterBundle in config/bundles.php.',
        );
    }
}
