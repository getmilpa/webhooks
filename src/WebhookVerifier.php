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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Authenticate one message without claiming it. Use WebhookMiddleware for route and replay enforcement.
 */
final readonly class WebhookVerifier
{
    /** Use the same time source as the replay store. */
    public function __construct(
        private WebhookConfig $config,
        private ClockInterface $clock = new SystemClock(),
    ) {
    }

    /**
     * Read the three fields first, then the exact bytes, then check freshness and authenticity.
     *
     * @throws WebhookRejection For malformed, oversized, expired or incorrectly signed deliveries.
     */
    public function verify(ServerRequestInterface $request): WebhookDelivery
    {
        try {
            $timestamp = $this->timestamp($this->field($request, $this->config->timestampHeader));
            $id = $this->field($request, $this->config->idHeader);
            if (!preg_match('/\A[\x21-\x2b\x2d-\x7e]{1,128}\z/', $id)) {
                throw new \UnexpectedValueException();
            }
            $signatures = $this->signatures($this->field($request, $this->config->signatureHeader));
            $body = $this->body($request->getBody());
        } catch (\Throwable) {
            throw new WebhookRejection(400);
        }
        if (\strlen($body) > $this->config->maxBodyBytes) {
            throw new WebhookRejection(413);
        }
        $now = $this->clock->now()->getTimestamp();
        if (abs($now - $timestamp) > $this->config->toleranceSeconds) {
            throw new WebhookRejection(401);
        }
        $keys = $this->config->matchingKeys("v1\n" . $timestamp . "\n" . $id . "\n" . $body, $signatures);
        $preferred = null;
        foreach ($keys as $index) {
            if ($preferred === null || $index < $preferred->secretIndex) {
                $preferred = new WebhookDelivery($id, $timestamp, $now, $index);
            }
        }

        return $preferred ?? throw new WebhookRejection(401);
    }

    /** Preserve the cardinality of each field. Joining duplicate values would hide repeated headers. */
    private function field(ServerRequestInterface $request, string $name): string
    {
        $values = $request->getHeader($name);
        if (\count($values) !== 1 || !isset($values[0])) {
            throw new \UnexpectedValueException();
        }

        return $values[0];
    }

    /** Require a round trip through the native integer, including its upper limit. */
    private function timestamp(string $text): int
    {
        $value = (int) $text;
        if ($value < 0 || (string) $value !== $text) {
            throw new \UnexpectedValueException();
        }

        return $value;
    }

    /**
     * One version marker per digest. One optional ASCII space may follow a comma.
     *
     * @return list<string>
     */
    private function signatures(string $value): array
    {
        $length = \strlen(hash($this->config->algorithm, ''));
        $count = $this->config->keyCount;
        if (\strlen($value) > ($length + 5) * $count - 2) {
            throw new \UnexpectedValueException();
        }
        $tokens = explode(',', $value);
        if (\count($tokens) > $count) {
            throw new \UnexpectedValueException();
        }
        $hex = [];
        foreach ($tokens as $position => $token) {
            $space = $position === 0 ? '' : ' ?';
            if (!preg_match('/\A' . $space . 'v1=([0-9a-f]{' . $length . '})\z/', $token, $m)
                || \in_array($m[1], $hex, true)) {
                throw new \UnexpectedValueException();
            }
            $hex[] = $m[1];
        }

        return $hex;
    }

    /** Read at most one byte past the limit. Restore the stream even when a read fails. */
    private function body(StreamInterface $stream): string
    {
        if (!$stream->isSeekable() || !$stream->isReadable()) {
            throw new \UnexpectedValueException();
        }
        $body = '';
        $left = $this->config->maxBodyBytes + 1;
        try {
            $stream->rewind();
            while ($left > 0) {
                $limit = min(8192, $left);
                $part = $stream->read($limit);
                if ($part === '' && $stream->eof()) {
                    break;
                }
                if ($part === '' || \strlen($part) > $limit) {
                    throw new \UnexpectedValueException();
                }
                $body .= $part;
                $left -= \strlen($part);
                if ($stream->eof()) {
                    break;
                }
            }
        } finally {
            $stream->rewind();
        }

        return $body;
    }
}
