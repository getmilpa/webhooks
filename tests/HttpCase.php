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
use Milpa\Webhooks\WebhookConfig;
use Milpa\Webhooks\WebhookMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Independent sender and fixtures for the HTTP boundary. */
abstract class HttpCase extends TempCase
{
    protected const ACTIVE = '0123456789abcdef';
    protected const PREVIOUS = 'fedcba9876543210';
    protected const SIGNATURE = 'X-Webhook-Signature';
    protected const DATE = 'X-Webhook-Timestamp';
    protected const ID = 'X-Webhook-Id';
    protected const PATH = '/incoming';
    protected const NOW = 1700000000;

    protected ManualClock $clock;
    protected Receiver $receiver;
    protected WatchStore $store;
    protected Psr17Factory $factory;

    /** {@inheritDoc} */
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new ManualClock();
        $this->receiver = new Receiver();
        $this->store = new WatchStore();
        $this->factory = new Psr17Factory();
    }

    protected function middleware(?WebhookConfig $config = null, ?ReplayStoreInterface $store = null): WebhookMiddleware
    {
        return new WebhookMiddleware(
            $config ?? new WebhookConfig([self::PATH], [self::ACTIVE]),
            $store ?? $this->store,
            $this->factory,
            $this->clock,
        );
    }

    protected function signed(
        string $body = 'content',
        int $timestamp = self::NOW,
        string $id = 'item.1',
        string $key = self::ACTIVE,
        string $path = self::PATH,
    ): ServerRequestInterface {
        $input = implode("\n", ['v1', (string) $timestamp, $id, $body]);

        return new ServerRequest('POST', $path, [
            self::DATE => (string) $timestamp,
            self::ID => $id,
            self::SIGNATURE => 'v1=' . hash_hmac('sha256', $input, $key),
        ], $body);
    }

    protected function assertDenied(ResponseInterface $response, int $status): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame(['no-store'], $response->getHeader('Cache-Control'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame([], $response->getHeader('Set-Cookie'));
    }

    protected function beforeStore(ServerRequestInterface $request, int $expected, ?WebhookConfig $config = null): void
    {
        $response = $this->middleware($config)->process($request, $this->receiver);
        $this->assertDenied($response, $expected);
        self::assertSame([], $this->store->attempts);
        self::assertSame(0, $this->receiver->calls);
        self::assertDirectoryDoesNotExist($this->folder);
    }
}
