<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container\Proxy\Generation;

use ProxyManager\ProxyGenerator\Util\Properties;
use ProxyManager\ProxyGenerator\Util\UnsetPropertiesGenerator;
use ReflectionClass;

/**
 * The code a proxy unsets the properties it inherits with, so that reading one reaches __get() and through
 * it the instance the proxy stands for - ProxyManager's, without the properties that have hooks.
 *
 * A property with hooks (PHP 8.4) cannot be unset: PHP stops the proxy from being built at all with
 * "Cannot unset hooked property". Symfony 8.2's kernel has one, `AbstractKernel::$bundleClasses`, a
 * virtual property over a private array, so every kernel proxy failed to build. A hooked property is left
 * as it is and runs its hooks on the proxy itself; whatever a virtual one stores lives in ordinary
 * properties, which are unset as before.
 */
final class UnsetProperties
{
    /**
     * @template T of object
     * @param ReflectionClass<T> $originalClass
     */
    public static function generateSnippet(ReflectionClass $originalClass, string $instanceName): string
    {
        $properties = Properties::fromReflectionClass($originalClass);
        $hooked = array_keys(array_filter($properties->getInstanceProperties(), self::hasHooks(...)));

        return UnsetPropertiesGenerator::generateSnippet($properties->filter($hooked), $instanceName);
    }

    /**
     * Asked of what is given rather than of ReflectionProperty, which has no such method before PHP 8.4.
     */
    public static function hasHooks(object $property): bool
    {
        $hasHooks = [$property, 'hasHooks'];

        return is_callable($hasHooks) && $hasHooks() === true;
    }
}
