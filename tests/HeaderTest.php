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
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ServerRequestInterface;

/** Present raw values, including inputs a particular HTTP transport might normally trim. */
final class HeaderTest extends HttpCase
{
    /** @param list<string> $values */
    private function invalid(string $field, array $values): void
    {
        $base = $this->signed();
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getUri')->willReturn($base->getUri());
        $request->method('getHeader')->willReturnCallback(
            static fn (string $name): array => $name === $field ? $values : $base->getHeader($name),
        );
        $request->expects(self::never())->method('getBody');
        $this->beforeStore($request, 400, new WebhookConfig([self::PATH], [self::ACTIVE, self::PREVIOUS]));
    }

    /** Reject absent and duplicated fields even when their contents agree. */
    #[TestWith([self::SIGNATURE])]
    #[TestWith([self::DATE])]
    #[TestWith([self::ID])]
    public function testMissingOrRepeated(string $field): void
    {
        $this->invalid($field, []);
        $v = $this->signed()->getHeaderLine($field);
        $this->invalid($field, [$v, $v]);
    }

    /**
     * Provide raw timestamp and identifier syntax failures by field.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function fields(): iterable
    {
        $times = ['', '+1', '-0', '-1', '01', '1e3', '12.0', '1 ', ' 1', "1700000000\n", '9223372036854775808', '1700000000,1700000000'];
        $ids = ['', 'item 1', 'item.1,2', "item.1\r\n", "item.1\x00", "item.1\t", "item.1\x7f", "item.1\x80", 'ñ'];
        foreach ([self::DATE => $times, self::ID => $ids] as $field => $values) {
            foreach ($values as $i => $value) {
                yield $field . '-' . $i => [$field, $value];
            }
        }
    }

    /** Enforce the wire grammar before the request body is fetched. */
    #[DataProvider('fields')]
    public function testNonCanonicalFields(string $name, string $value): void
    {
        $this->invalid($name, [$value]);
    }

    /** Reject the first identifier length over the bound. */
    public function testOverlongIdentifier(): void
    {
        $this->invalid(self::ID, [str_repeat('a', 129)]);
    }

    /** Check signature token lengths, separators, versions, case and list cardinality. */
    public function testBadListOrToken(): void
    {
        $valid = $this->signed()->getHeaderLine(self::SIGNATURE);
        $other = 'v1=' . str_repeat('a', 64);
        foreach ([
            '', 'a,b,c', 'v1=', ' ' . $valid, $valid . ' ', $valid . "\r\n", substr($valid, 1),
            'v2=' . substr($valid, 3), strtoupper($valid), 'v1=' . strtoupper(substr($valid, 3)),
            'v1=' . str_repeat('z', 64), 'v1=' . str_repeat('b', 96), $valid . '0',
            substr($valid, 0, -1), $valid . ',', ',' . $valid, $valid . ',' . $valid,
            $valid . ',junk', $valid . ",\t" . $other, $valid . ',  ' . $other,
            $valid . ' ,' . $other, $valid . ',' . $other . ',' . $valid,
        ] as $bad) {
            $this->invalid(self::SIGNATURE, [$bad]);
        }
    }
}
