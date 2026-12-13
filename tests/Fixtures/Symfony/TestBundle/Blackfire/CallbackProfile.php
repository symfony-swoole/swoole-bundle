<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire;

use Closure;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profile;

final readonly class CallbackProfile implements Profile
{
    /**
     * @param Closure(Response): void $stop
     */
    public function __construct(private Closure $stop) {}

    public function stop(Response $response): void
    {
        ($this->stop)($response);
    }
}
