<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\EventListener\FailingOnceRequestListener;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use Throwable;

/**
 * A request whose kernel.request listener fails to be built must not take the router away from the
 * requests after it.
 *
 * The debug event dispatcher sorts an event's listeners the first time it dispatches the event, building
 * each lazy listener on the way. When building one throws, Symfony 8.2 keeps an empty list as the event's
 * sorted listeners and never sorts it again, and its debug dispatcher calls exactly that list. A pooled
 * dispatcher is handed to the next request, so every later request through it went without RouterListener
 * and ended as a 404 - for as long as the worker lived.
 *
 * The request that fails is the HEAD the client sends to see that the server is up.
 *
 * @see \SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher\InterruptedListenerSorting
 */
final class PooledEventDispatcherListenerFailureTest extends ServerTestCase
{
    private const string ENV = 'coroutines_failing_listener';

    private const int REQUESTS = 3;

    /**
     * The dispatcher goes back to the free pool once the request coroutine has finished, after the response
     * reached the client. Without this pause the next request overtakes the release, is handed a new
     * dispatcher, and nothing is ever recycled.
     */
    private const int RELEASE_GRACE_MICROSECONDS = 300_000;

    private const int PROCESS_TIMEOUT_SECONDS = 60;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    public function testTheRequestsAfterAListenerFailedToBeBuiltAreRouted(): void
    {
        /** @var list<array{statusCode: int|null, body: string, failedBefore: bool}> $responses */
        $responses = [];

        // Assertions run after the server scenario: one thrown inside the coroutine takes the whole PHP
        // process down with it.
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->withServer(static function (HttpClient $client) use (&$responses): void {
            for ($i = 0; $i < self::REQUESTS; ++$i) {
                usleep(self::RELEASE_GRACE_MICROSECONDS);

                try {
                    $response = $client->send('/')['response'];
                } catch (Throwable $clientFailure) {
                    $responses[] = [
                        'statusCode' => null,
                        'body' => $clientFailure->getMessage(),
                        'failedBefore' => false,
                    ];

                    break;
                }

                $body = $response['body'];
                $headers = $response['headers'];
                $responses[] = [
                    'statusCode' => $response['statusCode'],
                    'body' => is_string($body) ? $body : (string) json_encode($body),
                    'failedBefore' => is_array($headers)
                        && ($headers[FailingOnceRequestListener::FAILED_BEFORE_HEADER] ?? null) === 'yes',
                ];
            }
        });

        self::assertCount(self::REQUESTS, $responses);

        foreach ($responses as $i => $response) {
            self::assertTrue(
                $response['failedBefore'],
                sprintf('request #%d does not show that the listener failed to be built before it.', $i),
            );
            self::assertSame(
                200,
                $response['statusCode'],
                sprintf(
                    "request #%d was not routed - the pooled event dispatcher kept the listeners it had sorted "
                        . "before the failure.\n%s",
                    $i,
                    mb_substr($response['body'], 0, 500),
                ),
            );
        }
    }

    /**
     * @param callable(HttpClient): void $scenario
     */
    private function withServer(callable $scenario): void
    {
        $envs = ['APP_ENV' => self::ENV, 'WORKER_COUNT' => '1'];

        $clearCache = $this->createConsoleProcess(['cache:clear'], $envs);
        $clearCache->setTimeout(self::PROCESS_TIMEOUT_SECONDS);
        $clearCache->disableOutput();
        $clearCache->run();

        $this->assertProcessSucceeded($clearCache);

        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
        ], $envs);

        $serverStart->setTimeout(self::PROCESS_TIMEOUT_SECONDS);
        $serverStart->run();

        $this->assertProcessSucceeded($serverStart);

        $connected = false;

        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->runAsCoroutineAndWait(function () use ($scenario, $envs, &$connected): void {
            $this->deferServerStop([], $envs);

            $client = HttpClient::fromDomain('localhost', self::port(), false);
            $connected = $client->connect(self::connectTimeout(), 1, true);

            if (!$connected) {
                return;
            }

            $scenario($client);
        });

        self::assertTrue($connected, 'the server was started but never answered.');
    }
}
