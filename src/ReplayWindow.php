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

namespace Milpa\Webhooks;

use Psr\Clock\ClockInterface;

/**
 * Shared key and expiry rules for both storage engines.
 *
 * @internal
 */
final class ReplayWindow
{
    /** Reject invalid arguments before allocating any resources. */
    public static function validate(string $key, int $ttlSeconds): void
    {
        if ($ttlSeconds < 1 || !preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new \InvalidArgumentException('Expected a SHA-256 digest and positive lifetime.');
        }
    }

    /**
     * Sample once inside the critical section. Refuse an unrepresentable expiration.
     *
     * @return array{int, int}
     */
    public static function interval(ClockInterface $clock, int $ttlSeconds): array
    {
        $now = $clock->now()->getTimestamp();
        if ($now > \PHP_INT_MAX - $ttlSeconds) {
            throw new \OverflowException('Expiration exceeds the clock range.');
        }

        return [$now, $now + $ttlSeconds];
    }
}
