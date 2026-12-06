<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Server\RequestHandler;

use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Swoole\Coroutine\Scheduler;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\OpenSwoole\OpenSwoole;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Common\System\Extension;
use SwooleBundle\SwooleBundle\Server\RequestHandler\ConcurrencyLimitingRequestHandler;
use SwooleBundle\SwooleBundle\Server\RequestHandler\RequestHandler;

final class ConcurrencyLimitingRequestHandlerTest extends TestCase
{
    use ProphecyTrait;

    /**
     * Ten requests through a limit of three: never more than three run at once, and the ones that waited run in
     * the order they came.
     */
    public function testAtMostTheLimitRunAtOnceAndTheRestInTurn(): void
    {
        $swoole = $this->swoole();
        $swoole->enableCoroutines();

        try {
            $decorated = new class implements RequestHandler {
                private int $running = 0;

                private int $peak = 0;

                /**
                 * @var list<int>
                 */
                private array $started = [];

                public function handle(Request $request, Response $response): void
                {
                    $this->started[] = (int) $request->get['n'];
                    ++$this->running;
                    $this->peak = max($this->peak, $this->running);
                    usleep(2000);
                    --$this->running;
                }

                public function peak(): int
                {
                    return $this->peak;
                }

                /**
                 * @return list<int>
                 */
                public function started(): array
                {
                    return $this->started;
                }
            };
            $handler = new ConcurrencyLimitingRequestHandler($decorated, 3);
            $scheduler = new Scheduler();

            for ($n = 0; $n < 10; ++$n) {
                $scheduler->add(static function (int $n) use ($handler): void {
                    $request = new Request();
                    $request->get = ['n' => $n];
                    $handler->handle($request, new Response());
                }, $n);
            }

            $scheduler->start();

            self::assertSame(3, $decorated->peak());
            self::assertSame(range(0, 9), $decorated->started());
        } finally {
            $swoole->disableCoroutines();
        }
    }

    /**
     * A limit of one with one more allowed to wait: of three requests at once, the third is answered 503 without
     * reaching the application, and the other two run.
     */
    public function testARequestOverTheQueueIsRefused(): void
    {
        $swoole = $this->swoole();
        $swoole->enableCoroutines();

        try {
            $decorated = new class implements RequestHandler {
                private int $handled = 0;

                public function handle(Request $request, Response $response): void
                {
                    usleep(2000);
                    ++$this->handled;
                }

                public function handled(): int
                {
                    return $this->handled;
                }
            };
            $handler = new ConcurrencyLimitingRequestHandler($decorated, 1, 1);
            $refused = $this->prophesize(Response::class);
            $refused->status(503)->shouldBeCalledOnce()->willReturn(true);
            $refused->header('Content-Type', 'text/plain')->shouldBeCalledOnce()->willReturn(true);
            $refused->header('Retry-After', '1')->shouldBeCalledOnce()->willReturn(true);
            $refused->end('Service Unavailable')->shouldBeCalledOnce()->willReturn(true);
            $responses = [new Response(), new Response(), $refused->reveal()];
            $scheduler = new Scheduler();

            foreach ($responses as $response) {
                $scheduler->add(static function () use ($handler, $response): void {
                    $handler->handle(new Request(), $response);
                });
            }

            $scheduler->start();

            self::assertSame(2, $decorated->handled());
        } finally {
            $swoole->disableCoroutines();
        }
    }

    private function swoole(): Swoole|OpenSwoole
    {
        if (extension_loaded(Extension::SWOOLE)) {
            return new Swoole();
        }

        if (extension_loaded(Extension::OPENSWOOLE)) {
            return new OpenSwoole();
        }

        self::markTestSkipped('No supported extension loaded.');
    }
}
