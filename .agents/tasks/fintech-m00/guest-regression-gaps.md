# Guest Exchange regression: gaps and open items

Written with the `guest-exchange-regression` test group. Only tests were added. No production file was changed.
Nothing here is a statement of AML, sanctions or regulatory compliance.

## REQUIRES EXPLICIT OWNER APPROVAL

### GAP-1: legacy `POST guest/exchange` requires identity data and a document
- Code: `app/Http/Controllers/Api/Guest/GuestExchangeController.php::store` validates `full_name`, `national_id_number` and `id_document` as required, stores the file under `guest-kyc/`.
- Product requirement: no mandatory registration, KYC onboarding or identity-document upload by default.
- A test that the legacy flow works without an identity document cannot pass without changing the controller. It exists and is skipped:
  `GuestNoRegistrationNoKycTest::test_legacy_guest_exchange_works_without_identity_document` (reason: REQUIRES EXPLICIT OWNER APPROVAL).
- Today's behavior is recorded by `test_current_legacy_guest_exchange_requires_id_document_characterization` (HTTP 422 on `id_document`). If the owner approves a change, update that test in the same commit and un-skip the skipped one.
- Owner decision needed: which flow the frontend uses today, and whether the legacy flow should keep the document requirement.

## NEEDS_VERIFICATION (not decided by engineering)

1. Provider-required verification for one transaction. No code path was found where a provider demands extra verification for a single guest transaction. The only per-transaction paths are `GuestLimitService` (`GUEST_LIMIT_EXCEEDED`, quote left unconsumed) and a non-routable selected provider (order created with no deposit address, log line "manual review required"). Both are characterized in `GuestPerTransactionHandlingTest`. Whether a provider adapter should surface "verification required" explicitly is an owner decision.
2. Sanctions screening, fraud scoring and transaction monitoring for guest orders: no such service is referenced by the guest-only files (`test_current_guest_files_reference_no_sanctions_fraud_or_aml_services_characterization`). Audit observers, ledger v2 and the investigation API deliberately exclude guests. Which controls apply is a compliance decision (FE-M14).
3. Reconciliation sources: whether guest orders enter provider or webhook reconciliation sources was not verified and no test asserts it. The investigation API exclusion is tested.
4. Admin-only actions on guest orders (for example `GET admin/orders`, admin order operations) are out of scope of the governance isolation tests. They are admin routes behind admin auth.
5. `HoldService` is `final`, so it cannot be mocked. `GuestWalletHardeningIsolationTest` fails if the guest flow resolves it from the container and asserts no `wallet_holds` rows.

## ExchangeRequestController boundary
- `ExchangeRequestIndexTest` is untouched. `ExchangeRequestStatusFilterGuestLinkedTest` stays skipped in `setUp()`. `ExchangeRequestBoundaryTest` guards both statically. No new test uses `?status=`.
