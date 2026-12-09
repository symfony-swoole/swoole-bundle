<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Security;

use Assert\Assertion;
use ReflectionProperty;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Resetter;
use Symfony\Component\Security\Http\Firewall\ContextListener;

/**
 * Puts a pooled ContextListener back to not having registered its response listener.
 *
 * The listener registers itself on the firewall's dispatcher the first time it authenticates a request,
 * and takes itself off again in onKernelResponse(). Between the two it remembers having done so in a flag,
 * and that flag does not always get cleared: onKernelResponse() returns before clearing it when the request
 * has no session, or when the firewall that ran was not the one this listener belongs to - neither of which
 * stops authenticate() from having set it.
 *
 * Written for a listener that is thrown away with the request, that is harmless. Pooled, the flag is
 * carried into every later request the instance serves, and a listener that believes it is registered
 * never registers again - so nothing writes the security token back to the session, and the user is
 * quietly logged out on every request that instance happens to serve.
 *
 * There is no method to ask for this, so the property is written directly.
 *
 * Symfony 8.2 took the flag out: SecurityBundle now registers onKernelResponse() as an ordinary
 * `kernel.event_listener`, and the listener no longer adds or removes itself on the dispatcher. With
 * nothing left to put back, resetting such a listener does nothing.
 */
final class ContextListenerResetter implements Resetter
{
    /**
     * The flag, false once it is known not to exist, null until it was first looked for.
     */
    private ReflectionProperty|false|null $registeredProperty = null;

    /**
     * @param class-string $listenerClass The class the flag is looked up on - the listener's own, unless a test
     *                                    wants to see what the resetter does where there is none
     */
    public function __construct(private readonly string $listenerClass = ContextListener::class) {}

    public function reset(object $service): void
    {
        Assertion::isInstanceOf($service, ContextListener::class);

        $this->registeredProperty()?->setValue($service, false);
    }

    private function registeredProperty(): ?ReflectionProperty
    {
        $this->registeredProperty ??= property_exists($this->listenerClass, 'registered')
            ? new ReflectionProperty($this->listenerClass, 'registered')
            : false;

        return $this->registeredProperty !== false ? $this->registeredProperty : null;
    }
}
