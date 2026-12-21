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
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\StreamInterface;

/** Verify body handling before persistence, independently of Content-Length and parsed data. */
final class BodyTest extends HttpCase
{
    private function readable(): StreamInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('isSeekable')->willReturn(true);

        return $stream;
    }

    /** Read from offset zero and leave the complete stream available to the receiver. */
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([8192])]
    #[TestWith([8193])]
    #[TestWith([262144])]
    public function testEntireStreamRewoundForHandler(int $size): void
    {
        $body = str_repeat("\x80", $size);
        $request = $this->signed($body)->withParsedBody(['other' => true]);
        $request->getBody()->seek($size);
        $response = $this->middleware()->process($request, $this->receiver);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(0, $this->receiver->last->getBody()->tell());
        self::assertSame($body, $this->receiver->last->getBody()->getContents());
        self::assertSame(1, $this->receiver->calls);
    }

    /** Allow short reads and an empty final read that reaches EOF. */
    public function testShortReadsAndEmptyReadAtEnd(): void
    {
        $stream = $this->readable();
        $stream->expects(self::exactly(2))->method('rewind');
        $stream->expects(self::exactly(3))->method('read')->willReturn('x', 'y', '');
        $stream->method('eof')->willReturn(false, false, true);
        $request = $this->signed('xy')->withBody($stream);
        self::assertSame(201, $this->middleware()->process($request, $this->receiver)->getStatusCode());
    }

    /** Use the byte budget even with misleading length metadata and stale time. */
    public function testOversizeWinsBeforeSignature(): void
    {
        $stream = $this->readable();
        $stream->expects(self::exactly(2))->method('rewind');
        $stream->expects(self::once())->method('read')->with(9)->willReturn(str_repeat('x', 9));
        $stream->method('eof')->willReturn(false);
        $request = $this->signed('ignored', timestamp: 0)->withBody($stream)->withHeader('Content-Length', '1');
        $this->beforeStore($request, 413, new WebhookConfig([self::PATH], [self::ACTIVE], maxBodyBytes: 8));
    }

    /** Leave the stream rewound after rejecting the first excessive byte. */
    public function testOneByteOverDefault(): void
    {
        $request = $this->signed(str_repeat('x', 262145));
        $this->beforeStore($request, 413);
        self::assertSame(0, $request->getBody()->tell());
    }

    /** Do not attempt to read an unreadable or unseekable stream. */
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testIneligibleStream(bool $seekable, bool $readable): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn($seekable);
        $stream->method('isReadable')->willReturn($readable);
        $stream->expects(self::never())->method('read');
        $this->beforeStore($this->signed()->withBody($stream), 400);
    }

    /** Refuse stalled, broken and oversized reads and failed cursor restoration. */
    #[TestWith(['stall'])]
    #[TestWith(['exception'])]
    #[TestWith(['overread'])]
    #[TestWith(['rewind'])]
    public function testFailedReadsStillAttemptRewind(string $failure): void
    {
        $stream = $this->readable();
        $stream->method('eof')->willReturn($failure === 'rewind');
        $rewinds = 0;
        $stream->method('rewind')->willReturnCallback(static function () use (&$rewinds, $failure): void {
            if (++$rewinds === 2 && $failure === 'rewind') {
                throw new \RuntimeException('cannot rewind');
            }
        });
        $stream->expects(self::once())->method('read')->willReturnCallback(
            static fn (int $length): string => match ($failure) {
                'exception' => throw new \RuntimeException('cannot read'),
                'overread' => str_repeat('x', $length + 1),
                'rewind' => 'content',
                default => '',
            },
        );
        $this->beforeStore($this->signed()->withBody($stream), 400);
        self::assertSame(2, $rewinds);
    }
}
