<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Log;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter;
use SwooleBundle\SwooleBundle\Bridge\Log\SymfonyAccessLogDataMap;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request as HttpFoundationRequest;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;
use Symfony\Component\HttpFoundation\ServerBag;

final class SymfonyAccessLogDataMapTest extends TestCase
{
    /**
     * @var HttpFoundationRequest
     */
    private $request;

    private HttpFoundationResponse $response;

    protected function setUp(): void
    {
        $this->request = new HttpFoundationRequest();
        $this->response = new HttpFoundationResponse('My response', 200);
    }

    protected function tearDown(): void
    {
        HttpFoundationRequest::setTrustedProxies([], 0);
    }

    /**
     * @return iterable<array{array<string, string>, array<string, string>, string, array<string>}>
     */
    public static function provideServer(): iterable
    {
        yield 'no address' => [[], [], '-', []];
        yield 'x-forwarded-for' => [
            ['x-forwarded-for' => '3.3.3.3'],
            ['REMOTE_ADDR' => '4.4.4.4'],
            '3.3.3.3',
            ['4.4.4.4'],
        ];

        yield 'x-forwarded-for-multi' => [
            ['x-forwarded-for' => '1.1.1.1, 2.2.2.2'],
            ['REMOTE_ADDR' => '4.4.4.4'],
            '1.1.1.1',
            ['4.4.4.4', '2.2.2.2'],
        ];

        yield 'remote-addr' => [[], ['REMOTE_ADDR' => '4.4.4.4'], '4.4.4.4', []];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $server
     * @param array<string> $trustedProxies
     */
    #[DataProvider('provideServer')]
    public function testClientIpIsProperlyResolved(
        array $headers,
        array $server,
        string $expectedIp,
        array $trustedProxies,
    ): void {
        if ($trustedProxies !== []) {
            HttpFoundationRequest::setTrustedProxies($trustedProxies, HttpFoundationRequest::HEADER_X_FORWARDED_FOR);
        }

        $this->request->server = new ServerBag($server);
        $this->request->headers = new HeaderBag($headers);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);

        $this->assertEquals($expectedIp, $map->getClientIp());
    }

    /**
     * @return iterable<array{?string, string}>
     */
    public static function provideLocalAddress(): iterable
    {
        yield 'IPv4' => ['192.0.2.1', '192.0.2.1'];
        yield 'IPv6' => ['2001:db8::1', '2001:db8::1'];
        yield 'missing' => [null, '-'];
        yield 'invalid' => ['not-an-address', '-'];
    }

    #[DataProvider('provideLocalAddress')]
    public function testLogsLocalAddressSeparatelyFromClientAddress(?string $serverAddress, string $expected): void
    {
        $this->request->server->set('REMOTE_ADDR', '203.0.113.7');
        if ($serverAddress !== null) {
            $this->request->server->set('SERVER_ADDR', $serverAddress);
        }

        $map = new SymfonyAccessLogDataMap()->setRequestResponse($this->request, $this->response);
        $formatter = new SimpleAccessLogFormatter('%a %A');

        $this->assertSame('203.0.113.7 ' . $expected, $formatter->format($map));
    }

    public function testLogsMessageSizesInBytes(): void
    {
        $body = 'žluťoučký kůň';
        $request = new HttpFoundationRequest(server: [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/café',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_X_LABEL' => 'été',
        ], content: $body);
        $response = new HttpFoundationResponse($body, 200, [
            'X-Label' => 'été',
            'Cache-Control' => 'no-cache, private',
            'Date' => 'Thu, 01 Jan 1970 00:00:00 GMT',
        ]);
        $map = new SymfonyAccessLogDataMap()->setRequestResponse($request, $response);
        $formatter = new SimpleAccessLogFormatter('%B %b %I %O %S');

        $this->assertSame('19 19 59 125 184', $formatter->format($map));
    }

    public function testGetRequestTimeAsRequestedByFormatterReturnsFormattedString(): void
    {
        $tz = new DateTimeZone(date_default_timezone_get());
        $date = new DateTimeImmutable('2021-12-02T02:21:12.4242', $tz);
        $this->request->server = new ServerBag(['REQUEST_TIME_FLOAT' => (float) $date->getTimestamp()]);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);
        $requestTime = $map->getRequestTime('begin:%d/%b/%Y:%H:%M:%S %z');

        $this->assertSame('[02/Dec/2021:02:21:12 ' . $date->format('O') . ']', $requestTime);
    }

    public function testGetHttpFoundationRequestTimeAsRequestedByFormatterReturnsFormattedString(): void
    {
        $tz = new DateTimeZone(date_default_timezone_get());
        $date = new DateTimeImmutable('2021-12-02T02:21:12.4242', $tz);
        $this->request->server = new ServerBag(['REQUEST_TIME_FLOAT' => (float) $date->getTimestamp()]);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);
        $requestTime = $map->getRequestTime('begin:%d/%b/%Y:%H:%M:%S %z');

        $this->assertSame('[02/Dec/2021:02:21:12 ' . $date->format('O') . ']', $requestTime);

        $date = new DateTimeImmutable('2021-12-03T02:22:12.4242', $tz);
        $this->request->server = new ServerBag(['REQUEST_TIME_FLOAT' => (float) $date->getTimestamp()]);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);
        $requestTime = $map->getRequestTime('begin:%d/%b/%Y:%H:%M:%S %z');

        $this->assertSame('[03/Dec/2021:02:22:12 ' . $date->format('O') . ']', $requestTime);
    }

    public function testGetHttpFoundationRequestTimeInDifferentTimeZoneAsUTC(): void
    {
        $oldTZ = date_default_timezone_get();
        date_default_timezone_set('Europe/Bratislava');
        $tz = new DateTimeZone(date_default_timezone_get());
        $date = new DateTimeImmutable('2021-12-02T02:21:12.4242', $tz);
        $this->request->server = new ServerBag(['REQUEST_TIME_FLOAT' => (float) $date->getTimestamp()]);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);
        $requestTime = $map->getRequestTime('begin:%d/%b/%Y:%H:%M:%S %z');

        $this->assertSame('[02/Dec/2021:02:21:12 ' . $date->format('O') . ']', $requestTime);
        date_default_timezone_set($oldTZ);
    }

    public function testGetServerNameReturnsHostname(): void
    {
        $map = new SymfonyAccessLogDataMap(false);
        $expectedHostname = gethostname() ?: '-';

        $this->assertSame($expectedHostname, $map->getServerName());
    }
}
