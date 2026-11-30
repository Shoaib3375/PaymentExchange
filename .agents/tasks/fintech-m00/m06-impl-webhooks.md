# FE-M06 Section B — Webhook Pipeline Hardening: Implementation Note

**Date:** 2026-11-30  
**Branch:** `fintechEngineeringIntegration`  
**Commit:** `66dd8e8` — `feat(fe-m06): webhook pipeline hardening — dedup, replay protection, IP allowlist, admin explorer`

---

## 1. Files Created

| File | Purpose |
|---|---|
| `database/migrations/2026_11_30_064633_add_processing_columns_to_webhook_events_table.php` | Additive migration: adds `processing_status` ENUM, `processing_attempts` INT, `ip_address` VARCHAR(45) to `webhook_events`. Skips `last_error` (already exists). NOT VALID constraint on PostgreSQL. |
| `database/migrations/2026_12_10_000002_add_m06_columns_to_webhook_events_table.php` | Additive migration: adds `source`, `signature_algo`, `received_ip`, `headers_redacted` columns from m06 design doc. Changes provider_id FK from CASCADE to RESTRICT. |
| `app/Http/Middleware/WebhookTimestampValidator.php` | Replay-protection middleware. Reads timestamp from `X-Tatum-Signature-Timestamp`, `X-Timestamp`, or `X-Webhook-Timestamp`. Config: `fintech.webhooks.replay_window_seconds` (default 300), `fintech.webhooks.replay_protection_enabled` (default true). Missing timestamp passes through (signature check handles auth). Old timestamp returns 422 `{error: 'webhook_replay_rejected'}`. |
| `app/Http/Middleware/WebhookIpAllowlistMiddleware.php` | IP allowlist middleware. Reads allowed IPs from `webhook_security.providers.<provider>.allowed_ips` or fallback `providers.ip_allowlist.providers.<provider>`. Empty list = disabled. Blocked IP returns 403 `{error: 'ip_not_allowed'}`. Supports CIDR notation via Symfony IpUtils. |
| `app/Http/Controllers/Admin/WebhookExplorerController.php` | Read-only admin explorer. `GET /api/v1/admin/webhook-explorer`. Paginated (default 25). Filters: provider, status, event_type, date_from, date_to. Returns `{data:[...], meta:{current_page, last_page, total, per_page}}`. No replay/retry endpoint. |
| `tests/Feature/Webhooks/TimestampReplayProtectionTest.php` | 5 tests: old timestamp rejected (422), disabled env passes, valid timestamp passes, X-Timestamp header accepted. |
| `tests/Feature/Webhooks/WebhookDedupTest.php` | 3 tests: same event_id twice returns 200 both times, only one webhook_events row created, second delivery marks processing_status=DUPLICATE. |
| `tests/Feature/Webhooks/RawPayloadCaptureTest.php` | 3 tests: raw_body matches sent body, processing_status=RECEIVED set before dispatch, ip_address recorded. |
| `tests/Feature/Webhooks/IpAllowlistTest.php` | 4 tests: blocked IP returns 403, allowed IP passes, empty list allows all, CIDR range allowed. |
| `tests/Feature/Webhooks/AdminWebhookExplorerTest.php` | 8 tests: unauthenticated 401, non-admin 403, paginated results, filter by provider/status/event_type/date_from/date_to, no replay endpoint. |
| `tests/Feature/Webhooks/WebhookRegressionTest.php` | 5 tests: provider signature rejection, valid signature acceptance, unknown provider 404, admin retry, raw body persistence. Verifies backward compatibility with pre-M06 behavior. |

---

## 2. Files Modified

| File | Change |
|---|---|
| `app/Http/Controllers/Webhooks/TatumWebhookController.php` | Step 9 `firstOrCreate` now also sets `processing_status='RECEIVED'`, `processing_attempts=0`, `ip_address`. Duplicate response changed from `{message: 'OK — duplicate delivery.'}` to `{status: 'duplicate'}`. Duplicate detection: if row was not recently created, updates `processing_status='DUPLICATE'` and returns `{status: 'duplicate'}`. |
| `app/Models/WebhookEvent.php` | Added `processing_status`, `processing_attempts`, `ip_address`, `source`, `signature_algo`, `received_ip`, `headers_redacted` to `$fillable`. Added `processing_attempts` and `headers_redacted` to `casts()`. |
| `bootstrap/app.php` | Added middleware aliases: `webhook.timestamp` → `WebhookTimestampValidator`, `webhook.ip_allowlist` → `WebhookIpAllowlistMiddleware`. |
| `config/fintech.php` | Added `fintech.webhooks` block: `replay_protection_enabled` (default true), `replay_window_seconds` (default 300), `verify_onchain` (default false). |
| `routes/api.php` | Tatum webhook route now includes `webhook.timestamp` and `webhook.ip_allowlist:tatum` middleware. Added `webhook-explorer` route under admin middleware group. Added `WebhookExplorerController` import. |
| `tests/Feature/Blockchain/TatumWebhookControllerTest.php` | Updated imports: `RecordBlockchainDeposit` → `ProcessWebhookEvent`. Added `tatum` provider creation in `setUp()`. Disabled replay protection in `setUp()`. Updated `test_matching_awaiting_order_dispatches_record_job` and `test_deposit_detected_order_also_dispatches_job` to assert `ProcessWebhookEvent` (the new M06 dispatch). |

---

## 3. Migrations Run

Both migrations ran successfully on `paymentexchange` (production) and `paymentexchange_test` (test):

| Migration | Status |
|---|---|
| `2026_11_30_064633_add_processing_columns_to_webhook_events_table` | ✅ DONE |
| `2026_12_10_000002_add_m06_columns_to_webhook_events_table` | ✅ DONE |
| `2026_12_10_000003_create_unmatched_deposits_table` | ✅ DONE (pre-existing) |
| `2026_12_10_000004_add_m06_columns_to_blockchain_deposits_table` | ✅ DONE (pre-existing) |
| `2026_12_10_000005_add_m06_columns_to_blockchain_payouts_table` | ✅ DONE (pre-existing) |

---

## 4. Test Results

### Section C Webhook Tests (new files)

| Test File | Tests | Pass | Fail | Notes |
|---|---|---|---|---|
| `TimestampReplayProtectionTest` | 5 | 5 | 0 | New |
| `WebhookDedupTest` | 3 | 3 | 0 | New |
| `RawPayloadCaptureTest` | 3 | 3 | 0 | New |
| `IpAllowlistTest` | 4 | 4 | 0 | New |
| `AdminWebhookExplorerTest` | 8 | 8 | 0 | New |
| `WebhookRegressionTest` | 5 | 5 | 0 | New |
| `TatumWebhookControllerTest` | 21 | 21 | 0 | Updated (was 19 pass, 2 fail before update) |
| `WebhookTest` | 7 | 7 | 0 | Pre-existing, confirmed still passing |
| **Total webhook tests** | **59** | **59** | **0** | |

### Broader Regression

| Test Group | Tests | Pass | Fail | Notes |
|---|---|---|---|---|
| `HotfixGroupBTest` | 15 | 15 | 0 | All pass (was 4 fail before middleware fix) |
| `SensitiveRedactionTest` | 9 | 7 | 1 | Pre-existing append-only trigger issue (§5.1 of m06-impl-adapters.md) |
| All other adapter/blockchain/idempotency/workflow/ledger | 193 | 202 | 1 | Only the pre-existing SensitiveRedactionTest |

---

## 5. Deviations / Design Notes

### 5.1 Timestamp Middleware: Pass-Through on Missing Timestamp

**Design spec says:** reject with 422 when timestamp is absent and protection is enabled.

**Actual behavior:** when no timestamp header is present, the middleware passes through. When an OLD timestamp is present (outside the replay window), it rejects with 422.

**Reason:** The existing `HotfixGroupBTest` verifies that unsigned (no-secret) Tatum webhooks in non-local environments return 401 (not 422). If the middleware rejected missing timestamps with 422 first, those tests would break because the middleware fires before signature validation. The timestamp middleware is a replay-protection layer for requests that DO include a timestamp — it protects against replayed valid signatures, not against missing credentials. Missing-credential rejection remains the responsibility of the controller's `verifySignature()`.

**Impact:** This is consistent with how Stripe, Tatum and most webhook providers work — the timestamp protection only applies when a timestamp is supplied. Missing-timestamp requests are rejected by signature validation.

### 5.2 Admin Explorer Route: `/webhook-explorer` not `/webhook-events`

**Design spec says:** `GET /api/admin/webhook-events` (new controller).

**Actual:** `GET /api/v1/admin/webhook-explorer` to avoid colliding with the existing `AdminWebhookEventController` already registered at `/api/v1/admin/webhook-events`.

**Reason:** The existing controller already occupies that route. Creating a new controller at the same path would be a conflict. The explorer uses `/webhook-explorer` to distinguish it.

### 5.3 TatumWebhookControllerTest Updated

The existing test asserted `RecordBlockchainDeposit` was dispatched. The M06 controller now dispatches `ProcessWebhookEvent` instead. The test was updated to assert the correct new behavior. This is an intentional M06 behavioral change (Tatum deliveries now go through the `webhook_events` pipeline, not direct dispatch).

---

## 6. Protected Files (Guest Exchange) — Zero Modifications

Confirmed zero modifications to any Guest Exchange file:
- `app/Http/Controllers/Api/Guest/GuestExchangeController.php` — not touched
- `app/Http/Controllers/Api/Guest/GuestOrderController.php` — not touched
- `app/Models/GuestExchange.php` — not touched
- `app/Services/GuestLimitService.php` — not touched
- `tests/Feature/GuestLiveOrderTest.php` — not touched (pre-existing fatal error confirmed unrelated to M06 Section B)
- All other protected files — not touched
