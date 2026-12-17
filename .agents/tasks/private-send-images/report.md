# Report: real coin images in Private Send

Branch `fintechEngineeringIntegration`. Nothing committed or pushed in this step.

## Files changed

Backend
- `app/Domain/PrivateSend/PrivateSendAssetImages.php` (new): a read-only resolver. It runs one `whereIn` query on `currencies` (`status = active`), cached for 600 s with `Cache::remember` under the key `private_send:asset_images:<sha1 of candidate codes>`. No assets cache existed before, so this is the only cache. It returns `"ASSET|NETWORK" => ?url`.
- `app/Http/Controllers/Api/PrivateSend/AssetController.php`: injects the resolver, resolves images once for `catalog->enabled()`, and adds `image_url` to each row.
- `app/Http/Resources/PrivateSend/AssetResource.php`: adds `image_url` (string|null) to the whitelist.
- `tests/Feature/PrivateSend/AssetImagesTest.php` (new) and `tests/Feature/PrivateSend/RoutesFlagTest.php` (asserts the `image_url` key).

Frontend
- `frontend/lib/privateSend/types.ts`: `PsAsset.image_url: string | null`.
- `frontend/lib/privateSend/hooks.ts`: `usePsAssetImage(asset, network)` and `usePsAssetImages()`. Both read the existing `psKeys.assets` query, so there is no new endpoint.
- `frontend/components/private-send/ui.tsx`: adds `AssetIcon` and `InlineAssetIcon`. `AssetIcon` uses the same pattern as the exchange `CurrencyAvatar`: a plain `<img>`, a `bg-paper ring-1 ring-paper/20` circle, `object-cover`, and `onError` switching to the existing letter `AssetBadge`. It also falls back to the badge when `image_url` is null. `AssetBadge` is unchanged.
- Where the icon now shows:
  - `AssetSelect.tsx`: picker button (28 px) and list (24 px).
  - `AmountStep.tsx`: "You need to send" asset chip.
  - `ConfirmStep.tsx`: "Recipient gets" row.
  - `PayInInstructions.tsx`: replaces the badge.
  - `TransferStatusView.tsx`: "Recipient gets" line.
  - `HistoryList.tsx`: transfers list rows.
  - Inline icons are 18 px. Text, test ids and aria labels are unchanged, and the icons are `aria-hidden`.
- `FeeBreakdown.tsx` was not changed. It is optional in the plan and the task list does not include it.
- Tests changed: `frontend/__tests__/privateSend/{fixtures.ts, AssetSelect, ConfirmStep, HistoryList, PayInInstructions, PayInQrValue, TransferScreen, TransferStatusView}.test.tsx`.
  - `fixtures.ts` gains `image_url` values and an `assetsWrapper()` QueryClient seeded with ASSETS.
  - The `HistoryList` and `TransferScreen` API mocks gain `assets`.

Not touched: compliance, jurisdiction, quote and transfer logic and payloads, `currencies` data, and `.env`. `.env` already had `AGIO_PRIVATE_SEND_ENABLED=true` and `AGIO_PRIVATE_SEND_MODE=mock`, so no edit or restore was needed, which I verified after the run.

## Resolution rule

Candidates are `[ASSET-TAG, ASSET]`. The first candidate is skipped when TAG equals ASSET. TAG uses the same map as `SyncChangeNowCurrencies::normalizeNetworkTag()`:

| Network | TAG |
|---|---|
| ETH | ERC20 |
| BSC | BEP20 |
| TRX | TRC20 |
| SOL | SOL |
| MATIC | MATIC |
| ARBITRUM | ARB |
| OP | OP |
| AVAXC | AVAX |
| BASE | BASE |
| ZKSYNC | ZKSYNC |
| TON | TON |
| ALGO | ALGO |
| anything else | the network name in upper case |

The first candidate with a non-empty `image_path` wins. If none has one, the result is null. URLs follow `getCurrencyImage()`: an `http(s)` path is returned as-is, otherwise the result is `/storage/currencies/<basename>`.

## Asset to currency mapping (local DB, read-only query via `mapping.php`)

| Asset/Network | Candidate 1 (local image_path) | Candidate 2 (local image_path) | Winner, image_url returned |
|---|---|---|---|
| BTC/BTC | BTC (`currencies/cn_btc.svg`) | none | BTC: `/storage/currencies/cn_btc.svg` |
| ETH/ETH | ETH-ERC20 (`cn_eth_erc20.svg`) | ETH (`ss_eth_eth.svg`) | ETH-ERC20: `/storage/currencies/cn_eth_erc20.svg` |
| USDT/ETH | USDT-ERC20 (`cn_usdt_erc20.svg`) | USDT (NULL) | USDT-ERC20: `/storage/currencies/cn_usdt_erc20.svg` |
| USDT/TRX | USDT-TRC20 (NULL) | USDT (NULL) | none: `null`, letter badge "U" |
| USDC/SOL | USDC-SOL (`cn_usdc_sol.svg`) | USDC (NULL) | USDC-SOL: `/storage/currencies/cn_usdc_sol.svg` |
| SOL/SOL | SOL (`cn_sol.svg`) | none | SOL: `/storage/currencies/cn_sol.svg` |
| TON/TON | TON (`cn_ton.svg`) | none | TON: `/storage/currencies/cn_ton.svg` |
| XLM/XLM | XLM (`cn_xlm.svg`) | none | XLM: `/storage/currencies/cn_xlm.svg` |
| XRP/XRP | XRP (`cn_xrp.svg`) | none | XRP: `/storage/currencies/cn_xrp.svg` |
| (future) USDT/BSC | USDT-BEP20 | USDT | not enabled |

USDT/TRX has no image locally because neither USDT-TRC20 nor USDT has one. It goes through the null path and shows the letter badge. In production it will show an image once either row has an `image_path`.

## Commands and results

1. `docker exec payment-exchange-app php artisan test --filter=AssetImagesTest`
   - All 8 tests pass: resolved, base-asset fallback, ETH prefers ETH-ERC20, full URL passthrough, null, disabled currency ignored, key whitelist, and one `currencies` query then 0 on the cached call.
   - The first run failed one test because I used `status = 'inactive'`. The `currencies.status` check allows only `active` and `disabled`, so I fixed the test.
2. `docker exec payment-exchange-app php artisan test --filter=PrivateSend` (run inside the container with output to `/tmp/ps_all.log`, copied to `ps_all.log` here)
   - Result: **135 failed, 218 passed (3066 assertions), 755 s.**
   - All new and changed tests pass: `AssetImagesTest` 8/8, `RoutesFlagTest`, and `PrivateSendIsolationTest` 3/3.
   - The failures come from the test environment, not from this change:
     - The `paymentexchange_test` DB has no `private_send_quotes`, `private_send_transfers` or `private_send_provider_events` tables, although `migrate:status --env=testing` lists the migrations as Ran. The log has 65 + 3 + 2 "relation ... does not exist" errors plus cascading failed-transaction errors. `MigrationsTest::all_five_tables_exist` fails for the same reason.
     - `ConfigDefaultsTest` and `FlagsTest::defaults` expect `private_send.enabled = false`, but the container environment has `AGIO_PRIVATE_SEND_ENABLED=true` from the local `.env`.
     - None of the failing tests touch the assets endpoint. I did not repair the test DB because that is a schema change outside this task.
   - An earlier direct `docker exec ... php artisan test` call from pwsh hung with no output until the tool timeout, so the later runs wrote to a log file.
3. `cd frontend; npx tsc --noEmit`: exit 0.
4. `cd frontend; npx jest __tests__/privateSend`: 18 suites, 189 tests pass, including `copyLint.test.ts`.
   - New tests: picker button and list images, `XRP` letter badge, `onError` switching to the badge, pay-in image and fallback, transfer status image, history row image.
5. `cd frontend; npx jest` (full): 33 suites, 321 tests pass.
6. `cd frontend; npx next lint --dir components/private-send --dir lib/privateSend --dir __tests__/privateSend`: exit 0.
   - One warning, `@next/next/no-img-element` in `ui.tsx`. The exchange's own `<img>` avatars get the same warning.
   - A full `npx next lint` exits 1 because of existing errors in unrelated files (admin pages, referrals, marketing `react/no-unescaped-entities`, and `rules-of-hooks` in `subscription-payment-methods`). None are in the files I changed.
7. Visual check against the local stack: `payment-exchange-frontend` Next dev server on :3000 and `payment-exchange-app` on :8000. I did not SSH anywhere or touch the VPS.
   - Local php-fpm runs with `opcache.validate_timestamps=Off`, so I reloaded it with `posix_kill(<fpm master pid>, SIGUSR2)` inside the local container.
   - After the reload, `curl http://localhost:8000/api/v1/private-send/assets` returns `image_url` on every item, matching the table above.
   - I created a temporary Sanctum token named `ps-visual-check` for local user 1 with `mktoken.php`. I deleted the tokens afterwards with `rmtoken.php` ("deleted 2") and removed the `.token` file.
   - `TOKEN=... node visual-check.mjs` uses Playwright from `../mobile-menu-fix/node_modules` and runs at desktop 1280x900 and on an iPhone 13. **ALL PASS, exit 0.** In both runs, 8 options show a loaded image (`naturalWidth > 0`) and USDT/TRX shows the letter badge "U". The button shows the BTC image.
   - Each `/storage` image takes about 3 s through the Next dev rewrite, so the script waits for the images to finish loading. The direct backend takes 0.04 s.

## Screenshots

- `.agents/tasks/private-send-images/private-send-picker-desktop.png`
- `.agents/tasks/private-send-images/private-send-picker-mobile.png`

Both show the picker open. Bitcoin, Ethereum, Tether (Ethereum), USD Coin (Solana) and Solana show coin images, and Tether (Tron) shows the "U" letter badge.

## Notes for commit

Stage only the source and test files listed above, plus `plan.md` and `report.md` if wanted. Do not stage the `.agents` helpers (`*.php`, `visual-check.mjs`, `ps_all.log`), the screenshots, `node_modules`, the unrelated `.agents/tasks/mobile-menu-fix/*.png`, or `.env`.
