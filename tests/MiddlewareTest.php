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

use Milpa\Webhooks\InMemoryReplayStore;
use Milpa\Webhooks\SqliteReplayStore;
use Milpa\Webhooks\WebhookConfig;
use Milpa\Webhooks\WebhookDelivery;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ServerRequestInterface;

/** Exercise route selection, the authorization boundary and downstream failures. */
final class MiddlewareTest extends HttpCase
{
    /** Pass through the original request without inspecting signed fields or data. */
    #[TestWith(['GET', '/ping'])]
    #[TestWith(['GET', '/'])]
    #[TestWith(['GET', self::PATH])]
    #[TestWith(['PUT', self::PATH])]
    #[TestWith(['POST', '/incoming/'])]
    #[TestWith(['POST', '/incom%69ng'])]
    public function testUntouchedRequest(string $method, string $path): void
    {
        $req = $this->createMock(ServerRequestInterface::class);
        $req->method('getMethod')->willReturn($method);
        $req->method('getUri')->willReturn($this->factory->createUri($path));
        $req->expects(self::never())->method('getHeader');
        $req->expects(self::never())->method('getBody');
        $this->clock->observe = static fn () => throw new \LogicException('clock read');
        $response = $this->middleware()->process($req, $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame($req, $this->receiver->last);
        self::assertSame([], $this->store->attempts);
        self::assertSame([], $response->getHeader('Set-Cookie'));
        self::assertSame(1, $this->receiver->calls);
    }

    /** Check the untouched connection and absent parent directory on an unrelated route. */
    public function testPingNeverOpensSqlite(): void
    {
        $sqlite = new SqliteReplayStore($this->file);
        self::assertDirectoryDoesNotExist($this->folder);
        $response = $this->middleware(store: $sqlite)->process(new ServerRequest('GET', '/ping'), $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        self::assertDirectoryDoesNotExist($this->folder);
        self::assertNull((new \ReflectionProperty($sqlite, 'pdo'))->getValue($sqlite));
    }

    /** A bad MAC can neither claim an ID nor disclose an existing reservation. */
    public function testOnlyAuthenticatedDeliveriesCanReserveAnId(): void
    {
        $guard = $this->middleware(store: new SqliteReplayStore($this->file, $this->clock));
        $invalid = $this->signed(key: self::PREVIOUS);
        $this->assertDenied($guard->process($invalid, $this->receiver), 401);
        self::assertDirectoryDoesNotExist($this->folder);
        $request = $this->signed()->withAttribute('webhook.delivery', 'untrusted');
        $response = $guard->process($request, $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('accepted', (string) $response->getBody());
        self::assertInstanceOf(WebhookDelivery::class, $this->receiver->last->getAttribute('webhook.delivery'));
        $this->assertDenied($guard->process($invalid, $this->receiver), 401);
        $this->assertDenied($guard->process($request, $this->receiver), 409);
        self::assertSame(1, $this->receiver->calls);
    }

    /** Deny without calling the receiver or publishing the storage error. */
    public function testStoreFailure(): void
    {
        $this->store->fail = true;
        $this->assertDenied($this->middleware()->process($this->signed(), $this->receiver), 503);
        self::assertCount(1, $this->store->attempts);
        self::assertSame(0, $this->receiver->calls);
    }

    /** Propagate an application exception and retain the original delivery ID. */
    public function testHandlerFailureDoesNotReleaseTheClaim(): void
    {
        $guard = $this->middleware(store: new InMemoryReplayStore($this->clock));
        $this->receiver->fail = true;
        try {
            $guard->process($this->signed(), $this->receiver);
            self::fail('Handler exception was swallowed.');
        } catch (\DomainException $failure) {
            self::assertSame('receiver failed', $failure->getMessage());
        }
        $this->assertDenied($guard->process($this->signed(), $this->receiver), 409);
        self::assertSame(1, $this->receiver->calls);
    }

    /** Separate scopes and paths while retaining the same ID across signed variants. */
    public function testScopeAndEndpointIsolationInOneDatabase(): void
    {
        $paths = [self::PATH, '/different'];
        $target = $this->signed();
        foreach (['one', 'two'] as $scope) {
            $policy = new WebhookConfig($paths, [self::ACTIVE, self::PREVIOUS], ['POST', 'PUT'], scope: $scope);
            $guard = $this->middleware($policy, new SqliteReplayStore($this->file, $this->clock));
            self::assertSame(201, $guard->process($target, $this->receiver)->getStatusCode());
            $other = $this->signed(path: '/different');
            self::assertSame(201, $guard->process($other, $this->receiver)->getStatusCode());
            $this->assertDenied($guard->process($other, $this->receiver), 409);
            $retry = $this->signed('changed', self::NOW + 1, key: self::PREVIOUS, path: self::PATH . '?q=1');
            $this->assertDenied($guard->process($retry->withMethod('PUT'), $this->receiver), 409);
        }
        self::assertSame(4, $this->receiver->calls);
        $db = new \PDO('sqlite:' . $this->file);
        $select = $db->query('SELECT digest FROM webhook_replays');
        self::assertInstanceOf(\PDOStatement::class, $select);
        $hex = $select->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(4, array_unique($hex));
        foreach ($hex as $digest) {
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $digest);
        }
    }

    /** Exercise the handler factory with shared memory and a persistent file. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOptionalHandler(bool $sqlite): void
    {
        $factory = require __DIR__ . '/../config/handler.php';
        $config = new WebhookConfig([self::PATH], [self::ACTIVE]);
        $handler = $factory($this->receiver, $config, $this->factory, $sqlite ? $this->file : ':memory:', $this->clock);
        self::assertDirectoryDoesNotExist($this->folder);
        self::assertSame(201, $handler->handle($this->signed())->getStatusCode());
        $this->assertDenied($handler->handle($this->signed()), 409);
        self::assertSame(1, $this->receiver->calls);
        self::assertSame($sqlite, is_file($this->file));
    }
}
