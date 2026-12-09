<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices;

use UnexpectedValueException;

/**
 * Reads Symfony's `kernel.reset` methods - from the tag and from the `services_resetter` built out of
 * it - in every shape a supported Symfony version writes them, and tells which of them is run between
 * requests.
 *
 * Up to Symfony 8.1 ResettableServicePass lists each service's methods as plain names, an optional one
 * prefixed with "?". From 8.2 on every method is a [name, optional, on_shutdown] triple, and the
 * `on_shutdown` attribute can be "only": a method Symfony runs when the kernel shuts down and never
 * between requests - the event dispatcher's and the serializer's shutdown(), close() of the mailer and
 * messenger transports, of lock stores and of session handlers. Such a method is no resetter. Run on a
 * pooled instance after every request it would tear down what the next request is about to use, and a
 * `kernel.reset` tag carrying nothing else does not make a service stateful either. "flag" and no
 * `on_shutdown` at all both mean a method run between requests as well.
 */
final class ResetMethods
{
    private const string ON_SHUTDOWN_ONLY = 'only';

    /**
     * The method that resets a service between requests, as one `services_resetter` entry lists them -
     * prefixed with "?" when the service may not have it - or null when every method listed for the
     * service runs only on shutdown.
     *
     * @param mixed $methods The value `services_resetter`'s second argument holds for the service
     */
    public static function betweenRequests(string $serviceId, mixed $methods): ?string
    {
        return self::allBetweenRequests($serviceId, $methods)[0] ?? null;
    }

    /**
     * Every method that resets a service between requests, in the order one `services_resetter` entry lists
     * them, each prefixed with "?" when the service may not have it. The methods that run only on shutdown
     * are left out.
     *
     * @param mixed $methods The value `services_resetter`'s second argument holds for the service
     * @return list<string>
     */
    public static function allBetweenRequests(string $serviceId, mixed $methods): array
    {
        if (is_string($methods)) {
            $methods = [$methods];
        }

        if (!is_array($methods)) {
            throw self::unexpectedShape($serviceId, $methods);
        }

        $betweenRequests = [];

        foreach ($methods as $method) {
            // Symfony 8.1 and earlier: the name alone, "?"-prefixed when optional
            if (is_string($method)) {
                $betweenRequests[] = $method;

                continue;
            }

            // Symfony 8.2 and later: [name, optional, on_shutdown]
            if (!is_array($method) || !isset($method[0], $method[1]) || !is_string($method[0])) {
                throw self::unexpectedShape($serviceId, $methods);
            }

            if (($method[2] ?? null) === self::ON_SHUTDOWN_ONLY) {
                continue;
            }

            $betweenRequests[] = ($method[1] === true ? '?' : '') . $method[0];
        }

        return $betweenRequests;
    }

    /**
     * Whether any of a service's `kernel.reset` tags asks for it to be reset between requests.
     *
     * @param array<array<string, mixed>> $tags The attributes of each of the service's `kernel.reset` tags
     */
    public static function tagsResetBetweenRequests(array $tags): bool
    {
        foreach ($tags as $attributes) {
            if (($attributes['on_shutdown'] ?? null) !== self::ON_SHUTDOWN_ONLY) {
                return true;
            }
        }

        return false;
    }

    private static function unexpectedShape(string $serviceId, mixed $methods): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf(
            'The reset methods "services_resetter" lists for service "%s" are in a shape this bundle does not '
            . 'know: %s. Expected a list of method names (Symfony <= 8.1) or of [method, optional, on_shutdown] '
            . 'triples (Symfony >= 8.2).',
            $serviceId,
            json_encode($methods, JSON_THROW_ON_ERROR),
        ));
    }
}
