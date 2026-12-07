<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Closure;
use Co;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;

final class CoWrapper
{
    /**
     * Built once: defer() runs for every request, and a closure made there would be allocated each time.
     */
    private readonly Closure $release;

    private static ?self $instance; /** @phpstan-ignore property.unusedType */

    public function __construct(
        ServicePoolContainer $servicePoolContainer,
    ) {
        $this->release = $servicePoolContainer->releaseFromCoroutine(...);
        self::$instance = $this;
    }

    public function defer(): void
    {
        Co::defer($this->release);
    }

    /**
     * instead of Co::go(), CoWrapper::go() has to be used to run coroutines in Symfony apps, so Symfony
     * is able to reset all stateful service instances.
     *
     * @SuppressWarnings(PHPMD.ShortMethodName)
     */
    public static function go(callable $fn): void
    {
        go(static function () use ($fn): void {
            self::getInstance()->defer();
            $fn();
        });
    }

    private static function getInstance(): self
    {
        if (self::$instance === null) {
            throw UsageBeforeInitialization::notInitializedYet();
        }

        return self::$instance;
    }
}
