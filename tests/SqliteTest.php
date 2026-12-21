<?php

/**
 * This file is part of milpa/webhooks.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/webhooks
 */

declare(strict_types=1);

namespace Milpa\Webhooks\Tests;

use Milpa\Webhooks\SqliteReplayStore;
use PHPUnit\Framework\Attributes\TestWith;

/** Exercise SQLite contention and transaction failures with independent handles. */
final class SqliteTest extends HttpCase
{
    /** Reject ambiguous and relative database paths. */
    #[TestWith([''])]
    #[TestWith(['relative'])]
    #[TestWith([':memory:'])]
    #[TestWith(['/'])]
    #[TestWith(['//file'])]
    #[TestWith(['/file/'])]
    #[TestWith(['/dir/../file'])]
    #[TestWith(['/dir/./file'])]
    #[TestWith(["/file\0name"])]
    #[TestWith(["/file\nname"])]
    public function testPath(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteReplayStore($path);
    }

    /** Reject invalid, qualified and reserved table identifiers. */
    #[TestWith([''])]
    #[TestWith(['1events'])]
    #[TestWith(['sqlite_internal'])]
    #[TestWith(['Events.Database'])]
    #[TestWith(['bad"table'])]
    public function testTable(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteReplayStore($this->file, table: $name);
    }

    /** Enforce the bounded wait before opening SQLite. */
    #[TestWith([-1])]
    #[TestWith([60001])]
    public function testTimeout(int $ms): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SqliteReplayStore($this->file, busyTimeoutMs: $ms);
    }

    private function open(): \PDO
    {
        $other = new \PDO('sqlite:' . $this->file);
        $other->exec('PRAGMA busy_timeout = 0');

        return $other;
    }

    /** Probe the writer lock with an independent connection while sampling time. */
    public function testWriteLockHeldWhenClockIsRead(): void
    {
        $store = new SqliteReplayStore($this->file, $this->clock);
        $seen = 0;
        $this->clock->observe = function () use (&$seen): void {
            $probe = $this->open();
            try {
                $probe->exec('BEGIN IMMEDIATE');
                self::fail('The clock was sampled without holding the writer lock.');
            } catch (\PDOException $e) {
                self::assertSame(5, $e->errorInfo[1] ?? null);
                ++$seen;
            }
        };
        self::assertTrue($store->record(hash('sha256', 'first'), 5));
        self::assertFalse($store->record(hash('sha256', 'first'), 5));
        self::assertSame(2, $seen);
    }

    /** A lock timeout is a temporary failure and consumes no delivery ID. */
    public function testBusyThenRetry(): void
    {
        $store = new SqliteReplayStore($this->file, $this->clock, busyTimeoutMs: 0);
        self::assertTrue($store->record(hash('sha256', 'a'), 1));
        $handler = $this->middleware(store: $store);
        $other = $this->open();
        $other->exec('BEGIN IMMEDIATE');
        try {
            $this->assertDenied($handler->process($this->signed(), $this->receiver), 503);
            self::assertSame(0, $this->receiver->calls);
        } finally {
            $other->exec('ROLLBACK');
        }
        self::assertSame(201, $handler->process($this->signed(), $this->receiver)->getStatusCode());
        self::assertSame(1, $this->receiver->calls);
    }

    /** Fail closed when the parent directory cannot be created. */
    public function testDirectoryCreationFailure(): void
    {
        mkdir($this->folder);
        touch($this->file);
        $store = new SqliteReplayStore($this->file . '/state.sqlite');
        $this->assertDenied($this->middleware(store: $store)->process($this->signed(), $this->receiver), 503);
        self::assertSame(0, $this->receiver->calls);
    }

    /** Roll back the purge and recover even if a trigger rolled back first. */
    #[TestWith(['ABORT'])]
    #[TestWith(['ROLLBACK'])]
    public function testPurgeAndInsertAreAtomic(string $action): void
    {
        $store = new SqliteReplayStore($this->file, $this->clock);
        $first = hash('sha256', 'first');
        $second = hash('sha256', 'second');
        self::assertTrue($store->record($first, 1));
        $other = $this->open();
        $other->exec(<<<SQL
            CREATE TRIGGER refuse BEFORE INSERT ON webhook_replays
            BEGIN SELECT RAISE({$action}, 'internal trigger failed'); END
            SQL);
        ++$this->clock->instant;
        try {
            $store->record($second, 8);
            self::fail('Unexpected write under failing trigger.');
        } catch (\PDOException $ex) {
            self::assertStringContainsString('internal trigger failed', $ex->getMessage());
        }
        self::assertSame([$first], $this->digests($other));
        $other->exec('DROP TRIGGER refuse');
        self::assertTrue($store->record($second, 8));
        self::assertSame([$second], $this->digests($other));
    }

    /** @return list<string> */
    private function digests(\PDO $db): array
    {
        $query = $db->query('SELECT digest FROM webhook_replays');
        self::assertInstanceOf(\PDOStatement::class, $query);

        return array_values($query->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Verify coordination across handles and isolation across tables. */
    public function testMultipleHandlesAndTables(): void
    {
        $key = hash('sha256', 'item');
        $first = new SqliteReplayStore($this->file, $this->clock, 'deliveries');
        $next = new SqliteReplayStore($this->file, $this->clock, 'deliveries');
        $separate = new SqliteReplayStore($this->file, $this->clock, 'other');
        self::assertTrue($first->record($key, 8));
        self::assertFalse($next->record($key, 8));
        self::assertTrue($separate->record($key, 4));
        $this->clock->instant += 8;
        self::assertTrue($next->record($key, 4));
        self::assertFalse($first->record($key, 8));
    }
}
