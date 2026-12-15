# Frontend container recreated to restore currencies and images behind the backend proxy

The currencies page and currency images broke because the running frontend container predated the `BACKEND_URL: http://app:8000` compose setting from 3c75232. The Next rewrite fell back to `http://localhost:8000`, which inside the container points at itself. The coder recreated the container with `docker compose up -d --no-deps frontend` and changed no source. The backend URL stays hidden, and no revert was needed.

Watch for: the user must recreate the container themselves on other machines (documented in the report; confirmed). The report took no browser screenshot (confirmed). The `/currencies` page renders client-side, so a 200 on the page does not prove it lists items. The proxied data endpoints returned 200, which covers this.

**Verdict**: APPROVED

## High-level view

The root cause is supported by the evidence. The direct backend call returned 200 while the proxied call returned 500 with ECONNREFUSED on 127.0.0.1:8000. That pattern matches the fallback to localhost inside the container. Recreating the container applies the committed env, and no code needed to change.

Scope is clean. The only commit from this step adds the report. `git diff` shows no uncommitted tracked changes, so the user's `.env` and `DatabaseSeeder.php` were neither overwritten nor committed. Nothing in agio-investigation or agio-sentinel was touched. No node or php host processes are running, and the frontend container is up, as expected.

## Issues (0)

No blocking issues.

<details><summary>Details</summary>

## Spot-check

I made one narrow check. `http://localhost:3000/api/v1/currencies` returned 200 with 1,047,905 bytes, and `/currencies` returned 200. Both match the report.

</details>

<details><summary>File map</summary>

- `.agents/tasks/hide-backend-url-regression/report.md`: the only file added by this step's commit 6d1528e.

</details>
