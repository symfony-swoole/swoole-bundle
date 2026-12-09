<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Controller;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\LazyObjects;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService\LazyCycleEnd;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService\SlowlyConstructedLazyService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Holds a lazy service, which it is handed before the service has been constructed.
 */
final readonly class LazyServiceController
{
    public const string WARM_UP_PATH = '/lazy-service/warm-up';

    public const string GREET_PATH = '/lazy-service/greet';

    public const string CYCLE_PATH = '/lazy-service/cycle';

    public const string ONE_INSTANCE_EACH = 'each end of the cycle is one instance';

    public const string WARMED_UP_LAZY = 'warmed up, the lazy service is not built yet';

    public const string WARMED_UP_BUILT = 'warmed up, the lazy service is built';

    private const int WARM_UP_MICROSECONDS = 200_000;

    public function __construct(
        private SlowlyConstructedLazyService $lazyService,
        private LazyCycleEnd $cycleEnd,
    ) {}

    /**
     * Builds this controller, and with it the lazy service, without touching the service.
     *
     * Held for a moment, so that concurrent warm-up requests overlap in the worker, and each of them has
     * what a request needs built for it - as the requests that follow will.
     */
    #[Route(path: self::WARM_UP_PATH, methods: ['GET'])]
    public function warmUp(): Response
    {
        usleep(self::WARM_UP_MICROSECONDS);

        return new Response(
            LazyObjects::isUninitialized($this->lazyService) ? self::WARMED_UP_LAZY : self::WARMED_UP_BUILT,
        );
    }

    #[Route(path: self::GREET_PATH, methods: ['GET'])]
    public function greet(): Response
    {
        return new Response($this->lazyService->greet());
    }

    /**
     * Whether the circular reference between a lazy service and one that is not came out as one instance of
     * each, as Symfony builds it.
     */
    #[Route(path: self::CYCLE_PATH, methods: ['GET'])]
    public function cycle(): Response
    {
        $start = $this->cycleEnd->start;

        return new Response(
            $start->end === $this->cycleEnd && $start->end->start === $start
                ? self::ONE_INSTANCE_EACH
                : 'the cycle was built with more than one instance of an end',
        );
    }
}
