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
use Milpa\Webhooks\WebhookDelivery;
use Milpa\Webhooks\WebhookRejection;
use Milpa\Webhooks\WebhookVerifier;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;

/** Fixed independent vectors include whitespace, a NUL and a non-UTF8 byte. */
final class SignatureTest extends HttpCase
{
    /** Check independent MACs over binary input with a displaced cursor and unrelated parsed data. */
    #[TestWith(['sha256', '9e3d8336a8a32d69117158b6c1f4b8bda259bdf55c51e7aeb6129647f6c1452d'])]
    #[TestWith(['sha384', '4387376b2fa5718c74d0bd1f29d2c6ab109022d5ed40e52d112904c0e588caea44657fe9626ebe683d6463cad1d9219d'])]
    #[TestWith(['sha512', '5fdb50e51d6e8b7deaa2488d40b4da60f3f2bfd1f43a298e107db6fde8532ca0f4c26e53c5e2a148fa75530e7d2e898c0f3379fee958819e2badb9c65ca2693c'])]
    public function testExternalVector(string $algorithm, string $mac): void
    {
        $config = new WebhookConfig([self::PATH], [self::ACTIVE], algorithm: $algorithm);
        $data = "{\"a\": 1}\r\n\0\xff";
        $request = new ServerRequest('POST', self::PATH, [
            self::SIGNATURE => 'v1=' . $mac,
            self::DATE => (string) self::NOW,
            self::ID => 'A!~',
        ], $data);
        $request->getBody()->seek(3);
        $verified = (new WebhookVerifier($config, $this->clock))->verify($request->withParsedBody(['a' => 2]));
        self::assertEquals(new WebhookDelivery('A!~', self::NOW, self::NOW, 0), $verified);
        self::assertSame(0, $request->getBody()->tell());
        self::assertSame($data, $request->getBody()->getContents());
        $this->beforeStore($request->withBody($this->factory->createStream(substr($data, 0, -1))), 401, $config);
    }

    /** Preserve the original request and publish only four verified fields. */
    public function testCustomHeadersAndMetadata(): void
    {
        $config = new WebhookConfig(
            [self::PATH],
            [self::ACTIVE, self::PREVIOUS],
            ['PUT'],
            'Delivery-Mac',
            'When',
            'Event',
            attributeName: 'signed',
        );
        $mac = $this->signed(key: self::PREVIOUS)->getHeaderLine(self::SIGNATURE);
        $request = new ServerRequest('PUT', self::PATH, [
            'when' => (string) self::NOW,
            'EVENT' => 'item.1',
            'Delivery-Mac' => $mac,
        ], 'content');
        $response = $this->middleware($config)->process($request, $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        $actual = $this->receiver->last->getAttribute('signed');
        self::assertInstanceOf(WebhookDelivery::class, $actual);
        self::assertSame([
            'deliveryId' => 'item.1',
            'timestamp' => self::NOW,
            'verifiedAt' => self::NOW,
            'secretIndex' => 1,
        ], get_object_vars($actual));
        self::assertSame(1, $actual->secretIndex);
        self::assertTrue((new \ReflectionClass($actual))->isReadOnly());
        self::assertNull($request->getAttribute('signed'));
        self::assertNull($this->receiver->last->getAttribute('webhook.delivery'));
    }

    /** Prefer the active key even when its signature arrives last. */
    public function testRotationPreferenceDoesNotDependOnHeaderOrder(): void
    {
        $c = new WebhookConfig([self::PATH], [self::ACTIVE, self::PREVIOUS]);
        $v = new WebhookVerifier($c, $this->clock);
        $request = $this->signed();
        $a = $request->getHeaderLine(self::SIGNATURE);
        $b = $this->signed(key: self::PREVIOUS)->getHeaderLine(self::SIGNATURE);
        $invalid = 'v1=' . str_repeat('0', 64);
        foreach ([$a . ',' . $b, $b . ', ' . $a] as $pair) {
            self::assertSame(0, $v->verify($request->withHeader(self::SIGNATURE, $pair))->secretIndex);
        }
        foreach ([$b, $invalid . ',' . $b, $b . ', ' . $invalid] as $pair) {
            self::assertSame(1, $v->verify($request->withHeader(self::SIGNATURE, $pair))->secretIndex);
        }
        $this->beforeStore($request->withHeader(self::SIGNATURE, $a . ',' . $b), 400);
        $this->beforeStore($request->withHeader(self::SIGNATURE, $b), 401);
    }

    /** Bind every metadata field and preserve the ID to body boundary. */
    public function testTamperedMessageAndRepartitionAreRejected(): void
    {
        $request = $this->signed('bc', id: 'a');
        $this->beforeStore($request->withBody($this->factory->createStream('bd')), 401);
        $this->beforeStore($request->withHeader(self::DATE, (string) (self::NOW + 1)), 401);
        $this->beforeStore($request->withHeader(self::ID, 'b'), 401);
        $this->beforeStore($request->withHeader(self::ID, 'ab')->withBody($this->factory->createStream('c')), 401);
    }

    /** Deny an incorrect MAC before any replay operation. */
    public function testBadSignatureNeverTouchesStore(): void
    {
        $this->beforeStore($this->signed(key: self::PREVIOUS), 401);
    }

    /** Expose only the public rejection category from the standalone verifier. */
    public function testVerifierRejectsWithoutExposingInputs(): void
    {
        try {
            (new WebhookVerifier(new WebhookConfig([self::PATH], [self::ACTIVE]), $this->clock))
                ->verify($this->signed(key: self::PREVIOUS));
            self::fail('Invalid authentication passed.');
        } catch (WebhookRejection $failure) {
            self::assertSame(401, $failure->getCode());
            self::assertSame('Webhook rejected.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    /** Exercise the default clock and both visible identifier boundaries. */
    public function testSystemTimeAndSuppliedDeliveryIdLimits(): void
    {
        $now = time();
        $v = new WebhookVerifier(new WebhookConfig([self::PATH], [self::ACTIVE]));
        foreach (['!', str_repeat('~', 128), '+-/:.9;=*'] as $id) {
            $delivery = $v->verify($this->signed(timestamp: $now, id: $id));
            self::assertSame($id, $delivery->deliveryId);
            self::assertGreaterThanOrEqual($now, $delivery->verifiedAt);
            self::assertSame($now, $delivery->timestamp);
        }
    }
}
