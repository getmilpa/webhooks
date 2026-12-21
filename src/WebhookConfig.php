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

/**
 * Exact targets, one signing policy and one trusted replay scope. Use independent keys per receiver.
 */
final readonly class WebhookConfig
{
    /** @var list<string> Encoded URI paths as seen by the router. */
    private array $paths;

    /** @var list<string> Uppercase methods as received in the request. */
    private array $methods;

    /** Hide the key ring from diagnostics and prevent ordinary object serialization. */
    private \SensitiveParameterValue $keys;

    /** Number of signature tokens permitted in the single signature field. */
    public int $keyCount;

    /**
     * Supply the active secret first, followed by any keys still in rotation.
     *
     * @param list<string> $paths
     * @param list<string> $secrets
     * @param list<string> $methods
     */
    public function __construct(
        array $paths,
        #[\SensitiveParameter]
        array $secrets,
        array $methods = ['POST'],
        public string $signatureHeader = 'X-Webhook-Signature',
        public string $timestampHeader = 'X-Webhook-Timestamp',
        public string $idHeader = 'X-Webhook-Id',
        public string $algorithm = 'sha256',
        public int $toleranceSeconds = 300,
        public int $replayTtlSeconds = 86400,
        public int $maxBodyBytes = 262144,
        public string $attributeName = 'webhook.delivery',
        public string $scope = 'default',
    ) {
        $this->paths = self::strings($paths, '~\A/(?:[a-zA-Z0-9._!$&\'()*+,;=:@/\~-]|%[\da-fA-F]{2})*\z~');
        $this->methods = self::strings($methods, '/\A(?:POST|PUT|PATCH|DELETE)\z/');
        $this->keyCount = \count($secrets);
        if ($this->keyCount > 8 || !\in_array($algorithm, ['sha256', 'sha384', 'sha512'], true)) {
            throw new \InvalidArgumentException('Unsupported signing policy.');
        }
        $this->keys = new \SensitiveParameterValue(self::strings($secrets, '/\A.{16,4096}\z/s'));
        $this->validateHeaders();
        $this->validateLimits();
    }

    /** Match the method and path without normalizing them or inspecting the request body. */
    public function matches(string $method, string $path): bool
    {
        return \in_array($path, $this->paths, true) && \in_array($method, $this->methods, true);
    }

    /**
     * Compute each MAC once, then compare every key with every token in sender order.
     *
     * @internal
     *
     * @param list<string> $signatures
     *
     * @return list<int> Matching key indexes in signature order.
     */
    public function matchingKeys(string $message, array $signatures): array
    {
        $expected = [];
        foreach ($this->keys->getValue() as $key) {
            $expected[] = hash_hmac($this->algorithm, $message, $key);
        }
        $matches = [];
        foreach ($signatures as $signature) {
            foreach ($expected as $index => $mac) {
                if (hash_equals($mac, $signature)) {
                    $matches[] = $index;
                }
            }
        }

        return $matches;
    }

    /**
     * Copy each scalar by value so external references cannot change a validated list.
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private static function strings(#[\SensitiveParameter] array $values, string $rule): array
    {
        if (!$values || !array_is_list($values)) {
            throw new \InvalidArgumentException('Expected a non-empty list.');
        }
        $copy = [];
        foreach ($values as $value) {
            if (!\is_string($value) || preg_match($rule, $value) !== 1 || \in_array($value, $copy, true)) {
                throw new \InvalidArgumentException('Invalid or duplicate policy entry.');
            }
            $copy[] = $value;
        }

        return $copy;
    }

    /** Accept distinct field names and keep signing metadata separate from transport fields. */
    private function validateHeaders(): void
    {
        $reserved = ['authorization', 'proxy-authorization', 'content-length', 'cookie', 'host', 'connection', 'transfer-encoding'];
        foreach ([$this->signatureHeader, $this->timestampHeader, $this->idHeader] as $field) {
            $name = strtolower($field);
            if (!preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $name) || \in_array($name, $reserved, true)) {
                throw new \InvalidArgumentException('Invalid or conflicting webhook field.');
            }
            $reserved[] = $name;
        }
    }

    /** Bound memory, replay retention and the two caller-defined identifiers. */
    private function validateLimits(): void
    {
        if ($this->toleranceSeconds < 1 || $this->toleranceSeconds > 86400
            || $this->replayTtlSeconds < $this->toleranceSeconds || $this->replayTtlSeconds > 31536000
            || $this->maxBodyBytes < 1 || $this->maxBodyBytes > 16777216) {
            throw new \InvalidArgumentException('Invalid webhook limits.');
        }
        foreach ([$this->attributeName, $this->scope] as $value) {
            if (!preg_match('/\A[\x21-\x7e]{1,128}\z/', $value)) {
                throw new \InvalidArgumentException('Invalid attribute name or scope.');
            }
        }
    }
}
