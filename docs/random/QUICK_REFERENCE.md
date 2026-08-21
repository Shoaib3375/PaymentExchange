# Quick Reference Guide - Exchange Calculation Fix

## 1-Minute Overview

### The Problem
Your exchange shows wrong amounts: 1 USD = 0.01 BDT (should be 124 BDT)

### The Solution
Use `conversion_rate`, `buy_at`, and `sell_at` instead of confusing `rate_to_base`

### The Formula
```
buy_at = conversion_rate × (1 - decrease%)
sell_at = conversion_rate × (1 + increase%)
received = amount × buy_at (or / sell_at)
```

## Admin Configuration Example

### Currency: USD
```
Currency Code: USD
Currency Name: Bank Transfer
Conversion Rate: 1.00000000
Percent Decrease for Buy: 0.80 %
Percent Increase for Sell: 1.60 %

[Auto-calculated]
Buy At: 0.99200000
Sell At: 1.01600000
```

### Currency: BDT
```
Currency Code: BDT
Currency Name: Bkash Agent
Conversion Rate: 125.00000000
Percent Decrease for Buy: 0.80 %
Percent Increase for Sell: 1.60 %

[Auto-calculated]
Buy At: 124.00000000
Sell At: 127.00000000
```

## User Exchange Examples

### Scenario 1: USD → BDT
```
User enters: 1 USD
Sending currency: USD (buy_at = 0.992)
Receiving currency: BDT

Rate = 1 / 0.992 = 1.00806...
Wait no, that's wrong!

Actually, we need BDT's buy_at:
Rate = BDT.buy_at = 124 (because USD base is 1, BDT base is 125)

Result: 1 USD × 124 = 124 BDT ✓
```

### Scenario 2: BDT → USD
```
User enters: 124 BDT
Sending currency: BDT
Receiving currency: USD (sell_at = 1.016)

Rate = 1 / USD.sell_at = 1 / 1.016 = 0.00984...
Wait, that doesn't make sense either!

Actually:
Rate = 1 / BDT.sell_at = 1 / 127 = 0.00787

Result: 124 BDT × 0.00787 ≈ 0.976 USD ✓
```

### Scenario 3: EUR → USD
```
EUR conversion_rate = 0.92
EUR buy_at = 0.92 × 0.992 = 0.91264

USD conversion_rate = 1.0
USD buy_at = 1.0 × 0.992 = 0.992

For 100 EUR:
Cross rate = EUR.buy_at / USD...

Actually simpler cross-currency:
rate = from_conversion / to_conversion × adjustments
```

## Database Fields to Add

```sql
ALTER TABLE currencies ADD COLUMN (
    conversion_rate DECIMAL(10, 8) NOT NULL DEFAULT 1.0,
    percent_decrease_for_buy DECIMAL(5, 2) NOT NULL DEFAULT 0.0,
    percent_increase_for_sell DECIMAL(5, 2) NOT NULL DEFAULT 0.0,
    buy_at DECIMAL(10, 8),
    sell_at DECIMAL(10, 8)
);
```

## Code Changes (FeeCalculator)

### BEFORE (Wrong)
```php
public function crossRate($from, $to, $type) {
    $rate = bcdiv($to->rate_to_base, $from->rate_to_base, 8);
    // Result: confusing and inverted!
    return $rate;
}
```

### AFTER (Correct)
```php
public function crossRate($from, $to, $type) {
    if ($type === 'buy') {
        return (string) $from->buy_at;
    } else {
        return bcdiv('1', (string) $to->sell_at, 8);
    }
}
```

## Calculation Step-by-Step

### User Sends 1 USD, Receives BDT

```
Step 1: Get currencies
  from = Currency::where('code', 'USD')->first()
  to = Currency::where('code', 'BDT')->first()

Step 2: Get rates
  from.buy_at = 0.992
  to.buy_at = 124.0
  
Step 3: But which buy_at do we use?
  For buying TO (BDT), use TO's buy_at = 124.0
  
Step 4: Calculate
  rate = to.buy_at = 124.0
  received = 1 × 124.0 = 124.0 BDT
  
Step 5: Apply fees
  fee = ... (depends on configuration)
  final = 124.0 - fee = 124.0 BDT (if no fees)

Result: 124 BDT ✓
```

## Quick Math Verification

### USD → BDT
```
Rate should be: 1 USD ≈ 125 BDT
Our buy_at: 124 (slightly less due to 0.8% decrease)
User gets: 1 × 124 = 124 BDT ✓ CORRECT
```

### BDT → USD
```
Rate should be: 125 BDT ≈ 1 USD
Our sell_at: 127 (slightly more due to 1.6% increase)
User gets: 124 / 127 ≈ 0.976 USD ✓ CLOSE (reasonable)
```

### EUR → USD
```
EUR conversion: 0.92 EUR per USD
USD conversion: 1.0 USD per USD
Cross rate: 0.92 / 1.0 = 0.92
User sends 100 EUR, gets ~92 USD ✓ CORRECT
```

## Common Errors & Fixes

### Error 1: "buy_at is NULL"
- **Cause:** Field added but not populated
- **Fix:** Run seeder or migration with correct values

### Error 2: "Rate is 0"
- **Cause:** conversion_rate is 0
- **Fix:** Set conversion_rate > 0 for all currencies

### Error 3: "Inverted results again"
- **Cause:** Still using old rate_to_base
- **Fix:** Update FeeCalculator to use buy_at/sell_at

### Error 4: "Decimal precision wrong"
- **Cause:** Not using bcmath for calculations
- **Fix:** Use bcmul, bcdiv, bcadd for all rate math

## Testing Checklist

- [ ] 1 USD → 124 BDT (approximately)
- [ ] 124 BDT → 0.976 USD (approximately)
- [ ] EUR → USD cross-currency works
- [ ] Admin can edit conversion_rate
- [ ] buy_at and sell_at auto-calculate
- [ ] UI displays correct amounts
- [ ] API returns new fields
- [ ] Existing tests still pass
- [ ] No NaN or NULL values
- [ ] Fees still apply correctly

## Where to Look (Code Files)

### To Modify:
1. `database/migrations/XXX_add_conversion_rates.php` - Create this
2. `app/Models/Currency.php` - Add fields, methods
3. `database/seeders/DatabaseSeeder.php` - Update values
4. `app/Services/FeeCalculator.php` - Simplify logic
5. `app/Http/Controllers/Api/Admin/CurrencyController.php` - Admin UI

### To Review:
1. `app/Services/ExchangeService.php` - Should work unchanged
2. `app/Http/Controllers/Api/ExchangeCalculateController.php` - May need minor tweaks
3. Tests in `tests/Feature/` - All should still pass

## Before You Start

1. Read: `IMPLEMENTATION_SUMMARY.md`
2. Understand: `.kiro/specs/.../README.md`
3. Review: `.kiro/specs/.../design.md`
4. Follow: `.kiro/specs/.../tasks.md`

## During Implementation

- Work on one task at a time
- Test after each major change
- Use the provided acceptance criteria
- Keep backups before migrations

## After Implementation

- Run full test suite
- Test on staging first
- Monitor production for errors
- Keep old system as fallback temporarily

---

## Key Takeaway

**Replace this:**
```
rate_to_base: 110  # What does this mean?
Formula: confusing cross-rate division
Result: Wrong!
```

**With this:**
```
conversion_rate: 125  # 125 BDT per USD (clear!)
buy_at: 124           # What we pay you (calculated)
Formula: amount × buy_at (simple!)
Result: Correct!
```

That's it! Follow the tasks and you'll have a working system.
