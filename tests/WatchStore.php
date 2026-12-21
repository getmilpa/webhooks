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

use Milpa\Webhooks\ReplayStoreInterface;

/** Count even unsuccessful storage attempts. */
final class WatchStore implements ReplayStoreInterface
{
    /** @var list<array{string, int}> */
    public array $attempts = [];
    public bool $fail = false;

    /** {@inheritDoc} */
    public function record(string $key, int $ttlSeconds): bool
    {
        $this->attempts[] = [$key, $ttlSeconds];
        if ($this->fail) {
            throw new \RuntimeException('internal storage failure');
        }

        return true;
    }
}
