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
 * A verification failure with a public HTTP status and no input or key material in the message.
 */
final class WebhookRejection extends \RuntimeException
{
    /** Report malformed input (400), an oversized request (413) or failed authentication (401). */
    public function __construct(int $status)
    {
        parent::__construct('Webhook rejected.', $status);
    }
}
