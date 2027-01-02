<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketUpgrade;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(WebSocketUpgrade::class)]
final class WebSocketUpgradeTest extends TestCase
{
    /**
     * The example of RFC 6455, section 1.3.
     */
    public function testAnswersTheKeyOfTheRequestAsTheProtocolSays(): void
    {
        $request = Request::create('/live');
        $request->headers->set('Sec-WebSocket-Key', 'dGhlIHNhbXBsZSBub25jZQ==');

        $upgrade = new WebSocketUpgrade($request, '/live');

        self::assertSame(101, $upgrade->getStatusCode());
        self::assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $upgrade->headers->get('Sec-WebSocket-Accept'));
        self::assertSame('websocket', $upgrade->headers->get('Upgrade'));
        self::assertSame('Upgrade', $upgrade->headers->get('Connection'));
        self::assertFalse($upgrade->headers->has('Sec-WebSocket-Protocol'));
        self::assertSame($request, $upgrade->request());
        self::assertSame('/live', $upgrade->path());
        self::assertNull($upgrade->token());
        self::assertNull($upgrade->subprotocol());
    }

    public function testNamesTheSubprotocolThatWasPicked(): void
    {
        $upgrade = new WebSocketUpgrade(Request::create('/live'), '/live', null, 'v2');

        self::assertSame('v2', $upgrade->headers->get('Sec-WebSocket-Protocol'));
        self::assertSame('v2', $upgrade->subprotocol());
    }
}
