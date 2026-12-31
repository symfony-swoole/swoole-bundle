<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Override;
use Ramsey\Uuid\Uuid;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Entity\Test;
use SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\LeakyResource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A worker of an application's own, reduced to its loop: every iteration leaves something in services that are pooled
 * and reset between requests, and ends with services_resetter, the way Symfony's own loops end theirs.
 *
 * The loop stays in one coroutine, so its instances go back to no pool until it ends.
 */
#[AsCommand(
    name: 'test:pooled-services:reset-check',
    description: 'Tells what a loop in one coroutine still holds after each iteration.',
)]
final class PooledServicesResetCheckCommand extends Command
{
    public function __construct(
        private readonly Stopwatch $stopwatch,
        private readonly LeakyResource $resource,
        private readonly EntityManagerInterface $entityManager,
        private readonly ResetInterface $servicesResetter,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        for ($iteration = 1; $iteration <= 3; $iteration++) {
            $this->stopwatch->start('iteration')->stop();
            $this->resource->record('iteration');
            $this->entityManager->persist(new Test(Uuid::uuid4()));
            $this->report($output, sprintf('iteration %d', $iteration));

            $this->servicesResetter->reset();
            $this->report($output, sprintf('iteration %d after reset', $iteration));
        }

        return self::SUCCESS;
    }

    private function report(OutputInterface $output, string $moment): void
    {
        $event = $this->stopwatch->getSectionEvents('__root__')['iteration'] ?? null;

        $output->writeln(sprintf(
            '%s: %d periods, %d entries, %d entities',
            $moment,
            $event === null ? 0 : count($event->getPeriods()),
            count($this->resource->getEntries()),
            count($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions()),
        ));
    }
}
