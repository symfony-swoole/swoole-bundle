<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Symfony\Container\LazyGhost;

use Closure;
use SwooleBundle\SwooleBundle\Common\Adapter\WaitGroup;

/**
 * A service to make a lazy ghost of, with what a ghost has to get right: a property with a default value, a
 * typed one without, a readonly one, and a constructor that yields before it sets any of them.
 */
// phpcs:disable SlevomatCodingStandard.Classes.ForbiddenPublicProperty.ForbiddenPublicProperty
// phpcs:ignore SlevomatCodingStandard.Classes.RequireAbstractOrFinal.ClassNeitherAbstractNorFinal
class Service implements Describable
{
    public static int $destructed = 0;

    /**
     * @var list<object>
     */
    public static array $registered = [];

    /**
     * @var list<int>
     */
    public array $items = [];

    public ?string $name = null;

    public readonly string $id;

    public ?Closure $callback = null;

    private string $secret;

    /**
     * @param Closure(self): void|null $beforeItIsBuilt run after the yield and before any property is set
     */
    public function __construct(WaitGroup $never, ?Closure $beforeItIsBuilt = null, bool $keepThis = false)
    {
        // yields: nothing ever finishes this wait group
        $never->wait(0.05);

        if ($beforeItIsBuilt !== null) {
            $beforeItIsBuilt($this);
        }

        $this->items = [1, 2, 3];
        $this->name = 'built';
        $this->secret = 'secret';
        $this->id = 'id-1';

        if (!$keepThis) {
            return;
        }

        self::$registered[] = $this;
        $this->callback = fn(): string => (string) $this->name;
    }

    public function __destruct()
    {
        ++self::$destructed;
    }

    public function describe(): string
    {
        return sprintf('%s %s %s %s', json_encode($this->items), $this->name, $this->secret, $this->id);
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }
}
// phpcs:enable SlevomatCodingStandard.Classes.ForbiddenPublicProperty.ForbiddenPublicProperty
