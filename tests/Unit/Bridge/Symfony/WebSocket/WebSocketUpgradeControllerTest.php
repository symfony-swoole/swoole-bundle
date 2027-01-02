<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\WebSocket;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketRouteLoader;
use SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket\WebSocketUpgradeController;
use SwooleBundle\SwooleBundle\Tests\Unit\Server\SwooleSpy;
use SwooleBundle\SwooleBundle\WebSocket\Server\Handshakes;
use SwooleBundle\SwooleBundle\WebSocket\Server\PendingHandshake;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketUpgrade;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(WebSocketUpgradeController::class)]
final class WebSocketUpgradeControllerTest extends TestCase
{
    public function testARequestThatIsNoHandshakeOfTheWebSocketPortIsAnswered426(): void
    {
        $controller = new WebSocketUpgradeController(new Handshakes(new SwooleSpy()));

        $response = $controller($this->request('/live'));

        self::assertNotInstanceOf(WebSocketUpgrade::class, $response);
        self::assertSame(426, $response->getStatusCode());
        self::assertSame('websocket', $response->headers->get('Upgrade'));
    }

    public function testAHandshakeOfAnotherPathIsNotUpgraded(): void
    {
        $handshakes = new Handshakes(new SwooleSpy());
        $handshakes->begin(new PendingHandshake(1, '/feed'));

        $response = new WebSocketUpgradeController($handshakes)($this->request('/live'));

        self::assertSame(426, $response->getStatusCode());
    }

    public function testAHandshakeIsUpgradedWithTheTokenItWasAuthenticatedWith(): void
    {
        $handshakes = new Handshakes(new SwooleSpy());
        $handshakes->begin(new PendingHandshake(1, '/live'));
        $token = new UsernamePasswordToken(new InMemoryUser('alice', null), 'main');
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);
        $request = $this->request('/live');

        $response = new WebSocketUpgradeController($handshakes, $tokenStorage)($request);

        self::assertInstanceOf(WebSocketUpgrade::class, $response);
        self::assertSame(101, $response->getStatusCode());
        self::assertSame($token, $response->token());
        self::assertSame($request, $response->request());
        self::assertSame('/live', $response->path());
        self::assertNull($response->subprotocol());
    }

    public function testWithoutAFirewallTheConnectionHasNoToken(): void
    {
        $handshakes = new Handshakes(new SwooleSpy());
        $handshakes->begin(new PendingHandshake(1, '/live'));

        $response = new WebSocketUpgradeController($handshakes, new TokenStorage())($this->request('/live'));

        self::assertInstanceOf(WebSocketUpgrade::class, $response);
        self::assertNull($response->token());
    }

    public function testPicksTheFirstOfItsSubprotocolsThatTheClientOffers(): void
    {
        $handshakes = new Handshakes(new SwooleSpy());
        $handshakes->begin(new PendingHandshake(1, '/live'));
        $controller = new WebSocketUpgradeController($handshakes, null, ['v3', 'v2', 'v1']);

        $offered = $this->request('/live');
        $offered->headers->set('Sec-WebSocket-Protocol', 'v1, v2');
        $response = $controller($offered);
        self::assertInstanceOf(WebSocketUpgrade::class, $response);
        self::assertSame('v2', $response->subprotocol());

        $unknown = $this->request('/live');
        $unknown->headers->set('Sec-WebSocket-Protocol', 'v9');
        $response = $controller($unknown);
        self::assertInstanceOf(WebSocketUpgrade::class, $response);
        self::assertNull($response->subprotocol());
        self::assertFalse($response->headers->has('Sec-WebSocket-Protocol'));
    }

    private function request(string $path): Request
    {
        $request = Request::create($path);
        $request->attributes->set(WebSocketRouteLoader::PATH_ATTRIBUTE, $path);

        return $request;
    }
}
