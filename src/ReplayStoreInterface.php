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

/**
 * An atomic, expiring set. All processes for the same receiver must share one store and time base.
 */
interface ReplayStoreInterface
{
    /**
     * Record a lowercase SHA-256 digest for a positive TTL in seconds.
     * Return true only on insertion. A live duplicate returns false without extending its lifetime.
     * Throw on storage failure. The caller must authenticate before invoking this method.
     */
    public function record(string $key, int $ttlSeconds): bool;
}
