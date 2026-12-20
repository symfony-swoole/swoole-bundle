<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Log;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\Bridge\Log\AccessLogDataMap;
use SwooleBundle\SwooleBundle\Bridge\Log\SimpleAccessLogFormatter;
use SwooleBundle\SwooleBundle\Bridge\Log\SymfonyAccessLogDataMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AccessLogFormatterTest extends TestCase
{
    public function testFormatterDelegatesToDataMapToReplacePlaceholdersInFormat(): void
    {
        $hostname = gethostname();

        $dataMap = $this->createMock(AccessLogDataMap::class);
        $dataMap->method('getClientIp')->willReturn('127.0.0.10'); // %a
        $dataMap->method('getLocalIp')->willReturn('127.0.0.1'); // %A
        $dataMap
            ->expects($this->exactly(2))
            ->method('getResponseBodySize')
            ->willReturnCallback(
                static fn(string $default) => match ([$default]) { // @phpstan-ignore-line
                    ['0'] => '1234', // %B
                    ['-'] => '1234', // %b
                }
            );
        $dataMap
            ->expects($this->exactly(3))
            ->method('getRequestDuration')
            ->willReturnCallback(
                static fn(string $format) => match ([$format]) { // @phpstan-ignore-line
                    ['ms'] => '4321', // %{ms}T
                    ['s'] => '4', // %T
                    ['us'] => '4321210', // %{us}T, %D
                }
            );
        $dataMap->method('getFilename')->willReturn(__FILE__); // %f
        $dataMap->method('getRemoteHostname')->willReturn($hostname); // %h
        $dataMap->method('getProtocol')->willReturn('HTTP/1.1'); // %H
        $dataMap->method('getMethod')->willReturn('POST'); // %m
        $dataMap
            ->expects($this->exactly(2))
            ->method('getPort')
            ->willReturnCallback(
                static fn(string $format) => match ([$format]) { // @phpstan-ignore-line
                    ['canonical'] => '9000', // %p
                    ['local'] => '9999', // %{local}p
                }
            );
        $dataMap->method('getQuery')->willReturn('?foo=bar'); // %q
        $dataMap->method('getRequestLine')->willReturn('POST /path?foo=bar HTTP/1.1'); // %r
        $dataMap->method('getStatus')->willReturn('202'); // %s
        $dataMap
            ->expects($this->exactly(2))
            ->method('getRequestTime')
            ->willReturnCallback(
                static fn(string $format) => match ([$format]) { // @phpstan-ignore-line
                    ['begin:%d/%b/%Y:%H:%M:%S %z'] => '[1234567890]', // %t
                    ['end:sec'] => '[1234567890]', // %{end:sec}t
                }
            );

        $dataMap->method('getRemoteUser')->willReturn('swoole'); // %u
        $dataMap->method('getPath')->willReturn('/path'); // %U
        $dataMap->method('getHost')->willReturn('swoole.local'); // %v
        $dataMap->method('getServerName')->willReturn('swoole.local'); // %V
        $dataMap->expects($this->once())->method('getRequestMessageSize')->with('-')->willReturn(78); // %I
        $dataMap->expects($this->once())->method('getResponseMessageSize')->with('-')->willReturn(89); // %O
        $dataMap->method('getTransferredSize')->willReturn('123'); // %S
        $dataMap->expects($this->once())->method('getCookie')->with('cookie_name')
            ->willReturn('chocolate'); // %{cookie_name}C
        $dataMap->expects($this->once())->method('getEnv')->with('env_name')->willReturn('php'); // %{env_name}e
        $dataMap->expects($this->once())->method('getRequestHeader')->with('X-Request-Header')
            ->willReturn('request'); // %{X-Request-Header}i
        $dataMap->expects($this->once())->method('getResponseHeader')->with('X-Response-Header')->willReturn(
            'response'
        ); // %{X-Response-Header}o

        $format = '%a %A %B %b %D %f %h %H %m %p %q %r %s %t %T %u %U %v %V %I %O %S'
            . ' %{cookie_name}C %{env_name}e %{X-Request-Header}i %{X-Response-Header}o'
            . ' %{local}p %{end:sec}t %{us}T';
        $expected = [
            '127.0.0.10',
            '127.0.0.1',
            '1234',
            '1234',
            '4321210',
            __FILE__,
            $hostname,
            'HTTP/1.1',
            'POST',
            '9000',
            '?foo=bar',
            'POST /path?foo=bar HTTP/1.1',
            '202',
            '[1234567890]',
            '4',
            'swoole',
            '/path',
            'swoole.local',
            'swoole.local',
            '78',
            '89',
            '123',
            'chocolate',
            'php',
            'request',
            'response',
            '9999',
            '[1234567890]',
            '4321210',
        ];
        $expected = implode(' ', $expected);

        $formatter = new SimpleAccessLogFormatter($format);

        $message = $formatter->format($dataMap);

        $this->assertEquals($expected, $message);
    }

    public function testFormatsRequestTimeWithStrftimeTokens(): void
    {
        $requestTime = new DateTimeImmutable('2026-02-03 12:05:06');
        $request = Request::create('/', server: ['REQUEST_TIME_FLOAT' => (float) $requestTime->getTimestamp()]);
        $map = new SymfonyAccessLogDataMap()->setRequestResponse($request, new Response('hello'));
        $formatter = new SimpleAccessLogFormatter('%b %{%C %Y-%m-%d %I:%M:%S %j}t');

        self::assertSame('5 [20 2026-02-03 12:05:06 034]', $formatter->format($map));
    }

    public function testReplacesDirectivesOnlyInTheOriginalFormat(): void
    {
        $dataMap = $this->createMock(AccessLogDataMap::class);
        $dataMap->method('getRequestLine')->willReturn('GET /%{example}i HTTP/1.1');
        $dataMap->method('getStatus')->willReturn('200');
        $dataMap->expects($this->once())->method('getRequestHeader')->with('X-Test')->willReturn('%>s');
        $formatter = new SimpleAccessLogFormatter('%r %>s %<{X-Test}i %%{X-Test}i %% %Z %{example%s}Z');

        self::assertSame(
            'GET /%{example}i HTTP/1.1 200 %>s %{X-Test}i % %Z %{example%s}Z',
            $formatter->format($dataMap)
        );
    }
}
