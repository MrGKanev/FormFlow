# Webhooks

Generic, Slack, Discord and Telegram deliveries are JSON `POST` requests. Each carries
`X-FormFlow-Delivery-ID` (stable across retries; use it to deduplicate).

## Signing

Set a shared secret to let the receiver verify that a request came from your FormFlow and was not
altered or replayed:

```dotenv
WEBHOOK_SIGNING_SECRET=<long random string, e.g. output of: openssl rand -hex 32>
```

When set, every outgoing webhook adds two headers (when empty, nothing is added):

| Header | Value |
|---|---|
| `X-FormFlow-Timestamp` | Unix time in seconds when this attempt was sent (refreshed on every retry) |
| `X-FormFlow-Signature` | `sha256=` + hex HMAC-SHA256 of `"<timestamp>.<raw request body>"` using the secret |

Verify against the **raw body bytes** (not re-encoded JSON), compare in constant time and reject
timestamps outside a short window (5 minutes below). The secret is read from the environment at
send time; restart long-running workers after changing it. Rotate it by deploying the new secret to
the receiver first, accepting both during the switch.

### Verification (PHP)

```php
$secret    = getenv('WEBHOOK_SIGNING_SECRET');
$body      = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_FORMFLOW_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_FORMFLOW_SIGNATURE'] ?? '';

$expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300 || !hash_equals($expected, $signature)) {
    http_response_code(401);
    exit;
}
// Authentic: process json_decode($body, true).
```

### Verification (Node.js)

```js
import { createHmac, timingSafeEqual } from 'node:crypto';

// rawBody must be the unparsed request body (Buffer or string).
function verify(rawBody, headers, secret) {
  const timestamp = headers['x-formflow-timestamp'] ?? '';
  const signature = headers['x-formflow-signature'] ?? '';
  if (!/^\d+$/.test(timestamp) || Math.abs(Date.now() / 1000 - Number(timestamp)) > 300) return false;
  const expected = 'sha256=' + createHmac('sha256', secret).update(`${timestamp}.`).update(rawBody).digest('hex');
  const a = Buffer.from(expected), b = Buffer.from(signature);
  return a.length === b.length && timingSafeEqual(a, b);
}
```

A signature proves origin and integrity only. Deduplicate retries with `X-FormFlow-Delivery-ID`.
