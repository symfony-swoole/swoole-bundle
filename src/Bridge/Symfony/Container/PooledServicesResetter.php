<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
use SwooleBundle\SwooleBundle\Common\Adapter\Swoole;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Resets the pooled services that services_resetter lists, in the calling coroutine only.
 *
 * Symfony's resetter calls reset() on each service it lists. For a pooled service that is a call through its
 * proxy, and the proxy checks an instance out of the pool for the calling coroutine just to reset it. The
 * kernel runs the resetter at the start of every request, when the coroutine holds nothing yet, so each
 * request took one more instance out (and released it again at the end) for nothing: every instance in the
 * free pool was already reset when the coroutine before it let it go.
 *
 * Here a pooled service is reset only when the calling coroutine holds an instance of it, and that instance is
 * reached in the pool directly. That is what a loop that stays in one coroutine needs - a messenger consumer, or
 * any worker that calls services_resetter between its iterations: its instances go back to their pools, and are
 * reset there, only once it ends.
 *
 * services_resetter itself stays Symfony's: it resets everything that is not pooled, and this service as one
 * of them.
 */
final readonly class PooledServicesResetter implements ResetInterface
{
    /**
     * @param list<array{BaseServicePool<object>, list<string>}> $pooled pool and reset methods, '?' for optional
     */
    public function __construct(
        private array $pooled,
        private Swoole $swoole,
    ) {}

    public function reset(): void
    {
        $cId = $this->swoole->getCoroutineId();

        if (BaseServicePool::touchedIn($cId) === []) {
            return;
        }

        $throwable = null;

        foreach ($this->pooled as [$pool, $methods]) {
            $instance = $pool->getAssignedTo($cId);

            if ($instance === null) {
                continue;
            }

            foreach ($methods as $method) {
                if ($method[0] === '?') {
                    $method = mb_substr($method, 1);

                    if (!method_exists($instance, $method)) {
                        continue;
                    }
                }

                try {
                    $instance->$method();
                } catch (Throwable $e) {
                    // failing to reset one service should not prevent resetting the remaining ones
                    $throwable ??= $e;
                }
            }
        }

        if ($throwable !== null) {
            throw $throwable;
        }
    }
}
