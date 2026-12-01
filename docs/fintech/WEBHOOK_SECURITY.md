# Webhook Security Guide

**Document:** `WEBHOOK_SECURITY.md`
**Milestone:** FE-M06 — External API and Webhook Reliability
**Branch:** `fintechEngineeringIntegration`
**Last updated:** 2026-11-30

---

## 1. Purpose

This document describes the security controls applied to inbound webhooks, with particular focus on the Tatum blockchain-event pipeline. It covers signature verification, replay protection, deduplication, IP allowlist, the admin explorer endpoint, and production security recommendations.

---

## 2. Tatum Signature Verification

Tatum webhooks arrive at `POST /api/v1/webhooks/tatum/{network}`.

**Mechanism:** HMAC-SHA512. The controller reads the raw request body (before any framework parsing) and computes:

```php
hash_hmac('sha512', $rawBody, $tatumHmacSecret)
```

The result is compared to the value in the `x-payload-hash` header using `hash_equals` (constant-time comparison to prevent timing attacks).

**H3 fix (FE-M00.1):** A previous bug used `ltrim($candidate, 'sha256=')`, which stripped any leading characters in the set `{s,h,a,2,5,6,=}`. The fix uses explicit literal prefix removal with `str_starts_with` and `substr`, applied only to the `sha256=` prefix when present in provider webhook middleware. This fix is in `app/Http/Middleware/VerifyProviderWebhook.php`.

**Secret location:** `TATUM_HMAC_SECRET` environment variable. Never hardcoded. Never logged.

---

## 3. Replay Protection

Replay protection prevents an attacker who captures a valid webhook delivery from re-submitting it after the original event was processed.

### 3.1 Timestamp Window

Middleware: `App\Http\Middleware\WebhookTimestampValidator` (alias: `webhook.timestamp`)

The middleware reads the webhook timestamp from these headers (tried in order):
1. `X-Tatum-Signature-Timestamp`
2. `X-Timestamp`
3. `X-Webhook-Timestamp`

If a timestamp header is present and the timestamp is older than `replay_window_seconds` from the current server time, the middleware returns:
```json
HTTP 422 {"error": "webhook_replay_rejected"}
```

If no timestamp header is present, the middleware passes through. Credential rejection (missing or invalid signature) is handled by the controller's `verifySignature()` call.

### 3.2 Configuration

| Config key | Env var | Default | Description |
|---|---|---|---|
| `fintech.webhooks.replay_protection_enabled` | `FINTECH_WEBHOOK_REPLAY_PROTECTION` | `true` | Enable/disable the timestamp middleware globally |
| `fintech.webhooks.replay_window_seconds` | `FINTECH_WEBHOOK_REPLAY_WINDOW_SECONDS` | `300` | Seconds within which a timestamp is valid (5 minutes) |

Set `FINTECH_WEBHOOK_REPLAY_PROTECTION=false` in `local` and `testing` environments where test requests do not include timestamps.

### 3.3 Route Registration

The timestamp middleware is applied to the Tatum webhook route in `routes/api.php`:

```php
Route::post('/webhooks/tatum/{network}', [...])
    ->middleware(['webhook.timestamp', 'webhook.ip_allowlist:tatum']);
```

---

## 4. Deduplication Strategy

Duplicate webhook delivery is handled at the `webhook_events` table level using a unique constraint on `(provider_id, provider_event_id)`.

**Flow:**
1. `TatumWebhookController` calls `WebhookEvent::firstOrCreate(['provider_id' => ..., 'provider_event_id' => ...], [...])`.
2. If `wasRecentlyCreated = true`: set `processing_status = 'RECEIVED'`, dispatch `ProcessWebhookEvent` job.
3. If `wasRecentlyCreated = false` (duplicate delivery): update `processing_status = 'DUPLICATE'`, return `HTTP 200 {"status": "duplicate"}`.

The `200 OK` response on duplicate is intentional — the provider considers the delivery acknowledged and will not retry. The `processing_status = 'DUPLICATE'` column records that the delivery was a repeat for audit purposes.

**Dedup index:** `UNIQUE (provider_id, provider_event_id)` on `webhook_events`. The database constraint is the authoritative dedup gate; the application-level `firstOrCreate` is an optimistic fast path.

---

## 5. IP Allowlist

Middleware: `App\Http\Middleware\WebhookIpAllowlistMiddleware` (alias: `webhook.ip_allowlist`)

### 5.1 Config Path and Format

Allowed IPs are read from (tried in order):
1. `webhook_security.providers.<provider>.allowed_ips`
2. `providers.ip_allowlist.providers.<provider>`

Both keys expect an array of IP addresses or CIDR ranges:

```php
// config/webhook_security.php
'providers' => [
    'tatum' => [
        'allowed_ips' => [
            '34.123.45.67',
            '10.0.0.0/8',
        ],
    ],
],
```

### 5.2 Default State

**Default: disabled.** An empty `allowed_ips` array (or a missing config key) allows all IPs through. No IPs are blocked unless the list is explicitly populated.

### 5.3 CIDR Support

CIDR notation is supported via `Symfony\Component\HttpFoundation\IpUtils::checkIp()`. Both IPv4 and IPv6 addresses and ranges are accepted.

### 5.4 Blocked Response

A request from a blocked IP returns:
```json
HTTP 403 {"error": "ip_not_allowed"}
```

---

## 6. Admin Explorer Endpoint

A read-only admin endpoint exposes the `webhook_events` log for investigation:

```
GET /api/v1/admin/webhook-explorer
```

**Authentication:** requires admin authentication (the same middleware group as other `/api/v1/admin/*` routes).

**Response format:**
```json
{
  "data": [ { ...webhook_event fields... } ],
  "meta": {
    "current_page": 1,
    "last_page": 10,
    "total": 243,
    "per_page": 25
  }
}
```

**Filters (query string):**

| Parameter | Description |
|---|---|
| `provider` | Filter by provider identifier |
| `status` | Filter by `processing_status` value |
| `event_type` | Filter by event type string |
| `date_from` | ISO 8601 start date/time |
| `date_to` | ISO 8601 end date/time |

**No replay/retry endpoint.** The explorer is read-only. Replaying a webhook delivery is a financial operation that requires separate governance approval (deferred pending governance gate review — see `FINTECH_IMPLEMENTATION_ROADMAP.md §FE-M06 Known Limitations`).

---

## 7. `webhook_events` Table Columns (M06 additions)

| Column | Type | Description |
|---|---|---|
| `processing_status` | ENUM | `RECEIVED`, `PROCESSING`, `PROCESSED`, `DUPLICATE`, `FAILED` |
| `processing_attempts` | INT | Number of dispatch attempts |
| `ip_address` | VARCHAR(45) | Source IP recorded at receipt |
| `source` | VARCHAR | Provider source identifier |
| `signature_algo` | VARCHAR | Algorithm used for signature verification |
| `received_ip` | VARCHAR(45) | Alias of `ip_address` for query compatibility |
| `headers_redacted` | JSON | Inbound headers with secrets removed |

---

## 8. Security Recommendations

1. **Rotate `TATUM_HMAC_SECRET` on a schedule** — at minimum annually and immediately after any suspected compromise. Tatum's dashboard supports secret rotation with a grace window.

2. **Enable IP allowlist in production.** Once Tatum publishes its outbound IP ranges, populate `webhook_security.providers.tatum.allowed_ips`. Run with an empty list (all allowed) until the IP list is verified.

3. **Keep `FINTECH_WEBHOOK_REPLAY_PROTECTION=true` in production** at all times. Only disable in `local` and `testing`.

4. **Do not log raw webhook bodies** in application logs. The `webhook_events.raw_body` column is the authoritative storage; application logs must not echo it.

5. **Review `DUPLICATE` rows periodically.** A spike in duplicate deliveries may indicate a provider retry storm or a processing failure that is causing the provider to resend.

6. **Upgrade replay window conservatively.** The 300-second (5-minute) default is the industry standard. Narrowing it risks rejecting legitimate deliveries on clock-skewed provider infrastructure.

7. **INV-GATE-1 for `verify_onchain`.** The `fintech.webhooks.verify_onchain` flag must stay `false` until the Q8 decision is resolved and M09a governance is active. Setting it to `true` without governance changes the crediting behavior of the platform.
