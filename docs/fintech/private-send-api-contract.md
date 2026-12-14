# AGIO Private Send: ChangeNOW Private Transfers API Contract (Phase 1, Stage B)

Date checked: 2026-12-13 (live calls between 16:51Z and 17:01Z).
Mode: read-only. No repo file was modified apart from this report. No POST, no transfer, no deposit address was created. About 45 GET calls were made in total, at most about 1 per second.
Key handling: `CHANGENOW_API_KEY` was read from `e:\laravel\payments\PaymentExchange\.env` inside each PowerShell call and passed only as the `x-changenow-api-key` header. It was never printed or saved. Every example below shows `<REDACTED>` in its place. `rateId` values are truncated because they are opaque and expire after 2 minutes.

Labels used in this report:
- **CONFIRMED (doc)**: stated in the official ChangeNOW Postman collection or a ChangeNOW support article.
- **CONFIRMED (observed)**: seen in a live response today.
- **ASSUMPTION**: inferred from evidence, not stated anywhere.
- **OPEN QUESTION**: cannot be settled without a POST or without ChangeNOW support.

---

## 0. Summary answer

1. **The API exposes only two Private Transfer endpoints**: `GET /v2/private-transfer/estimated-amount` and `POST /v2/private-transfer` (CONFIRMED doc + observed). No Private-Transfer-specific status, currency, range, webhook, cancel or refund endpoint is documented. Probes of `/v2/private-transfer/{id}`, `/status`, `/by-id`, `/currencies` and `/range` return `404 Not Found`, and `GET /v2/private-transfer` returns `405`.
2. **The key works for Private Transfers.** The estimate endpoint returns `200` with the existing key and `401` without it (CONFIRMED observed). This matches the owner's decision.
3. **A transfer moves one asset on one network.** The request takes one `currency` and one `network`, and the sender pays the same asset that the recipient receives. The contract has no `fromCurrency`/`toCurrency` fields, so cross-asset and cross-chain Private Send is not supported (CONFIRMED doc + observed: `currency=btc&network=eth` gives `Currency btc is not supported`). The public marketing page suggests the recipient can receive a different asset, which conflicts with the API (OPEN QUESTION).
4. **Quotes are reverse-only.** The caller sets `toAmount`, the amount the recipient will receive, and ChangeNOW returns `fromAmount`, the amount the sender must deposit. `fromAmount` is rejected (CONFIRMED observed).
5. **A quote is valid for 120 seconds.** `validUntil` is consistently 2 minutes after the response (CONFIRMED observed). The doc says create needs the `rateId` from the estimate (CONFIRMED doc). The repo's configured ChangeNOW quote TTL is 30 s (`config/providers.php` `changenow.quote_ttl_seconds`), which is a different number for a different API.
6. **Status lookup reuses the swap endpoint.** The create doc says the returned `id` is used "at the Transaction status API endpoint", which is `GET /v2/exchange/by-id` (CONFIRMED doc). Whether it returns the same fields and statuses for a private transfer has not been observed (OPEN QUESTION, needs a real id).
7. **Create has no idempotency.** The create body has no idempotency key or client reference. The only partner identifier is `userId`, documented on the estimate endpoint as a "special partner field" that must be enabled by ChangeNOW. A timeout on create is therefore ambiguous, and a blind retry can create two transfers (CONFIRMED doc for the absence; behaviour of `userId` on PT is OPEN).
8. **No webhooks are documented.** The words "webhook" and "callback" have 0 hits in the official collection. The repo's `CHANGENOW_WEBHOOK_SECRET`, `X-Signature` and `hmac_sha256` settings are AGIO placeholders, not a ChangeNOW contract. Plan V1 on polling.
9. **Fees:** the observed price is about `toAmount / 0.99` plus a per-asset network fee (for example about 9 USDT on TRX), so fees eat most of a small transfer (ASSUMPTION fitted to observed numbers). The press release says commissions and partner margins follow the standard swap rules (secondary source).
10. **Refunds:** create accepts an optional `refundAddress`/`refundExtraId` (CONFIRMED doc). The refund, continue and actions endpoints need separate activation, and `GET /v2/exchange/actions` returns `401` for this key (CONFIRMED observed). Whether they apply to private transfers is OPEN.
11. **There is no sandbox or test mode in the docs.** Status names, the create response, failure and refund behaviour cannot be fully verified without one real, owner-approved, minimum-amount transfer, or a test mode from ChangeNOW.

---

## 1. Sources

| # | Source | Type | Used for |
|---|---|---|---|
| S1 | Official ChangeNOW Postman collection, JSON at `https://documenter.gw.postman.com/api/collections/8180765/SVfTPnM8?segregateAuth=true&versionTag=latest` (UI: `https://documenter.getpostman.com/view/8180765/SVfTPnM8`) | Official API doc | Endpoints, fields, auth, rate limits, error guide. It has a folder "API v2 / Private Transfers" with 2 requests. |
| S2 | [ChangeNOW support: Integration, transaction management and troubleshooting](https://support.changenow.io/hc/en-us/articles/22686695418396-Integration-Transaction-management-and-troubleshooting) | Official support | Endpoint activation list, pay-in address reuse, `verifying` = SumSub KYC (3 days), refund/continue endpoints, late/underpaid rules for fixed rate |
| S3 | [ChangeNOW Private Transfers product page](https://changenow.io/private-transfers) | Official marketing | Flow description, "no fixed public limits", risk review, 0.4% starting revenue share |
| S4 | [u.today press release: ChangeNOW Enables Private Crypto Transfers for Partners via API](https://u.today/press-releases/changenow-enables-private-crypto-transfers-for-partners-via-api) | Secondary | Same API key, coverage matches swaps, fees as swaps, AML screening on every transaction |
| S5 | `https://changenow.io/api/docs` | Official | JS app only. It rendered no API content when fetched, so S1 was used. |
| L | Live GET calls to `https://api.changenow.io` on 2026-12-13 | Observed | Section 4 examples |
| R | Repo: `app/Exchange/Providers/ChangeNowProvider.php`, `config/providers.php`, `config/provider_capabilities.php`, `app/Services/QuoteService.php`, `routes/api.php` | Code | Comparison with the swap adapter |

Content from S2 to S4 is paraphrased for licensing compliance.

---

## 2. Authentication

| Item | Finding | Label |
|---|---|---|
| Header | `x-changenow-api-key: <REDACTED>` on both PT endpoints | CONFIRMED (doc S1 + observed) |
| Same key as swaps | Yes. The existing `CHANGENOW_API_KEY` returned 200 on the PT estimate. | CONFIRMED (observed) |
| Missing key | `401`, `Content-Type: text/plain`, body `Unauthorized` | CONFIRMED (observed) |
| Invalid key | `401`, text/plain, body `Unauthorized` (same as missing) | CONFIRMED (observed) |
| Endpoint not enabled | The S1 error guide says `403 Forbidden` for "endpoint is not activated". However, `GET /v2/exchange/actions` (an activation-gated endpoint) returned `401 Unauthorized` for this key. Treat 401 and 403 as "not authorised or not enabled" and do not retry. | CONFIRMED (doc + observed) |
| Private API key | S1: a separate private key is needed for the transaction-list method (`GET /v2/exchanges`). It is meant for cases where the standard key could leak. | CONFIRMED (doc) |
| `x-forwarded-for` | Documented on swap create (`POST /v2/exchange`) to pass the end-user IP. It is **not** listed on PT create (headers listed: `x-changenow-api-key`, `Content-Type`). | CONFIRMED (doc) / OPEN whether PT honours it |
| Content-Type | `application/json` on PT create | CONFIRMED (doc) |

---

## 3. Endpoints table

| Method | Path | Purpose | Activation | Label |
|---|---|---|---|---|
| GET | `/v2/private-transfer/estimated-amount?currency&network&toAmount[&userId]` | Quote: deposit amount for a desired received amount, `rateId`, `validUntil` | Works with current key | CONFIRMED (doc + observed) |
| POST | `/v2/private-transfer` | Create transfer, returns `id` and `payinAddress` | Assumed to work (owner decision). **Not called.** | CONFIRMED (doc), not observed |
| GET | `/v2/exchange/by-id?id=` | Status of a transfer. The PT create doc points to "Transaction status". | Works for swaps | CONFIRMED (doc), not observed for a PT id |
| GET | `/v2/exchanges?limit&offset&sortDirection&sortField&dateField&statuses` | Partner transaction list with `partnerInfo.userId/payload` (reconciliation candidate) | Needs the private API key | CONFIRMED (doc). Not called (would return real customer data). |
| GET | `/v2/exchange/currencies?active=true&flow=standard` | Asset catalogue (860 entries, 163 networks). No PT-specific flag. | Works | CONFIRMED (observed) |
| GET | `/v2/validate/address?currency&address` | Address format check | Works | CONFIRMED (observed) |
| GET | `/v2/exchange/actions?id=` | Can refund/continue? | Gated. **401** for this key. | CONFIRMED (doc + observed) |
| POST | `/v2/exchange/refund`, `/v2/exchange/continue` | Refund or continue a stuck exchange | Gated. Not called. | CONFIRMED (doc). OPEN whether it applies to PT. |
| GET | `/v2/exchange/range`, `/v2/exchange/min-amount` | Swap limits. Same-asset pairs return values. | Works | CONFIRMED (observed). OPEN whether PT uses them. |
| - | `/v2/private-transfer/{id}`, `/status`, `/by-id`, `/currencies`, `/range` | Do not exist | - | CONFIRMED (observed 404) |
| - | Webhooks / callbacks | Not documented | - | CONFIRMED absent in S1 |

Rate limits (S1, whole API): 1800 calls per minute and 30 calls per second. No `X-RateLimit-*` or `Retry-After` headers were seen on 200 or 400 responses (CONFIRMED observed). 429 behaviour was not tested.

---

## 4. Request and response schemas, with real redacted examples

### 4.1 GET /v2/private-transfer/estimated-amount

Query parameters:

| Param | Required | Notes | Label |
|---|---|---|---|
| `currency` | yes | v2 ticker such as `usdt`, `btc`. Legacy tickers (`usdttrc20`) are rejected. | CONFIRMED (doc + observed) |
| `network` | yes | v2 network code such as `trx`, `eth`, `sol`, `btc` | CONFIRMED (doc + observed) |
| `toAmount` | yes | Must be a positive number. This is the amount the recipient receives. | CONFIRMED (doc + observed) |
| `userId` | no | Special partner field that must be enabled by ChangeNOW. `userId=probe-1` was accepted with 200 and no echo, so storage or enablement cannot be seen. | CONFIRMED (doc); effect OPEN |
| `fromAmount`, `fromCurrency`, `toCurrency`, `flow`, `type` | not supported | `fromAmount` alone gives `toAmount must be a positive number`. `fromCurrency`/`toCurrency` give `currency is invalid`. | CONFIRMED (observed) |

Response fields (S1). Observed values are JSON **strings**, although S1 types `fromAmount`/`toAmount` as Number:

| Field | Type observed | Meaning |
|---|---|---|
| `currency` | string | echo |
| `network` | string | echo |
| `fromAmount` | string decimal | Amount the sender must deposit |
| `toAmount` | string decimal | Amount the recipient gets |
| `rateId` | string, about 200 base64 chars | Needed to create the transfer |
| `validUntil` | ISO-8601 UTC string | When the estimate expires |
| `warningMessage` | string or null | Network warnings, for example slow network or migrated network |

Real example (2026-12-13T16:53:48.71Z):

```
GET https://api.changenow.io/v2/private-transfer/estimated-amount?currency=btc&network=btc&toAmount=0.01
x-changenow-api-key: <REDACTED>

HTTP/1.1 200  Content-Type: application/json; charset=utf-8
{"currency":"btc","network":"btc","fromAmount":"0.01011764","toAmount":"0.01",
 "rateId":"bddLQUBVe4V8225ICLRW...<truncated>","validUntil":"2026-12-13T16:55:49.182Z","warningMessage":null}
```

More observed 200 responses (rateId omitted):

| currency/network | toAmount | fromAmount | Implied cost |
|---|---|---|---|
| btc/btc | 0.0001 | 0.00010944 | 9.4% |
| btc/btc | 0.0002 | 0.00021045 | 5.2% |
| btc/btc | 0.0005 | 0.00051348 | 2.7% |
| btc/btc | 0.002 | 0.00202863 | 1.4% |
| btc/btc | 0.01 | 0.01011764 | 1.18% |
| btc/btc | 1000 | 1010.10107723 | 1.01% |
| btc/btc | 100000 | 101010.10107723 | 1.01% (no max at quote time) |
| eth/eth | 0.1 | 0.10125132 | 1.25% |
| usdt/eth | 100 | 101.849203 | 1.85% |
| usdt/trx | 5 | 14.053769 | 181% |
| usdt/trx | 100 | 110.013365 | 10.0% |
| xmr/xmr | 1 | 1.02519192 | 2.5% |
| xrp/xrp | 100 | 101.050304 | 1.05% |
| xlm/xlm | 50 | 50.5452526 | 1.09% |
| sol/sol | 1 | 1.0113312 | 1.13% |
| ton/ton | 10 | 10.11858586 | 1.19% |
| usdc/sol | 50 | 50.802274 | 1.6% |

### 4.2 POST /v2/private-transfer (documented only, NOT called)

Request body (S1, JSON):

| Field | Required | Label |
|---|---|---|
| `currency` | yes | CONFIRMED (doc) |
| `network` | yes | CONFIRMED (doc) |
| `toAmount` | yes | CONFIRMED (doc) |
| `address` | yes (recipient) | CONFIRMED (doc) |
| `rateId` | needed. The estimate doc says "RateId is needed for creating private transfer". | CONFIRMED (doc). Behaviour when missing is OPEN. |
| `extraId` | optional, recipient memo/tag | CONFIRMED (doc) |
| `refundAddress`, `refundExtraId` | optional | CONFIRMED (doc) |
| `userId`, `payload`, `contactEmail`, idempotency key, client reference | **not documented for PT** | CONFIRMED absent (doc) |

Documented example from S1 (not a live call; the doc's sample addresses are public examples):

```
POST https://api.changenow.io/v2/private-transfer
x-changenow-api-key: <REDACTED>
Content-Type: application/json
{"currency":"eth","network":"eth","toAmount":"10","address":"0xd0c9...2501","rateId":"<rateId from estimate>"}

200
{"id":"366e345a27d6a1","currency":"eth","network":"eth","fromAmount":"10.10113071","toAmount":"10",
 "payinAddress":"0x5a96...6537","payoutAddress":"0xd0c9...2501"}

400 (invalid recipient)
{"error":"BAD_PARAMS","message":"bc1qz8...dwn is not valid ETH address"}
```

Response fields listed in S1: `id`, `fromAmount`, `toAmount`, `payinAddress`, `payoutAddress`, `payinExtraId`, `payoutExtraId`, `currency`, `network`, `refundAddress`, `refundExtraId`. The response has no `validUntil`, no `status`, and no deposit deadline (CONFIRMED doc). Swap IDs are 14 hex characters (S1 troubleshooting text), and the PT example id `366e345a27d6a1` has the same shape (ASSUMPTION that PT ids follow the same format).

Note: the error message echoes the recipient address. AGIO logs must redact provider error messages as well as fields.

### 4.3 GET /v2/exchange/by-id (status, swap-documented)

S1 fields (swap): `id, status, actionsAvailable, fromCurrency, fromNetwork, toCurrency, toNetwork, expectedAmountFrom, expectedAmountTo, amountFrom, amountTo, payinAddress, payoutAddress, payinExtraId, payoutExtraId, refundAddress, refundExtraId, createdAt, updatedAt, depositReceivedAt, payinHash, payoutHash, fromLegacyTicker, toLegacyTicker, refundHash, refundAmount, userId, validUntil, relatedExchangesInfo, repeatedExchangesInfo, originalExchangeInfo`. S1 notes that the fields present depend on the status and the transaction type.

Documented statuses: `new, waiting, confirming, exchanging, sending, finished, failed, refunded, verifying` (CONFIRMED doc). The repo also maps `expired` and `cancelled` (`ChangeNowProvider::PROVIDER_STATUS_MAP`), but neither is in the S1 list. Other documented responses: `403 {"error":"forbidden","message":"The transaction was made from another api key"}` and `401 Unauthorized`.

Observed for unknown ids:

```
GET /v2/exchange/by-id?id=0000000000000000         (16 chars)
400 {"error":"not_valid_params","message":"Not valid ID"}

GET /v2/exchange/by-id?id=00000000000000           (14 chars, does not exist)
400 {"error":404,"message":"Request failed with status 404 Not Found Info: Not Found"}
```

"Not found" therefore comes back as HTTP **400** with a **numeric** `error: 404`. The status client must classify this as "provider has no such record", not as a transport error. It must also never treat it as a terminal failure without manual review, because a just-created transfer might not be visible yet (ASSUMPTION).

### 4.4 Supporting endpoints observed

```
GET /v2/validate/address?currency=eth&address=0xd0c9...2501   -> 200 {"isActivated":null,"result":true,"message":null}
GET /v2/validate/address?currency=eth&address=bc1qz8...dwn    -> 200 {"isActivated":null,"result":false,"message":"bc1qz8...dwn is not valid"}
GET /v2/exchange/range?fromCurrency=btc&toCurrency=btc&fromNetwork=btc&toNetwork=btc&flow=standard
    -> 200 {"fromCurrency":"btc","fromNetwork":"btc","toCurrency":"btc","toNetwork":"btc","flow":"standard","maxAmount":null,"minAmount":0.0000614}
GET /v2/exchange/min-amount?fromCurrency=usdt&toCurrency=usdt&fromNetwork=trx&toNetwork=trx&flow=standard
    -> 200 {...,"minAmount":9.405922}
GET /v2/exchange/currencies?active=true&flow=standard -> 200, 860 items;
    fields: ticker,name,image,hasExternalId,isExtraIdSupported,isFiat,featured,isStable,supportsFixedRate,network,tokenContract,buy,sell,legacyTicker
    e.g. usdt/trx: legacyTicker "usdttrc20", isExtraIdSupported false; xlm/xlm: hasExternalId true, isExtraIdSupported true
```

S2 says `/v2/validate/address` covers a limited set of assets and that regex rules are available on request (CONFIRMED doc).

---

## 5. Status mapping candidates (provider status to proposed AGIO state)

Provider statuses come from the swap status list (S1). Their use for private transfers is an ASSUMPTION until one PT is observed.

| ChangeNOW status | Meaning (S1/S2) | Proposed AGIO state | Notes |
|---|---|---|---|
| (create 200, no status in response) | Transfer created, pay-in address issued | `awaiting_deposit` | Set by AGIO from the create response, not from a provider status |
| `new` | Created, not yet waiting | `awaiting_deposit` | |
| `waiting` | Waiting for deposit | `awaiting_deposit` | |
| `confirming` | Deposit seen, confirming on chain | `deposit_detected` | `payinHash` / `depositReceivedAt` expected |
| `verifying` | Flagged by ChangeNOW AML. The end user is asked to pass SumSub KYC via a link valid for 3 days (S2). | `processing`, with sub-flag `provider_review` | AGIO has no channel for the SumSub link (OPEN). Not `compliance_pending`, which is AGIO's own pre-create check. |
| `exchanging` | Internal movement | `processing` | |
| `sending` | Payout being sent | `payout_pending` | `payoutHash` may appear |
| `finished` | Payout done | `completed` | Only after a server-side `by-id` read; check `payoutHash` and `amountTo` |
| `failed` | Failed | `failed` | May later become refunded (S1 `actionsAvailable`) |
| `refunded` | Deposit refunded | `refunded` | Record `refundHash`, `refundAmount` |
| `expired` (repo only, not in S1) | - | `expired` | Keep as a defensive mapping |
| `cancelled` (repo only, not in S1) | - | `cancelled` | Defensive |
| any unknown value | - | no transition, raise an alert | Never coerce |

AGIO-only states: `draft`, `quoted` (estimate held, `validUntil` not passed), `compliance_pending` (AGIO screening before create), `expired` (quote passed `validUntil` before create; AGIO-local), `cancelled` (user abandons before create; after create there is no provider cancel API), `refund_pending` (AGIO sets this only from provider evidence such as `failed` with `actionsAvailable=true`).

---

## 6. Quote / rateId expiry

| Item | Finding | Label |
|---|---|---|
| Validity | `validUntil - response time = 120 s` in every sample (for example request at 16:53:48.71Z, validUntil 16:55:49.18Z) | CONFIRMED (observed) |
| rateId per call | A new `rateId` is issued on every estimate, even with identical parameters | CONFIRMED (observed) |
| rateId needed on create | Yes (S1 wording) | CONFIRMED (doc) |
| Expired or unknown rateId on create | Swap create documents `{"error":"rate_id_not_found_or_expired","message":"No data found for rateId ..."}`. PT behaviour is not documented. | OPEN |
| rateId reuse (two creates from one rateId) | Not documented | OPEN. If ChangeNOW rejected reuse, that would give a partial idempotency guard. |
| Rate guarantee after create | The create response has no `validUntil`. S2 rules for late or underpaid fixed-rate swaps: more than 10 min late and unprofitable means cancelled; underpaid but above minimum is processed proportionally; overpaid is halted for review. Whether these apply to PT is unknown. | OPEN |
| Design guidance | AGIO quote TTL = `min(validUntil, now+120s)` minus a safety margin (for example 15 s). Create must happen before that. Re-quote rather than reuse. | Recommendation |

---

## 7. Limits and supported assets/networks

| Item | Finding | Label |
|---|---|---|
| Asset model | One `currency` + `network`. Sender and recipient asset are the same. | CONFIRMED (doc + observed) |
| Cross-asset / cross-chain | Not supported by this contract. `btc` on `eth` gives `Currency btc is not supported`. | CONFIRMED (observed). Conflicts with the S3 marketing text (OPEN). |
| Ticker format | v2 `ticker` + `network` (for example `usdt`+`trx`). Legacy `usdttrc20` is rejected. | CONFIRMED (observed) |
| PT asset list endpoint | None (`/v2/private-transfer/currencies` returns 404). S4 says coverage matches swaps. | CONFIRMED absent; coverage claim from secondary source |
| Assets observed working | btc/btc, eth/eth, usdt/eth, usdt/trx, usdc/sol, sol/sol, ton/ton, xmr/xmr, xrp/xrp, xlm/xlm | CONFIRMED (observed) |
| Minimum | No min endpoint. The estimate returns `400 {"error":"BAD_PARAMS","message":"amountTo is too small"}`: btc 0.00001 is rejected and 0.0001 accepted; usdt/trx 1 is rejected and 5 accepted. The same-asset swap min (`/v2/exchange/min-amount`) may be the source, but that is unproven. | CONFIRMED (observed) / ASSUMPTION on source |
| Maximum | None enforced at quote time (100000 BTC quoted). S3 says there are no fixed public limits but risk controls may review or restrict. | CONFIRMED (observed + S3) |
| Recipient memo | Use `/v2/exchange/currencies` `hasExternalId`/`isExtraIdSupported` to decide whether to require `extraId` (xlm: both true) | CONFIRMED (observed fields); exact required-vs-optional semantics OPEN |
| Monero | xmr/xmr is quotable. A privacy coin is a compliance and jurisdiction decision for AGIO. | CONFIRMED (observed) |

---

## 8. Error shapes and HTTP codes

| Case | HTTP | Content-Type | Body | Label |
|---|---|---|---|---|
| Missing or invalid key | 401 | text/plain | `Unauthorized` | observed |
| Endpoint not enabled | 401 (observed on `/v2/exchange/actions`); 403 per S1 guide | text/plain or JSON | `Unauthorized` / `{"error":"forbidden",...}` | observed + doc |
| Missing currency | 400 | JSON | `{"error":"BAD_PARAMS","message":"currency is invalid"}` | observed |
| Missing network | 400 | JSON | `{"error":"BAD_PARAMS","message":"network is invalid"}` | observed |
| Missing or invalid toAmount | 400 | JSON | `{"error":"BAD_PARAMS","message":"toAmount must be a positive number"}` | observed |
| Below minimum | 400 | JSON | `{"error":"BAD_PARAMS","message":"amountTo is too small"}` | observed |
| Unsupported currency/network | 400 | JSON | `{"error":"BAD_PARAMS","message":"Currency foo is not supported"}` | observed |
| Invalid recipient (create) | 400 | JSON | `{"error":"BAD_PARAMS","message":"<address> is not valid ETH address"}` | doc |
| Unknown path | 404 | text/plain | `Not Found` | observed |
| Wrong method | 405 | text/plain | `Method Not Allowed` | observed |
| by-id bad format | 400 | JSON | `{"error":"not_valid_params","message":"Not valid ID"}` | observed |
| by-id not found | 400 | JSON | `{"error":404,"message":"Request failed with status 404 ..."}` (numeric `error`) | observed |
| by-id other key | 403 | JSON | `{"error":"forbidden","message":"The transaction was made from another api key"}` | doc |
| Server error | 500 | ? | contact support | doc |
| Rate limited | 429 expected | ? | not observed | OPEN |

Parser rules: accept text/plain bodies on 401/404/405; `error` may be a string or a number; decide on HTTP code first and `error` second. The current `ChangeNowProvider::assertSuccess()` treats all 4xx except 429 as fatal, which is right for create but would make a "not found" by-id fatal during reconciliation.

---

## 9. Webhook findings

- The official collection S1 has 0 occurrences of "webhook" or "callback". There is no documented push notification, payload or signature scheme for swaps or private transfers (CONFIRMED absent).
- S2 lists `push` among endpoints that are enabled on request. Its meaning is not documented (it may be the "continue/push" action, not a webhook) (OPEN).
- Repo: `routes/api.php` has a generic `POST v1/webhooks/providers/{provider}` with `webhook.provider` middleware. `config/providers.php` `changenow.webhook_header = X-Signature` and `webhook_algo = hmac_sha256` are AGIO defaults, and `CHANGENOW_WEBHOOK_SECRET` is empty (Phase 0). `config/provider_capabilities.php` has `webhooks_enabled` default false. None of this proves that ChangeNOW sends webhooks.
- Recommendation: V1 uses polling of `GET /v2/exchange/by-id` and a reconciliation job. Leave `PrivateSendWebhookHandler` out of scope until ChangeNOW documents a signed webhook.

---

## 10. Refund and failure findings

| Item | Finding | Label |
|---|---|---|
| Refund address on create | Optional `refundAddress`/`refundExtraId` | CONFIRMED (doc) |
| Without refund address | For swaps, S1 `actions.refund.additionalAddressList` lists the "initial addresses" (sender addresses) as possible targets. Behaviour for PT is unknown, and refunding to the sender's address could undo part of the privacy. | OPEN |
| Refund/continue API | `/v2/exchange/actions`, `/refund`, `/continue` exist but need activation (S1, S2). This key gets 401 on `actions`. | CONFIRMED |
| Failure reasons (swap actions) | `deviance_error`, `deposit_deviance_error`, `outdated_error` (outdated rateId), `exchange_error`, `deposit_error` (wrong currency) | CONFIRMED (doc, swap) |
| Wrong network or wrong asset deposit | Handled by ChangeNOW support (S1 marketing, S2). There is no API path without the refund endpoint. | CONFIRMED (doc) |
| AML hold | `verifying` status means the user must complete SumSub KYC (link valid 3 days). Suspicious cases are escalated (S2). S3/S4: every PT is AML-screened; flagged ones are reviewed or restricted. | CONFIRMED (doc) |
| Late, under- or over-payment of PT | Not documented for PT (swap fixed-rate rules in section 6) | OPEN |
| Pay-in address validity | Swaps: the address may be reused, and deposits months later can still be processed. Memo coins reuse the address with a unique memo (S2). The repo assumes "addresses do not expire" (`ChangeNowProvider::getDepositInstructions`). PT is not documented. | OPEN for PT |
| Cancel | No cancel endpoint (S1; repo `requestCancellation => false`) | CONFIRMED |

---

## 11. Idempotency and timeout-ambiguity findings

| Question | Answer | Label |
|---|---|---|
| Does PT create accept an idempotency key or client reference? | No. The documented body is `currency, network, toAmount, address, extraId, refundAddress, refundExtraId, rateId`. | CONFIRMED (doc) |
| Can a transfer be looked up by AGIO's id? | Not by any documented PT endpoint. `by-id` needs ChangeNOW's `id`. `GET /v2/exchanges` (private key) returns `partnerInfo.userId` and `payload` and could be filtered on the client side, but only if (a) the private key is issued, (b) `userId` is enabled and accepted on PT create, and (c) PTs appear in that list. All three are OPEN. | OPEN |
| Is a retry after timeout safe? | No. Each create issues a new `id` and pay-in address, so a retry can create a duplicate transfer. The user would see one address while the other stays open. Whether reusing the same `rateId` blocks a duplicate is OPEN. | CONFIRMED risk / OPEN mitigation |
| Repo precedent | `ProvisionDepositAddress` calls create before writing durable state (Phase 0, audit H-8). `RetryPolicy` lists create calls as non-idempotent, but `ProviderHttpClient` is not wired to any adapter. | CONFIRMED (repo) |
| Recommended handling | (1) Persist an intent row (`create_requested`) with a local UUID before the POST. (2) Never retry the POST automatically. (3) On timeout or 5xx, mark it `create_unknown` and route it to manual reconciliation. Do not show any address to the user. (4) Once ChangeNOW confirms a lookup path (`userId` + `/v2/exchanges`, or rateId single-use), automate the resolution. | Recommendation |

---

## 12. Differences from the existing swap adapter (`app/Exchange/Providers/ChangeNowProvider.php`)

| Aspect | Swap adapter (repo) | Private Transfer |
|---|---|---|
| Quote endpoint | `GET /v2/exchange/estimated-amount` with `fromCurrency, toCurrency, fromAmount, flow, type=direct` (`getQuote`, lines about 140-146) | `GET /v2/private-transfer/estimated-amount` with `currency, network, toAmount` only |
| Direction | Direct (sell amount fixed) | Reverse only (receive amount fixed) |
| Pair | Two assets, two networks | One asset, one network |
| Flow/type | `standard` / `fixed-rate`, `type` | None |
| rateId | Only when `CHANGENOW_FIXED_RATE` is true (`createExecution`) | Always needed |
| Quote TTL | Local config 30 s (`changenow.quote_ttl_seconds`) | Provider `validUntil`, observed 120 s |
| Create | `POST /v2/exchange` with `fromAmount, address, flow, type, refundAddress?, fromNetwork, toNetwork, rateId?` | `POST /v2/private-transfer` with `currency, network, toAmount, address, extraId?, refundAddress?, refundExtraId?, rateId` |
| Create response | Numbers (doc), includes `flow`, `type`, `validUntil` (fixed) | Strings (estimate observed; create example strings), no `validUntil`, no `flow` |
| Status | `GET /v2/exchange/by-id` | Same endpoint per doc; PT field set unverified |
| Ticker mapping | `splitCode()` / `resolveNetwork()` from AGIO codes like `USDT-SOL` | Must send v2 ticker + network. Legacy tickers are rejected. |
| End-user IP | Not sent | Not documented |
| Error handling | `assertSuccess()`: 4xx except 429 fatal | Same codes, plus text/plain bodies and numeric `error` on by-id not found |
| Circuit breaker | Shared `LiquidityProvider::recordFailure()` | Must stay separate (Phase 0) so PT failures never take swaps out of routing |

The swap adapter cannot be reused for PT. A new, separate `ChangeNowPrivateTransferClient` can share only the config key (`providers.changenow.api_key`) and base URL.

---

## 13. Open questions for ChangeNOW support

1. Is there a sandbox, test mode or test API key for Private Transfers? If not, can ChangeNOW refund a test transfer at minimum amount?
2. Is `GET /v2/exchange/by-id` the authoritative status source for PT ids? Which statuses can a PT take (`new … finished`, `verifying`, `failed`, `refunded`, others such as `expired`)? Is there any PT-specific field?
3. Are there plans for an idempotency key or client reference on `POST /v2/private-transfer`? Is a `rateId` single-use, so that a second create with the same `rateId` is rejected? What error is returned?
4. Can `userId` (and `payload`) be enabled for PT create? Are they returned by `by-id` and `GET /v2/exchanges`? Do PTs appear in `GET /v2/exchanges`, and can AGIO get a private API key for reconciliation?
5. What happens with a late deposit (after `validUntil`), an underpayment or an overpayment on a PT? How long is a PT pay-in address valid, and is a late deposit processed or refunded?
6. Refund behaviour without `refundAddress`: where do the funds go? Can `/v2/exchange/actions`, `/refund` and `/continue` be enabled for this key, and do they work for PTs?
7. Are webhooks or push notifications available for PTs? If so, what are the payload, signature algorithm, header, secret provisioning and source IPs?
8. When a PT enters `verifying`, how is the SumSub link delivered? Can it be sent to AGIO's user, or must the user contact ChangeNOW?
9. Is cross-asset Private Transfer (the "asset the recipient will receive" on the product page) available via API, or only same-asset?
10. Fee structure for PT: what makes up the about 1% plus network fee seen today? What is the partner commission rate on PT, and where is it reported (for example `partnerInfo.commission`)?
11. Minimum and maximum amounts: is there an endpoint for PT limits, or is the same-asset `/v2/exchange/range` authoritative? What are the review thresholds?
12. Should AGIO send the end-user IP (`x-forwarded-for`) on PT create, as on swap create?
13. Are there jurisdiction or asset restrictions for PT (for example XMR) that partners must enforce?

---

## 14. Conclusions and recommendations (nothing implemented)

1. Design Stage C as **same-asset, same-network, reverse-quoted** transfers: the user enters the amount the recipient should receive and is shown the deposit amount. Remove the "recipient cryptocurrency and network" choice (owner brief section 7, step 4) unless ChangeNOW confirms cross-asset support.
2. Quote: store the provider `rateId`, `fromAmount`, `toAmount` and `validUntil` in AGIO's own `private_transfer_quotes`. AGIO expiry = provider `validUntil` minus a margin. Never store these in `quotes` (Phase 0).
3. Create: write the intent first, send one POST with no automatic retry, and treat a timeout as `create_unknown` that goes to manual reconciliation. Store `id`, `payinAddress`, `payinExtraId`, amounts. Hash or encrypt the recipient address and redact provider error messages, which echo addresses.
4. Status: poll `GET /v2/exchange/by-id` through a dedicated job. Map statuses using section 5. Handle 400 with `error:404` as "not found", and never auto-fail on it. Respect 30 requests per second and 1800 per minute.
5. Parse all amounts as decimal strings (bcmath / `DecimalString`), never floats.
6. Validate recipients with `/v2/validate/address` where it is supported, plus AGIO-side format rules. Require `extraId` where `hasExternalId` is true.
7. Fees: show the full fee breakdown (`fromAmount - toAmount`) and block or warn when cost exceeds a configured percentage. The usdt/trx 5 example costs 181%.
8. Webhooks: out of scope for V1. Use polling and reconciliation only.
9. Before production, run one owner-approved, minimum-amount live transfer (for example usdt/trx or xlm), or use a ChangeNOW test mode, to confirm the create response, the status sequence and the `by-id` fields for a PT. This needs the owner's written approval and must run outside Guest Exchange code paths.

---

## 15. Items that block Stage C design

1. **Status contract for PT ids is unverified** (by-id fields and status set). This needs ChangeNOW support confirmation (Q2) or one approved live transfer.
2. **There is no idempotency or lookup-by-client-reference on create.** The owner must accept the "no auto-retry, manual reconciliation of `create_unknown`" design, or ChangeNOW must confirm `userId`, `/v2/exchanges` or rateId single-use (Q3, Q4).
3. **Same-asset-only scope versus the owner's user flow (section 7, step 4).** The owner must accept same-asset V1, or ChangeNOW must confirm cross-asset (Q9).
4. **Refund behaviour without `refundAddress`, and access to refund/actions endpoints** (Q6). This decides whether AGIO collects a refund address, which has privacy and compliance implications.
5. **Late, under- and over-payment rules and pay-in address lifetime for PT** (Q5). These drive the `expired` and `refund_pending` transitions and the UX deadline.
6. **Handling of the `verifying` (SumSub KYC) state** (Q8). This affects the user flow for guests.
7. **No sandbox** (Q1). The test strategy for automated and internal sandbox tests must rely on mocks until this is resolved.

Non-blocking but needed before production: fee and commission breakdown (Q10), limits endpoint (Q11), `x-forwarded-for` (Q12), asset and jurisdiction restrictions including XMR (Q13), and webhook availability (Q7).

---
## Addendum: official Postman docs facts (items a-f)

Source: official ChangeNOW Postman documentation for Private Transfers. These facts take precedence over earlier assumptions in this contract where they conflict.

### (a) Status endpoint for private transfer ids
- The create-transfer doc says the returned `id` "can be used to get private transfer status at the Transaction status API endpoint". That link points to the OLD v1 endpoint `GET https://api.changenow.io/v1/transactions/:id/:api_key`. The API key sits in the URL path there.
- v1 statuses: `new`, `waiting`, `confirming`, `exchanging`, `sending`, `finished`, `failed`, `refunded`, `verifying`.
- v1 fields: `payinAddress`, `payoutAddress`, `payinHash`, `payoutHash`, `amountSend`, `amountReceive`, `refundAddress`, `validUntil`, `depositReceivedAt`, `userId`, `payload`.
- The earlier assumption was `GET /v2/exchange/by-id`. **Neither endpoint is verified for PT ids.**
- Design rules:
  1. The status endpoint path is a config value. Documented default: `/v2/exchange/by-id`. It uses header auth, and the key never appears in a URL.
  2. The v1 path-key variant (`/v1/transactions/:id/:api_key`) is NOT used by default. It would leak the API key into logs, proxies and exception traces. Enabling it needs an explicit owner decision and URL redaction in all logging.
  3. Status mapping stays isolated in `ChangeNowStatusMapper`. **Every mapping is labeled ASSUMED** until verified by ChangeNOW support or one owner-approved live transfer.
  4. An unknown status maps to a hold state and raises an alert. It never maps to completed.

### (b) Create response shape
- The sample success response contains only: `id`, `currency`, `network`, `fromAmount`, `toAmount`, `payinAddress`, `payoutAddress`.
- The field table also lists: `payinExtraId`, `payoutExtraId`, `refundAddress`, `refundExtraId`.
- Design rule: the parser requires only the sample fields, and treats the table-only fields as optional.

### (c) Create error example and x-forwarded-for
- The invalid-address example sends the header `x-forwarded-for` with the end user's IP. It returns HTTP 400 with `{"error":"BAD_PARAMS","message":"<address> is not valid ETH address"}`.
- The error message echoes the recipient address. Design rule: redact addresses in error messages before they are stored, logged, shown or put in provider events.
- Forwarding the end-user IP via `x-forwarded-for` on create is a config option, **default OFF**.
- **Open question for ChangeNOW (Q12):** is `x-forwarded-for` required or recommended for compliance or risk checks? Forwarding the IP has privacy implications for the end user. It stays OFF until the owner and ChangeNOW answer.

### (d) 401 response
- A 401 body is plain text `Unauthorized`, not JSON. The client must not assume a JSON body on 401. It maps the status code to an auth-failure error, without echoing the body.

### (e) Estimate validity
- The estimate `validUntil` equals the response time plus 2 minutes. The quote TTL is derived from this, and the UI must treat the quote as expired after that time.

### (f) userId
- `userId` needs ChangeNOW enablement. AGIO does not send it (owner default). The status field `userId` is ignored if present.
