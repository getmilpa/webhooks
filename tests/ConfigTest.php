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

use Milpa\Webhooks\WebhookConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Invalid policy is a startup failure. */
final class ConfigTest extends TestCase
{
    private const KEY = '0123456789abcdef';

    /**
     * Vary one configuration dimension per case and name the coupled lifetime constraints.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function policies(): iterable
    {
        $invalid = [
            'paths' => [[], [''], ['relative'], ['/foo?x=1'], ['/foo%xy'], [1 => '/foo']],
            'methods' => [[], ['GET'], ['TRACE'], ['HEAD'], ['POST', 'OPTIONS'], ['post']],
            'secrets' => [[], [''], [self::KEY, ''], [self::KEY, '0123456789abcde'], [self::KEY, self::KEY], [null]],
            'algorithm' => ['sha1', 'SHA256', 'md5'],
            'timestampHeader' => ['', 'X-Custom:'],
            'signatureHeader' => ["X-End\r\n"],
            'idHeader' => ['Host', 'x-webhook-signature'],
            'maxBodyBytes' => [0, 16777217],
            'toleranceSeconds' => [0],
            'replayTtlSeconds' => [0, 31536001],
            'attributeName' => [''],
            'scope' => ["bad\nscope"],
        ];
        foreach ($invalid as $option => $values) {
            foreach ($values as $i => $value) {
                yield $option . '-' . $i => [[$option => $value]];
            }
        }
        yield 'duplicated field' => [['idHeader' => 'X-A', 'timestampHeader' => 'x-A']];
        yield 'large tolerance' => [['toleranceSeconds' => 86401, 'replayTtlSeconds' => 86401]];
        yield 'short ttl' => [['toleranceSeconds' => 300, 'replayTtlSeconds' => 299]];
    }

    /**
     * No malformed policy can enable a partial or optional verification mode.
     *
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('policies')]
    public function testInvalidPolicy(array $overrides): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WebhookConfig(...($overrides + ['paths' => ['/'], 'secrets' => [self::KEY]]));
    }

    /** Refuse an oversized rotation set before any delivery arrives. */
    public function testExcessKeys(): void
    {
        $keys = array_map(static fn (int $n) => self::KEY . $n, range(1, 9));
        $this->expectException(\InvalidArgumentException::class);
        new WebhookConfig(['/'], $keys);
    }

    /** Reject an individual signing key beyond the byte limit. */
    public function testExcessBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WebhookConfig(['/'], [str_repeat('a', 4097)]);
    }

    /** Prove that reference elements cannot mutate a validated configuration. */
    public function testExternalReferencesCannotReplaceAKeyOrPath(): void
    {
        $key = self::KEY;
        $path = '/target';
        $config = new WebhookConfig([&$path], [&$key]);
        $key = '';
        $path = '/other';
        self::assertTrue($config->matches('POST', '/target'));
        self::assertFalse($config->matches('POST', '/other'));
        self::assertSame([0], $config->matchingKeys('x', [hash_hmac('sha256', 'x', self::KEY)]));
        self::assertSame([], $config->matchingKeys('x', [hash_hmac('sha256', 'x', '')]));
    }

    /** Exercise inclusive size, duration and encoded path limits. */
    public function testPolicyBoundaries(): void
    {
        $c = new WebhookConfig(
            ['/', '/x%20y', '/:~+'],
            [str_repeat("\0", 4096)],
            ['POST', 'PUT', 'PATCH', 'DELETE'],
            toleranceSeconds: 86400,
            replayTtlSeconds: 31536000,
            maxBodyBytes: 16777216,
        );
        self::assertTrue($c->matches('DELETE', '/:~+'));
        self::assertTrue($c->matches('PATCH', '/x%20y'));
        self::assertFalse($c->matches('POST', '/x y'));
    }

    /** Prevent accidental key disclosure through diagnostics or serialization. */
    public function testSecretsAreNotSerializedOrDumped(): void
    {
        $c = new WebhookConfig(['/'], [self::KEY]);
        self::assertStringNotContainsString(self::KEY, print_r($c, true));
        self::assertStringNotContainsString(self::KEY, json_encode($c, \JSON_THROW_ON_ERROR));
        $this->expectException(\Exception::class);
        serialize($c);
    }
}
