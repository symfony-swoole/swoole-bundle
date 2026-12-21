<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Fixtures\Symfony\TestBundle\Service\NoAutowiring;

use Override;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\CoroutinesRegistry;

final class ResetCountingRegistry extends CoroutinesRegistry
{
    private int $resetCount = 0;

    #[Override]
    public function reset(): void
    {
        ++$this->resetCount;

        parent::reset();
    }

    public function getResetCount(): int
    {
        return $this->resetCount;
    }
}
