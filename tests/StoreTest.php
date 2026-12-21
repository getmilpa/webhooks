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

use Milpa\Webhooks\InMemoryReplayStore;
use Milpa\Webhooks\SqliteReplayStore;
use PHPUnit\Framework\Attributes\TestWith;

/** Both engines implement the same expiring set with no lease extension on duplicates. */
final class StoreTest extends TempCase
{
    /** A duplicate never changes the original expiry and IDs expire independently. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testClockAndLifetime(bool $sqlite): void
    {
        $clock = new ManualClock();
        $records = $sqlite ? new SqliteReplayStore($this->file, $clock) : new InMemoryReplayStore($clock);
        $key = hash('sha256', 'a');
        $other = hash('sha256', 'b');
        self::assertTrue($records->record($key, 3));
        self::assertTrue($records->record($other, 1));
        self::assertFalse($records->record($key, 1));
        $clock->instant += 2;
        self::assertFalse($records->record($key, 99));
        self::assertTrue($records->record($other, 3));
        ++$clock->instant;
        self::assertTrue($records->record($key, 4));
        self::assertFalse($records->record($other, 1));
    }

    /** Refuse invalid digests and lifetimes before allocating storage. */
    #[TestWith(['', 1])]
    #[TestWith(['bad', 30])]
    #[TestWith(['digest', 0])]
    #[TestWith(['digest', -1])]
    public function testInvalidInput(string $key, int $ttl): void
    {
        $key = $key === 'digest' ? hash('sha256', 'a') : $key;
        foreach ([new InMemoryReplayStore(), new SqliteReplayStore($this->file)] as $store) {
            try {
                $store->record($key, $ttl);
                self::fail('Invalid record was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertDirectoryDoesNotExist($this->folder);
            }
        }
    }

    /** Reject unrepresentable deadlines and recover for a later valid insert. */
    public function testExpirationOverflowDoesNotLoseTheNextAttempt(): void
    {
        foreach ([new InMemoryReplayStore(), new SqliteReplayStore($this->file)] as $store) {
            try {
                $store->record(hash('sha256', 'x'), \PHP_INT_MAX);
                self::fail('Expiration exceeds the native clock range.');
            } catch (\OverflowException) {
                self::assertTrue($store->record(hash('sha256', 'x'), 1));
            }
        }
    }
}
