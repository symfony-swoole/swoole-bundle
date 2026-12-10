<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use LogicException;
use ReflectionClass;
use Symfony\Component\VarExporter\Internal\LazyObjectState;

/**
 * The state var-exporter keeps on a lazy object it generated the class of, in the private property its lazy
 * traits declare.
 *
 * @internal
 */
final class VarExporterLazyState
{
    public const string PROPERTY = 'lazyObjectState';

    public static function of(object $lazyObject): LazyObjectState
    {
        // the property is private: the class the object is of may have inherited it
        for ($class = new ReflectionClass($lazyObject); $class !== false; $class = $class->getParentClass()) {
            if (!$class->hasProperty(self::PROPERTY)) {
                continue;
            }

            $property = $class->getProperty(self::PROPERTY);

            if (!$property->isInitialized($lazyObject)) {
                break;
            }

            $state = $property->getValue($lazyObject);

            if ($state instanceof LazyObjectState) {
                return $state;
            }
        }

        throw new LogicException(sprintf('"%s" is not a lazy object of var-exporter.', $lazyObject::class));
    }
}
