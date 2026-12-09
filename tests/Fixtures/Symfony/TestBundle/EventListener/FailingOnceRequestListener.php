<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\EventListener;

use RuntimeException;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * A kernel.request listener that cannot be built the first time in a worker, as a listener whose dependency
 * is not reachable yet would - it is built on every later try.
 *
 * Its priority puts it before RouterListener, so a dispatcher that stops sorting kernel.request at it has
 * no router left in the list it keeps. Every response it sees afterwards says that it failed before, so a
 * test can tell that the failure did happen.
 */
final class FailingOnceRequestListener
{
    public const string FAILED_BEFORE_HEADER = 'x-listener-failed-before';

    private static bool $failed = false;

    public function __construct()
    {
        if (self::$failed) {
            return;
        }

        self::$failed = true;

        throw new RuntimeException('The request listener could not be built this time.');
    }

    public function onRequest(): void {}

    public function onResponse(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set(self::FAILED_BEFORE_HEADER, 'yes');
    }
}
