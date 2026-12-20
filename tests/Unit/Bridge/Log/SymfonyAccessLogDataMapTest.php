<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Log;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    /**
     * What PHP's strftime() gave for these moments in UTC and the C locale, with every supported token
     * that it implements there. The dates cover the turns of the year, where the ISO week-based year
     * (%G, %g, %V) and the week numbers (%U, %W) differ from the calendar.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function provideStrftimeResults(): iterable
    {
        yield '2026-02-03T14:05:06Z' => [
            '2026-02-03T14:05:06Z',
            '[Tue|Tuesday|Feb|February|20|03|02/03/26| 3|2026-02-03|26|2026|Feb|14|02|'
            . '034|02|05|PM|02:05:06 PM|14:05|06|1770127506|14:05:06|2|05|06|2|05|26|2026|'
            . '+0000]',
        ];

        yield '2026-01-01T00:00:00Z' => [
            '2026-01-01T00:00:00Z',
            '[Thu|Thursday|Jan|January|20|01|01/01/26| 1|2026-01-01|26|2026|Jan|00|12|'
            . '001|01|00|AM|12:00:00 AM|00:00|00|1767225600|00:00:00|4|00|01|4|00|26|2026|'
            . '+0000]',
        ];

        yield '2027-01-01T12:00:00Z' => [
            '2027-01-01T12:00:00Z',
            '[Fri|Friday|Jan|January|20|01|01/01/27| 1|2027-01-01|26|2026|Jan|12|12|001|'
            . '01|00|PM|12:00:00 PM|12:00|00|1798804800|12:00:00|5|00|53|5|00|27|2027|+0000]',
        ];

        yield '2024-12-30T08:09:10Z' => [
            '2024-12-30T08:09:10Z',
            '[Mon|Monday|Dec|December|20|30|12/30/24|30|2024-12-30|25|2025|Dec|08|08|'
            . '365|12|09|AM|08:09:10 AM|08:09|10|1735546150|08:09:10|1|52|01|1|53|24|2024|'
            . '+0000]',
        ];

        yield '2026-01-04T23:59:59Z' => [
            '2026-01-04T23:59:59Z',
            '[Sun|Sunday|Jan|January|20|04|01/04/26| 4|2026-01-04|26|2026|Jan|23|11|004|'
            . '01|59|PM|11:59:59 PM|23:59|59|1767571199|23:59:59|7|01|01|0|00|26|2026|+0000]',
        ];
    }

    #[DataProvider('provideStrftimeResults')]
    public function testRequestTimeTokensGiveWhatStrftimeGives(string $moment, string $expected): void
    {
        $requestTime = $this->requestTimeInUtc(
            $moment,
            '%a|%A|%b|%B|%C|%d|%D|%e|%F|%g|%G|%h|%H|%I|%j|%m|%M|%p|%r|%R|%S|%s|%T|%u|%U|%V|%w|%W|%y|%Y|%z',
        );

        self::assertSame($expected, $requestTime);
    }

    /**
     * glibc's space-padded hours, which strftime() has only where the C library has them.
     */
    public function testSpacePaddedHoursAreTheOnesOfGlibc(): void
    {
        self::assertSame('[14| 2]', $this->requestTimeInUtc('2026-02-03T14:05:06Z', '%k|%l'));
        self::assertSame('[ 0|12]', $this->requestTimeInUtc('2026-01-01T00:00:00Z', '%k|%l'));
    }

    public function testLocalIpIsNotTheClientsAddress(): void
    {
        $this->request->server = new ServerBag(['REMOTE_ADDR' => '203.0.113.7']);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);

        self::assertSame('-', $map->getLocalIp());
    }

    public function testLocalIpIsTheServerAddress(): void
    {
        $this->request->server = new ServerBag(['REMOTE_ADDR' => '203.0.113.7', 'SERVER_ADDR' => '10.0.0.5']);
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);

        self::assertSame('10.0.0.5', $map->getLocalIp());
    }

    /**
     * 13 characters, 19 bytes in UTF-8.
     */
    public function testSizesAreInBytes(): void
    {
        $body = 'žluťoučký kůň';
        $request = HttpFoundationRequest::create(
            '/',
            'POST',
            server: ['SERVER_PROTOCOL' => 'HTTP/1.1'],
            content: $body,
        );
        $request->headers->replace(['x-name' => 'kůň']);
        $response = new HttpFoundationResponse($body, 200, ['x-name' => 'kůň']);
        $response->headers->remove('cache-control');
        $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($request, $response);
        // Symfony adds a date header of its own, all ASCII
        $dateHeaderSize = strlen("\r\ndate: " . $response->headers->get('date'));

        self::assertSame('19', $map->getResponseBodySize('-'));
        // "POST / HTTP/1.1" CRLF "x-name: kůň" (13 bytes) CRLF CRLF body
        self::assertSame(15 + 2 + 13 + 4 + 19, $map->getRequestMessageSize());
        // "HTTP/1.1 200 OK" CRLF "x-name: kůň" CRLF "date: ..." CRLF CRLF body
        self::assertSame(15 + 2 + 13 + $dateHeaderSize + 4 + 19, $map->getResponseMessageSize());
    }

    public function testGetServerNameReturnsHostname(): void
    {
        $map = new SymfonyAccessLogDataMap(false);
        $expectedHostname = gethostname() ?: '-';

        $this->assertSame($expectedHostname, $map->getServerName());
    }

    private function requestTimeInUtc(string $moment, string $format): string
    {
        $defaultTimeZone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $this->request->server = new ServerBag([
                'REQUEST_TIME_FLOAT' => (float) new DateTimeImmutable($moment)->getTimestamp(),
            ]);
            $map = new SymfonyAccessLogDataMap(false)->setRequestResponse($this->request, $this->response);

            return $map->getRequestTime($format);
        } finally {
            date_default_timezone_set($defaultTimeZone);
        }
    }
}
