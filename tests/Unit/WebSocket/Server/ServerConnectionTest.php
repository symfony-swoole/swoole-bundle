<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\WebSocket\CloseReason;
use SwooleBundle\SwooleBundle\WebSocket\Frame;
use SwooleBundle\SwooleBundle\WebSocket\Server\ConnectionSink;
use SwooleBundle\SwooleBundle\WebSocket\Server\ServerConnection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(ServerConnection::class)]
#[CoversClass(Frame::class)]
#[CoversClass(CloseReason::class)]
final class ServerConnectionTest extends TestCase
{
    public function testIsWhatTheHandshakeMadeIt(): void
    {
        $request = Request::create('/live?room=1');
        $user = new InMemoryUser('alice', null);
        $token = new UsernamePasswordToken($user, 'main', ['ROLE_USER']);

        $connection = new ServerConnection(7, '/live', $request, $token, 'v1', $this->sink(), 100.0);

        self::assertSame(7, $connection->id());
        self::assertSame('/live', $connection->path());
        self::assertSame($request, $connection->request());
        self::assertSame($token, $connection->token());
        self::assertSame($user, $connection->user());
        self::assertSame('v1', $connection->subprotocol());
        self::assertSame(100.0, $connection->openedAt());
        self::assertTrue($connection->isOpen());
        self::assertTrue($connection->isWritable());

        $connection->attributes()->set('room', 1);
        self::assertSame(1, $connection->attributes()->get('room'));
    }

    public function testHasNoUserWhereNoFirewallAuthenticatedTheHandshake(): void
    {
        $connection = $this->connection();

        self::assertNull($connection->token());
        self::assertNull($connection->user());
        self::assertNull($connection->subprotocol());
    }

    public function testSendsAndClosesThroughItsWorkersServer(): void
    {
        $sink = $this->sink();
        $connection = $this->connection($sink);

        self::assertTrue($connection->push('text'));
        self::assertTrue($connection->push('bytes', true));
        $connection->close(4000, 'done');

        self::assertSame([['text', false], ['bytes', true]], $sink->sentMessages());
        self::assertSame([[4000, 'done']], $sink->closes());
    }

    public function testIsNotWritableWhileItsBufferIsFull(): void
    {
        $connection = $this->connection();
        self::assertFalse($connection->hadFullBuffer());

        $connection->markWritable(false);
        self::assertFalse($connection->isWritable());
        self::assertTrue($connection->hadFullBuffer());
        self::assertTrue($connection->isOpen());

        $connection->markWritable(true);
        self::assertTrue($connection->isWritable());
    }

    public function testKeepsTheMessagesThatWaitInOrderAndOnlySoMany(): void
    {
        $connection = $this->connection();
        $first = Frame::text('first');
        $second = Frame::binary('second');

        // onOpen() comes first
        self::assertTrue($connection->isBusy());

        self::assertTrue($connection->enqueue($first, 2));
        self::assertTrue($connection->enqueue($second, 2));
        self::assertFalse($connection->enqueue(Frame::text('third'), 2));

        self::assertSame($first, $connection->dequeue());
        self::assertSame($second, $connection->dequeue());
        self::assertNull($connection->dequeue());

        self::assertTrue($first->isText());
        self::assertFalse($first->isBinary());
        self::assertTrue($second->isBinary());
        self::assertSame('second', $second->data());
    }

    public function testEndsOnceAndItsCloseIsAnnouncedOnce(): void
    {
        $connection = $this->connection();
        $connection->enqueue(Frame::text('never handled'), 10);

        self::assertFalse($connection->takeCloseAnnouncement(), 'An open connection has no close to announce.');

        self::assertTrue($connection->end(new CloseReason(CloseReason::SERVICE_RESTART, 'restart')));
        self::assertFalse($connection->end(new CloseReason(CloseReason::ABNORMAL, '', true)));

        self::assertFalse($connection->isOpen());
        self::assertFalse($connection->isWritable());
        self::assertNull($connection->dequeue(), 'What waited is dropped with the connection.');
        self::assertSame(1012, $connection->closeReason()?->code());
        self::assertSame('restart', $connection->closeReason()->reason());
        self::assertFalse($connection->closeReason()->byPeer());

        self::assertTrue($connection->takeCloseAnnouncement());
        self::assertFalse($connection->takeCloseAnnouncement());
    }

    public function testTheReasonKnownBeforeTheEndIsTheOneThatStays(): void
    {
        $connection = $this->connection();

        $connection->closingWith(new CloseReason(4001, 'leaving', true));
        $connection->closingWith(new CloseReason(CloseReason::GOING_AWAY));
        $connection->end(new CloseReason(CloseReason::ABNORMAL, '', true));

        self::assertSame(4001, $connection->closeReason()?->code());
        self::assertTrue($connection->closeReason()->byPeer());
    }

    public function testRemembersWhenItsClientWasLastHeardAndPinged(): void
    {
        $connection = $this->connection();

        self::assertSame(100.0, $connection->lastSeenAt());
        self::assertSame(100.0, $connection->lastPingAt());

        $connection->seen(105.5);
        $connection->pinged(110.0);

        self::assertSame(105.5, $connection->lastSeenAt());
        self::assertSame(110.0, $connection->lastPingAt());
    }

    private function connection(?ConnectionSink $sink = null): ServerConnection
    {
        return new ServerConnection(1, '/live', Request::create('/live'), null, null, $sink ?? $this->sink(), 100.0);
    }

    private function sink(): RecordingConnectionSink
    {
        return new RecordingConnectionSink();
    }
}
