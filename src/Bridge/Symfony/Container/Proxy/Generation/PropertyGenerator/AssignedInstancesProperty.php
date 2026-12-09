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
 * Property that holds the service pool's assigned instances, which every forwarded method reads its instance off.
 */
final class AssignedInstancesProperty extends PropertyGenerator
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct()
    {
        parent::__construct(IdentifierSuffixer::getIdentifier('assignedInstances'));

        $docBlock = new DocBlockGenerator();
        $docBlock->setWordWrap(false);
        $docBlock->setLongDescription('@var \\' . AssignedInstances::class . ' the service pool\'s assigned instances');
        $this->setDocBlock($docBlock);
        $this->setVisibility(self::VISIBILITY_PRIVATE);
        $this->setType(TypeGenerator::fromTypeString(AssignedInstances::class));
        $this->omitDefaultValue();
    }
}
