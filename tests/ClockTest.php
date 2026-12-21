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
use Milpa\Webhooks\WebhookConfig;
use PHPUnit\Framework\Attributes\TestWith;

/** A valid signed timestamp is protected through the last inclusive second. */
final class ClockTest extends HttpCase
{
    /** Reject both directions of excess clock skew before persistence. */
    #[TestWith([-301])]
    #[TestWith([301])]
    public function testBeyondWindow(int $delta): void
    {
        $this->beforeStore($this->signed(timestamp: self::NOW + $delta), 401);
    }

    /** Cover the inclusive freshness boundary even at minimum retention. */
    #[TestWith([-300, 300])]
    #[TestWith([0, 301])]
    #[TestWith([300, 601])]
    public function testExactRetention(int $delta, int $lifetime): void
    {
        $request = $this->signed(timestamp: self::NOW + $delta);
        $policy = new WebhookConfig([self::PATH], [self::ACTIVE], replayTtlSeconds: 300);
        $response = $this->middleware($policy)->process($request, $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        $digest = hash('sha256', "milpa.webhooks.v1\ndefault\n/incoming\nitem.1");
        self::assertSame([[$digest, $lifetime]], $this->store->attempts);
    }

    /** Accept zero and the largest representable Unix timestamp. */
    #[TestWith([0])]
    #[TestWith([\PHP_INT_MAX])]
    public function testRepresentableTimeBounds(int $ts): void
    {
        $this->clock->instant = $ts;
        $response = $this->middleware()->process($this->signed(timestamp: $ts), $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(86400, $this->store->attempts[0][1]);
    }

    /** Protect a future delivery through its last valid second in both stores. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFutureDeliveryCannotReturnAtTheTtlBoundary(bool $sqlite): void
    {
        $store = $sqlite ? new SqliteReplayStore($this->file, $this->clock) : new InMemoryReplayStore($this->clock);
        $policy = new WebhookConfig([self::PATH], [self::ACTIVE], toleranceSeconds: 5, replayTtlSeconds: 5);
        $guard = $this->middleware($policy, $store);
        $first = $this->signed(timestamp: self::NOW + 5);
        self::assertSame(201, $guard->process($first, $this->receiver)->getStatusCode());
        foreach ([5, 9, 10] as $delta) {
            $this->clock->instant = self::NOW + $delta;
            $this->assertDenied($guard->process($first, $this->receiver), 409);
        }
        $this->clock->instant = self::NOW + 11;
        $this->assertDenied($guard->process($first, $this->receiver), 401);
        self::assertSame(1, $this->receiver->calls);
        $fresh = $this->signed(timestamp: $this->clock->instant);
        self::assertSame(201, $guard->process($fresh, $this->receiver)->getStatusCode());
        self::assertSame(2, $this->receiver->calls);
    }

    /** Stop on a failed time source before any record attempt. */
    public function testClockUnavailable(): void
    {
        $this->clock->observe = static fn () => throw new \RuntimeException('internal clock fault');
        $this->beforeStore($this->signed(), 503);
    }
}
