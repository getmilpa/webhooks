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

use Milpa\Webhooks\InMemoryReplayStore;
use Milpa\Webhooks\SqliteReplayStore;
use Milpa\Webhooks\SystemClock;
use Milpa\Webhooks\WebhookConfig;
use Milpa\Webhooks\WebhookMiddleware;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Wrap a PSR-15 handler. Share the returned handler or use a private absolute SQLite path.
 * The explicit ':memory:' setting limits replay detection to this one instance.
 */
return static function (
    RequestHandlerInterface $handler,
    WebhookConfig $config,
    ResponseFactoryInterface $responses,
    string $storage,
    ClockInterface $clock = new SystemClock(),
): RequestHandlerInterface {
    $store = $storage === ':memory:'
        ? new InMemoryReplayStore($clock)
        : new SqliteReplayStore($storage, $clock);

    return new class (new WebhookMiddleware($config, $store, $responses, $clock), $handler) implements RequestHandlerInterface {
        /** Keep the same middleware and replay store across calls. */
        public function __construct(
            private readonly WebhookMiddleware $middleware,
            private readonly RequestHandlerInterface $next,
        ) {
        }

        /** {@inheritDoc} */
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return $this->middleware->process($request, $this->next);
        }
    };
};
