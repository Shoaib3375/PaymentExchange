# Implementation Plan: real coin images in Private Send

Repo `e:/laravel/payments/PaymentExchange`, branch `fintechEngineeringIntegration`. Read-only investigation is done; this is the ordered work list.

## Findings (from code read)

- Assets are static config: `config/private_send.php` `assets` rows, exposed by `app/Domain/PrivateSend/PrivateSendAssetCatalog::enabled()` -> `app/Http/Controllers/Api/PrivateSend/AssetController::index()` -> whitelist `app/Http/Resources/PrivateSend/AssetResource.php` (fields: asset, network, display_name, min_receive, max_receive, memo). No assets-response cache exists today.
- Enabled pairs (code/network): BTC/BTC, ETH/ETH, USDT/ETH, USDT/TRX, USDC/SOL, SOL/SOL, TON/TON, XLM/XLM, XRP/XRP (XMR disabled).
- `currencies.code` is built by `app/Jobs/SyncChangeNowCurrencies.php::normalizeNetworkTag()`: ETH->ERC20, BSC->BEP20, TRX->TRC20, SOL->SOL, MATIC->MATIC, ARBITRUM->ARB, OP->OP, AVAXC->AVAX, BASE->BASE, ZKSYNC->ZKSYNC, TON->TON, ALGO->ALGO, else uppercase network. The tag is dropped when it equals the ticker (BTC, SOL, TON, XLM, XRP stay plain). Code = `TICKER-TAG`. Native aliases in `config/exchange.php` `native_coin_aliases` (ETH -> ETH-ERC20, BNB -> BNB-BEP20, TRX -> TRX-TRC20). `database/seeders/DatabaseSeeder.php` seeds USDT-TRC20 and USDT-BEP20 only; the rest come from the ChangeNOW sync (live data).
- Image URL convention: `currencies.image_path` is either a full http(s) URL or a relative path such as `currencies/cn_btc.svg`. Frontend `getCurrencyImage()` in `frontend/lib/utils.ts` returns full URLs as-is and otherwise `/storage/currencies/<basename>`. Next rewrites `/storage/:path*` to the backend (`frontend/next.config.*`). Exchange UI avatar pattern (img + `onError` -> initials fallback): `CurrencyAvatar` in `frontend/components/shared/AuthenticatedExchangeWizard.tsx`.
- Local DB sample (docker `payment-exchange-app`): BTC `currencies/cn_btc.svg`, ETH-ERC20 `cn_eth_erc20.svg`, ETH `ss_eth_eth.svg`, USDT-ERC20 `cn_usdt_erc20.svg`, USDC-SOL `cn_usdc_sol.svg`, SOL/TON/XLM/XRP `cn_*.svg`; USDT-TRC20, USDT, USDC have NO image locally. So the fallback and null paths are real locally.
- Where the asset is shown in the UI (`frontend/components/private-send/`): `AssetSelect.tsx` (button and list use `AssetBadge`), `PayInInstructions.tsx` (`AssetBadge` at line ~30), `ConfirmStep.tsx` (text only, line ~84), `FeeBreakdown.tsx` (text), `TransferStatusView.tsx` (text, line ~56), `HistoryList.tsx` (text, line ~36), `AmountStep.tsx` (text suffix at line ~81, picker at ~59). `AssetBadge` is defined in `ui.tsx`. Quote and transfer payloads carry only `asset` + `network`, no image.
- Constraints: `tests/Unit/Architecture/PrivateSendIsolationTest.php` scans `app/Domain/PrivateSend`, the Api/Admin controllers, Resources, etc. It forbids float patterns (the `float` word, `round(`, decimals like `1.5` in code), `env()`, and class names such as `Order`, `Quote` (as whole identifiers, outside strings/comments). Currency model reads are allowed (read-only). Keep the new class clean of those tokens.

## Design decisions

1. Resolve images server-side in a new read-only class `PrivateSendAssetImages` (domain), one `whereIn` query on `currencies` (`status = active`), result cached 10 minutes with `Cache::remember`, keyed by sha1 of the candidate codes. Rationale: matches the "one query, cached" requirement and keeps `AssetResource` pure.
2. Field name `image_url` (string|null), returned as a ready URL: full http(s) path as-is, else `/storage/currencies/<basename>` (identical rule to `getCurrencyImage`). Rationale: the Private Send API returns display-ready values and the frontend module has no currency ids; same-origin `/storage` already works through the Next rewrite.
3. Candidate order per asset/network: `[ASSET-TAG, ASSET]`, where TAG comes from the map above and the first candidate is skipped when TAG equals ASSET. First candidate with a non-empty `image_path` wins; otherwise null. Rationale: ETH/ETH tries ETH-ERC20 (the exchange's canonical native row, same as the alias) before plain ETH; USDT/TRX tries USDT-TRC20 then USDT.
4. Frontend: new `AssetIcon` component in `ui.tsx` (replaces `AssetBadge` usage, keeps the letter badge as fallback). Quote/transfer/history/pay-in views have no image in their payloads, so they look up `image_url` from the already-cached assets query (`usePsAssets`, key `psKeys.assets`) by asset+network via a small hook `usePsAssetImage(asset, network)`. No change to quote/transfer API payloads or compliance logic.
5. Image fallback uses `useState` failed flag + `onError`, like `CurrencyAvatar`. Use a plain `<img>` (the exchange UI does) with `alt=""`, `aria-hidden`, same box size as the badge (default 28, list 24).

## Asset to currency mapping (expected; verify in the report from the local DB)

| Asset/Network | Candidate 1 | Candidate 2 (base fallback) |
|---|---|---|
| BTC/BTC | BTC (tag skipped) | - |
| ETH/ETH | ETH-ERC20 | ETH |
| USDT/ETH | USDT-ERC20 | USDT |
| USDT/TRX | USDT-TRC20 | USDT |
| USDC/SOL | USDC-SOL | USDC |
| SOL/SOL | SOL (tag skipped) | - |
| TON/TON | TON (tag skipped) | - |
| XLM/XLM | XLM (tag skipped) | - |
| XRP/XRP | XRP (tag skipped) | - |
| (future) USDT/BSC | USDT-BEP20 | USDT |

## Steps

- [ ] 1. Backend resolver. Create `app/Domain/PrivateSend/PrivateSendAssetImages.php` (final class, `declare(strict_types=1)`). Public `forAssets(array $rows): array` returns map `"ASSET|NETWORK" => ?string` URL. Build candidate codes per row (decision 3, TAG map as a private const), run one `Currency::query()->where('status','active')->whereIn('code', $all)->pluck('image_path','code')` inside `Cache::remember('private_send:asset_images:'.sha1(...), 600, ...)`, pick first non-empty candidate, build URL per decision 2. Read-only; no `env()`, no floats.
  Files: `app/Domain/PrivateSend/PrivateSendAssetImages.php`
  Verify: `docker exec payment-exchange-app php artisan test --filter=PrivateSendIsolation` passes.

- [ ] 2. Expose `image_url`. In `AssetController::index()` inject `PrivateSendAssetImages`, compute images once for `$this->catalog->enabled()`, and merge `image_url` into each resolved row. Easiest: add `'image_url' => $row['image_url'] ?? null` to `AssetResource::toArray()` and have the controller put the key into each row array before `AssetResource::collection(...)`. Do not touch quote/transfer resources.
  Files: `app/Http/Controllers/Api/PrivateSend/AssetController.php`, `app/Http/Resources/PrivateSend/AssetResource.php`
  Verify: `docker exec payment-exchange-app php artisan test --filter=PrivateSend` passes; `curl` of the local assets endpoint (authenticated) shows `image_url` on each item.

- [ ] 3. Backend tests. Extend `tests/Feature/PrivateSend/RoutesFlagTest.php` or add `tests/Feature/PrivateSend/AssetImagesTest.php` (use `EnablesPrivateSend` trait; `Cache::flush()` in setUp). Create `Currency` rows with the factory/`Currency::create` pattern used elsewhere in tests, and cover: (a) USDT-TRC20 with image -> USDT/TRX `image_url` = `/storage/currencies/<file>`; (b) no USDT-ERC20 but USDT with image -> USDT/ETH falls back to the base image; (c) ETH/ETH prefers ETH-ERC20 over ETH; (d) full `https://` image_path returned as-is; (e) BTC with null image_path and nothing else -> `image_url` null; (f) inactive currency ignored; (g) the response contains no extra keys (still no `address_regex`); (h) query count for the endpoint with N assets does not grow per asset (`DB::getQueryLog`, currencies queries <= 1; second call served from cache => 0).
  Files: `tests/Feature/PrivateSend/AssetImagesTest.php` (and a minimal assertion in `RoutesFlagTest.php` that `image_url` key exists)
  Verify: `docker exec payment-exchange-app php artisan test --filter=PrivateSend` all pass.

- [ ] 4. Frontend types and component. Add `image_url: string | null` to `PsAsset` in `frontend/lib/privateSend/types.ts`. In `frontend/components/private-send/ui.tsx` add `AssetIcon({ asset, imageUrl, size })`: when `imageUrl` set and not failed render `<img>` in a rounded-full `overflow-hidden bg-white/5` box of `size` px with `onError` -> failed state; else render the existing `AssetBadge`. Reset the failed flag when `imageUrl` changes (`useEffect`). Keep `AssetBadge` exported. In `frontend/lib/privateSend/hooks.ts` add `usePsAssetImage(asset, network): string | null` reading `usePsAssets().data?.data` (same query key, no extra request, `staleTime` already 60s) and finding the matching row.
  Files: `frontend/lib/privateSend/types.ts`, `frontend/components/private-send/ui.tsx`, `frontend/lib/privateSend/hooks.ts`
  Verify: `cd frontend && npx tsc --noEmit` passes (fixtures will fail until step 6, so do steps 4 to 6 before running; if run earlier make `image_url` required and update fixtures in the same step).

- [ ] 5. Use the icon in every view. `AssetSelect.tsx`: button `AssetIcon` (28) and list items (24) use `current.image_url` / `a.image_url`. `PayInInstructions.tsx` line ~30: replace `AssetBadge` with `AssetIcon` using `usePsAssetImage(payin.asset, payin.network)`. Add a small inline icon (size 20, `mr-1.5`, `align-middle`) before the asset text in: `ConfirmStep.tsx` (receive line ~84), `TransferStatusView.tsx` (recipient-gets line ~56), `HistoryList.tsx` (row ~36), `FeeBreakdown.tsx` (receive/deposit lines ~23-25 only if it fits without layout change; skip otherwise), `AmountStep.tsx` (suffix at ~81, size 20). Keep existing text, test ids and aria labels unchanged (icon is `aria-hidden`).
  Files: `frontend/components/private-send/{AssetSelect,PayInInstructions,ConfirmStep,TransferStatusView,HistoryList,FeeBreakdown,AmountStep}.tsx`
  Verify: `cd frontend && npx tsc --noEmit && npx next lint` pass.

- [ ] 6. Frontend tests. Update `frontend/__tests__/privateSend/fixtures.ts` (`image_url` on `USDT_TRX` = `/storage/currencies/cn_usdt_trc20.svg`, `XRP` = `null`). Extend `AssetSelect.test.tsx`: button shows `<img>` for USDT, letter badge `X` for the null one; opening the list shows an img for USDT; firing `error` on the img swaps to the letter badge. Add a test for `usePsAssetImage`/PayIn icon if wrapper utilities exist in `PayInInstructions.test.tsx` (otherwise cover via `PrivateSendWizard.test.tsx`). Keep `copyLint.test.ts` passing (no new user-facing copy; do not add text strings).
  Files: `frontend/__tests__/privateSend/fixtures.ts`, `frontend/__tests__/privateSend/AssetSelect.test.tsx`, plus `PayInInstructions.test.tsx` or `PrivateSendWizard.test.tsx` as needed
  Verify: `cd frontend && npx jest __tests__/privateSend` passes (including `copyLint.test.ts`), then `npx tsc --noEmit` and `npx next lint`.

- [ ] 7. Visual check with Playwright. Local `.env` already has `AGIO_PRIVATE_SEND_ENABLED=true` and `AGIO_PRIVATE_SEND_MODE=mock` (guests disabled, so log in); do not edit it, and if any change becomes necessary restore it and report. Write `.agents/tasks/private-send-images/visual-check.mjs` modeled on `.agents/tasks/mobile-menu-fix/live-check.mjs` (import playwright from that folder's `node_modules`, e.g. run with `NODE_PATH`/`cd` into mobile-menu-fix or `createRequire`). Against the local dev stack (frontend dev URL and backend from `frontend/.env*`; confirm with `docker ps`), log in, open `/private-send`, click the picker, and save screenshots `private-send-picker-desktop.png` (1280x900) and `private-send-picker-mobile.png` (iPhone 13) into `.agents/tasks/private-send-images/`. Also assert at least one `img` inside `[role=listbox]` has `naturalWidth > 0`, and that assets with no DB image show the letter badge. If local dev currency images are missing for USDT-TRC20/USDC, note it (that exercises the fallback) and optionally set a local `image_path` only inside a rolled-back tinker session; never commit data changes. Do not SSH or touch any VPS.
  Files: `.agents/tasks/private-send-images/visual-check.mjs` and the two PNGs
  Verify: `node visual-check.mjs` exits 0 and prints PASS lines; open both PNGs to confirm images are visible.

- [ ] 8. Full verification. `docker exec payment-exchange-app php artisan test --filter=PrivateSend`; `docker exec payment-exchange-app php artisan test --filter=Isolation`; `cd frontend && npx next lint && npx tsc --noEmit && npx jest`.
  Verify: all green; record counts in the report.

- [ ] 9. Report. Write `.agents/tasks/private-send-images/report.md`: files changed, the final mapping table (using the real local DB codes and which candidate won, from a tinker/API query), commands run with results, screenshot paths, and any limits (production has image_path for 1132/1252 currencies; USDT-TRC20 and USDC may lack one locally).
  Files: `.agents/tasks/private-send-images/report.md`
  Verify: file exists and lists every changed file from `git status`.

- [ ] 10. Review, commit, push (after reviewer APPROVED). Stage only named source files (app, tests, frontend changes, and `.agents/tasks/private-send-images/{plan,report}.md` and PNGs if small; never `node_modules`, never the unrelated `.agents/tasks/mobile-menu-fix/*.png`). Commit on `fintechEngineeringIntegration` with message `feat(private-send): show real coin images in asset picker`, then `git push origin fintechEngineeringIntegration`. No force push, no reset.
  Verify: `git status` clean for the staged scope; `git log -1` shows the commit; push succeeds.
