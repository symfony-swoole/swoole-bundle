<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation\PropertyGenerator;

use Laminas\Code\Generator\DocBlockGenerator;
use Laminas\Code\Generator\Exception\InvalidArgumentException;
use Laminas\Code\Generator\PropertyGenerator;
use Laminas\Code\Generator\TypeGenerator;
use ProxyManager\Generator\Util\IdentifierSuffixer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\AssignedInstances;

/**
 * Property through which every forwarded method finds the instance assigned to its coroutine.
 *
 * It holds the service pool's AssignedInstances::$byCoroutine by reference, so a forwarded method reads its instance
 * with one property read and one array read. A readonly class's proxy is readonly too, and a readonly property
 * cannot be a reference: there it holds the AssignedInstances object, and a forwarded method reads the array off it.
 */
final class AssignedInstancesProperty extends PropertyGenerator
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        private readonly bool $byReference,
    ) {
        parent::__construct(IdentifierSuffixer::getIdentifier('assignedInstances'));

        $docBlock = new DocBlockGenerator();
        $docBlock->setWordWrap(false);
        $docBlock->setLongDescription(
            $byReference
                ? '@var array<int, object> the service pool\'s assigned instances, by coroutine (a reference to \\'
                    . AssignedInstances::class . '::$byCoroutine)'
                : '@var \\' . AssignedInstances::class . ' the service pool\'s assigned instances',
        );
        $this->setDocBlock($docBlock);
        $this->setVisibility(self::VISIBILITY_PRIVATE);
        $this->setType(TypeGenerator::fromTypeString($byReference ? 'array' : AssignedInstances::class));
        $this->omitDefaultValue();
    }

    /**
     * The statement that points the property of $object at the assigned instances of the pool $servicePool evaluates
     * to.
     */
    public function assignFrom(string $object, string $servicePool): string
    {
        return $this->byReference
            ? sprintf('%s->%s = &%s->assignedInstances()->byCoroutine;', $object, $this->getName(), $servicePool)
            : sprintf('%s->%s = %s->assignedInstances();', $object, $this->getName(), $servicePool);
    }

    /**
     * The expression that reads the instance assigned to the coroutine $coroutineId evaluates to, or null.
     */
    public function lookup(string $coroutineId): string
    {
        return $this->byReference
            ? sprintf('$this->%s[%s]', $this->getName(), $coroutineId)
            : sprintf('$this->%s->byCoroutine[%s]', $this->getName(), $coroutineId);
    }
}
