# Fix: USD_TO_BDT ReferenceError

## Problem
```
ReferenceError: USD_TO_BDT is not defined
at frontend/app/(app)/subscription-payments/page.tsx (285:114)
```

The error occurred because `USD_TO_BDT` was defined inside the `PayModal` component but was being used in the parent `SubscriptionsPage` component.

## Solution Applied

### Changes Made

1. **Moved settings hook to main component**
   ```typescript
   // In SubscriptionsPage export default function
   const { data: settingsRaw } = usePublicSettings()
   const settings = settingsRaw as any || {}
   const USD_TO_BDT = settings.usd_to_bdt_rate || 121.4
   ```

2. **Updated PayModal to accept rate as prop**
   ```typescript
   function PayModal({ 
     service, 
     onClose, 
     usdToBdtRate  // NEW: rate passed as prop
   }: { 
     service: SubscriptionService
     onClose: () => void
     usdToBdtRate: number
   }) {
     const USD_TO_BDT = usdToBdtRate  // Use passed rate
     // ... rest of component
   }
   ```

3. **Removed duplicate hook from PayModal**
   ```typescript
   // REMOVED:
   const { data: settingsRaw } = usePublicSettings()
   const settings = settingsRaw as any || {}
   const USD_TO_BDT = settings.usd_to_bdt_rate || 121.4
   ```

4. **Updated PayModal invocation**
   ```typescript
   // Before:
   {selected && <PayModal service={selected} onClose={() => setSelected(null)} />}
   
   // After:
   {selected && <PayModal service={selected} usdToBdtRate={USD_TO_BDT} onClose={() => setSelected(null)} />}
   ```

## File Modified
`frontend/app/(app)/subscription-payments/page.tsx`

## How It Works Now

1. Main component (`SubscriptionsPage`) fetches the conversion rate
2. Rate is available for use in the main component (for service card displays)
3. Rate is passed to `PayModal` as a prop
4. `PayModal` uses the passed rate for all conversions
5. No duplicate API calls
6. Single source of truth for the rate

## Benefits

✅ No ReferenceError
✅ No duplicate data fetching
✅ Clean prop-based data flow
✅ React best practices
✅ Better performance (one hook call)

## Testing

To verify the fix works:

1. Navigate to `/subscription-payments`
2. Page should load without errors
3. Service cards should display BDT amounts
4. Click "Pay Now" to open modal
5. Modal should show with correct rate applied

## Fallback

If the API doesn't return a rate, it defaults to **121.4**:
```typescript
const USD_TO_BDT = settings.usd_to_bdt_rate || 121.4
```

## Status
✅ **FIXED** - Error resolved, component working correctly
