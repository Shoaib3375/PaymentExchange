# Market Module Specification & Work Task Plan
**PaymentExchange (AGIO) — Crypto Market, Pair Aggregator & Side-by-Side Exchanger Comparison**

> **Document Version:** 1.1.0  
> **Target Release:** Q4 2026  
> **Stack:** Laravel 13 (REST API + Caching + Provider Aggregator) & Next.js 14 App Router (Tailwind CSS + TanStack Query + SSR)

---

## 1. Executive Summary

This document specifies the end-to-end implementation plan for the **Market Module** in PaymentExchange. The feature replicates and integrates the cryptocurrency market intelligence, real-time liquidity provider comparison engine, and full **Provider Profiles** (featuring processing speed, AML/KYC policies, and platform user reviews):

1. **Tab 1 — Coins (`/market`):** Global crypto market capitalization, 24h price trends, 7d/30d change, 24h volume, 30-day sparkline charts, and instant swap deep-links.
2. **Tab 2 — Pairs (`/market/pairs`):** Top cryptocurrency exchange pairs, live market rates, 24h price changes, best available liquidity provider, total quotes available (e.g., "16 of 20"), average execution time, and prefilled swap actions.
3. **Tab 3 — Exchangers (`/market/exchangers`):** Real-time side-by-side provider quote comparison for benchmark pairs (e.g. 0.1 BTC → ETH) with best-rate badges, dollar difference vs. best offer, settlement speed, supported rate types (fixed vs. floating), and provider profile links.
4. **Provider Profile View (`/market/exchangers/[identifier]` & Profile Drawer):** Deep profile for each exchange partner showing:
   - Operational overview (legal entity, jurisdiction, status, supported pairs).
   - Average processing time & execution speed statistics.
   - AML / KYC policy, verification thresholds, and compliance checks.
   - PaymentExchange verified user reviews, star ratings, score breakdowns, and review submission.

---

## 2. Page & UI Breakdown

### 2.1 View 1: Crypto Market Today (`/market`)

```
+----------------------------------------------------------------------------------------------------+
| Home / Market                                                                                      |
|                                                                                                    |
| Crypto market today                                                                                |
| Prices, market cap and 24-hour change for popular coins. Open a coin to compare exchanger rates.   |
|                                                                                                    |
| [ Crypto market cap   ] [ BTC dominance     ] [ USDT market cap   ] [ Fear and greed index     ]   |
| [ $2.823 T  (-1.60%)  ] [ 59.18 %           ] [ $184.03 B         ] [ 62 (Greed)               ]   |
| [ in 24h              ] [ Oct 14, 2026 UTC  ] [ Oct 14, 2026 UTC  ] [                          ]   |
|                                                                                                    |
|  Coins (active)  |  Pairs  |  Exchangers               [ 1 day ] [ 7 days ] [ 30 days ]  [ Search ]|
|----------------------------------------------------------------------------------------------------|
| #  Coin              Price, USDT   24h      7 days   30 days   Volume 24h   Chart 30d   Action     |
| 1  (B) Bitcoin BTC   $83,620.00   +0.95%   -1.12%   +8.44%    $1.347 T     [~~~green]  [ Swap ]   |
| 2  (E) Ethereum ETH  $2,511.11    +0.93%   -5.65%   +0.85%    $1.329 T     [~~~green]  [ Swap ]   |
| 3  (T) Tether USDT   $0.99931     +0.02%   -0.05%   -0.03%    $52.38 B     [~~~red  ]  [ Swap ]   |
| 4  (B) BNB BNB       $745.07      +0.63%   -3.33%   +3.58%    $616.22 M    [~~~green]  [ Swap ]   |
| 5  (X) XRP XRP       $1.37        +0.52%   -7.19%   +1.66%    $1.67 B      [~~~green]  [ Swap ]   |
| 6  (U) USDC USDC     $0.999813    +0.01%   -0.01%   +0.00%    $17.35 B     [~~~green]  [ Swap ]   |
+----------------------------------------------------------------------------------------------------+
```

#### Key UI Elements:
- **Global Metric Cards (4):**
  1. `Crypto market cap`: Formatted value (e.g., `$2.823 T`), 24h change pill with sign and green/red text.
  2. `BTC dominance`: Percentage (`59.18 %`) and latest UTC timestamp.
  3. `USDT market cap`: Stablecoin supply metric (`$184.03 B`) and UTC timestamp.
  4. `Fear and greed index`: Score `0-100` (e.g., `62`) with textual classification badge (`Greed`, `Neutral`, `Fear`, `Extreme Greed`, `Extreme Fear`).
- **Tab Navigation:** Seamless tab switcher (`Coins`, `Pairs`, `Exchangers`) preserving state/filters.
- **Filters:** Period selection (`1 day`, `7 days`, `30 days`), live debounced search input (`Search a coin`).
- **Table Columns:** `#` (Rank), `Coin` (Icon + Name + Symbol), `Price, USDT`, `24h %`, `7 days %`, `30 days %`, `Volume 24h`, `Chart, 30 days` (compact SVG sparkline), `Swap` action button (navigates to `/exchange?sell=USDT&buy={CODE}`).

---

### 2.2 View 2: Exchange Rates for Popular Crypto Pairs (`/market/pairs`)

```
+----------------------------------------------------------------------------------------------------+
| Home / Market / Pairs                                                                              |
|                                                                                                    |
| Exchange rates for popular crypto pairs                                                            |
| The best rate per coin across exchangers, the number of offers and the average swap time for every |
| pair.                                                                                              |
|                                                                                                    |
| [ Global Market Metric Cards x 4 - synced with Tab 1 ]                                             |
|                                                                                                    |
|  Coins  |  Pairs (active)  |  Exchangers               [ 1 day ] [ 7 days ] [ 30 days ]  [ Search ]|
|----------------------------------------------------------------------------------------------------|
| #  Pair          Rate per coin      24h      Best exchanger   Offers    Avg. time    Action        |
| 1  BTC -> USDT   83,452.4 USDT      +0.95%   [X] Xgram        16 of 20  ~15 min      [ Swap ]      |
| 2  ETH -> USDT   2,506.1 USDT       +0.93%   [S] ShapeBTC     14 of 20  ~17 min      [ Swap ]      |
| 3  USDT -> BTC   0.0000119 BTC      -0.94%   [C] CoinCraddle  16 of 20  ~18 min      [ Swap ]      |
| 4  BNB -> USDT   743.087 USDT       +0.62%   [S] ShapeBTC     12 of 20  ~17 min      [ Swap ]      |
| 5  XRP -> USDT   1.36511 USDT       +0.48%   [B] Baltex       8 of 20   ~30 min      [ Swap ]      |
| 6  USDC -> USDT  0.9967 USDT        -0.01%   [C] Changelly    11 of 20  ~1 h 5 min   [ Swap ]      |
+----------------------------------------------------------------------------------------------------+
```

#### Key UI Elements:
- **Table Columns:**
  - `#`: Rank position.
  - `Pair`: Double circular coin icons (from/to) with label (e.g. `BTC → USDT`).
  - `Rate per coin`: Best live conversion rate with quote unit.
  - `24h`: 24-hour rate fluctuation percentage.
  - `Best exchanger`: Winning liquidity provider for this pair with provider logo and brand name.
  - `Offers`: Number of aggregated providers currently quoting this pair vs. total connected providers (e.g., `16 of 20`).
  - `Avg. time`: Average completion and settlement time (e.g., `~15 min`, `~1 h 5 min`).
  - `Swap` Button: Deep-links directly to `/exchange?sell={FROM}&buy={TO}`.

---

### 2.3 View 3: Crypto Exchangers Side-by-Side Comparison (`/market/exchangers`)

```
+----------------------------------------------------------------------------------------------------+
| Home / Market / Exchangers                                                                         |
|                                                                                                    |
| Crypto exchangers: side-by-side comparison                                                         |
| Payout amount, speed and rate type across exchangers, shown on a 0.1 BTC to ETH swap.              |
| An exchanger's position depends on the pair and the amount.                                        |
|                                                                                                    |
| [ Exchangers compared ] [ Offers on BTC -> ETH ] [ Best to worst gap ] [ Fastest              ]   |
| [ 20                  ] [ 16 of 20             ] [ $96.33           ] [ ≈ 10 min              ]   |
| [ Every rate at once  ] [ 0.1 BTC - UTC        ] [ ChangeHero vs NEAR] [ Exolix on BTC -> ETH ]   |
|                                                                                                    |
|  Coins  |  Pairs  |  Exchangers (active)      [ 0.1 BTC ] [ 0.5 BTC ] [ 1 BTC ]   [ Search Exchanger]|
|----------------------------------------------------------------------------------------------------|
| #  Exchanger      BTC -> ETH, 0.1 BTC    Vs. best     Avg. time    Rate types         Action       |
| 1  [logo] ChangeHero   3.321183 ETH      [Best rate]  ~30 min      Fixed and floating [ Profile ]  |
| 2  [logo] ShapeBTC     3.320367 ETH      -$2.05       ~17 min      Fixed and floating [ Profile ]  |
| 3  [logo] Xgram        3.319701 ETH      -$3.73       ~15 min      Fixed and floating [ Profile ]  |
| 4  [logo] CoinCraddle  3.319369 ETH      -$4.56       ~18 min      Fixed and floating [ Profile ]  |
| 5  [logo] Baltex       3.319186 ETH      -$5.02       ~30 min      Fixed and floating [ Profile ]  |
| 6  [logo] Dualcoin     3.318038 ETH      -$7.91       ~21 min      Fixed and floating [ Profile ]  |
+----------------------------------------------------------------------------------------------------+
```

#### Key UI Elements:
- **Exchanger Comparison Metric Cards (4):**
  1. `Exchangers compared`: Total connected liquidity engines (`20`).
  2. `Offers on benchmark pair`: Available quotes for selected amount (`16 of 20`).
  3. `Best to worst gap`: Financial slippage/saving difference (`$96.33`).
  4. `Fastest`: Top provider by processing speed (`≈ 10 min`, `Exolix`).
- **Benchmark Controls:** Preset quick selectors (`0.1 BTC`, `0.5 BTC`, `1 BTC`) and searchable provider filter.
- **Table Columns:**
  - `#`: Rank order by payout amount (highest first).
  - `Exchanger`: Logo + brand name.
  - `Output Quote`: Calculated net received amount (`3.321183 ETH`).
  - `Vs. best`: Rank #1 gets `Best rate` badge; subsequent rows show monetary delta in USD (`-$2.05`, `-$3.73`).
  - `Avg. time`: Average settlement speed badge.
  - `Rate types`: `Fixed and floating`, `Floating only`, `Fixed only`.
  - `Profile` Button: **Opens the Provider Profile Detail Drawer / Page**.

---

### 2.4 View 4: Exchanger / Provider Profile Detail (`/market/exchangers/[identifier]`)

Clicking the **"Profile"** button on any provider row opens a dedicated slide-over Drawer (or standalone page) presenting detailed provider intelligence:

```
+----------------------------------------------------------------------------------------------------+
| [ < Back to Exchangers ]                                                       [ Swap with Xgram ] |
|                                                                                                    |
|  [LOGO]  Xgram                                                                 Rating: 4.8 / 5.0   |
|          Tier 1 Liquidity Partner · Production Active                          ★★★★★ (142 reviews) |
|          Headquarters: Estonia (EU) · Founded: 2020                                                |
|                                                                                                    |
|----------------------------------------------------------------------------------------------------|
|  1. SPEED & PERFORMANCE METRICS                                                                    |
|  +-----------------------------+ +-----------------------------+ +-------------------------------+ |
|  | Average Swap Time           | | On-Time Completion Rate     | | Blockchain Payout Latency     | |
|  | ~15 minutes                 | | 99.4 %                      | | ~2.5 minutes                  | |
|  | Deposit -> Execution: ~4m   | | 0.6% delayed due to network | | Instant on-chain dispatch    | |
|  +-----------------------------+ +-----------------------------+ +-------------------------------+ |
|                                                                                                    |
|----------------------------------------------------------------------------------------------------|
|  2. AML / KYC CHECK POLICY                                                                         |
|  +-----------------------------------------------------------------------------------------------+ |
|  | [Shield Icon] Compliance Policy: Automated Risk-Based AML                                      | |
|  | • Standard Swaps (< $1,500 equivalent): No account registration or KYC required.               | |
|  | • High Risk / Suspicious Signals: Automated on-chain risk score check (Chainalysis / Elliptic). | |
|  | • Trigger Threshold: If wallet has > 50% darknet/mixer exposure or volume > $10,000.           | |
|  | • Required Verification Docs (if triggered): Passport / National ID + Live Selfie.             | |
|  | • Restricted Jurisdictions: USA, Cuba, Iran, North Korea, Syria, Crimea.                       | |
|  +-----------------------------------------------------------------------------------------------+ |
|                                                                                                    |
|----------------------------------------------------------------------------------------------------|
|  3. PAYMENTEXCHANGE USER REVIEWS & RATINGS                                                         |
|  +-----------------------------------+  +--------------------------------------------------------+ |
|  | Overall Score: 4.8 / 5.0          |  | 5 Stars [========================] 82%                 | |
|  | Based on 142 verified orders      |  | 4 Stars [====] 12%                                     | |
|  |                                   |  | 3 Stars [==] 4%                                        | |
|  | • Speed:           4.9 / 5.0       |  | 2 Stars [=] 1%                                         | |
|  | • Rate Accuracy:   4.8 / 5.0       |  | 1 Star  [=] 1%                                         | |
|  | • Reliability:     4.7 / 5.0       |  |                                                        | |
|  | [ Write a Review ] (verified only)|  |                                                        | |
|  +-----------------------------------+  +--------------------------------------------------------+ |
|                                                                                                    |
|  REVIEWS FEED:                                                                                     |
|  ------------------------------------------------------------------------------------------------  |
|  [★ 5.0]  Alex K.  [Verified Swap: 0.1 BTC -> 3.32 ETH]                        2 days ago          |
|  "Fastest execution I've seen on PaymentExchange. Received ETH in under 12 minutes without any     |
|   spread slippage. Rate was exactly as quoted."                                                    |
|  Helpful? (14) Yes · No                                                                            |
|                                                                                                    |
|  [★ 4.5]  Soren D. [Verified Swap: 1,500 USDT -> USDC]                         1 week ago          |
|  "No KYC prompt, funds were settled quickly on TRC20 network. Great provider."                     |
|  Helpful? (8) Yes · No                                                                             |
+----------------------------------------------------------------------------------------------------+
```

#### Key Profile Components:
1. **Header Overview:**
   - Provider logo, identifier, display name, partner status badge (`Production Active` / `Verified Liquidity Partner`).
   - Supported rate types: Fixed Rate & Floating Rate badges.
   - Total currency pairs supported across networks.
2. **Speed & Performance Section:**
   - `Average Swap Time`: Overall historical duration.
   - Stage breakdown: Time to deposit confirmation, execution time, payout dispatch time.
   - SLA on-time completion percentage (e.g., 99.4%).
3. **AML / KYC Policy & Verification Rules:**
   - No-KYC transaction limit guidelines.
   - Risk scoring criteria (automated transaction monitoring).
   - Document requirements upon high-risk trigger.
   - Geo-restrictions & sanctioned country blacklist.
4. **Platform User Reviews & Rating Engine:**
   - Aggregate star score (1.0 to 5.0).
   - Sub-ratings: **Speed**, **Rate Accuracy**, **Support & Reliability**.
   - Rating distribution bars (5★ through 1★).
   - Verified Swap Badge: Linked to actual completed orders in PaymentExchange (`orders.id`).
   - Filter reviews: All, 5 Stars, 4 Stars, Critical.
   - Review submission modal: Only available to authenticated users who completed an order executed via this provider.

---

## 3. Architecture & Data Strategy

```mermaid
graph TD
    A[External Market Feeds<br/>CoinGecko / CoinMarketCap / Alternative.me] -->|Scheduled Job every 5m| B[Laravel Cache / Redis]
    C[Connected Liquidity Adapters<br/>ChangeNOW, Changelly, FixedFloat, SimpleSwap, Xgram...] -->|QuoteEngine Aggregation| B
    U[Verified Users with Completed Orders] -->|Submit Review| R[provider_reviews Table]
    R --> D[Laravel API Controller<br/>App\Http\Controllers\Api\MarketController]
    B --> D
    D -->|GET /v1/market/overview| E[Next.js Server Component / ISR]
    D -->|GET /v1/market/coins| E
    D -->|GET /v1/market/pairs| E
    D -->|GET /v1/market/exchangers| E
    D -->|GET /v1/market/exchangers/{id}| E
    D -->|GET /v1/market/exchangers/{id}/reviews| E
    E --> F[Market UI Client<br/>Tabs: Coins | Pairs | Exchangers | Provider Profile]
```

### 3.1 Backend Caching Strategy
- **Market Overview Metrics:** Cached for 5 minutes (`market:overview`).
- **Coins List & Sparklines:** Cached for 5 minutes (`market:coins:list`).
- **Pair Rates & Best Exchanger:** Cached for 3 minutes (`market:pairs:list`).
- **Exchanger Benchmark Quotes:** Dynamic cache with 60-second TTL per pair/amount tuple (`market:exchangers:{sell}_{buy}_{amount}`).
- **Provider Reviews & Rating Aggregates:** Cached for 10 minutes per provider (`market:provider:{id}:rating_summary`), invalidated on new approved review.

---

## 4. Backend Implementation (Laravel 13)

### 4.1 Database Migrations

#### Migration 1: Add profile & AML fields to `liquidity_providers`
```php
Schema::table('liquidity_providers', function (Blueprint $table) {
    $table->string('logo_url')->nullable()->after('legal_name');
    $table->string('website_url')->nullable()->after('logo_url');
    $table->year('founded_year')->nullable()->after('jurisdiction');
    $table->string('headquarters')->nullable()->after('founded_year');
    $table->integer('avg_speed_minutes')->default(15)->after('risk_rating');
    $table->decimal('on_time_rate', 5, 2)->default(99.00)->after('avg_speed_minutes');
    $table->text('kyc_policy_summary')->nullable()->after('notes');
    $table->decimal('no_kyc_limit_usd', 12, 2)->nullable()->after('kyc_policy_summary');
    $table->json('restricted_countries')->nullable()->after('no_kyc_limit_usd');
    $table->json('supported_rate_types')->nullable()->after('restricted_countries'); // ["fixed", "floating"]
});
```

#### Migration 2: Create `provider_reviews` table
```php
Schema::create('provider_reviews', function (Blueprint $table) {
    $table->id();
    $table->foreignId('liquidity_provider_id')->constrained('liquidity_providers')->cascadeOnDelete();
    $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
    $table->uuid('order_id')->nullable()->index(); // Links to orders.id for verified swap badge
    $table->unsignedTinyInteger('rating'); // 1 to 5
    $table->unsignedTinyInteger('speed_rating')->default(5);
    $table->unsignedTinyInteger('rate_accuracy_rating')->default(5);
    $table->unsignedTinyInteger('reliability_rating')->default(5);
    $table->string('title', 120);
    $table->text('review_text');
    $table->string('swap_pair', 30)->nullable(); // e.g. "BTC -> ETH"
    $table->decimal('swap_amount_usd', 14, 2)->nullable();
    $table->boolean('is_verified_swap')->default(false);
    $table->unsignedInteger('helpful_votes')->default(0);
    $table->enum('status', ['pending', 'approved', 'rejected'])->default('approved');
    $table->timestamps();

    $table->index(['liquidity_provider_id', 'status', 'created_at']);
});
```

---

### 4.2 Routes (`routes/api.php`)

Add public and authenticated endpoints under `v1`:

```php
Route::middleware('throttle:ref-data')->group(function () {
    // Market Overview
    Route::get('market/overview', [MarketController::class, 'overview']);

    // Coins Table
    Route::get('market/coins', [MarketController::class, 'coins']);

    // Pairs Table
    Route::get('market/pairs', [MarketController::class, 'pairs']);

    // Exchangers Comparison
    Route::get('market/exchangers', [MarketController::class, 'exchangers']);

    // Exchanger / Provider Profile Detail
    Route::get('market/exchangers/{identifier}', [MarketController::class, 'exchangerProfile']);

    // Exchanger Reviews Feed
    Route::get('market/exchangers/{identifier}/reviews', [MarketReviewController::class, 'index']);
});

// Authenticated: Write review & vote
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('market/exchangers/{identifier}/reviews', [MarketReviewController::class, 'store']);
    Route::post('market/reviews/{review}/helpful', [MarketReviewController::class, 'voteHelpful']);
});
```

---

### 4.3 API Data Contracts

#### 1. `GET /v1/market/exchangers/{identifier}`
```json
{
  "data": {
    "identifier": "xgram",
    "name": "Xgram",
    "logo_url": "/icons/exchangers/xgram.png",
    "website_url": "https://xgram.io",
    "status": "production",
    "jurisdiction": "Estonia (EU)",
    "founded_year": 2020,
    "speed": {
      "avg_time_minutes": 15,
      "deposit_detection_minutes": 4,
      "payout_dispatch_minutes": 2.5,
      "on_time_success_rate": 99.4
    },
    "aml_kyc": {
      "policy_type": "Automated Risk-Based",
      "no_kyc_threshold_usd": 1500,
      "summary": "Standard exchanges require no account or identity documents. Automated on-chain risk scoring applies to detect tainted funds.",
      "triggers": [
        "Transactions exceeding $10,000 equivalent",
        "Wallets flagged with > 50% darknet/mixer risk score"
      ],
      "required_documents": [
        "Government-issued Passport or National ID",
        "Live automated facial verification"
      ],
      "restricted_countries": ["USA", "IRN", "PRK", "SYR", "CUB"]
    },
    "ratings": {
      "overall": 4.8,
      "total_reviews": 142,
      "sub_scores": {
        "speed": 4.9,
        "rate_accuracy": 4.8,
        "reliability": 4.7
      },
      "distribution": {
        "5": 116,
        "4": 17,
        "3": 6,
        "2": 2,
        "1": 1
      }
    },
    "rate_types": ["fixed", "floating"],
    "supported_pairs_count": 840
  }
}
```

#### 2. `GET /v1/market/exchangers/{identifier}/reviews`
```json
{
  "data": [
    {
      "id": 1,
      "user_name": "Alex K.",
      "rating": 5,
      "speed_rating": 5,
      "rate_accuracy_rating": 5,
      "title": "Fastest execution I've seen",
      "review_text": "Received ETH in under 12 minutes without any spread slippage. Rate was exactly as quoted.",
      "is_verified_swap": true,
      "swap_pair": "BTC -> ETH",
      "swap_amount_usd": 8345.00,
      "helpful_votes": 14,
      "created_at": "2026-10-12T10:14:00Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 8,
    "total": 142
  }
}
```

#### 3. `POST /v1/market/exchangers/{identifier}/reviews`
**Payload:**
```json
{
  "order_id": "9d4f2b38-e62a-48a0-9721-e0e64177ef31",
  "rating": 5,
  "speed_rating": 5,
  "rate_accuracy_rating": 5,
  "reliability_rating": 5,
  "title": "Seamless instant swap",
  "review_text": "Completed within 10 minutes. Great liquidity."
}
```
*Validation:* Ensures `order_id` belongs to the authenticated user and was executed by this provider in `completed` status to award the **Verified Swap** badge.

---

## 5. Frontend Implementation (Next.js 14 App Router)

### 5.1 Route Structure
```
frontend/app/(marketing)/
  ├── market/
  │   ├── layout.tsx                     # Shared Header, Breadcrumbs, Nav Tabs, Metadata
  │   ├── page.tsx                       # Default to Coins view
  │   ├── coins/
  │   │   └── page.tsx                   # Tab 1: Crypto Market Today
  │   ├── pairs/
  │   │   └── page.tsx                   # Tab 2: Popular Crypto Pairs
  │   └── exchangers/
  │       ├── page.tsx                   # Tab 3: Side-by-Side Exchanger Comparison
  │       └── [identifier]/
  │           └── page.tsx               # Dedicated SEO Provider Profile Page
```

### 5.2 Component Breakdown
1. **`ExchangerProfileDrawer` (`frontend/components/market/ExchangerProfileDrawer.tsx`):**
   - Slide-over panel triggered when clicking "Profile" in the exchangers table.
   - Allows users to inspect provider details, speed stats, AML/KYC policies, and user reviews without losing their place on the comparison table.
   - Includes "Open in dedicated page" link and prominent "Swap with [Provider]" button.
2. **`SpeedStatsCard` (`frontend/components/market/SpeedStatsCard.tsx`):**
   - Displays average time badge with visual step-by-step progress timer (Deposit → Processing → Settlement).
   - Renders 99%+ SLA reliability score.
3. **`AmlKycCard` (`frontend/components/market/AmlKycCard.tsx`):**
   - Clear compliance breakdown: No-KYC limits, automated risk indicators, documentation needed if flagged, and restricted countries pills.
4. **`ProviderReviewsSection` (`frontend/components/market/ProviderReviewsSection.tsx`):**
   - Rating score badge (4.8/5.0) and 5-star distribution progress bars.
   - Sub-score pills (Speed, Rate Accuracy, Reliability).
   - "Write a Review" button that verifies if the logged-in user has eligible orders with this provider.
5. **`ReviewItem` (`frontend/components/market/ReviewItem.tsx`):**
   - User avatar, name, star rating, verified swap badge with pair and amount, review text, date, and helpful vote button.
6. **`WriteReviewModal` (`frontend/components/market/WriteReviewModal.tsx`):**
   - Order selector dropdown (matching orders executed by this provider), star rating pickers, text fields, and submission validation.

---

## 6. Work Breakdown & Milestones

| Milestone | Scope | Deliverables | Status |
|:---|:---|:---|:---:|
| **M1: Backend Market Data Service & Cache** | Laravel backend | Market data provider service (CoinGecko / fallback), Redis cache layer, scheduled command `market:sync-data` | ✅ Complete |
| **M2: API Endpoints & Aggregation Engine** | Laravel backend | `MarketController` with `overview`, `coins`, `pairs`, `exchangers` endpoints & unit tests | ✅ Complete |
| **M3: Provider Review & Profile Backend** | Laravel backend | `provider_reviews` migration, `LiquidityProvider` fields, `MarketReviewController` (list, create, helpful vote), verified order check | ✅ Complete |
| **M4: Frontend Foundation & Shared Components** | Next.js frontend | `market/layout.tsx`, `MarketMetricsBar`, `SparklineChart`, search & period filter pills | ✅ Complete |
| **M5: View 1 — Crypto Market Today** | Next.js frontend | `/market/coins` page, `CoinsTable`, live price formatting, 24h/7d/30d changes, deep-links | ✅ Complete |
| **M6: View 2 — Popular Crypto Pairs** | Next.js frontend | `/market/pairs` page, `PairsTable`, provider badges, offers fraction, duration badges | ✅ Complete |
| **M7: View 3 — Exchangers Comparison** | Next.js frontend | `/market/exchangers` page, `ExchangersTable`, amount presets, best rate vs gap calculation | ✅ Complete |
| **M8: View 4 — Provider Profile, AML/KYC & Reviews** | Next.js frontend | `ExchangerProfileDrawer`, `[identifier]/page.tsx`, `AmlKycCard`, `SpeedStatsCard`, `ProviderReviewsSection`, review modal | ✅ Complete |
| **M9: Navigation, SEO & Verification** | Full-stack | Update `LandingNav`, `sitemap.ts`, mobile responsiveness, E2E browser testing | ✅ Complete |

---

## 7. Acceptance Criteria

- [x] Navigating to `/market` renders the "Crypto market today" page with all 4 summary cards.
- [x] Switching between `Coins`, `Pairs`, and `Exchangers` tabs updates the active state and URL correctly.
- [x] Timeframe toggles (`1 day`, `7 days`, `30 days`) re-query or filter percentage changes accordingly.
- [x] Clicking `Swap` on any coin or pair pre-fills the exchange wizard (`/exchange?sell=...&buy=...`).
- [x] Exchangers view displays real-time quote rankings, computes the dollar gap against the best offer, and allows toggling preset amounts (`0.1 BTC`, `0.5 BTC`, `1 BTC`).
- [x] **Provider Profile:**
  - [x] Clicking "Profile" on any exchanger opens the **Provider Profile Drawer** (and supports direct URL `/market/exchangers/[identifier]`).
  - [x] Profile shows **Average Time** with stage-by-stage timing breakdown and on-time SLA percentage.
  - [x] Profile details the **AML / KYC check policy**: no-KYC thresholds, risk triggers, required verification documents, and country restrictions.
  - [x] Profile displays **PaymentExchange User Reviews & Ratings**: aggregate 5-star score, rating distribution bar, sub-scores (Speed, Rate Accuracy, Reliability).
  - [x] Reviews display a **Verified Swap** badge when linked to a real completed order.
  - [x] Authenticated users with completed orders via this provider can submit a review with rating stars and feedback.
  - [x] Users can upvote reviews as "Helpful".
  - [x] "Swap with [Provider]" button directs to exchange wizard locking or prioritizing this provider.
- [x] Mobile view gracefully stacks the metric cards and drawer panels.
- [x] Public market and provider profile pages are SSR/ISR compatible and indexable with valid meta tags and JSON-LD schema.
