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
 * Supply the system time when no shared test or application clock was provided.
 *
 * @internal
 */
final class SystemClock implements ClockInterface
{
    /** {@inheritDoc} */
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
