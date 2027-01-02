<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\WebSocket;

use SwooleBundle\SwooleBundle\WebSocket\Server\Handshakes;
use SwooleBundle\SwooleBundle\WebSocket\WebSocketUpgrade;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The controller of every handshake route: by the time it runs, the firewalls and access rules of the path have
 * let the request through.
 *
 * An upgrade request on the WebSocket port is answered with {@see WebSocketUpgrade}, which carries the token the
 * request was authenticated with. Anything else that reaches the route - a request on the main port - is answered
 * 426 Upgrade Required.
 */
final readonly class WebSocketUpgradeController
{
    /**
     * @param list<string> $subprotocols the subprotocols the server speaks, in order of preference
     */
    public function __construct(
        private Handshakes $handshakes,
        private ?TokenStorageInterface $tokenStorage = null,
        private array $subprotocols = [],
    ) {}

    public function __invoke(Request $request): Response
    {
        $path = $request->attributes->get(WebSocketRouteLoader::PATH_ATTRIBUTE);
        $handshake = $this->handshakes->current();

        if (!is_string($path) || $handshake === null || $handshake->path() !== $path) {
            return new Response(
                'WebSocket connections are accepted on the WebSocket port only.',
                Response::HTTP_UPGRADE_REQUIRED,
                ['Content-Type' => 'text/plain', 'Upgrade' => 'websocket'],
            );
        }

        return new WebSocketUpgrade(
            $request,
            $path,
            $this->tokenStorage?->getToken(),
            $this->pickSubprotocol($request),
        );
    }

    private function pickSubprotocol(Request $request): ?string
    {
        if ($this->subprotocols === []) {
            return null;
        }

        $offered = array_map(trim(...), explode(',', (string) $request->headers->get('Sec-WebSocket-Protocol')));

        foreach ($this->subprotocols as $subprotocol) {
            if (in_array($subprotocol, $offered, true)) {
                return $subprotocol;
            }
        }

        return null;
    }
}
