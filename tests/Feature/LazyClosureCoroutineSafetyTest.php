<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Controller\LazyClosureController;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyClosure\SlowlyBuiltGreeter;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use Throwable;

/**
 * A lazy closure has to answer every coroutine calling it, including those calling it while another
 * coroutine is still building the service behind it.
 *
 * Symfony's LazyClosure keeps that service in a readonly property it unsets in its constructor, so the
 * first read reaches __get(), which runs the initializer and only then sets the property. PHP stops
 * __get() from recursing with a guard it keeps on the object, not on the coroutine: while one coroutine
 * is inside __get() and has yielded - waiting for the container mutex, or in a constructor doing I/O -
 * a second coroutine reading the property skips __get() and reads the uninitialized property itself.
 * That is "Typed property LazyClosure::$service must not be accessed before initialization", which
 * Symfony 8.2 showed from its error_controller on a cold worker, through the lazy closure its
 * SerializerErrorRenderer holds the HTML error renderer in.
 *
 * @see \SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoroutineSafeLazyClosure
 */
final class LazyClosureCoroutineSafetyTest extends ServerTestCase
{
    private const int CONCURRENT_REQUESTS = 5;

    /**
     * Both commands are awaited synchronously and return as soon as they are done, so this only ever
     * caps a machine that has genuinely stalled.
     */
    private const int PROCESS_TIMEOUT_SECONDS = 60;

    private const int CONCURRENT_REQUESTS_TIMEOUT_SECONDS = 10;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    /**
     * @param array<string, string> $envs
     */
    #[DataProvider('environmentDataProvider')]
    public function testALazyClosureAnswersCoroutinesCallingItWhileItsServiceIsBeingBuilt(array $envs): void
    {
        /** @var list<array{statusCode: int|null, body: string}> $responses */
        $responses = [];
        $warmedUp = null;

        // Assertions run after the server scenario: an assertion failure thrown from inside a coroutine
        // escapes the coroutine and takes the whole PHP process down with it.
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->withServer($envs, function (HttpClient $client) use (&$responses, &$warmedUp): void {
            // The controller, holding the lazy closure, is built first and alone. The concurrent requests
            // then all find it built and call the closure at once, the first of them building the
            // service behind it - slowly, so that it yields while the others call the closure.
            $warmedUp = $client->send(LazyClosureController::WARM_UP_PATH)['response']['statusCode'];
            $wg = $this->getSwoole()->waitGroup();

            for ($i = 0; $i < self::CONCURRENT_REQUESTS; ++$i) {
                $wg->add();
                // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
                go(static function () use ($wg, &$responses): void {
                    try {
                        $concurrentClient = HttpClient::fromDomain('localhost', self::port(), false);
                        $concurrentClient->connect(self::connectTimeout(), waitIfNoConnection: true);
                        $response = $concurrentClient->send(LazyClosureController::GREET_PATH)['response'];
                        $body = $response['body'];
                        $responses[] = [
                            'statusCode' => $response['statusCode'],
                            'body' => is_string($body) ? $body : (string) json_encode($body),
                        ];
                    } catch (Throwable $clientFailure) {
                        $responses[] = ['statusCode' => null, 'body' => $clientFailure->getMessage()];
                    } finally {
                        $wg->done();
                    }
                });
            }

            $wg->wait(self::CONCURRENT_REQUESTS_TIMEOUT_SECONDS);
        });

        self::assertSame(200, $warmedUp, 'the controller holding the lazy closure could not be built.');
        self::assertCount(self::CONCURRENT_REQUESTS, $responses);

        foreach ($responses as $i => $response) {
            self::assertSame(
                200,
                $response['statusCode'],
                sprintf("response #%d failed:\n%s", $i, mb_substr($response['body'], 0, 2000)),
            );
            self::assertSame(SlowlyBuiltGreeter::GREETING, $response['body']);
        }
    }

    /**
     * Factories in files of their own and inline in the container class: the closure is generated into
     * one or the other, and the bundle rewrites each of them separately.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function environmentDataProvider(): iterable
    {
        foreach (['1', '0'] as $debug) {
            $debugName = $debug === '1' ? 'on' : 'off';

            yield sprintf('factory files, debug %s', $debugName) => [
                ['APP_ENV' => 'coroutines', 'APP_DEBUG' => $debug, 'WORKER_COUNT' => '1', 'REACTOR_COUNT' => '1'],
            ];

            yield sprintf('inline factories, debug %s', $debugName) => [
                [
                    'APP_ENV' => 'prod',
                    'APP_DEBUG' => $debug,
                    'OVERRIDE_PROD_ENV' => 'coroutines',
                    'WORKER_COUNT' => '1',
                    'REACTOR_COUNT' => '1',
                ],
            ];
        }
    }

    /**
     * @param array<string, string> $envs
     * @param callable(HttpClient): void $scenario
     */
    private function withServer(array $envs, callable $scenario): void
    {
        // setUp() throws the compiled cache away before the test, so compile the container here instead
        // of leaving it for the server to do while booting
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
