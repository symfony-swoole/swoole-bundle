<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test;

use Assert\Assertion;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Helper\CoroutinePause;
use SwooleBundle\SwooleBundle\Tests\Helper\WebSocketTestClient;

/**
 * What the WebSocket feature tests share: starting a server of one of the websocket environments, connecting to
 * its WebSocket port, and reading what the test handlers wrote down.
 *
 * @mixin ServerTestCase
 */
trait WebSocketServer
{
    /**
     * The WebSocket port of this test worker: the fourth of its block. The first is the HTTP server's, the second
     * the API server's and the third the health endpoint's.
     */
    protected static function webSocketPort(): int
    {
        return self::port(3);
    }

    /**
     * @param array<string, string> $envs
     * @param int<1, max> $workers how many workers the server has. Said here and not left to the environment: with
     *                             coverage on, the fixture's coverage configuration gives every server one worker
     *                             unless COVERAGE_WORKER_COUNT says otherwise, and the tests about connections of
     *                             different workers need two then as well.
     * @return array<string, string> the environment of the server, for the commands that follow it
     */
    protected function startWebSocketServer(string $environment, array $envs = [], int $workers = 2): array
    {
        $envs += [
            'APP_ENV' => self::resolveEnvironment($environment),
            'WEBSOCKET_PORT' => (string) self::webSocketPort(),
            'WORKER_COUNT' => (string) $workers,
            'COVERAGE_WORKER_COUNT' => (string) $workers,
        ];

        $clearCache = $this->createConsoleProcess(['cache:clear'], $envs);
        $clearCache->setTimeout(60);
        $clearCache->disableOutput();
        $clearCache->run();
        $this->assertProcessSucceeded($clearCache);

        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
            sprintf('--api-port=%d', self::port(1)),
        ], $envs);
        $serverStart->setTimeout(10);
        $serverStart->disableOutput();
        $serverStart->run();
        $this->assertProcessSucceeded($serverStart);

        return $envs;
    }

    /**
     * Waits until the server that was just started answers. Its workers build their container on the first request,
     * which takes a while where coroutines are on.
     */
    protected function awaitWebSocketServer(): void
    {
        $http = HttpClient::fromDomain('localhost', self::port(), false);
        self::assertTrue(
            $http->connect(self::connectTimeout(30), waitIfNoConnection: true),
            'The server was started but never answered.',
        );
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $settings
     */
    protected function connectWebSocket(
        string $path,
        array $headers = [],
        array $settings = [],
        ?int $port = null,
    ): WebSocketTestClient {
        return WebSocketTestClient::connect(
            $port ?? self::webSocketPort(),
            $path,
            $headers,
            $settings,
        );
    }

    /**
     * Connects to the echo handler and takes its greeting off the line.
     */
    protected function connectToEcho(string $path = '/ws/echo'): WebSocketTestClient
    {
        $client = $this->connectWebSocket($path);
        self::assertTrue($client->isUpgraded(), sprintf('The handshake on %s was not upgraded.', $path));
        self::assertSame('open:anonymous', $client->receiveData());

        return $client;
    }

    /**
     * @return array{id: int, path: string, worker: int, pid: int, user: string|null, subprotocol: string|null,
     *               query: string|null, coroutine: bool,}
     */
    protected function whoAmI(WebSocketTestClient $client): array
    {
        $client->send('whoami');
        $answer = json_decode($client->receiveData(), true, flags: JSON_THROW_ON_ERROR);
        Assertion::isArray($answer);

        /** @phpstan-ignore return.type */
        return $answer;
    }

    /**
     * Opens connections until two of them are on different workers, which the server decides.
     *
     * @return array{WebSocketTestClient, WebSocketTestClient} the two, a worker each
     */
    protected function connectToTwoWorkers(): array
    {
        $first = $this->connectToEcho();
        $firstWorker = $this->whoAmI($first)['worker'];

        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $other = $this->connectToEcho();

            if ($this->whoAmI($other)['worker'] !== $firstWorker) {
                return [$first, $other];
            }

            $other->sendClose(1000);
        }

        self::fail('Twenty connections all went to the same worker.');
    }

    /**
     * Forgets what the handlers of an earlier test wrote down.
     */
    protected function forgetWebSocketJournal(): void
    {
        foreach (['websocket-events.log', 'websocket-access.log'] as $file) {
            @unlink($this->getVarDirectoryPath() . '/' . $file);
        }
    }

    /**
     * The lines the test handlers wrote that start with the given fields.
     *
     * @return list<string>
     */
    protected function journal(string ...$startingWith): array
    {
        $file = $this->getVarDirectoryPath() . '/websocket-events.log';

        if (!is_file($file)) {
            return [];
        }

        $prefix = implode(' ', $startingWith);
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return array_values(array_filter(
            $lines === false ? [] : $lines,
            static fn(string $line): bool => $prefix === '' || str_starts_with($line . ' ', $prefix . ' '),
        ));
    }

    /**
     * Waits until the echo handler has been told that each of these connections closed, then answers every close
     * it was told about them: one a connection, unless onClose() was called twice.
     *
     * @param list<int> $connectionIds
     * @return list<string>
     */
    protected function awaitClosesOf(array $connectionIds, string $path = '/ws/echo'): array
    {
        $closes = [];

        foreach ($connectionIds as $id) {
            $this->awaitJournal(1, 'close', $path, (string) $id);
        }

        // time for a second call, which there must not be
        CoroutinePause::seconds(0.3);

        foreach ($connectionIds as $id) {
            $closes = [...$closes, ...$this->journal('close', $path, (string) $id)];
        }

        sort($closes);

        return $closes;
    }

    /**
     * Waits for the handlers to have written as many such lines, then answers them.
     *
     * @return list<string>
     */
    protected function awaitJournal(int $count, string ...$startingWith): array
    {
        $deadline = microtime(true) + WebSocketTestClient::patience();

        while (count($this->journal(...$startingWith)) < $count && microtime(true) < $deadline) {
            CoroutinePause::seconds(0.01);
        }

        return $this->journal(...$startingWith);
    }
}
