<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\WebSocket;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * The answer that opens a WebSocket connection: 101 Switching Protocols, with the handshake's headers.
 *
 * The kernel answers with it from the bundle's handshake route. Any other response of the kernel - a firewall's
 * 401, an access rule's 403, a redirect - is sent as it is, and no connection opens.
 */
final class WebSocketUpgrade extends Response
{
    /**
     * RFC 6455, section 1.3
     */
    private const string ACCEPT_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public function __construct(
        private readonly Request $request,
        private readonly string $path,
        private readonly ?TokenInterface $token = null,
        private readonly ?string $subprotocol = null,
    ) {
        $headers = [
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => self::acceptKey((string) $request->headers->get('Sec-WebSocket-Key')),
            'Upgrade' => 'websocket',
        ];

        if ($subprotocol !== null) {
            $headers['Sec-WebSocket-Protocol'] = $subprotocol;
        }

        parent::__construct('', self::HTTP_SWITCHING_PROTOCOLS, $headers);
    }

    public static function acceptKey(string $key): string
    {
        return base64_encode(sha1($key . self::ACCEPT_GUID, true));
    }

    public function request(): Request
    {
        return $this->request;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function token(): ?TokenInterface
    {
        return $this->token;
    }

    public function subprotocol(): ?string
    {
        return $this->subprotocol;
    }
}
