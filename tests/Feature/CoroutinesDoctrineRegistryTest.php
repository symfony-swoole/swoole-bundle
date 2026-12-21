<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Feature;

use Override;
use SwooleBundle\SwooleBundle\Client\HttpClient;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Test\ServerTestCase;

final class CoroutinesDoctrineRegistryTest extends ServerTestCase
{
    private const array ENVS = [
        'APP_ENV' => 'coroutines',
        'APP_DEBUG' => '0',
        'WORKER_COUNT' => '1',
        'REACTOR_COUNT' => '1',
    ];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->deleteVarDirectory();
    }

    /**
     * Once an entity manager existed, Symfony's EntityValueResolver took one from the pool for a service argument
     * of a controller, by asking the registry whether the service's class is an entity. The request kept it until
     * it ended, so every such request counted against the pool's limit, whether it used Doctrine or not.
     */
    public function testARequestThatDoesNotUseDoctrineTakesNoEntityManagerFromThePool(): void
    {
        foreach ([['cache:clear'], ['doctrine:schema:drop', '--full-database', '--force']] as $command) {
            $process = $this->createConsoleProcess($command, self::ENVS);
            $process->setTimeout(5);
            $process->disableOutput();
            $process->run();

            $this->assertProcessSucceeded($process);
        }

        $migrations = $this->createConsoleProcess(['doctrine:migrations:migrate', '--no-interaction'], self::ENVS);
        $migrations->setTimeout(5);
        $migrations->disableOutput();
        $migrations->run();

        $this->assertProcessSucceeded($migrations);

        $serverStart = $this->createConsoleProcess(
            ['swoole:server:start', '--host=localhost', sprintf('--port=%d', self::port())],
            self::ENVS,
        );
        $serverStart->setTimeout(6);
        $serverStart->disableOutput();
        $serverStart->run();

        $this->assertProcessSucceeded($serverStart);

        $this->runAsCoroutineAndWait(function (): void {
            $this->deferServerStop([], self::ENVS);

            $client = HttpClient::fromDomain('localhost', self::port(), false);
            $this->assertTrue($client->connect(self::connectTimeout(), 1, true));
            // from here on the entity manager exists, and DoctrineBundle's registry asks it rather than its driver
            $this->assertSame(200, $client->send('/doctrine')['response']['statusCode']);

            $response = $client->send('/entity-manager-assigned')['response'];

            $this->assertSame(200, $response['statusCode']);
            $this->assertSame(['pooled' => true, 'assigned' => false], $response['body']);
        });
    }
}
