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
 * Immutable metadata attached after verification. Times are Unix seconds. Key numbering starts at zero.
 */
final readonly class WebhookDelivery
{
    /** Carry the original delivery ID, signed timestamp, observed time and matching key index. */
    public function __construct(
        public string $deliveryId,
        public int $timestamp,
        public int $verifiedAt,
        public int $secretIndex,
    ) {
    }
}
