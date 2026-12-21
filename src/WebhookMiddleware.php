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
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Authenticate exact targets before recording a replay key or invoking the application. */
final readonly class WebhookMiddleware implements MiddlewareInterface
{
    private WebhookVerifier $verifier;

    /** Supply a shared store and mount this middleware before body parsing. */
    public function __construct(
        private WebhookConfig $config,
        private ReplayStoreInterface $store,
        private ResponseFactoryInterface $responses,
        ClockInterface $clock = new SystemClock(),
    ) {
        $this->verifier = new WebhookVerifier($config, $clock);
    }

    /** {@inheritDoc} */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!$this->config->matches($request->getMethod(), $path)) {
            return $handler->handle($request);
        }

        try {
            $delivery = $this->verifier->verify($request);
        } catch (WebhookRejection $failure) {
            return $this->deny($failure->getCode());
        } catch (\Throwable) {
            return $this->deny(503);
        }

        try {
            $first = $this->record($path, $delivery);
        } catch (\Throwable) {
            return $this->deny(503);
        }
        if (!$first) {
            return $this->deny(409);
        }

        return $handler->handle($request->withAttribute($this->config->attributeName, $delivery));
    }

    /** Scope the digest to the endpoint, independently of key rotation and request variants. */
    private function record(string $path, WebhookDelivery $delivery): bool
    {
        $key = hash('sha256', "milpa.webhooks.v1\n" . $this->config->scope . "\n" . $path . "\n" . $delivery->deliveryId);
        // A future-dated delivery stays valid through the last second of its symmetric window.
        $remaining = $delivery->timestamp - $delivery->verifiedAt + $this->config->toleranceSeconds + 1;
        $ttl = max($this->config->replayTtlSeconds, $remaining);

        return $this->store->record($key, $ttl);
    }

    /** Emit only a status and a cache prohibition. */
    private function deny(int $status): ResponseInterface
    {
        return $this->responses->createResponse($status)->withHeader('Cache-Control', 'no-store');
    }
}
