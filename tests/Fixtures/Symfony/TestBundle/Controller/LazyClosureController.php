<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Controller;

use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyClosure\Greeter;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyClosure\SlowlyBuiltGreeter;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Holds a lazy closure the way Symfony's own SerializerErrorRenderer holds the HTML error renderer in
 * the error_controller: an adapter Symfony generates as an anonymous subclass of its LazyClosure, which
 * builds the service behind it on the first call.
 */
final readonly class LazyClosureController
{
    public const string WARM_UP_PATH = '/lazy-closure/warm-up';

    public const string GREET_PATH = '/lazy-closure/greet';

    public function __construct(
        #[AutowireCallable(service: SlowlyBuiltGreeter::class, method: 'greet', lazy: true)]
        private Greeter $greeter,
    ) {}

    /**
     * Builds this controller, and with it the lazy closure, without calling it.
     */
    #[Route(path: self::WARM_UP_PATH, methods: ['GET'])]
    public function warmUp(): Response
    {
        return new Response('warmed up');
    }

    #[Route(path: self::GREET_PATH, methods: ['GET'])]
    public function greet(): Response
    {
        return new Response($this->greeter->greet());
    }
}
