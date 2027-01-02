<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\WebSocketServer;

/**
 * The WebSocket port with coroutines enabled: every handler callback runs in a coroutine of its own, the messages
 * of a connection still come in order, and the pooled services a callback used are given back when it ends.
 *
 * @see \SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketServer
 */
final class WebSocketServerCoroutinesTest extends ServerTestCase
{
    use WebSocketServer;

    private const string ENVIRONMENT = 'websocket_coroutines';

    /**
     * A thousand times the limit of the pool of the service the pooled handler uses, in the fixture environment.
     */
    private const int FRAMES = 10000;

    /**
     * With coverage on, every callback is measured, and a tenth of the frames still is a hundred times the limit.
     */
    private const int FRAMES_WITH_COVERAGE = 1000;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
        $this->forgetWebSocketJournal();
    }

    public function testTheMessagesOfAConnectionAreHandledInOrderUnlessItsHandlerIsConcurrent(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT, workers: 1);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $http = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertHelloWorldRequestSucceeded($http);

            $client = $this->connectToEcho();
            $this->assertTrue($this->whoAmI($client)['coroutine']);

            // the first one waits, and lets other coroutines run while it does
            $client->send('slow:300:first');
            $client->send('slow:0:second');
            $client->send('third');
            $this->assertSame('done:first', $client->receiveData());
            $this->assertSame('done:second', $client->receiveData());
            $this->assertSame('echo:third', $client->receiveData());

            // meanwhile another connection of the same handler is not held up
            $other = $this->connectToEcho();
            $client->send('slow:500:held');
            $other->send('quick');
            $this->assertSame('echo:quick', $other->receiveData());
            $this->assertSame('done:held', $client->receiveData());

            // a handler registered as concurrent takes them side by side
            $concurrent = $this->connectWebSocket('/ws/concurrent');
            $this->assertTrue($concurrent->isUpgraded());
            $concurrent->send('300:first');
            $concurrent->send('0:second');
            $this->assertSame('done:second', $concurrent->receiveData());
            $this->assertSame('done:first', $concurrent->receiveData());

            // a close during a callback is announced after the callback returned
            $closing = $this->connectToEcho();
            $closingId = $this->whoAmI($closing)['id'];
            $closing->send('slow:300:late');
            $closing->sendClose(4001, 'leaving');
            $this->assertSame(
                [sprintf('close /ws/echo %d 4001 peer closed', $closingId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $closingId),
            );
        });
    }

    public function testAFirewallAuthorizesTheHandshakeAndItsUserIsOnTheConnection(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT, workers: 1);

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

            // handshakes side by side keep their own users
            $anonymous = $this->connectToEcho();
            $this->assertNull($this->whoAmI($anonymous)['user']);
            $this->assertSame('alice', $this->whoAmI($allowed)['user']);
        });
    }

    public function testAPooledServiceUsedByAMessageIsGivenBackAfterIt(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT, workers: 1);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $http = HttpClient::fromDomain('localhost', self::port(), false);

            $client = $this->connectWebSocket('/ws/pooled');
            $this->assertTrue($client->isUpgraded());

            // Far more messages than the pool has instances: an instance a message did not give back would leave
            // the eleventh waiting for one, and no answer would come.
            $frames = self::coverageEnabled() ? self::FRAMES_WITH_COVERAGE : self::FRAMES;
            $answered = 0;

            for ($batch = 0; $batch < $frames / 100; ++$batch) {
                for ($i = 0; $i < 100; ++$i) {
                    $client->send((string) ($batch * 100 + $i));
                }

                for ($i = 0; $i < 100; ++$i) {
                    $this->assertSame((string) ($batch * 100 + $i), $client->receiveData());
                    ++$answered;
                }
            }

            $this->assertSame($frames, $answered);

            // and requests are served beside it, with the pools they need
            $this->assertHelloWorldRequestSucceeded($http);
        });
    }

    public function testAReloadClosesEveryConnectionWith1012AndTellsItsHandlerOnce(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT, workers: 1);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $first = $this->connectToEcho();
            $second = $this->connectToEcho();
            $ids = [$this->whoAmI($first)['id'], $this->whoAmI($second)['id']];

            $reload = $this->createConsoleProcess(['swoole:server:reload'], $envs);
            $reload->setTimeout(10);
            $reload->run();
            $this->assertProcessSucceeded($reload);

            $this->assertSame(1012, $first->receiveCloseCode());
            $this->assertSame(1012, $second->receiveCloseCode());

            $expected = array_map(
                static fn(int $id): string => sprintf('close /ws/echo %d 1012 server closed', $id),
                $ids,
            );
            sort($expected);
            $this->assertSame($expected, $this->awaitClosesOf($ids), 'onClose() is called once a connection.');

            $again = $this->connectToEcho();
            $again->send('after the reload');
            $this->assertSame('echo:after the reload', $again->receiveData());
        });
    }
}
