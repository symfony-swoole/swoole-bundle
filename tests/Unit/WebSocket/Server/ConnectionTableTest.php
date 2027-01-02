<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\WebSocket\Server;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SwooleBundle\SwooleBundle\WebSocket\Server\ConnectionTable;
use SwooleBundle\SwooleBundle\WebSocket\Server\WebSocketMetrics;

#[CoversClass(ConnectionTable::class)]
#[CoversClass(WebSocketMetrics::class)]
final class ConnectionTableTest extends TestCase
{
    public function testKnowsNothingBeforeItIsCreated(): void
    {
        $table = new ConnectionTable(4);

        self::assertFalse($table->add(1, 0, 0));
        self::assertFalse($table->has(1));
        self::assertSame(0, $table->count());
        self::assertSame([], [...$table->connectionIds()]);
    }

    public function testListsTheConnectionsOfEachPath(): void
    {
        $table = new ConnectionTable(8);
        $table->create();

        self::assertTrue($table->add(11, 0, 0));
        self::assertTrue($table->add(12, 1, 1));
        self::assertTrue($table->add(13, 0, 1));

        self::assertTrue($table->has(12));
        self::assertFalse($table->has(14));
        self::assertSame(1, $table->workerOf(12));
        self::assertNull($table->workerOf(14));
        self::assertSame(3, $table->count());
        self::assertSame(2, $table->count(0));
        self::assertSame(0, $table->count(5));

        $onFirstPath = [...$table->connectionIds(0)];
        sort($onFirstPath);
        self::assertSame([11, 13], $onFirstPath);

        $ofSecondWorker = [...$table->connectionIdsOfWorker(1)];
        sort($ofSecondWorker);
        self::assertSame([12, 13], $ofSecondWorker);
        self::assertSame([], [...$table->connectionIdsOfWorker(7)]);

        $table->remove(11);
        self::assertFalse($table->has(11));
        self::assertSame([13], [...$table->connectionIds(0)]);
    }

    public function testTakesNoMoreConnectionsThanItWasMadeFor(): void
    {
        $table = new ConnectionTable(2);
        $table->create();

        self::assertTrue($table->add(1, 0, 0));
        self::assertTrue($table->add(2, 0, 0));
        self::assertFalse($table->add(3, 0, 0));

        $table->remove(1);
        self::assertTrue($table->add(3, 0, 0));
    }

    public function testCarriesWhatOneWorkerHasToTellAnotherAboutAConnection(): void
    {
        $table = new ConnectionTable(4);
        $table->create();
        $table->add(5, 0, 0);

        self::assertTrue($table->isWritable(5));
        $table->markWritable(5, false);
        self::assertFalse($table->isWritable(5));
        $table->markWritable(5, true);
        self::assertTrue($table->isWritable(5));

        self::assertNull($table->closing(5));
        $table->markClosing(5, 4000, 'by a peer');
        self::assertSame([4000, 'by a peer'], $table->closing(5));

        // nothing is made up for a connection that is not there
        $table->markWritable(6, false);
        $table->markClosing(6, 4000, '');
        self::assertFalse($table->has(6));
        self::assertFalse($table->isWritable(6));
        self::assertNull($table->closing(6));
    }

    public function testCountsWhatThePortDoes(): void
    {
        $table = new ConnectionTable(4);
        $table->create();
        $metrics = new WebSocketMetrics($table);

        // before the counters are made, nothing is counted and nothing fails
        $metrics->opened();
        self::assertSame(0, $metrics->toArray()['connections_opened']);

        $metrics->create();
        $table->add(1, 0, 0);
        $metrics->opened();
        $metrics->opened();
        $metrics->closed(1000);
        $metrics->closed(1012);
        $metrics->closed(1012);
        $metrics->handshakeRefused();
        $metrics->frameIn(10);
        $metrics->frameIn(5);
        $metrics->frameOut(7);
        $metrics->pushRefused();

        self::assertSame([
            'connections_open' => 1,
            'connections_opened' => 2,
            'connections_closed' => 3,
            'connections_closed_by_code' => [1000 => 1, 1012 => 2],
            'handshakes_refused' => 1,
            'frames_in' => 2,
            'frames_out' => 1,
            'bytes_in' => 15,
            'bytes_out' => 7,
            'pushes_refused' => 1,
        ], $metrics->toArray());
    }
}
