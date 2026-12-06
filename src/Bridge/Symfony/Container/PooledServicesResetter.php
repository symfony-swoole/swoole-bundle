<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\BaseServicePool;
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
 * Here a pooled service is reset only when the calling coroutine holds an instance of it - a messenger loop
 * that keeps one coroutine across messages, for one - and that instance is reached in the pool directly.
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
    ) {}

    public function reset(): void
    {
        $throwable = null;
        $cId = self::coroutineId();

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

    /**
     * Straight from Swoole: this runs for every request, and the adapter costs two more calls.
     */
    private static function coroutineId(): int
    {
        /** @var int $cId */
        $cId = Coroutine::getCid();

        return $cId;
    }
}
