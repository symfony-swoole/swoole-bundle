<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Security;

use Assert\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Security\ContextListenerResetter;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Firewall\ContextListener;

final class ContextListenerResetterTest extends TestCase
{
    /**
     * A listener that thinks it is still registered never registers again, and once that happens nothing
     * writes the security token back to the session for any request the instance goes on to serve.
     */
    public function testAListenerLeftThinkingItIsRegisteredIsPutBack(): void
    {
        self::skipWithoutTheRegisteredFlag();
        $listener = $this->contextListener();
        $registered = new ReflectionProperty(ContextListener::class, 'registered');
        $registered->setValue($listener, true);

        (new ContextListenerResetter())->reset($listener);

        self::assertFalse($registered->getValue($listener));
    }

    public function testResettingAListenerThatIsAlreadyBackToNormalChangesNothing(): void
    {
        self::skipWithoutTheRegisteredFlag();
        $listener = $this->contextListener();
        $registered = new ReflectionProperty(ContextListener::class, 'registered');

        (new ContextListenerResetter())->reset($listener);

        self::assertFalse($registered->getValue($listener));
    }

    public function testResettingSomethingElseIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ContextListenerResetter())->reset(new stdClass());
    }

    public function testTheSameReflectionPropertyInstanceIsReusedAcrossCalls(): void
    {
        self::skipWithoutTheRegisteredFlag();
        $resetter = new ContextListenerResetter();
        $cache = new ReflectionProperty(ContextListenerResetter::class, 'registeredProperty');

        self::assertNull($cache->getValue($resetter));

        $resetter->reset($this->contextListener());
        $cachedInstance = $cache->getValue($resetter);

        self::assertNotNull($cachedInstance);

        $resetter->reset($this->contextListener());

        self::assertSame($cachedInstance, $cache->getValue($resetter));
    }

    /**
     * Symfony 8.2 took the flag out of the listener and registers it for the response like any other
     * listener, so a pooled listener has nothing left to put back - and resetting one must not fail on
     * the flag being gone.
     */
    public function testAListenerWithoutTheRegisteredFlagIsLeftAsItIs(): void
    {
        if (property_exists(ContextListener::class, 'registered')) {
            self::markTestSkipped('The installed security-http still has the registered flag (Symfony < 8.2).');
        }

        $resetter = new ContextListenerResetter();
        $listener = $this->contextListener();
        $before = clone $listener;

        $resetter->reset($listener);
        $resetter->reset($listener);

        self::assertEquals($before, $listener);
        $cache = new ReflectionProperty(ContextListenerResetter::class, 'registeredProperty');
        self::assertFalse($cache->getValue($resetter));
    }

    /**
     * Whatever the installed Symfony has, the resetter can be shown a listener class that has no flag - which is
     * what Symfony 8.2 has - and has to leave the listener as it is, however often it is asked.
     */
    public function testAResetterLookingForTheFlagWhereThereIsNoneLeavesTheListenerAlone(): void
    {
        $withoutFlag = new class {};
        $resetter = new ContextListenerResetter($withoutFlag::class);
        $listener = $this->contextListener();
        $before = clone $listener;

        $resetter->reset($listener);
        $resetter->reset($listener);

        self::assertEquals($before, $listener);
        $cache = new ReflectionProperty(ContextListenerResetter::class, 'registeredProperty');
        self::assertFalse($cache->getValue($resetter));
    }

    private static function skipWithoutTheRegisteredFlag(): void
    {
        if (property_exists(ContextListener::class, 'registered')) {
            return;
        }

        self::markTestSkipped('Symfony 8.2 took the registered flag out of ContextListener.');
    }

    private function contextListener(): ContextListener
    {
        return new ContextListener(new TokenStorage(), [], 'main');
    }
}
