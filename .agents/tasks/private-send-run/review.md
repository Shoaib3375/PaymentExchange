# AGIO Private Send, steps 0 to 15 (pass 2)

Private Send is added as a flag-gated module (default off, mode mock) with 191 new files and two edited existing files. Backend, migrations, jobs, admin endpoints, outbox, metrics, and Next.js pages are included. Steps 16-18 are not present.

Watch for: frontend `npm run lint` and `npm run build` exit 1 on untouched files, and the "pre-existing" claim was not demonstrated at the base commit (LOW, likely). `phpunit.private-send.xml` is untracked in the worktree (LOW, confirmed).

**Verdict**: APPROVED

## High-level view

The change is additive. `git diff --name-status base...HEAD` shows only `A` entries plus two `M`: `bootstrap/providers.php` (a `use` line plus a flag-gated 3-line provider registration copied from the Reconciliation precedent) and `.env.example` (appended names, which the proposal lists as optional). There are 0 deletions. No existing test, route file, config file, nav file or ledger file is touched. The only new config is `config/private_send.php`.

Flag and mode defaults are `AGIO_PRIVATE_SEND_ENABLED=false` and `AGIO_PRIVATE_SEND_MODE=mock`. Live creation passes through `PrivateSendProviderResolver::resolveForCreate`, which calls `LiveCreateLock::assertAllows` before it returns the real adapter. The lock checks the extra env `AGIO_PRIVATE_SEND_LIVE_CREATE_ENABLED` (default false) and a user allow-list. Mock and sandbox never return the adapter that can POST. Status reads select the adapter by the mode the transfer was created in, so a mock id is never sent to the provider.

Addresses use the `PrivateSendEncrypted` cast with a dedicated data key. Outside local and testing, a missing key throws, so there is no silent fallback to APP_KEY in production. The status path is a config value defaulting to the header-auth `/v2/exchange/by-id`, and the v1 path-key URL is unsupported. End-user IP forwarding is off by default. Verification evidence is complete and consistent: 276 PHPUnit tests, the isolation test, and guest regression suites identical to baseline with the flag off and on.

<details>
<summary>Issues (3)</summary>

1. **Frontend lint/build failure unproven as pre-existing (LOW, likely)**: `npm run lint` and `npm run build` exit 1 on untouched files. The coder could not run the base commit. Have the owner or CI confirm the same failure on main, since CI may gate on `next build`.
2. **Untracked scratch phpunit config (LOW, confirmed)**: `phpunit.private-send.xml` is untracked in the worktree. Keep it out of the branch, or document it. It is correctly not committed.
3. **Concurrency and worker paths untested (LOW, confirmed)**: no parallel-create test, and no Horizon worker run. The coder disclosed both. Cover them in the staging gate (G).

</details>

<details>
<summary>Details</summary>

### Spot-checks performed

Spot-checks covered the diff status list (only A plus two M), the providers.php diff, `config/private_send.php` defaults, the resolver and live lock, the encrypted cast key handling, and a grep of new code for float casts. Float casts found by the grep were all in existing controllers outside the diff. No anonymity wording was found in new frontend sources. The copy-lint test and mutation check are reported in verification.md. The suites were not re-run, per instructions.

### Frontend lint and build

The verification reports that the failures sit in files this branch does not touch, and that the new directories lint clean and `next build --no-lint` succeeds. The reasoning holds because the diff adds frontend files only. It is still an inference, not a measured baseline.

### Not tested

Real worker execution, a real sanctions vendor, loading dashboards into Grafana, and two parallel creates. All are disclosed, and none is blocking for steps 0 to 15.

</details>

<details>
<summary>File map</summary>

191 added files under `app/Domain/PrivateSend`, `app/Http`, `app/Providers/PrivateSendServiceProvider.php`, `config/private_send.php`, five additive migrations, `frontend/` private-send pages, components and `__tests__/privateSend`, tests, and monitoring JSON/YAML. Modified: `bootstrap/providers.php`, `.env.example`. Full diff: `git diff b2c2dd6...HEAD`.

</details>
