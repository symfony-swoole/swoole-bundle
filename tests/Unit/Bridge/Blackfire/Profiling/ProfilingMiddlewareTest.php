<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ProfiledResponse;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Profiler;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\ProfilingMiddleware;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Blackfire\CallbackProfile;

final class ProfilingMiddlewareTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $sent = [];

    private Response|null $passed = null;

    public function testARequestThatIsNotProfiledGetsTheResponseAsItIs(): void
    {
        $profiler = $this->createStub(Profiler::class);
        $profiler->method('start')->willReturn(null);
        $response = $this->createStub(Response::class);

        $this->middleware($profiler)(new Request(), $response);

        self::assertSame($response, $this->passed);
    }

    public function testTheProfileStopsBeforeTheBodyIsSent(): void
    {
        $this->middleware($this->profiler(), static function (Request $request, Response $response): void {
            $response->end('body');
        })(new Request(), $this->recordingResponse());

        // The profile's header has to go out with the headers, so before the body that sends them.
        self::assertSame(['header: x-profile=done', 'end: body'], $this->sent);
    }

    public function testTheProfileStopsBeforeAStreamedBodyStarts(): void
    {
        $this->middleware($this->profiler(), static function (Request $request, Response $response): void {
            $response->write('first');
            $response->write('second');
            $response->end();
        })(new Request(), $this->recordingResponse());

        self::assertSame(['header: x-profile=done', 'write: first', 'write: second', 'end: '], $this->sent);
    }

    public function testTheProfileStopsWhenNothingIsSent(): void
    {
        $this->middleware($this->profiler(), static function (): void {})(new Request(), $this->recordingResponse());

        self::assertSame(['header: x-profile=done'], $this->sent);
    }

    public function testTheProfileStopsWhenTheRequestFails(): void
    {
        $failure = new RuntimeException('failed');

        try {
            $this->middleware($this->profiler(), static function () use ($failure): void {
                throw $failure;
            })(new Request(), $this->recordingResponse());
            self::fail('The failure has to reach the caller.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame(['header: x-profile=done'], $this->sent);
    }

    public function testAProfiledRequestIsHandledWithTheProfiledResponse(): void
    {
        $this->middleware($this->profiler())(new Request(), $this->createStub(Response::class));

        self::assertInstanceOf(ProfiledResponse::class, $this->passed);
    }

    private function middleware(Profiler $profiler, callable|null $next = null): ProfilingMiddleware
    {
        return new ProfilingMiddleware($next ?? function (Request $request, Response $response): void {
            $this->passed = $response;
        }, $profiler);
    }

    /**
     * A profiler profiling every request, whose profile ends with a header.
     */
    private function profiler(): Profiler
    {
        $profiler = $this->createStub(Profiler::class);
        $profiler->method('start')->willReturn(new CallbackProfile(static function (Response $response): void {
            $response->header('x-profile', 'done');
        }));

        return $profiler;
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
