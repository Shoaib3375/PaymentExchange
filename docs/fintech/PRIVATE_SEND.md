# AGIO Private Send (ChangeNOW Private Transfers)

Status: implemented behind a flag, **off by default**, mock provider by default. No live or real-money transfer has been made.
Design sources: `private-send-stage-c-proposal.md`, `private-send-api-contract.md` (copy in this folder, with the addendum a to f).

Private Send reduces on-chain linkability. It does not guarantee anonymity, and no UI or API text may say otherwise.
A copy lint test in the frontend (`__tests__/privateSend/copyLint.test.ts`) fails on claims such as "anonymous" or "untraceable".

## 1. What it is and what it is not

- A separate module. It writes only to its own five tables, `private_send_*`. It posts nothing to the ledger or wallets and never touches Guest Exchange, orders, quotes, holds or `provider_*` tables. `GuestExchangeIsolationTest` proves the tables and provider rows stay unchanged through a full cycle.
- Same-asset only: the recipient gets the same asset on the same network that the sender pays.
- The customer sends funds from their own wallet to a pay-in address issued by ChangeNOW. AGIO does not custody them. There is no fee ledger (fee accounting is open decision, see section 12).
- Guests are off by default (`guests_enabled=false`). A guest identifies a quote and its transfer with a 40-character token returned once (`X-Guest-Token`, same header name the Guest Exchange already uses; only the sha256 is stored).

## 2. Switches (all in `config/private_send.php`, the only file that reads `env()`)

| Env name | Default | Meaning |
|---|---|---|
| `AGIO_PRIVATE_SEND_ENABLED` | `false` | Master switch. When false the service provider is not registered: no routes, no schedule, no collector, no commands. |
| `AGIO_PRIVATE_SEND_MODE` | `mock` | `mock` (no HTTP at all), `sandbox` (real estimate GET, mock create and status), `live`. An unknown value is treated as `mock`. |
| `AGIO_PRIVATE_SEND_CREATE_ENABLED` | `true` | Kill switch for new quotes and creates. Reads and polling of existing transfers continue. |
| `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED` | `false` | Second lock for a real POST. |
| `AGIO_PRIVATE_SEND_LIVE_USER_ALLOWLIST` | empty | Comma separated user ids allowed a live create. Empty means nobody. Guests are never allowed live. |
| `AGIO_PRIVATE_SEND_GUESTS_ENABLED` | `false` | Allow guest quotes and transfers. |
| `AGIO_PRIVATE_SEND_OUTBOX_ENABLED` | `false` | Write `private_send.transfer.state_changed` to the shared outbox. Off because the investigation queue receives every event type. |
| `AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED` | `false` | Human attestation. Required for production registration. |
| `AGIO_PRIVATE_SEND_DATA_KEY`, `AGIO_PRIVATE_SEND_HASH_KEY` | empty | Dedicated base64 32-byte keys. Required in production. Only `local` and `testing` may fall back to `APP_KEY`. |
| `AGIO_PRIVATE_SEND_PROVIDER_BASE_URL` | `https://api.changenow.io` | |
| `AGIO_PRIVATE_SEND_STATUS_PATH`, `..._STATUS_ID_PARAM` | `/v2/exchange/by-id`, `id` | ASSUMED, see section 8. |
| `AGIO_PRIVATE_SEND_FORWARD_END_USER_IP` | `false` | OPEN question for ChangeNOW (addendum c). |

The ChangeNOW API key is not a Private Send setting. It is read at call time from `config('providers.changenow.api_key')` and is sent only in the `x-changenow-api-key` header. It never appears in a URL, a log line, a provider event row or an error message.

## 3. The live-create lock

A real POST to ChangeNOW is possible only when every condition holds. `LiveCreateLock` checks them in the resolver and again inside the real adapter:

1. `AGIO_PRIVATE_SEND_ENABLED=true`
2. mode is `live`
3. `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED=true`
4. `AGIO_PRIVATE_SEND_CREATE_ENABLED=true`
5. a sanctions screening driver other than the null driver is bound
6. the owner is a signed-in user whose id is in `AGIO_PRIVATE_SEND_LIVE_USER_ALLOWLIST`

Mock and sandbox cannot reach the real `create()`: the sandbox adapter is built from the read-only estimator interface. Tests run with `Http::preventStrayRequests()` and a fake key, and assert that no POST is sent in every locked combination.

## 4. API

Base `/api/v1/private-send` (middleware `api`, `throttle:api`, `api.maintenance`, `private-send.operational`).

| Method and path | Auth | Notes |
|---|---|---|
| `GET /assets` | public | Enabled assets, limits, memo rule, fee thresholds, mode, notice. |
| `POST /quote` | optional Sanctum | Reverse quote. 201 with decimal strings. Guests get `access_token` once. |
| `POST /transfers` | optional Sanctum, or `X-Guest-Token` | 201 new, 200 replay, 202 `create_unknown`. |
| `GET /transfers/{uuid}` | owner or token | Uniform 404 for wrong owner, wrong token and unknown id. Works while create is disabled. |
| `GET /transfers` | Sanctum | Cursor list of the user's own transfers. |
| `GET /api/v1/admin/private-send/transfers`, `/transfers/{uuid}`, `/reconciliation` | Sanctum, `admin`, `can:view-private-send` | Read-only. Addresses are masked to last four plus the keyed hash. |

Stable error codes: `PRIVATE_SEND_DISABLED`, `PRIVATE_SEND_UNAVAILABLE`, `PRIVATE_SEND_PROVIDER_UNAVAILABLE`, `PRIVATE_SEND_GUESTS_DISABLED`, `JURISDICTION_BLOCKED`, `PRIVATE_SEND_COMPLIANCE_HOLD`, `PRIVATE_SEND_ASSET_UNSUPPORTED`, `PRIVATE_SEND_AMOUNT_TOO_SMALL`, `PRIVATE_SEND_AMOUNT_TOO_LARGE`, `PRIVATE_SEND_FEE_TOO_HIGH`, `PRIVATE_SEND_FEE_NOT_ACKNOWLEDGED`, `PRIVATE_SEND_RECIPIENT_INVALID`, `PRIVATE_SEND_MEMO_REQUIRED`, `PRIVATE_SEND_QUOTE_EXPIRED`, `PRIVATE_SEND_QUOTE_ALREADY_USED`, `PRIVATE_SEND_QUOTE_MODE_MISMATCH`, `PRIVATE_SEND_CREATE_REFUSED`, `PRIVATE_SEND_LIVE_CREATE_LOCKED`, `PRIVATE_SEND_VALIDATION_FAILED`, `NOT_FOUND`. Every error carries `request_id`. No message contains an address or provider text.

Fee: warn at 5 percent (the customer must acknowledge), block at 15 percent (422, no quote stored). Amounts are decimal strings (Brick `BigDecimal` through `DecimalString`), never floats.

## 5. Compliance gates (fail closed)

- Jurisdiction (`PrivateSendJurisdictionPolicy`): needs an active `jurisdiction_rules` row for the exact country with `product='private_send'` and the asset or `*`. No row denies. No wildcard country or product fallback. Guests need a trusted country header (`TRUST_COUNTRY_HEADER=true` and a CDN country header), otherwise they are denied.
  **To open the product in a region, compliance must add these rows.** None exist.
- Sanctions (`PrivateSendComplianceGate`): required for every create. Exception, timeout, `not_screened`, unknown status and a hit all refuse with `PRIVATE_SEND_COMPLIANCE_HOLD`. The null driver is allowed only in mock and sandbox mode, and the transfer records `compliance_driver='null'`.
- The screening subject carries the address hash only. A real vendor needs the clear address; that decision (open item 6) is counsel's. Until it is made production readiness cannot pass, which is intended.

## 6. State machine

`create_requested` to `awaiting_deposit`, `create_failed` or `create_unknown`. `awaiting_deposit` to `expired`, `deposit_detected`, `processing`, `provider_review`, `payout_pending`, `completed`, `failed`, `refunded`. `expired` can still move on (late deposit) or become `abandoned` after 30 days. `failed` to `refund_pending` or `refunded`. Terminal: `completed`, `refunded`, `create_failed`, `abandoned`.

One map, `PrivateSendStateMachine::TRANSITIONS`, is the only writer of `transfers.state`. A backward provider answer is refused and recorded as `provider_regression` (critical). An unknown provider status holds the transfer, sets `needs_review`, opens `status_unmapped` (high) and alerts. It never becomes `completed`. `completed` is reached only from a server-side status read of `finished`.

## 7. Create path and `create_unknown`

Intent first: the transfer row is committed as `create_requested` and the quote is consumed in one transaction. Then a conditional `UPDATE ... SET create_attempted_at WHERE create_attempted_at IS NULL` claims the create. Only the process whose update touched one row posts. The POST is a single attempt and is never retried.

An outcome with no definitive answer (timeout, 5xx, malformed 200, a worker that died) is `create_unknown`: the customer sees "Do not send funds", no pay-in address is returned, a critical reconciliation case opens and operators are alerted. A definitive 4xx makes the transfer `create_failed`.

Watchdog `ResolveStaleCreateIntents` (every minute): a claimed intent with no outcome after 60 seconds becomes `create_unknown`. An intent nobody ever claimed becomes `create_failed` after 10 minutes (nothing was posted).

### Runbook: resolve a `create_unknown`

1. Find it: `php artisan private-send:status` (counts and open cases) or `GET /api/v1/admin/private-send/reconciliation`.
2. Ask ChangeNOW support whether a private transfer exists for that request. Do not guess.
3. If it exists: `php artisan private-send:resolve-unknown <transfer-uuid> --found-provider-id=<id> --reason=<code> --operator=<name>`. The command reads the transfer back from the provider, copies the pay-in details from the answer (you never type an address), checks the amounts against the quote and moves the transfer to `awaiting_deposit`. It refuses on any mismatch and changes nothing.
4. If it does not exist: `php artisan private-send:resolve-unknown <transfer-uuid> --not-created --reason=<code> --operator=<name>`. The transfer becomes `create_failed`.
5. The command closes the reconciliation case and writes an operator event. Reason codes are 3 to 48 characters of lower-case letters, digits and underscores. No command prints an address.

## 8. Provider contract: verified versus assumed

CONFIRMED by the Postman docs or observed: the two private-transfer endpoints, header auth, error body shapes (a plain-text `Unauthorized` on 401, `BAD_PARAMS` on a bad address), the estimate `validUntil` of about two minutes.
ASSUMED (every mapping is labelled in `ChangeNowStatusMapper`):

- Status endpoint for private transfer ids. The create doc points to the old v1 transaction status endpoint, which puts the API key in the URL path. That variant is not implemented because it would leak the key into logs. The default is `/v2/exchange/by-id` with header auth, configurable. Neither path is verified for private transfer ids.
- Status names (`new`, `waiting`, `confirming`, `exchanging`, `verifying`, `sending`, `finished`, `failed`, `refunded`) are documented for swaps only. No private transfer status was ever observed.
- Whether a `rateId` is single use, whether `userId` can be sent (not sent), and whether forwarding the end-user IP in `x-forwarded-for` is wanted (option off).

## 9. Jobs, queues, schedule

Registered by the provider only while the flag is on (so the schedule list with the flag off equals the base). Queues `default` and `low` only: no `horizon.php` change.

| Job | Queue | Cadence |
|---|---|---|
| `PollPrivateSendTransfers` (leases due rows with `FOR UPDATE SKIP LOCKED`, dispatches one sync each) | default | every minute |
| `SyncPrivateSendTransfer` (one poll, `tries=1`, 30 s) | default | per row |
| `ResolveStaleCreateIntents` | default | every minute |
| `ExpirePrivateSendQuotes` | low | every minute |
| `ExpirePrivateSendTransfers` (deposit window, abandon after 30 days) | low | every 5 minutes |
| `DetectStuckPrivateSendTransfers` (thresholds are placeholders in config) | low | every 5 minutes |
| `PrunePrivateSendSensitiveData` | low | daily. Does nothing: retention is an open decision. |

Polling is paced per state with plus or minus 20 percent jitter and exponential error backoff. A 429 uses `Retry-After`. Auth or permission errors back off 15 minutes and raise a critical case. A shared limiter keeps live status calls at 5 per second.

## 10. Monitoring

Prometheus gauges `app_private_send_*` (transfers by state, open cases, `create_unknown`, needs review, active quotes, poll lag, provider calls by outcome, breaker). Dashboard `.docker/monitoring/grafana/dashboards/private-send.json` and alert rules `.docker/monitoring/grafana/provisioning/alerting/private-send.yml` (placeholder thresholds, no contact point provisioned, not verified in a running Grafana). `php artisan private-send:readiness` prints the production checklist.

## 11. Deployment notes

- The five migrations `2027_07_01_000001` to `000005` are additive, PostgreSQL only, idempotent (`IF NOT EXISTS`) and touch no existing table. **Migrations run automatically on a push to main**, so merging this branch creates the tables even with the flag off. That is safe: empty tables are inert.
- Keep `AGIO_PRIVATE_SEND_ENABLED=false` in every deploy until the gates in section 12 are cleared. `.env.example` ships it false.
- Production guard: with the flag on in production the provider registers only when the readiness checklist passes (live mode, non-null screening driver, attestation, at least one `private_send` jurisdiction row, both keys). Otherwise it stays inert and logs a critical line. The per-request middleware re-checks it every 30 seconds.
- Rollout needs, in order: keys generated and stored in the secret store, jurisdiction rows, a screening vendor decision, `php artisan db:seed --class=PrivateSendPermissionsSeeder` (creates `view-private-send`, not part of `DatabaseSeeder`), then staging.

## 12. Rollback

- Fastest: `AGIO_PRIVATE_SEND_CREATE_ENABLED=false` stops new quotes and creates; existing transfers keep polling and stay readable.
- Switch the feature off: `AGIO_PRIVATE_SEND_ENABLED=false` and restart workers. Routes, schedule, collector and commands disappear. Data stays.
- Code rollback: revert the branch. The tables stay and are harmless. `down()` of each migration refuses to run while its table has rows, so data is never dropped by accident. An empty scratch DB rolls back with `php artisan migrate:rollback --step=5`.
- A transfer in flight at the provider is not cancelled by any of this. There is no provider cancel API.

## 13. Known limitations and open questions

- Provider status path and status names for private transfers are unverified (section 8).
- Retention and purge of recipient data is undecided (`retention.sensitive_days=null`, purge job inert).
- Fee accounting is a statement register only: no ledger postings and no fee income entry (option A).
- Sanctions screening has no real vendor. The screening subject carries no clear address.
- `x-forwarded-for` forwarding, single-use `rateId` and `userId` are open questions for ChangeNOW.
- The user's country is the declared one (weak evidence) until a geo provider exists. Region checks are advisory.
- No cancel, no recipient asset conversion, no XMR or other privacy coins (disabled in the asset list).
- Stuck-state thresholds, rate limits and asset limits are placeholders for the owner.
- Operator resolution is a command, not an admin button.
