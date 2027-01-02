<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Common\System\System;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\WebSocketServer;

/**
 * The WebSocket port in reactor mode, where each worker accepts and holds its own connections.
 *
 * What WebSocketConnections does there is what this test shows, on each engine: the list of connections is the
 * whole server's, since the workers share it, and both engines pass a push or a close on to the worker that holds
 * the connection. A worker that goes takes its connections with it.
 *
 * @see \SwooleBundle\SwooleBundle\WebSocket\Server\SharedConnections
 */
final class WebSocketServerReactorModeTest extends ServerTestCase
{
    use WebSocketServer;

    private const string ENVIRONMENT = 'websocket_reactor';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
        $this->forgetWebSocketJournal();
    }

    public function testEchoesBesideHttpAndReachesTheConnectionsOfAnotherWorker(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $http = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertHelloWorldRequestSucceeded($http);

            [$first, $second] = $this->connectToTwoWorkers();
            $secondId = $this->whoAmI($second)['id'];

            $first->send('hello');
            $this->assertSame('echo:hello', $first->receiveData());
            $this->assertHelloWorldRequestSucceeded($http);

            // the list is the whole server's
            $first->send('count');
            $this->assertSame('count:2', $first->receiveData());
            $second->send('count');
            $this->assertSame('count:2', $second->receiveData());

            // and a push to a connection of another worker arrives
            $first->send(sprintf('push-to:%d:from another worker', $secondId));
            $this->assertSame('pushed:true', $first->receiveData());
            $this->assertSame('from another worker', $second->receiveData());

            $second->send('broadcast:to all');
            $this->assertSame('broadcasted:1', $second->receiveData());
            $this->assertSame('broadcast:to all', $first->receiveData());

            $first->send('push-to:999999:nobody');
            $this->assertSame('pushed:false', $first->receiveData());

            // so does a close
            $first->send(sprintf('close-other:%d', $secondId));
            $this->assertSame('closed-other:true', $first->receiveData());
            $this->assertSame(4000, $second->receiveCloseCode());
            $this->assertSame(
                [sprintf('close /ws/echo %d 4000 server closed', $secondId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $secondId),
            );

            $first->send('count');
            $this->assertSame('count:1', $first->receiveData());
        });
    }

    public function testAFirewallAuthorizesTheHandshake(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $refused = $this->connectWebSocket('/ws/secure');
            $this->assertFalse($refused->isUpgraded());
            $this->assertSame(401, $refused->statusCode());

            $allowed = $this->connectWebSocket(
                '/ws/secure',
                ['Authorization' => 'Basic ' . base64_encode('alice:wonderland')],
            );
            $this->assertTrue($allowed->isUpgraded());
            $this->assertSame('open:alice', $allowed->receiveData());
        });
    }

    /**
     * A worker's connections end with it. Swoole lets the worker close them first, with 1012. OpenSwoole drops the
     * connections of some workers itself before the worker is told it is going: their clients see the connection
     * go without a close frame, and their handlers are told 1006.
     */
    public function testAReloadEndsEveryConnectionAndTellsItsHandlerOnce(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            [$first, $second] = $this->connectToTwoWorkers();
            $clients = [
                $this->whoAmI($first)['id'] => $first,
                $this->whoAmI($second)['id'] => $second,
            ];

            $reload = $this->createConsoleProcess(['swoole:server:reload'], $envs);
            $reload->setTimeout(10);
            $reload->run();
            $this->assertProcessSucceeded($reload);

            $expected = [];
            $closedWith1012 = 0;

            foreach ($clients as $id => $client) {
                $code = $client->receiveCloseCode(10);

                if (System::create()->extension()->isSwoole()) {
                    $this->assertSame(1012, $code);
                } else {
                    $this->assertContains($code, [1012, null]);
                }

                $closedWith1012 += (int) ($code === 1012);
                $expected[] = $code === 1012
                    ? sprintf('close /ws/echo %d 1012 server closed', $id)
                    : sprintf('close /ws/echo %d 1006 peer closed', $id);
            }

            $this->assertGreaterThanOrEqual(1, $closedWith1012);

            sort($expected);
            $this->assertSame(
                $expected,
                $this->awaitClosesOf(array_keys($clients)),
                'onClose() is called once a connection.',
            );

            $again = $this->connectToEcho();
            $again->send('after the reload');
            $this->assertSame('echo:after the reload', $again->receiveData());
        });
    }
}
