<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Upscale\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\Profiler;
use SwooleBundle\SwooleBundle\Bridge\Upscale\Blackfire\Profiling\ProfilerDecorator;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbe;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\FakeProbeFactory;

final class ProfilerDecoratorTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $sent = [];

    private Response|null $passed = null;

    public function testARequestThatIsNotProfiledGetsTheResponseAsItIs(): void
    {
        $probeFactory = new FakeProbeFactory();
        $response = $this->createStub(Response::class);

        $decorator = new ProfilerDecorator(
            function (Request $request, Response $response): void {
                $this->passed = $response;
            },
            new Profiler($probeFactory),
        );
        $decorator(ProfilerTest::request(), $response);

        self::assertSame($response, $this->passed);
        self::assertSame([], $probeFactory->probes());
    }

    public function testTheProfileEndsBeforeTheBodyIsSent(): void
    {
        $probeFactory = new FakeProbeFactory();
        $response = $this->recordingResponse();

        $decorator = new ProfilerDecorator(
            static function (Request $request, Response $response): void {
                $response->end('body');
            },
            new Profiler($probeFactory),
        );
        $decorator(ProfilerTest::request('signature=abc'), $response);

        // The profile header has to go out with the headers, so before the body that sends them.
        self::assertSame(
            ['header: x-blackfire-response=' . FakeProbe::responseFor('signature=abc'), 'end: body'],
            $this->sent
        );
        self::assertSame(1, $probeFactory->probes()[0]->closeCount());
    }

    public function testTheProfileEndsBeforeAStreamedBodyStarts(): void
    {
        $response = $this->recordingResponse();

        $decorator = new ProfilerDecorator(
            static function (Request $request, Response $response): void {
                $response->write('first');
                $response->write('second');
                $response->end();
            },
            new Profiler(new FakeProbeFactory()),
        );
        $decorator(ProfilerTest::request('signature=abc'), $response);

        self::assertSame([
            'header: x-blackfire-response=' . FakeProbe::responseFor('signature=abc'),
            'write: first',
            'write: second',
            'end: ',
        ], $this->sent);
    }

    public function testTheProfileEndsWhenTheMiddlewareSendsNothing(): void
    {
        $response = $this->recordingResponse();

        $decorator = new ProfilerDecorator(static function (): void {}, new Profiler(new FakeProbeFactory()));
        $decorator(ProfilerTest::request('signature=abc'), $response);

        self::assertSame(['header: x-blackfire-response=' . FakeProbe::responseFor('signature=abc')], $this->sent);
    }

    public function testTheProfileEndsWhenTheMiddlewareFails(): void
    {
        $probeFactory = new FakeProbeFactory();
        $response = $this->recordingResponse();
        $failure = new RuntimeException('failed');

        $decorator = new ProfilerDecorator(
            static function () use ($failure): void {
                throw $failure;
            },
            new Profiler($probeFactory),
        );

        try {
            $decorator(ProfilerTest::request('signature=abc'), $response);
            self::fail('The middleware failure has to reach the caller.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame(['header: x-blackfire-response=' . FakeProbe::responseFor('signature=abc')], $this->sent);
        self::assertFalse($probeFactory->probes()[0]->isEnabled());
    }

    private function recordingResponse(): Response
    {
        $response = $this->createStub(Response::class);
        $response->method('header')->willReturnCallback(function (string $key, string $value): bool {
            $this->sent[] = sprintf('header: %s=%s', $key, $value);

            return true;
        });
        $response->method('write')->willReturnCallback(function (string $content): bool {
            $this->sent[] = 'write: ' . $content;

            return true;
        });
        $response->method('end')->willReturnCallback(function (string|null $content = null): bool {
            $this->sent[] = 'end: ' . $content;

            return true;
        });

        return $response;
    }
}
