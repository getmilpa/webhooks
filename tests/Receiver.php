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

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Count actual calls and retain the precise object supplied to the application. */
final class Receiver implements RequestHandlerInterface
{
    public int $calls = 0;
    public ServerRequestInterface $last;
    public bool $fail = false;

    /** {@inheritDoc} */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;
        $this->last = $request;
        if ($this->fail) {
            throw new \DomainException('receiver failed');
        }

        return new Response(201, ['X-Effect' => (string) $this->calls], 'accepted');
    }
}
