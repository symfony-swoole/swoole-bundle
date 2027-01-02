<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use Swoole\Coroutine\Http\Client;
use Swoole\WebSocket\CloseFrame;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\WebSocketServer;
use SwooleBundle\SwooleBundle\Tests\Helper\CoroutinePause;
use SwooleBundle\SwooleBundle\Tests\Helper\WebSocketTestClient;

/**
 * The WebSocket port beside the HTTP server, in process mode without coroutines: what a client gets on each port,
 * and what the handlers are told.
 *
 * @see \SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketServer
 */
final class WebSocketServerTest extends ServerTestCase
{
    use WebSocketServer;

    private const string ENVIRONMENT = 'websocket';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
        $this->forgetWebSocketJournal();
    }

    public function testEchoesTextAndBinaryFramesWhileHttpIsServedAsBefore(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $http = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertHelloWorldRequestSucceeded($http);

            $client = $this->connectToEcho();

            $client->send('hello');
            $this->assertSame('echo:hello', $client->receiveData());

            $client->send("\x00\x01\xff", WebSocketTestClient::OPCODE_BINARY);
            $binary = $client->receive();
            $this->assertNotNull($binary);
            $this->assertSame(WebSocketTestClient::OPCODE_BINARY, $binary->opcode);
            $this->assertSame("\x00\x01\xff", $binary->data);

            // side by side with the open connection, on the same server
            $this->assertHelloWorldRequestSucceeded($http);
            $this->assertHelloWorldRequestSucceeded(HttpClient::fromDomain('localhost', self::port(), false));

            $client->send('still here');
            $this->assertSame('echo:still here', $client->receiveData());

            $who = $this->whoAmI($client);
            $this->assertSame('/ws/echo', $who['path']);
            $this->assertNull($who['user']);
        });
    }

    public function testTheHandshakeIsAnsweredByThePortAndThePathItCameOn(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $http = HttpClient::fromDomain('localhost', self::port(), false);

            // a path with no handler
            $unknown = $this->connectWebSocket('/ws/nobody');
            $this->assertFalse($unknown->isUpgraded());
            $this->assertSame(404, $unknown->statusCode());

            // a request for no upgrade on the WebSocket port
            $plain = HttpClient::fromDomain('localhost', self::webSocketPort(), false)->send('/ws/echo')['response'];
            $this->assertSame(426, $plain['statusCode']);
            $this->assertSame('websocket', $plain['headers']['upgrade'] ?? null);

            // an upgrade asked of the main port: the handshake route answers, as to any request
            $onMainPort = $this->connectWebSocket('/ws/echo', port: self::port());
            $this->assertFalse($onMainPort->isUpgraded());
            $this->assertSame(426, $onMainPort->statusCode());

            // and an upgrade asked of the main port on a path the application routes
            $onMainPortRoute = $this->connectWebSocket('/', port: self::port());
            $this->assertFalse($onMainPortRoute->isUpgraded());
            $this->assertSame(200, $onMainPortRoute->statusCode());

            // the handler's path as an ordinary request on the main port
            $ordinary = $http->send('/ws/echo')['response'];
            $this->assertSame(426, $ordinary['statusCode']);

            // the query string and the subprotocol of an accepted handshake
            $client = $this->connectWebSocket('/ws/echo?name=value', ['Sec-WebSocket-Protocol' => 'v1.test, v2.test']);
            $this->assertTrue($client->isUpgraded());
            $this->assertSame(101, $client->statusCode());
            $this->assertSame('v2.test', $client->header('Sec-WebSocket-Protocol'));
            $this->assertSame('open:anonymous', $client->receiveData());
            $who = $this->whoAmI($client);
            $this->assertSame('value', $who['query']);
            $this->assertSame('v2.test', $who['subprotocol']);
        });
    }

    public function testAFirewallAuthorizesTheHandshakeAndItsUserIsOnTheConnection(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $refused = $this->connectWebSocket('/ws/secure');
            $this->assertFalse($refused->isUpgraded());
            $this->assertSame(401, $refused->statusCode());
            $this->assertStringStartsWith('Basic', (string) $refused->header('WWW-Authenticate'));

            $wrong = $this->connectWebSocket('/ws/secure', ['Authorization' => 'Basic ' . base64_encode('alice:no')]);
            $this->assertFalse($wrong->isUpgraded());
            $this->assertSame(401, $wrong->statusCode());

            $this->assertSame([], $this->journal('open', '/ws/secure'));

            $allowed = $this->connectWebSocket(
                '/ws/secure',
                ['Authorization' => 'Basic ' . base64_encode('alice:wonderland')],
            );
            $this->assertTrue($allowed->isUpgraded());
            $this->assertSame('open:alice', $allowed->receiveData());
            $this->assertSame('alice', $this->whoAmI($allowed)['user']);

            // the token stays with its connection: one outside the firewall has none
            $anonymous = $this->connectToEcho();
            $this->assertNull($this->whoAmI($anonymous)['user']);
            $this->assertSame('alice', $this->whoAmI($allowed)['user']);
        });
    }

    public function testAMessageOverTheFrameSizeLimitClosesWith1009(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $client = $this->connectToEcho();

            // the environment's max_frame_size is 65536
            $client->send(str_repeat('a', 65536));
            $this->assertSame(65536 + 5, strlen($client->receiveData()));

            $client->send(str_repeat('a', 65537));
            $this->assertSame(1009, $client->receiveCloseCode());

            $closes = $this->awaitJournal(1, 'close', '/ws/echo');
            $this->assertCount(1, $closes);
            $this->assertStringContainsString(' 1009 server ', $closes[0] . ' ');
        });
    }

    public function testAPingIsAnsweredAndASilentClientIsClosedAfterTheIdleTimeout(): void
    {
        // seconds: longer where measuring coverage slows the server down
        $pingInterval = self::coverageEnabled() ? 4 : 1;
        $idleTimeout = 3 * $pingInterval;
        $envs = $this->startWebSocketServer(self::ENVIRONMENT, [
            'WEBSOCKET_PING_INTERVAL' => (string) $pingInterval,
            'WEBSOCKET_IDLE_TIMEOUT' => (string) $idleTimeout,
        ]);

        $this->runAsCoroutineAndWait(function () use ($envs, $idleTimeout): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $client = $this->connectToEcho();

            $client->send('are you there', WebSocketTestClient::OPCODE_PING);
            $pong = $client->receive();
            $this->assertNotNull($pong);
            $this->assertSame(WebSocketTestClient::OPCODE_PONG, $pong->opcode);
            $this->assertSame('are you there', $pong->data);

            // the server pings on its own, and a client that never answers is closed: this one does not
            $openedAt = microtime(true);
            $pings = 0;
            $closeCode = null;

            while (microtime(true) - $openedAt < 4 * $idleTimeout) {
                $frame = $client->receive(4 * $idleTimeout);

                if ($frame === null) {
                    break;
                }

                if ($frame->opcode === WebSocketTestClient::OPCODE_PING) {
                    ++$pings;

                    continue;
                }

                if ($frame instanceof CloseFrame) {
                    $closeCode = $frame->code;

                    break;
                }
            }

            $this->assertGreaterThanOrEqual(1, $pings);
            $this->assertSame(1001, $closeCode);
            $this->assertGreaterThanOrEqual($idleTimeout - 0.5, microtime(true) - $openedAt);

            $closes = $this->awaitJournal(1, 'close', '/ws/echo');
            $this->assertStringContainsString(' 1001 server ', $closes[0] . ' ');

            // a client that answers the pings stays
            $alive = $this->connectToEcho();
            $aliveSince = microtime(true);

            while (microtime(true) - $aliveSince < 1.5 * $idleTimeout) {
                $frame = $alive->receive(1);

                if ($frame === null) {
                    continue;
                }

                $this->assertSame(
                    WebSocketTestClient::OPCODE_PING,
                    $frame->opcode,
                    sprintf('Got %s after %.2f s.', json_encode($frame), microtime(true) - $aliveSince),
                );
                $this->assertTrue($alive->send($frame->data, WebSocketTestClient::OPCODE_PONG));
            }

            $alive->send('after the timeout');
            $this->assertSame('echo:after the timeout', $alive->receiveData());
        });
    }

    public function testAClientThatStopsReadingIsRefusedPushesAndToldWhenItReadsAgain(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $client = $this->connectToEcho();

            // 4 MiB at once, to a client that reads none of it: past the high watermark of 1 MiB
            $client->send('burst:64:65536');
            CoroutinePause::seconds(1.0);
            // the buffer is full by now, and stays so while nothing is read
            $client->send('burst:8:65536');
            CoroutinePause::seconds(0.5);

            $received = 0;
            $writableNotices = [];
            $deadline = microtime(true) + WebSocketTestClient::patience();

            // Everything that was taken, and the notice that follows the buffer draining; then a moment more, for
            // what must not come: a refused frame, or a second notice.
            while (microtime(true) < $deadline) {
                $complete = $received >= 64 && $writableNotices !== [];
                $frame = $client->receive($complete ? 1.0 : 0.5);

                if ($frame === null) {
                    if ($complete) {
                        break;
                    }

                    continue;
                }

                if ($frame->opcode === WebSocketTestClient::OPCODE_BINARY) {
                    ++$received;
                } elseif ($frame->opcode === WebSocketTestClient::OPCODE_TEXT) {
                    $writableNotices[] = $frame->data;
                }
            }

            $this->assertSame(64, $received, 'The frames pushed before the buffer filled all arrive.');
            $this->assertSame(['writable:1'], $writableNotices, 'onWritable() is called once as the buffer drains.');

            $client->send('stats');
            $stats = json_decode($client->receiveData(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['refused' => 8, 'writable_calls' => 1, 'writable' => true], $stats);

            // and pushes are taken again
            $client->send('hello');
            $this->assertSame('echo:hello', $client->receiveData());
        });
    }

    public function testAnyWorkerReachesEveryConnectionInProcessMode(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            [$first, $second] = $this->connectToTwoWorkers();
            $firstId = $this->whoAmI($first)['id'];
            $secondId = $this->whoAmI($second)['id'];

            $first->send(sprintf('push-to:%d:from another worker', $secondId));
            $this->assertSame('pushed:true', $first->receiveData());
            $this->assertSame('from another worker', $second->receiveData());

            $first->send('count');
            $this->assertSame('count:2', $first->receiveData());
            $second->send('count');
            $this->assertSame('count:2', $second->receiveData());

            $second->send('broadcast:to all');
            $this->assertSame('broadcasted:1', $second->receiveData());
            $this->assertSame('broadcast:to all', $first->receiveData());

            // an id that is no WebSocket connection is never written to
            $first->send('push-to:999999:nobody');
            $this->assertSame('pushed:false', $first->receiveData());

            // closing a connection of another worker: its own worker tells its handler why
            $first->send(sprintf('close-other:%d', $secondId));
            $this->assertSame('closed-other:true', $first->receiveData());
            $this->assertSame(4000, $second->receiveCloseCode());

            $closes = $this->awaitJournal(1, 'close', '/ws/echo', (string) $secondId);
            $this->assertSame([sprintf('close /ws/echo %d 4000 server closed', $secondId)], $closes);

            $first->send('count');
            $this->assertSame('count:1', $first->receiveData());
            $this->assertSame([], $this->journal('close', '/ws/echo', (string) $firstId));
        });
    }

    public function testAReloadClosesEveryConnectionWith1012AndTellsItsHandlerOnce(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            [$first, $second] = $this->connectToTwoWorkers();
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

            // the new workers take connections, and requests
            $http = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertHelloWorldRequestSucceeded($http);

            $again = $this->connectToEcho();
            $again->send('after the reload');
            $this->assertSame('echo:after the reload', $again->receiveData());
        });
    }

    public function testTheHandlerIsToldWhoClosedAndAHandlerThatFailsClosesWith1011(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            // the client closes, with a code of its own
            $leaving = $this->connectToEcho();
            $leavingId = $this->whoAmI($leaving)['id'];
            $leaving->sendClose(4001, 'done here');
            $this->assertSame(4001, $leaving->receiveCloseCode());
            $this->assertSame(
                [sprintf('close /ws/echo %d 4001 peer closed', $leavingId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $leavingId),
            );

            // the client goes without a word
            $dropping = $this->connectToEcho();
            $droppingId = $this->whoAmI($dropping)['id'];
            $dropping->disconnect();
            $this->assertSame(
                [sprintf('close /ws/echo %d 1006 peer closed', $droppingId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $droppingId),
            );

            // the handler closes
            $asked = $this->connectToEcho();
            $askedId = $this->whoAmI($asked)['id'];
            $asked->send('close:4100');
            $this->assertSame(4100, $asked->receiveCloseCode());
            $this->assertSame(
                [sprintf('close /ws/echo %d 4100 server closed', $askedId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $askedId),
            );

            // the handler throws
            $failing = $this->connectToEcho();
            $failingId = $this->whoAmI($failing)['id'];
            $failing->send('throw');
            $this->assertSame(1011, $failing->receiveCloseCode());
            $this->assertSame(
                [sprintf('close /ws/echo %d 1011 server closed', $failingId)],
                $this->awaitJournal(1, 'close', '/ws/echo', (string) $failingId),
            );

            // and the server goes on
            $client = $this->connectToEcho();
            $client->send('hello');
            $this->assertSame('echo:hello', $client->receiveData());
        });
    }

    /**
     * In process mode a connection is the master's, and outlives a worker that dies. The worker that takes its
     * place knows nothing of it, so it closes it: the client connects again.
     */
    public function testTheConnectionsOfAWorkerThatDiedAreClosedWith1012ByTheOneThatReplacesIt(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            [$orphan, $other] = $this->connectToTwoWorkers();
            $dying = $this->whoAmI($orphan);

            $this->killProcessUsingSignal($dying['pid'], SIGKILL);

            $this->assertSame(1012, $orphan->receiveCloseCode());

            // the other worker's connection is not touched, and the new worker takes connections
            $other->send('hello');
            $this->assertSame('echo:hello', $other->receiveData());

            [$first, $second] = $this->connectToTwoWorkers();
            $pids = [$this->whoAmI($first)['pid'], $this->whoAmI($second)['pid']];
            $this->assertNotContains($dying['pid'], $pids);

            $other->send('count');
            $this->assertMatchesRegularExpression('/^count:[3-9]$/', $other->receiveData());
        });
    }

    public function testTheApiServerReportsTheWebSocketPortsNumbersAndTheAccessLogHasItsLines(): void
    {
        $envs = $this->startWebSocketServer(self::ENVIRONMENT);

        $this->runAsCoroutineAndWait(function () use ($envs): void {
            $this->deferServerStop([], $envs);
            $this->awaitWebSocketServer();

            $client = $this->connectToEcho();
            $client->send('hello');
            $this->assertSame('echo:hello', $client->receiveData());

            $refused = $this->connectWebSocket('/ws/nobody');
            $this->assertFalse($refused->isUpgraded());

            $closing = $this->connectToEcho();
            $closing->sendClose(1000);
            $this->assertSame(1000, $closing->receiveCloseCode());
            $this->awaitJournal(1, 'close', '/ws/echo');

            $api = HttpClient::fromDomain('localhost', self::port(1), false);
            $this->assertTrue($api->connect(self::connectTimeout(), waitIfNoConnection: true));
            $metrics = $api->send('/api/server/metrics')['response'];
            $this->assertSame(200, $metrics['statusCode']);

            $webSocket = $metrics['body']['websocket'] ?? null;
            $this->assertIsArray($webSocket);
            $this->assertSame(1, $webSocket['connections_open']);
            $this->assertSame(2, $webSocket['connections_opened']);
            $this->assertSame(1, $webSocket['connections_closed']);
            $this->assertSame(['1000' => 1], $webSocket['connections_closed_by_code']);
            $this->assertSame(1, $webSocket['handshakes_refused']);
            $this->assertSame(1, $webSocket['frames_in']);
            $this->assertSame(5, $webSocket['bytes_in']);
            // the greeting of each connection, and the echo
            $this->assertSame(3, $webSocket['frames_out']);
            $this->assertSame(0, $webSocket['pushes_refused']);

            // HttpClient reads JSON, text and HTML only
            $scraper = new Client('localhost', self::port(1));
            $scraper->setHeaders(['Accept' => 'application/openmetrics-text']);
            $scraper->get('/api/server/metrics');
            $this->assertSame(200, $scraper->statusCode);
            $openMetrics = (string) $scraper->body;
            $scraper->close();
            $this->assertStringContainsString("swoole_websocket_connections_open 1\n", $openMetrics);
            $this->assertStringContainsString(
                "swoole_websocket_connections_closed_total{code=\"1000\"} 1\n",
                $openMetrics,
            );

            $accessLog = $this->getVarDirectoryPath() . '/websocket-access.log';
            CoroutinePause::until(
                static fn(): bool => is_file($accessLog)
                    && str_contains((string) file_get_contents($accessLog), 'WEBSOCKET CLOSE /ws/echo'),
            );
            $log = (string) file_get_contents($accessLog);
            // the handshake's line is the request's, answered 101
            $this->assertMatchesRegularExpression('#"GET /ws/echo[^"]*" 101 #', $log);
            $this->assertMatchesRegularExpression('#"WEBSOCKET CLOSE /ws/echo" 1000 "" \d+\.\d{3}#', $log);
        });
    }
}
