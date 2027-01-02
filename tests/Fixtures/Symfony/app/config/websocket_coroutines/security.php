<?php

/**
 * A firewall over one of the WebSocket paths: its handshake is authenticated as a request is, with HTTP basic,
 * and refused without a user. The other paths are outside any firewall.
 */

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('security', [
        'providers' => [
            'in_memory' => [
                'memory' => [
                    'users' => [
                        'alice' => ['password' => 'wonderland', 'roles' => ['ROLE_USER']],
                    ],
                ],
            ],
        ],
        'password_hashers' => [
            InMemoryUser::class => 'plaintext',
        ],
        'firewalls' => [
            'websocket_secure' => [
                'pattern' => '^/ws/secure',
                'stateless' => true,
                'provider' => 'in_memory',
                'http_basic' => true,
            ],
        ],
        'access_control' => [
            ['path' => '^/ws/secure', 'roles' => 'ROLE_USER'],
        ],
    ]);
};
