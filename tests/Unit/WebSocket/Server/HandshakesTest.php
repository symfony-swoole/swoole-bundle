<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use ArrayObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handshakes;
use SwooleBundle\SwooleBundle\WebSocket\Server\PendingHandshake;

#[CoversClass(Handshakes::class)]
final class HandshakesTest extends TestCase
{
    public function testAHandshakeIsTheCurrentOneOfItsCoroutineUntilItEnds(): void
    {
        $inFirstCoroutine = new Handshakes(new SwooleSpy(7));
        $handshake = new PendingHandshake(12, '/live');

        self::assertNull($inFirstCoroutine->current());

        $inFirstCoroutine->begin($handshake);
        self::assertSame($handshake, $inFirstCoroutine->current());
        self::assertSame(12, $handshake->connectionId());
        self::assertSame('/live', $handshake->path());

        $inFirstCoroutine->end();
        self::assertNull($inFirstCoroutine->current());
    }

    public function testTheServerIsToldOfAnUpgradeOfTheCurrentHandshakeOnly(): void
    {
        $handshakes = new Handshakes(new SwooleSpy());
        /** @var ArrayObject<int, array{PendingHandshake, object}> $told */
        $told = new ArrayObject();
        $handshakes->onUpgraded(static function (PendingHandshake $handshake, object $upgrade) use ($told): void {
            $told->append([$handshake, $upgrade]);
        });
        $upgrade = new stdClass();

        // an upgrade response outside any handshake: a request on the main port
        $handshakes->upgraded($upgrade);
        self::assertCount(0, $told);

        $handshake = new PendingHandshake(3, '/live');
        $handshakes->begin($handshake);
        $handshakes->upgraded($upgrade);

        self::assertSame([[$handshake, $upgrade]], $told->getArrayCopy());
    }
}
