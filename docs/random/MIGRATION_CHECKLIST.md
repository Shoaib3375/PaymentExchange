# Payment Provider Migration Checklist

## Pre-Deployment

- [ ] **Backup Database**
  ```bash
  php artisan backup:run
  ```

- [ ] **Review all changes**
  - Review `IMPLEMENTATION_SUMMARY.md`
  - Review `PAYMENT_PROVIDERS.md`

- [ ] **Test in development environment**
  ```bash
  php artisan migrate:refresh
  php artisan db:seed
  ```

## Deployment Steps

### 1. Database Migration
- [ ] Run migration
  ```bash
  php artisan migrate
  ```
- [ ] Verify `payment_providers` table created
- [ ] Verify `exchange_requests` updated (provider_code added, payment_method_id removed)
- [ ] Verify `currencies` updated (rate_to_base renamed to rate_to_bdt)

### 2. Seed Payment Providers
- [ ] Run PaymentProviderSeeder
  ```bash
  php artisan db:seed --class=PaymentProviderSeeder
  ```
- [ ] Verify providers exist:
  ```bash
  SELECT * FROM payment_providers;
  ```
  Should return: PayPal (98), Volet (121), MoneyGo (122)

### 3. Cache & Configuration
- [ ] Clear application cache
  ```bash
  php artisan cache:clear
  php artisan config:clear
  ```

- [ ] Clear view cache
  ```bash
  php artisan view:clear
  ```

### 4. Verify API Endpoints

#### Test Payment Providers Endpoint
```bash
curl http://localhost/api/v1/payment-methods
```
Expected response:
```json
{
  "data": [
    {
      "id": 1,
      "name": "PayPal",
      "code": "paypal",
      "wallet_id": "...",
      "rate_to_bdt": 98,
      ...
    }
  ]
}
```

#### Test Exchange Calculation with Provider
```bash
curl -X POST http://localhost/api/v1/exchange/calculate \
  -H "Content-Type: application/json" \
  -d '{
    "type": "buy",
    "from_currency_id": 1,
    "to_currency_id": 3,
    "amount": 100,
    "provider_code": "paypal"
  }'
```
Expected: Returns calculation with provider details

#### Test Admin Provider Management
```bash
curl -H "Authorization: Bearer {token}" \
  http://localhost/api/v1/admin/payment-methods
```
Expected: List of all providers

### 5. Frontend Updates

- [ ] **Update payment method selection**
  - Change from `id` based to `code` based
  - Example: Store `provider_code` instead of `payment_method_id`

- [ ] **Update exchange request form**
  - Replace `payment_method_id` field with `provider_code`
  - Validate provider code exists

- [ ] **Update display logic**
  - Show provider `wallet_id` when selected
  - Display `rate_to_bdt` from provider
  - Update rate calculation UI

- [ ] **Update exchange history view**
  - Change from showing payment method to showing provider
  - Display `provider.wallet_id` if available

### 6. Testing

#### Unit Tests
- [ ] Test PaymentProvider model methods
  - `convertToBdt()`
  - `convertFromBdt()`
  - `scopeActive()`

- [ ] Test FeeCalculator with provider parameter
- [ ] Test ExchangeService with provider code

#### Integration Tests
- [ ] Test exchange calculation endpoint with provider_code
- [ ] Test exchange request creation with provider
- [ ] Test admin provider CRUD operations
- [ ] Test existing exchanges still load (with null provider_code)

#### Manual Tests
- [ ] Create new exchange request with PayPal
- [ ] Create new exchange request with Volet
- [ ] Verify rates calculated correctly
- [ ] Verify wallet ID displayed
- [ ] Admin: Create new provider
- [ ] Admin: Update provider rate
- [ ] Admin: Disable provider

### 7. Data Validation

- [ ] Verify all existing exchanges load correctly
  - Check: SELECT * FROM exchange_requests LIMIT 5
  - Verify: provider_code is NULL for old exchanges

- [ ] Check wallet associations
  - User wallets still linked to currencies (not providers)

- [ ] Verify fee calculations
  - Test buy transaction
  - Test sell transaction
  - Compare with pre-migration rates

### 8. Monitoring

- [ ] Check application logs
  ```bash
  tail -f storage/logs/laravel.log
  ```

- [ ] Monitor error rates
  - No 404s on /api/v1/payment-methods
  - No 422s on exchange endpoints (unless expected)

- [ ] Check API response times
  - Should be similar to before

- [ ] Verify cache hits
  - Payment providers should cache correctly

### 9. Rollback Plan (if needed)

If issues arise:
```bash
php artisan migrate:rollback --step=1
```

This will:
- Restore `payment_methods` table
- Restore `rate_to_base` field (from `rate_to_bdt`)
- Restore `gateway` and `wallet_id` fields in currencies
- Restore `payment_method_id` in exchange_requests

## Post-Deployment

### Documentation
- [ ] Update API documentation
- [ ] Update developer guide
- [ ] Create provider management SOP

### Communication
- [ ] Notify frontend team of API changes
- [ ] Notify admin users of new provider management UI
- [ ] Document provider rates (for reference)

### Monitoring (Week 1)
- [ ] Daily log review
- [ ] Monitor exchange success rate
- [ ] Check provider usage metrics
- [ ] Verify no data inconsistencies

## File Changes Summary

### Models Changed
- ✓ PaymentProvider (renamed from PaymentMethod)
- ✓ ExchangeRequest
- ✓ Currency

### Controllers Changed
- ✓ PaymentMethodController (both user and admin)
- ✓ ExchangeCalculateController
- ✓ ExchangeRequestController (both user and admin)

### Services Changed
- ✓ FeeCalculator
- ✓ ExchangeService

### Resources Changed
- ✓ ExchangeRequestResource

### Database Changed
- ✓ Migration created
- ✓ Seeder created

### Seeders Changed
- ✓ DatabaseSeeder (removed PaymentMethod seeding)
- ✓ PaymentProviderSeeder (created)

## Verification Queries

### Check Migration Success
```sql
-- Verify payment_providers table
SELECT * FROM payment_providers;

-- Verify exchange_requests structure
DESCRIBE exchange_requests;

-- Verify currencies field renamed
DESCRIBE currencies;

-- Verify sample data
SELECT reference, provider_code, amount, receive_amount 
FROM exchange_requests 
LIMIT 5;
```

## Common Issues & Solutions

### Issue: Migration fails on foreign key
**Solution:**
```bash
php artisan migrate:rollback
php artisan migrate
```

### Issue: PaymentProvider model not found
**Solution:**
- Clear autoloader: `composer dump-autoload`
- Restart queue workers

### Issue: Old exchanges show errors
**Solution:**
- Run: `SELECT * FROM exchange_requests WHERE provider_code IS NULL`
- These are fine - they have NULL provider_code for backward compatibility

### Issue: Providers not seeding
**Solution:**
```bash
php artisan db:seed --class=PaymentProviderSeeder
```

### Issue: Frontend still requests payment_method_id
**Solution:**
- Update frontend API calls
- Change `payment_method_id` to `provider_code`
- Restart frontend dev server if needed

## Success Criteria

✓ All migrations run without errors  
✓ Payment providers table populated with 3 default providers  
✓ /api/v1/payment-methods returns providers (not old payment methods)  
✓ Exchange calculation accepts and uses provider_code  
✓ Exchange requests can be created with provider  
✓ Admin can manage providers via API  
✓ Existing exchanges still accessible  
✓ No data loss  
✓ All tests pass  
✓ Frontend updated and working  

## Sign-off

- [ ] Database Team: Verified migration
- [ ] Backend Team: Verified API endpoints
- [ ] Frontend Team: Updated and tested
- [ ] QA Team: Integration tests passed
- [ ] DevOps: Monitoring configured
- [ ] Product: Change documented
