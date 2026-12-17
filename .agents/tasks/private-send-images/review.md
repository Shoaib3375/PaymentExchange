# Private Send coin images on the asset picker and transfer views

The backend now returns `image_url` for each asset on `GET /api/v1/private-send/assets`. A new read-only resolver, `PrivateSendAssetImages`, looks up `currencies.image_path` by `ASSET-TAG` first, then by the base `ASSET`, and returns null when neither has a path. The frontend shows the image in the picker button, the dropdown, the amount chip, the confirm row, the pay-in block, the status page and the history list. It falls back to the existing letter badge when the URL is null or the image fails to load. The diff touches no compliance, jurisdiction, quote or transfer logic, makes no writes to `currencies`, and leaves `.env` and `node_modules` out.

Watch for: the backend PrivateSend suite shows 135 failures, caused by missing tables in the test DB and by env flag defaults (confirmed in the coder's log, unrelated to the assets endpoint). Local helper scripts under `.agents/tasks/private-send-images` (including token scripts) must not be committed (confirmed, untracked).

**Verdict**: APPROVED

## High-level view

The resolver does one cached query (600 s) for all enabled assets. The controller merges the result into the rows, and `AssetResource` whitelists the new nullable key. The cache key is a hash of the candidate codes.

On the frontend, `AssetIcon` and `InlineAssetIcon` wrap the existing `AssetBadge`. Views that only hold a transfer or quote (confirm, status, pay-in, history) look the image up from the already-cached assets query through `usePsAssetImage(s)`, so no new endpoint is called.

<details>
<summary>Issues (2)</summary>

1. **Backend suite red in the test environment** (confirmed, non-blocking) — the 135 failures are tied to missing private_send tables in `paymentexchange_test` and to the env `AGIO_PRIVATE_SEND_ENABLED=true`. Fix the test DB separately. The new `AssetImagesTest` (8 tests) and `RoutesFlagTest` pass.
2. **Untracked helper files** (confirmed, non-blocking) — `mktoken.php`, `rmtoken.php`, `mapping.php`, `visual-check.mjs`, `ps_all.log`, the screenshots and `mobile-menu-fix/*.png` are untracked. Do not stage them.

</details>

<details>
<summary>Details</summary>

## Image resolution by asset and network

`PrivateSendAssetImages` maps the network to the same tag table as `SyncChangeNowCurrencies::normalizeNetworkTag`. It tries `ASSET-TAG`, then `ASSET`, and takes the first non-empty path. It only reads active currencies, and URLs follow the `getCurrencyImage()` rule. A negative result is cached for the TTL, so a newly added image takes up to 10 minutes to appear. This is acceptable. USDT on Tron has no local image and falls through to null, which gives the letter badge. The desktop screenshot shows exactly this: real images for BTC, ETH, USDT (Ethereum), USDC and SOL, and a "U" badge for Tether (Tron).

## Frontend fallback and lookup

`AssetIcon` resets its `failed` state when `imageUrl` changes and switches to the badge on `onError`. Tests cover the null case and the error case. Row-level lookups use a linear `find` over a handful of assets, which is fine at this size. A plain `<img>` triggers one `no-img-element` lint warning, the same as the exchange's own avatars.

## Test coverage

The new Jest tests cover the picker, pay-in, status and history images and the fallbacks. Backend tests cover fallback, full-URL passthrough, null, disabled currencies, the key whitelist and the single-query cache. Playwright desktop and mobile checks passed against the local stack. Not tested: `FeeBreakdown` was intentionally left unchanged.

</details>

<details>
<summary>File map</summary>

Backend: `PrivateSendAssetImages.php` (new resolver), `AssetController.php` (merges image_url), `AssetResource.php` (whitelist key), `AssetImagesTest.php` and `RoutesFlagTest.php` (tests).
Frontend: `types.ts` and `hooks.ts` (type and lookup hooks), `ui.tsx` (AssetIcon, InlineAssetIcon), `AssetSelect`, `AmountStep`, `ConfirmStep`, `PayInInstructions`, `TransferStatusView` and `HistoryList` (render icons), and the matching `__tests__/privateSend` files.
Full diff: `git -C e:/laravel/payments/PaymentExchange diff`

</details>
