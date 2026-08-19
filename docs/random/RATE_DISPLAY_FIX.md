# USD to BDT Rate Display - Flash Update Fix

## Problem Observed
When loading the subscription page, the BDT amounts initially showed **incorrect rate** (2,428), then corrected to **correct rate** (2,520) after a moment.

**Example:** $20 service
- First display: ৳2,428 (using default fallback rate of 121.4)
- Then updates to: ৳2,520 (using admin-set rate of 126)

## Root Cause
**React Query Caching Issue:**
1. Hook `usePublicSettings()` had a 30-minute stale time
2. Old cached data (with default rate) was displayed immediately
3. Fresh API call was triggered in background
4. When fresh data arrived, component re-rendered with correct rate
5. User saw the "flash" of incorrect data then correct data

## Solution Applied

### 1. **Reduced Stale Time**
**Before:**
```typescript
staleTime: 30 * 60_000  // 30 minute cache
```

**After:**
```typescript
staleTime: 5 * 60_000   // 5 minute cache
gcTime: 30 * 60_000     // Keep in memory 30 min but fetch new data after 5 min
```

This means:
- After 5 minutes, the data is marked as "stale"
- Fresh data is fetched from API immediately
- Users won't see cached data on page load

### 2. **Added Loading State**
Added skeleton loader while settings are being fetched:

```typescript
{settingsLoading ? (
  <div className="h-4 bg-paper2 rounded animate-pulse mb-4 w-24"></div>
) : (
  <p className="text-xs text-muted font-mono mb-4">≈ ৳{bdt(Number(cheapest.price_usd), USD_TO_BDT)}</p>
)}
```

Now instead of showing incorrect rate, the component shows a **loading shimmer** while fetching fresh data.

### 3. **Track Settings Loading State**
Updated the subscription page to track when settings are loading:

```typescript
const { data: settingsRaw, isLoading: settingsLoading } = usePublicSettings()
```

## Behavior After Fix

### **First Page Load:**
1. Services load (showing skeleton placeholders)
2. Settings API call is triggered
3. While waiting: **Loading shimmer** appears instead of incorrect BDT amount
4. Once data arrives: **Correct BDT amount** (126 rate) is displayed
5. ✅ No more "flash" of wrong rate

### **Subsequent Loads (within 5 minutes):**
1. Services load with cached data
2. BDT amounts show immediately (from cache)
3. No loading state needed (data is fresh)

### **After 5 minutes of inactivity:**
1. Settings data marked as stale
2. Fresh API call triggered on page load
3. Loading state shown while fetching
4. Ensures latest rate is always displayed

## Benefits

✅ **No more flash of incorrect rates**
✅ **Users see loading state instead of stale data**
✅ **Fresh rate fetched every 5 minutes**
✅ **Old cached data still used for speed (within 5 min)**
✅ **Graceful degradation to default rate if API fails**
✅ **Better UX with skeleton loaders**

## Files Modified

1. **`frontend/lib/hooks/index.ts`**
   - Changed `usePublicSettings()` stale time from 30 min → 5 min
   - Added `gcTime` to maintain 30 min cache in memory

2. **`frontend/app/(app)/subscription-payments/page.tsx`**
   - Added `settingsLoading` state tracking
   - Added skeleton loader while settings load
   - Prevents displaying stale BDT amounts

## Testing the Fix

### Test 1: First Page Load
1. **Clear browser cache** (Ctrl+Shift+R)
2. **Navigate to** `/subscription-payments`
3. **Expected:** BDT amounts show **loading shimmer** briefly
4. **Then:** Shows **correct rate** (2,520 for $20 service)

### Test 2: Quick Reload (within 5 minutes)
1. **Reload page** (F5)
2. **Expected:** BDT amounts appear **instantly** with correct rate
3. **No loading shimmer** (data is fresh from cache)

### Test 3: After 5+ Minutes
1. **Wait 5 minutes** with page still open
2. **Reload page** (F5)
3. **Expected:** BDT amounts show **loading shimmer** briefly
4. **Then:** Shows **correct rate** (fresh from API)

### Test 4: Admin Updates Rate
1. **Go to admin panel** → Subscription Management
2. **Update rate** (e.g., 130 → 140)
3. **Go back to subscription page**
4. **Expected:** Shows **loading shimmer** while fetching
5. **Then:** Shows **new rate** applied (140)

## Cache Strategy Explained

| Scenario | What Happens |
|----------|--------------|
| First load | Fetch from API, show shimmer, then show data |
| Within 5 min | Use cache, show immediately (no API call) |
| After 5 min | Mark as stale, fetch from API on load, show shimmer |
| Admin changes rate | Cache cleared, fetch fresh, show new rate |
| API fails | Show default rate (121.4) fallback |

## Technical Details

### Stale Time vs Cache Time
- **Stale Time (5 min):** How long before data is "old" and needs refresh
- **GC Time / Cache Time (30 min):** How long to keep data in memory

This combo gives us:
- **Speed:** Use cache for 5 minutes (no API calls)
- **Freshness:** After 5 min, fetch latest from API
- **Efficiency:** Keep data in memory for quick recovery

### Loading Shimmer
The skeleton loader shows:
- Height: 4px
- Background: paper2 color (light gray)
- Animation: pulse effect
- Width: 24px (approximate width of BDT amount)

## Result

✅ **No more flash of incorrect rates**
✅ **Users experience graceful loading state**
✅ **Fresh data fetched every 5 minutes**
✅ **Better UX and faster perceived performance**
✅ **Fallback to 121.4 if API unavailable**

## Current Behavior

| Rate | Source | When |
|------|--------|------|
| 126 | Admin-set | Current (in database) |
| 121.4 | Default fallback | If API fails or not set |

**Status: ✅ FIXED - No more rate flash!**
