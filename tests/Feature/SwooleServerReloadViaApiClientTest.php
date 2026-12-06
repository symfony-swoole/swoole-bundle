<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Server\Api\ApiServerClientFactory;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Config\Sockets;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ReplacedContentController;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;
use SwooleBundle\SwooleBundle\Tests\Helper\TestToken;

final class SwooleServerReloadViaApiClientTest extends ServerTestCase
{
    use ReplacedContentController;

    private const int RELOAD_TIMEOUT_SECONDS = 10;

    private const int RELOAD_POLL_INTERVAL_MICROSECONDS = 250_000;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
        $this->writeOriginalTestController();
    }

    public function testStartRequestApiToReloadCallStop(): void
    {
        self::bootKernel();
        /** @var Sockets $sockets */
        $sockets = self::getContainer()->get(Sockets::class);
        $sockets->changeApiSocket(new Socket('0.0.0.0', self::port(1)));
        /** @var ApiServerClientFactory $apiClientFactory */
        $apiClientFactory = self::getContainer()->get(ApiServerClientFactory::class);
        $apiClient = $apiClientFactory->newClient();

        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
            '--api',
            sprintf('--api-port=%d', self::port(1)),
        ]);

        $serverStart->setTimeout(3);
        $serverStart->disableOutput();
        $serverStart->run();

        self::assertTrue($serverStart->isSuccessful());

        $this->runAsCoroutineAndWait(function () use ($apiClient): void {
            $this->deferServerStop();
            $this->deferRestoreOriginalTemplateControllerResponse();

            $serverClient = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertTrue($serverClient->connect(self::connectTimeout(), waitIfNoConnection: true));

            $response1 = $serverClient->send($this->replacedContentRoute())['response'];

            $this->assertSame(200, $response1['statusCode']);
            $this->assertSame('Wrong response!', $response1['body']);

            $expectedResponse = 'Hello world from reloaded server worker via HTTP API!';
            $this->replaceContentInTestController($expectedResponse);
            $this->assertTestControllerResponseEquals($expectedResponse);

            $response2 = $serverClient->send($this->replacedContentRoute())['response'];

            $this->assertSame(200, $response2['statusCode']);
            $this->assertNotSame($expectedResponse, $response2['body']);

            $apiClient->reload();

            $this->assertWorkersReloaded($serverClient, $expectedResponse);
        });
    }

    public function testStartRequestApiToReloadCallStopUsingApiEnv(): void
    {
        self::bootKernel(['environment' => 'api']);
        /** @var ApiServerClientFactory $apiClientFactory */
        $apiClientFactory = self::getContainer()->get(ApiServerClientFactory::class);
        $apiClient = $apiClientFactory->newClient();

        $envs = ['APP_ENV' => 'api'];
        $serverStart = $this->createConsoleProcess([
            'swoole:server:start',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
        ], $envs);

        $serverStart->setTimeout(3);
        $serverStart->disableOutput();
        $serverStart->run();

        self::assertTrue($serverStart->isSuccessful());

        $this->runAsCoroutineAndWait(function () use ($apiClient, $envs): void {
            $this->deferServerStop([], $envs);
            $this->deferRestoreOriginalTemplateControllerResponse();

            $serverClient = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertTrue($serverClient->connect(self::connectTimeout(), waitIfNoConnection: true));

            $response1 = $serverClient->send($this->replacedContentRoute())['response'];

            $this->assertSame(200, $response1['statusCode']);
            $this->assertSame('Wrong response!', $response1['body']);

            $expectedResponse = 'Hello world from reloaded server worker via HTTP API!';
            $this->replaceContentInTestController($expectedResponse);
            $this->assertTestControllerResponseEquals($expectedResponse);

            $response2 = $serverClient->send($this->replacedContentRoute())['response'];

            $this->assertSame(200, $response2['statusCode']);
            $this->assertNotSame($expectedResponse, $response2['body']);

            $apiClient->reload();

            $this->assertWorkersReloaded($serverClient, $expectedResponse);
        });
    }

    /**
     * Waits for a reloaded worker to answer with the new response.
     *
     * A reload restarts the workers one after another, and Swoole gives an exiting worker up to three seconds
     * before it kills it - many of these servers use all of them. Until then the old worker still answers, so
     * a single request after a fixed pause races the restart. On CircleCI's OpenSwoole job with Xdebug coverage
     * it lost five tries in a row.
     */
    private function assertWorkersReloaded(HttpClient $client, string $expected): void
    {
        $deadline = microtime(true) + self::RELOAD_TIMEOUT_SECONDS * TestToken::timeoutFactor();

        do {
            $response = $client->send($this->replacedContentRoute())['response'];

            if ($response['statusCode'] === 200 && $response['body'] === $expected) {
                break;
            }

            usleep(self::RELOAD_POLL_INTERVAL_MICROSECONDS);
        } while (microtime(true) < $deadline);

        self::assertSame(200, $response['statusCode']);
        self::assertSame($expected, $response['body'], 'The workers were never reloaded.');
    }
}
