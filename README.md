<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Webhooks

Verify incoming HTTP deliveries before your PSR-15 handler runs. The middleware
checks the original bytes, accepts overlapping signing keys during rotation and
records each authenticated delivery ID once within its retention period.

## Install and mount

```sh
composer require milpa/webhooks
```

Use PHP 8.3 or later. Supply your PSR-7 request, PSR-17 response factory and
PSR-15 handler. SQLite requires `ext-pdo_sqlite`. Composer autoloads the library.
Omit it from plugin requirements.

```php
use Milpa\Webhooks\SqliteReplayStore;
use Milpa\Webhooks\WebhookConfig;
use Milpa\Webhooks\WebhookMiddleware;

$config = new WebhookConfig(
    paths: [$path],
    secrets: [$active, $previous],
    scope: $receiver,
);
$store = new SqliteReplayStore($absoluteFile);
$middleware = new WebhookMiddleware($config, $store, $responses);
$response = $middleware->process($request, $handler);
```

Load the keys from trusted secret storage. Use one to eight distinct high-entropy
keys of 16 to 4,096 bytes each. Put the active key first. During rotation, keep
the previous key only while needed. For one key, pass `secrets: [$active]`.
Missing or invalid configuration throws `InvalidArgumentException`.

- Mount before parsing, decoding or rewriting the body. Use a transport that
  preserves duplicate header values separately and a readable, seekable stream.
- Choose the same exact encoded path and method as the router. Only POST is
  selected by default. PUT, PATCH and DELETE can be selected explicitly.
  Unselected requests pass through untouched. Exclude alternate routes and
  method overrides that could reach the same handler without verification.
- Use **independent keys for different destinations or senders**. The signing
  format covers only the three fields below. It omits host, path, method, query
  string and all other headers. A shared key grants the same signing authority
  everywhere it is accepted. Use trusted receiver configuration for `scope`.
- Inside the handler, read `$request->getAttribute('webhook.delivery')`. The
  immutable `WebhookDelivery` contains `deliveryId`, `timestamp`, `verifiedAt`
  (both times in Unix seconds) and zero-based `secretIndex`. The body starts at
  offset zero. Validate the event and its authority before changing state.

The optional factory in `config/handler.php` returns a wrapped handler. Call the
returned closure with `($handler, $config, $responses, $absoluteFile)`. A literal
`':memory:'` selects an in-process store. Keep the returned instance across
requests. For a custom PSR-20 clock, pass the same clock to the middleware and
store, or supply it as the fifth argument to the factory.

## Exact wire format

Each configurable field must appear once. Header names are case insensitive.
A transport that has already merged repeated fields can lose this distinction.

| Default field | Accepted value |
| --- | --- |
| `X-Webhook-Timestamp` | `0` or a positive ASCII decimal integer without leading zeroes, at most `PHP_INT_MAX`. |
| `X-Webhook-Id` | 1 to 128 bytes in `0x21..0x7e` excluding the comma. Use a unique ID per delivery. |
| `X-Webhook-Signature` | `v1=` followed by exactly 64, 96 or 128 lowercase hexadecimal digits for `sha256`, `sha384` or `sha512` respectively. |

A single signature suffices during rotation. To send more, separate distinct
tokens in the same field with a comma and optionally one ASCII space after it.
The maximum token count equals the configured key count. Every token must parse.
Every key is compared with every token using `hash_equals`. At least one must
match. The lowest matching key index wins, regardless of token order.

The sender uses the following PHP for the default algorithm. `$rawBody` is the
exact byte string that will be sent. The three separators are single LF bytes.
The ID and timestamp cannot contain LF. No trailing delimiter is added.

```php
$message = "v1\n" . $timestamp . "\n" . $deliveryId . "\n" . $rawBody;
$signature = 'v1=' . hash_hmac('sha256', $message, $active);
```

For an interoperability check, use the public test key `0123456789abcdef`,
timestamp `1700000000`, ID `A!~` and body bytes `7b2261223a20317d0d0a00ff`.
The expected token is
`v1=9e3d8336a8a32d69117158b6c1f4b8bda259bdf55c51e7aeb6129647f6c1452d`.
Use a fixed clock for this vector. Never use the fixture key in production.

## Limits and outcomes

| Setting | Default | Accepted range |
| --- | --- | --- |
| `toleranceSeconds` | 300 | 1 to 86,400 |
| `replayTtlSeconds` | 86,400 | At least the tolerance and at most 31,536,000 |
| `maxBodyBytes` | 262,144 | 1 to 16,777,216 |
| `scope` | `default` | 1 to 128 visible ASCII bytes without spaces |
| `attributeName` | `webhook.delivery` | 1 to 128 visible ASCII bytes without spaces |

Configure `signatureHeader`, `timestampHeader` and `idHeader` with distinct
names. They start with an ASCII letter and may include digits, underscores
and hyphens, up to 63 characters. Reserved transport fields are rejected.
Choose `algorithm` from the three names above. The default is `sha256`.

| First failed check | HTTP response | Store access |
| --- | ---: | --- |
| Missing, repeated or malformed fields | 400 | None |
| Stream cannot be read and rewound | 400 | None |
| More than the configured byte limit | 413 | None |
| Invalid signature or timestamp outside the inclusive window | 401 | None |
| Verification clock unavailable | 503 | None |
| Delivery already recorded | 409 | Atomic duplicate check |
| Store unavailable | 503 | Attempted |

Denials have an empty body and `Cache-Control: no-store`. The middleware reads at
most one byte past the limit. The clock window is symmetric. A future timestamp
can remain valid beyond the configured TTL. Retention is therefore the greater
of the TTL and `timestamp - verifiedAt + toleranceSeconds + 1`. The extra second
covers the inclusive endpoint. Keep worker clocks synchronized.

## Storage and recovery

`ReplayStoreInterface::record($key, $ttlSeconds)` receives a lowercase SHA-256
digest of `"milpa.webhooks.v1\n" . $scope . "\n" . $path . "\n" . $deliveryId`.
It atomically removes expired entries and inserts the digest if absent. A live
duplicate returns false without extending the deadline. Failures throw.
The key stays stable across key rotation, changed payloads and query strings.

`SqliteReplayStore` opens lazily in a trusted directory on one host. Workers
must share the file and table. The default table is `webhook_replays` and
`busyTimeoutMs` defaults to 3,000 (range 0 to 60,000). The write transaction
starts with `BEGIN IMMEDIATE` before reading the clock and ends before calling
the handler. `InMemoryReplayStore` forgets deliveries on process exit.

A standalone `WebhookVerifier` checks message authenticity only. The middleware
adds route selection and the atomic claim. A handler exception, failed effect
or process exit after the claim leaves the ID reserved. Plan recovery separately
and protect durable effects with your own transaction or business constraint.
A newly signed message may reuse an ID after its retention period ends.

[Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Apache-2.0](LICENSE)
Copyright 2026 Rodrigo Vicente - TeamX Agency.

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=webhooks)**.
