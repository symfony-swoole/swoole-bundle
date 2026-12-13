<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\CoverageBundle\Coverage;

use Assert\Assertion;
use DateTimeImmutable;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\FileIterator\Facade;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CodeCoverageManager implements ResetInterface
{
    private readonly string $testName;

    private readonly string $coveragePath;

    private readonly bool $enabled;

    private $finished = false;
    private $started = false;

    public function __construct(
        ParameterBagInterface $parameterBag,
        private readonly CodeCoverage $codeCoverage,
        private readonly Serializer $writer,
    ) {
        $this->enabled = $parameterBag->get('coverage.enabled');

        $testName = null;
        if ($parameterBag->has('coverage.test_name')) {
            $testName = $parameterBag->get('coverage.test_name');
        }

        $this->testName = $testName ?? $this->generateTestName();

        $this->coveragePath = $parameterBag->get('coverage.path');

        $this->initalizeCodeCoverage($parameterBag, $codeCoverage);
    }

    public function start(?string $testName = null): void
    {
        if (!$this->enabled || $this->started) {
            return;
        }

        $this->codeCoverage->start($testName ?? $this->testName);
        $this->started = true;

        if (!$this->finished) {
            return;
        }

        $this->finished = false;
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        if (!$this->enabled || $this->finished) {
            return;
        }

        $this->codeCoverage->stop();
        $this->started = false;
    }

    public function finish(?string $fileName = null, ?string $path = null): void
    {
        if (!$this->enabled || $this->finished) {
            return;
        }

        // Every server, manager and console process that finishes writes into one shared directory, and
        // the use-case names repeat by design - so the tail of the name is what has to tell two writers
        // apart. A timestamp in seconds does not: parallel workers finish within the same second
        // routinely, and the loser of that race is overwritten without a word. The pid separates
        // processes, the random suffix separates a pid reused within the same second.
        $timestamp = new DateTimeImmutable()->getTimestamp();
        $fileName = sprintf(
            '%s_%s_%d_%s.cov',
            $fileName ?? $this->testName,
            $timestamp,
            getmypid(),
            bin2hex(random_bytes(4)),
        );

        $this->writer->serialize(sprintf('%s/%s', $path ?? $this->coveragePath, $fileName), $this->codeCoverage);
        $this->codeCoverage->clear();
        $this->finished = true;

        if (!$this->started) {
            return;
        }

        $this->started = false;
    }

    public function reset(): void
    {
        $this->started = false;
        $this->finished = false;
    }

    private function initalizeCodeCoverage(ParameterBagInterface $parameterBag, CodeCoverage $codeCoverage): void
    {
        $coverageDir = $parameterBag->has('coverage.dir')
            ? $parameterBag->get('coverage.dir')
            : sprintf('%s/%s', dirname(__DIR__, 5), 'src');

        Assertion::string($coverageDir);
        Assertion::notEmpty($coverageDir);
        Assertion::directory($coverageDir);

        foreach (new Facade()->getFilesAsArray($coverageDir, '.php') as $file) {
            $codeCoverage->filter()->includeFile($file);
        }
    }

    private function generateTestName(): string
    {
        return sprintf('cc_test_%s', bin2hex(random_bytes(4)));
    }
}
