<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Controller\LazyServiceController;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LazyService\SlowlyConstructedLazyService;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use Throwable;

/**
 * A lazy service has to be whole for every coroutine touching it, including those touching it while another
 * coroutine is still running its constructor.
 *
 * Symfony hands out a lazy service as an empty object - a native lazy ghost on PHP 8.4, a var-exporter ghost
 * before - and runs the constructor on it when something first touches it. PHP marks a native ghost
 * initialized before it calls the initializer, so that the constructor can set the properties, and that
 * mark is on the object, not on the coroutine. While one coroutine is running the constructor and has
 * yielded - waiting for the container mutex, or doing I/O - a second coroutine touching the object finds
 * it initialized and reads properties the constructor has not set yet: "Typed property ... must not be
 * accessed before initialization", or the default value of a property without a type.
 *
 * @see \SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Modifier\Builder\Symfony63PlusBuilder
 */
final class LazyServiceCoroutineSafetyTest extends ServerTestCase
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
    public function testALazyServiceIsWholeForCoroutinesTouchingItWhileItIsBeingConstructed(array $envs): void
    {
        /** @var list<array{statusCode: int|null, body: string}> $warmUps */
        $warmUps = [];
        /** @var list<array{statusCode: int|null, body: string}> $responses */
        $responses = [];
        /** @var array{statusCode: int|null, body: mixed}|null $cycle */
        $cycle = null;

        // Assertions run after the server scenario: an assertion failure thrown from inside a coroutine
        // escapes the coroutine and takes the whole PHP process down with it.
        // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
        $this->withServer($envs, function (HttpClient $client) use (&$warmUps, &$responses, &$cycle): void {
            // The worker is warmed up first, with as many requests at once as follow, so that each of them
            // finds what it needs already built - as on a worker that has been serving for a while, and
            // unlike a cold one, where every request waits for the container while the first builds. Only
            // the lazy service is left untouched, held by the controller.
            $warmUps = $this->sendConcurrently(LazyServiceController::WARM_UP_PATH);
            // Then they all touch the service at once, the first of them constructing it - slowly, so that
            // it yields while the others touch it.
            $responses = $this->sendConcurrently(LazyServiceController::GREET_PATH);
            $cycle = $client->send(LazyServiceController::CYCLE_PATH)['response'];
        });

        self::assertCount(self::CONCURRENT_REQUESTS, $warmUps);

        foreach ($warmUps as $i => $warmUp) {
            self::assertSame(
                200,
                $warmUp['statusCode'],
                sprintf("warm-up #%d failed:\n%s", $i, mb_substr($warmUp['body'], 0, 2000)),
            );
            // On PHP 8.4 the service is a native ghost, which the bundle makes safe to build on first use: it
            // has to be untouched still. Before 8.4 it is built as soon as the container makes it.
            self::assertSame(
                PHP_VERSION_ID >= 80400
                    ? LazyServiceController::WARMED_UP_LAZY
                    : LazyServiceController::WARMED_UP_BUILT,
                $warmUp['body'],
            );
        }

        self::assertCount(self::CONCURRENT_REQUESTS, $responses);

        foreach ($responses as $i => $response) {
            self::assertSame(
                200,
                $response['statusCode'],
                sprintf("response #%d failed:\n%s", $i, mb_substr($response['body'], 0, 2000)),
            );
            self::assertSame(SlowlyConstructedLazyService::GREETING, $response['body']);
        }

        // A lazy service is also what breaks a circular reference between constructors, and the
        // initialization the bundle brings forward must not build either end twice.
        self::assertNotNull($cycle);
        self::assertSame(200, $cycle['statusCode']);
        self::assertSame(LazyServiceController::ONE_INSTANCE_EACH, $cycle['body']);
    }

    /**
     * Factories in files of their own and inline in the container class: the bundle wraps the factory of the
     * lazy service in one or the other.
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
     * @return list<array{statusCode: int|null, body: string}>
     */
    private function sendConcurrently(string $path): array
    {
        $responses = [];
        $wg = $this->getSwoole()->waitGroup();

        for ($i = 0; $i < self::CONCURRENT_REQUESTS; ++$i) {
            $wg->add();
            // phpcs:ignore SlevomatCodingStandard.PHP.DisallowReference
            go(static function () use ($wg, $path, &$responses): void {
                try {
                    $client = HttpClient::fromDomain('localhost', self::port(), false);
                    $client->connect(self::connectTimeout(), waitIfNoConnection: true);
                    $response = $client->send($path)['response'];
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

        return $responses;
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
