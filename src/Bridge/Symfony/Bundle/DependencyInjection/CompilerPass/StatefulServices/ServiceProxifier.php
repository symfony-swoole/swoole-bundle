<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices;

/**
 * The part of the proxifier a {@see CompileProcessor} is given.
 *
 * Kept separate from {@see Proxifier} so a processor can be tested for what it does to the container
 * without also standing up what proxifying needs. The real one reads the class it is about to replace
 * through z-engine, and z-engine initializes once per PHP process - which is not something a unit test
 * can ask for, since it would decide the engine's state for every test running after it in that process.
 */
interface ServiceProxifier
{
    /**
     * @param string $serviceId id of the service to replace with a proxy that takes an instance from a pool
     *                          for each coroutine
     * @param string|null $externalResetter name of a method of the service that resets an instance when a
     *                                      coroutine returns it to the pool, called without arguments, e.g.
     *                                      'reset', or null for none. Not a service id: to reset with a
     *                                      resetter service, tag the service swoole_bundle.stateful_service
     *                                      with a resetter attribute instead of calling this method.
     * @param int $resetPriority priority of the pool among the pools reset after a coroutine; it matters only
     *                           with a reset method or a resetter
     */
    public function proxifyService(string $serviceId, ?string $externalResetter = null, int $resetPriority = 0): void;
}
