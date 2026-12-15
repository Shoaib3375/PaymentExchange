# Classic Exchange authenticated UX redesign

The commit redesigns the authenticated Classic Exchange wizard. It adds one shared `max-w-5xl` container, a labeled step indicator, side-by-side lists with a swap button (stacked on mobile), rate and reserve empty states, initials avatars, search clear and no-results, a dark scrollbar, a sticky Continue bar with a hint, and a pair summary with limits. The change is presentational. `QuoteExchangeWizard`, `GuestExchangeWizard` and `CurrencyPicker` are untouched, and the report says validation, queries and payloads are unchanged.

Watch for: (1) the dark scrollbar and steps 2/3 were not visually verified (possible, low risk); (2) the "My Orders" tab looks clipped at 390px in the mobile screenshot (possible, may predate this change); (3) the BDT image avatar is low contrast on the dark surface (confirmed, cosmetic).

**Verdict**: APPROVED

## High-level view

The wizard now owns a dark surface, so it reads the same on the dark home hero and the light `/exchange` page. Both host pages use a single `max-w-5xl` width when the Classic tab is active, and the Live tab keeps its old widths.

Step 1 always shows the amount, the pair summary and a sticky Continue bar. Continue is disabled until the pair and amount are valid, and a live hint explains why. The existing cross-side filter still prevents the same currency on both sides.

The evidence is present. tsc shows only the baseline `qrcode.react` error. Lint on the changed files has 0 errors. jest passes 258/258. The after screenshots exist for home and `/exchange` at 1280 and 390, and they show no horizontal overflow. The Live and guest renders are included.

<details>
<summary>Issues (3)</summary>

1. **Dark scrollbar unverified** (possible) — headless Chrome hides scrollbars, so check once manually in desktop Chrome.
2. **Steps 2/3 not captured** (possible) — only text colors and the shell changed, but take a screenshot of them at some point.
3. **Mobile tab bar clip and BDT avatar contrast** (possible and confirmed, cosmetic) — "My Orders" is cut off at 390px, and the dark-green BDT image is barely visible on the dark background. Neither blocks approval.

</details>

<details>
<summary>Details</summary>

### Visual result

In the after screenshots the heading, step labels and rows are legible on both hosts. Rates read `0.007423 EUR` and reserves read "Reserve on request", so the old "1…" and "— EUR" are gone. The disabled Continue bar shows the hint "Choose a currency to receive". The pair summary shows BDT → USD-VOLET with rate, reserve and limits "500 – 150,000 BDT". On mobile the lists stack with the swap button between them and the step indicator reads "Step 1 of 3 · Pair & amount".

The `*-full.png` captures place the sticky bar over the lists because of the viewport height. The report explains this and it is expected sticky behavior.

### Evidence gaps

The scrollbar styling is CSS only and was not checked in a real browser. The Docker :3000 dev server will not show the new UI until it recompiles, which the report documents.

</details>

<details>
<summary>File map</summary>

- `frontend/components/shared/AuthenticatedExchangeWizard.tsx`: full presentational redesign
- `frontend/app/(marketing)/AuthCheck.tsx`: Classic-tab container width and greeting card truncation
- `frontend/app/(app)/exchange/page.tsx`: Classic-tab shared width
- `frontend/app/globals.css`: `.scrollbar-dark` utility
- `.agents/tasks/classic-exchange-ux/`: report and screenshots

Full diff: `git show f1b2192`.

</details>
