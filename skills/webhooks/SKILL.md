---
name: webhooks
description: Verify signed webhook bodies and claim each delivery ID before a PSR-15 handler runs.
---

# Using milpa/webhooks

Composer autoloads the library. Omit it from plugin requirements.

1. Use an exact encoded path such as `/<path>`. Replace the placeholder with the router's actual path.
2. In `Milpa\Webhooks` create `new WebhookConfig(paths: [$path], secrets: [$active, $previous])`. Use independent high-entropy keys per receiver, at least 16 bytes each. Omit a retired key.
3. Use `new SqliteReplayStore($absoluteFile)` for workers sharing a private local file. Share one `InMemoryReplayStore` only within a single process.
4. Mount `new WebhookMiddleware($config, $store, $responses)` before body parsing. Supply a PSR-17 response factory. Only POST is selected by default.
5. Expect one `X-Webhook-Timestamp` in Unix seconds, one `X-Webhook-Id` and one `X-Webhook-Signature`. Sign `v1`, the timestamp, the ID and the raw body joined by LF. The default token is `v1=` followed by lowercase HMAC-SHA256 hex.
6. Read the immutable `WebhookDelivery` from the `webhook.delivery` attribute. Validate the payload and the sender's authority before applying an effect.

Malformed input returns 400, excess bytes 413, invalid or stale authentication 401,
a live duplicate 409 and unavailable storage 503. A downstream failure retains the claim.

Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency.
