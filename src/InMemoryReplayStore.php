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

/** Process-local replay detection for the lifetime of this instance. */
final class InMemoryReplayStore implements ReplayStoreInterface
{
    /** @var array<string, int> Absolute expiry per digest. */
    private array $expires = [];

    /** Use the receiver's clock for insertion and eviction. */
    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
    }

    /** {@inheritDoc} */
    public function record(string $key, int $ttlSeconds): bool
    {
        ReplayWindow::validate($key, $ttlSeconds);
        [$now, $expires] = ReplayWindow::interval($this->clock, $ttlSeconds);
        foreach ($this->expires as $digest => $end) {
            if ($end <= $now) {
                unset($this->expires[$digest]);
            }
        }
        if (isset($this->expires[$key])) {
            return false;
        }
        $this->expires[$key] = $expires;

        return true;
    }
}
