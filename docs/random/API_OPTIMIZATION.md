# Exchange API Call Optimization

## Problem: Too Many API Calls

### Before Optimization:
- **Initial Load:** 1 API call to fetch currencies
- **When user selects "Send" currency:** N API calls (where N = number of other currencies)
  - Example: With 6 currencies, this means **5 API calls** just to show rates
- **When user enters amount:** 1 more API call for final calculation
- **Total:** 7+ API calls per exchange session

### Example Scenario (6 currencies):
1. Load page → 1 call to `/api/v1/currencies`
2. Select "BDT" as send currency → 5 calls to `/api/v1/exchange/calculate` (for EUR, USD-WISE, USD-VOLET, USDT-TRC20, USDT-BEP20)
3. Enter amount "1000" → 1 call to `/api/v1/exchange/calculate` with amount
4. **Total: 7 API calls**

## Solution: Local Rate Calculation

### Key Insight:
We already have `rate_to_base` for all currencies from the initial API call. We can calculate exchange rates **locally** without hitting the API!

### Algorithm:
```typescript
// Convert: Currency A -> Base (BDT) -> Currency B
const calculateLocalRate = (from: Currency, to: Currency): number => {
    const fromRate = parseFloat(from.rate_to_base)  // e.g., 120 BDT per USD
    const toRate = parseFloat(to.rate_to_base)      // e.g., 130 BDT per EUR
    return fromRate / toRate                         // = 0.923 EUR per USD
}
```

### Example Calculation:
**Question:** How many EUR for 1 USD-WISE?

**Data:**
- 1 USD-WISE = 120 BDT (`rate_to_base`)
- 1 EUR = 130 BDT (`rate_to_base`)

**Calculation:**
```
Rate = USD_rate / EUR_rate
     = 120 / 130
     = 0.923076923 EUR per USD
```

**Result:** 1 USD-WISE → 0.923 EUR

## After Optimization:

### API Calls:
- **Initial Load:** 1 API call to `/api/v1/currencies`
- **When user selects "Send" currency:** **0 API calls** (calculate locally)
- **When user enters amount:** 1 API call for final calculation with fees
- **Total:** 2 API calls per exchange session

### Performance Improvement:
- **Before:** 7+ API calls
- **After:** 2 API calls
- **Reduction:** **71% fewer API calls** (5 calls eliminated)

## Benefits

### 1. **Instant Rate Display**
- No loading spinners
- No waiting for API responses
- Rates appear immediately when selecting currencies

### 2. **Reduced Server Load**
- 71% reduction in API requests
- Lower database queries
- Better scalability

### 3. **Better User Experience**
- Instant feedback
- No lag when browsing currencies
- Smoother interaction

### 4. **Network Efficiency**
- Less bandwidth usage
- Faster page interaction
- Better performance on slow connections

## When API Is Still Called

The API is **only** called when we need:

1. **Initial currency data** (with rate_to_base, fees, limits, etc.)
2. **Final calculation with fees** when user enters amount
   - This includes: buy_percent_charge, sell_percent_charge, fixed charges
   - Backend applies business rules, limits validation
   - Returns: final amount after fees, detailed breakdown

## Implementation Details

### Before (Multiple API Calls):
```typescript
// Made N API calls for N currencies
const { data: sendCurrencyRates } = useQuery({
    queryKey: ['calc-send-currency', fromCurr?.id],
    queryFn: () => {
        return Promise.all(
            activeCurrencies.map(toCurr => 
                ExchangeApi.calculate({...})  // ❌ N API calls
            )
        )
    }
})
```

### After (Local Calculation):
```typescript
// Calculate locally using rate_to_base
const calculateLocalRate = (from: Currency, to: Currency): number => {
    return parseFloat(from.rate_to_base) / parseFloat(to.rate_to_base)
}

// Use in component
if (fromCurr && currency.id !== fromCurr.id) {
    const localRate = calculateLocalRate(fromCurr, currency)
    rate = `1 ${fromCurr.code} → ${localRate.toFixed(8)} ${currency.code}`
}
```

## Trade-offs

### Pros:
✅ 71% fewer API calls
✅ Instant rate display (no loading)
✅ Reduced server load
✅ Better scalability
✅ Lower latency

### Cons:
- Display rates don't include fees (but that's fine - fees are shown when user enters amount)
- Slight difference between display rate and final rate (expected, as final includes fees)

### Why This Is Acceptable:
The display rates are for **browsing and comparison**. When the user actually enters an amount, we call the API to get the **exact calculation with fees**. This is the industry standard approach used by:
- Currency exchange websites
- Crypto exchanges
- Financial platforms

## Monitoring

To verify the optimization is working:

### Browser DevTools:
1. Open Network tab
2. Select a "Send" currency
3. **Should see:** 0 new requests to `/exchange/calculate`
4. Enter an amount
5. **Should see:** 1 request to `/exchange/calculate`

### Expected Network Activity:
```
Initial page load:
  GET /api/v1/currencies         ✓ (1 call)

Select BDT as send currency:
  (no API calls)                 ✓ (0 calls)

Browse receive currencies:
  (no API calls)                 ✓ (0 calls)

Enter amount "1000":
  POST /api/v1/exchange/calculate ✓ (1 call)
```

## Future Enhancements

### Possible Further Optimizations:
1. **Cache currency data** longer (currently 5 minutes)
2. **WebSocket for live rates** if rates change frequently
3. **Batch calculate API** if you need server-side rates for multiple pairs
4. **Service Worker caching** for offline support

---

**Status:** ✅ Implemented
**Performance Gain:** 71% reduction in API calls (7 → 2)
**User Experience:** Instant rate display
**Date:** August 21, 2026
