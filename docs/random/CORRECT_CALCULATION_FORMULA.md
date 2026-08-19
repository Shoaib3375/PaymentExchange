# Correct Exchange Calculation Formula (From Reference System)

## Admin Panel Configuration

### Currency Fields
```
Conversion Rate *         → 1 USD = 125.00000000 BDT
Percent Decrease for Buy  → 0.80 %
Percent Increase for Sell → 1.60 %
Buy At                    → 124.00000000 BDT
Sell At                   → 127.00000000 BDT
Add with Automatic Rate   → 0.00 %
Reserve *                 → 5000.00000000 (USD)
Number of Digits After Decimal Point * → 3
Available for sell        → Yes
Available for buy         → Yes
```

## Calculation Logic

### Step 1: Calculate Buy At and Sell At Rates

**Buy At Rate** (what system buys from user):
```
Buy At = Conversion Rate × (1 - Percent Decrease for Buy / 100)
Buy At = 125.00000000 × (1 - 0.80 / 100)
Buy At = 125.00000000 × (1 - 0.008)
Buy At = 125.00000000 × 0.992
Buy At = 124.00000000 BDT per USD ✓
```

**Sell At Rate** (what system sells to user):
```
Sell At = Conversion Rate × (1 + Percent Increase for Sell / 100)
Sell At = 125.00000000 × (1 + 1.60 / 100)
Sell At = 125.00000000 × (1 + 0.016)
Sell At = 125.00000000 × 1.016
Sell At = 127.00000000 BDT per USD ✓
```

### Step 2: Exchange Calculation (User Sends USD → Receives BDT)

**Formula:**
```
Received Amount = Sending Amount × Buy At Rate
Received Amount = 1 USD × 124.00000000 BDT
Received Amount = 124.00000000 BDT ✓
```

This matches the screenshot!

### Step 3: Alternative Scenario (User Sends BDT → Receives USD)

**Formula:**
```
Received Amount = Sending Amount / Sell At Rate
Received Amount = 127 BDT / 127.00000000
Received Amount = 1 USD ✓
```

### Step 4: With Charges Applied (If Applicable)

If there are sending/receiving charges:

**Sending Charge:**
```
Sending Charge = Fixed Charge + (Amount × Percent Charge / 100)
Net Amount = Sending Amount - Sending Charge
```

**Receiving Charge:**
```
Receiving Charge = Fixed Charge + (Received Amount × Percent Charge / 100)
Final Received = Received Amount - Receiving Charge
```

## Data Structure Needed

### Per Currency

```php
currency: {
    code: 'USD',                           // Currency code
    name: 'Bank Transfer',                 // Display name
    conversion_rate: 125.00000000,         // Base conversion rate (relative to what?)
    percent_decrease_for_buy: 0.80,        // Decrease when buying from user
    percent_increase_for_sell: 1.60,       // Increase when selling to user
    buy_at: 124.00000000,                  // Calculated: rate × (1 - decrease%)
    sell_at: 127.00000000,                 // Calculated: rate × (1 + increase%)
    add_with_automatic_rate: 0.00,         // Additional rate adjustment
    reserve: 5000.00000000,                // Available stock in USD
    number_of_digits_after_decimal: 3,     // Display precision
    available_for_sell: true,              // Can user send this?
    available_for_buy: true,               // Can user receive this?
    payment_gateway: 'Manual',             // Payment method
}
```

### For Partner Currency (Receiving)

```php
receiving_currency: {
    code: 'BDT',
    name: 'Bkash Agent',
    buy_at: 124.00000000,  // Use this when converting FROM sending currency
    sell_at: 127.00000000, // Use this when converting TO sending currency
    reserve: 100000.00000000, // BDT reserve
}
```

## Complete Exchange Workflow

### Phase 1: User Selects Currencies and Amount

```
User Input:
- From: USD (Bank Transfer)
- To: BDT (Bkash Agent)
- Amount: 1 USD
```

### Phase 2: Calculate Rates

```
Step 1: Get sending currency (USD)
  - Conversion Rate: 125.00000000
  - Percent Decrease for Buy: 0.80%
  
Step 2: Calculate Buy At rate (what we pay user for USD)
  - Buy At = 125 × (1 - 0.008) = 124.00000000 BDT/USD
  
Step 3: Get receiving currency (BDT)
  - No further calculation needed, use Buy At from USD
```

### Phase 3: Calculate Exchange Amount

```
Received = Amount × Buy At Rate
Received = 1 × 124.00000000 = 124.000 BDT ✓
```

### Phase 4: Validate Limits

```
Sending Amount Limits (USD):
  - Min: 50 USD (from screenshot)
  - Max: 500 USD
  - Check: 1 USD < 50 ❌ BELOW MINIMUM

Receiving Amount Limits (BDT):
  - Min: 5000 BDT
  - Max: 250000 BDT
  - Check: 124 BDT < 5000 ❌ BELOW MINIMUM

Reserve Check (BDT):
  - Available: 100000 BDT
  - Needed: 124 BDT
  - Check: 124 < 100000 ✓ OK
```

### Phase 5: Display Best Rates

Show other providers (Nagad, Islami Bank) for the same sending amount:
```
1 USD = 124.000 BDT (Bkash Agent)
1 USD = 124.000 BDT (Nagad)
1 USD = 124.000 BDT (Islami Bank Bangladesh)
```

All show same rate because they use the same conversion base.

## Key Insight

**The formula is simple:**
1. Get conversion_rate for sending currency
2. Apply percent_decrease_for_buy to get buy_at rate
3. Multiply sending amount × buy_at rate = received amount
4. Apply charges if any
5. Validate against limits and reserve

**The system stores both:**
- `conversion_rate` - Base rate (125 BDT per USD)
- `buy_at` and `sell_at` - Adjusted rates (calculated from conversion_rate and percentages)

## Reverse Scenario (BDT → USD)

If user wants to send BDT and receive USD:

```
Received = Sending Amount / Sell At Rate
Received = 127 BDT / 127.00000000 BDT/USD
Received = 1 USD

OR using reciprocal:
Received = Sending Amount × (1 / Sell At)
Received = 127 × (1 / 127.00000000)
Received = 1 USD ✓
```

## Cross-Currency Example (USD → EUR)

If both currencies have conversion rates:

```
USD:
  - conversion_rate: 1.00
  - buy_at: 0.992 (1 - 0.8%)
  - sell_at: 1.016 (1 + 1.6%)

EUR:
  - conversion_rate: 0.92
  - buy_at: 0.911 (0.92 × (1 - 0.8%))
  - sell_at: 0.935 (0.92 × (1 + 1.6%))

User sends 1 USD, receives EUR:
Rate = USD Buy At / EUR Sell At
Rate = 0.992 / 0.935 = 1.061 EUR per USD

OR simpler:
Rate = Conversion of USD in terms of EUR
Rate = USD conversion_rate / EUR conversion_rate
Rate = 1.00 / 0.92 = 1.087 EUR per USD (base)
Then apply adjustments based on operation type
```

## Implementation in Your System

Your current system:
- Uses `rate_to_base` (relative to base currency)
- Needs to be changed to use:
  - `conversion_rate` (base rate)
  - `buy_at` (conversion_rate × (1 - decrease%))
  - `sell_at` (conversion_rate × (1 + increase%))

The calculation would be:
```php
// Calculate buy_at and sell_at when saving currency
$buy_at = $conversion_rate * (1 - ($percent_decrease_for_buy / 100));
$sell_at = $conversion_rate * (1 + ($percent_increase_for_sell / 100));

// When user exchanges
if ($type === 'buy') {
    // User is buying receiving currency (sending sending currency)
    $received = $amount * $sending_currency->buy_at;
} else {
    // User is selling receiving currency (sending receiving currency)
    $received = $amount / $receiving_currency->sell_at;
}
```

## Summary

**Key fields to add/modify:**
1. `conversion_rate` - Base rate between currencies
2. `percent_decrease_for_buy` - Spread when buying from user
3. `percent_increase_for_sell` - Spread when selling to user
4. `buy_at` - Calculated (conversion_rate × (1 - decrease%))
5. `sell_at` - Calculated (conversion_rate × (1 + increase%))

**Calculation rule:**
- User sends X of currency A
- Receives X × A.buy_at of currency B
- (Or X / B.sell_at if A is receiving currency)

**This is simpler and clearer than your current rate_to_base system!**
