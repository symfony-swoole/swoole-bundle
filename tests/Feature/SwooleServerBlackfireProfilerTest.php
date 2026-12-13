<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbe;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;

/**
 * The "blackfire" environment profiles with a fake probe (see its swoole.php), so this runs the whole
 * profiler in a real server - the request middleware it wraps, the response it watches and the header
 * it sends - without the Blackfire extension or an agent.
 */
final class SwooleServerBlackfireProfilerTest extends ServerTestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function responses(): iterable
    {
        yield 'response' => ['/http/request/uri'];
        yield 'streamed response' => ['/http/request/streamed-uri'];
    }

    #[DataProvider('responses')]
    public function testARequestAskingForAProfileGetsItsResponseHeader(string $path): void
    {
        $serverRun = $this->createConsoleProcess([
            'swoole:server:run',
            '--host=localhost',
            sprintf('--port=%d', self::port()),
        ], ['APP_ENV' => 'blackfire']);

        $serverRun->setTimeout(10);
        $serverRun->start();

        $this->runAsCoroutineAndWait(function () use ($path): void {
            $client = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertTrue($client->connect(self::connectTimeout(), 1, true));

            $profiled = $client->send($path, headers: ['X-Blackfire-Query' => 'signature=abc&expires=1'])['response'];

            $this->assertSame(200, $profiled['statusCode']);
            $this->assertSame(['requestUri' => $path], $profiled['body']);
            $this->assertSame(
                FakeProbe::responseFor('signature=abc&expires=1'),
                $profiled['headers']['x-blackfire-response'] ?? null,
            );

            $notProfiled = $client->send($path)['response'];

            $this->assertSame(200, $notProfiled['statusCode']);
            $this->assertSame(['requestUri' => $path], $notProfiled['body']);
            $this->assertArrayNotHasKey('x-blackfire-response', $notProfiled['headers']);
        });

        $serverRun->stop();
    }
}
