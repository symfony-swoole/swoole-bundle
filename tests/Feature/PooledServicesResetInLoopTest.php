<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;

/**
 * A loop that stays in one coroutine and calls services_resetter between its iterations - Symfony's messenger worker,
 * or any worker of an application's own - starts each of them with its pooled services reset.
 *
 * A pool resets an instance as the coroutine holding it ends, which such a loop does only when the process stops. When
 * services_resetter reached none of the pooled services, the stopwatch, the debug log processor and the traced cache
 * pools kept every event of every iteration, and the entity managers every entity.
 */
final class PooledServicesResetInLoopTest extends ServerTestCase
{
    private const string ENV = 'coroutines_profiler';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    public function testTheServiceResetterResetsWhatALoopHoldsBetweenItsIterations(): void
    {
        $process = $this->createConsoleProcess(['test:pooled-services:reset-check'], [
            'APP_ENV' => self::ENV,
            'WORKER_COUNT' => '1',
        ]);
        $process->setTimeout(self::coverageEnabled() ? 60 : 30);
        $process->run();

        $this->assertProcessSucceeded($process);

        $output = $process->getOutput();

        for ($iteration = 1; $iteration <= 3; $iteration++) {
            // each iteration has to leave something first, or nothing left afterwards would prove nothing
            self::assertStringContainsString(
                sprintf('iteration %d: 1 periods, 1 entries, 1 entities', $iteration),
                $output,
            );
            self::assertStringContainsString(
                sprintf('iteration %d after reset: 0 periods, 0 entries, 0 entities', $iteration),
                $output,
            );
        }
    }
}
