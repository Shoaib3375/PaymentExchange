# Legacy guest identity documents: data governance

Status: TOOLING ONLY. Nothing is deleted, moved, encrypted or opened by default or by the sign-off C workflow. No legal conclusion or compliance claim is made here. Every retention, jurisdiction and legal-basis value is **undecided** and needs qualified legal/compliance approval.

Scope: data collected by the deprecated `POST api/v1/guest/exchange` flow only (`full_name`, `national_id_number`, `email`, an identity document, optional payment proof). `guest/orders` collects none of it and is untouched. Owner decision (written): "Stop new legacy identity-document collection. Inventory existing documents, establish legally required retention, restrict access, encrypt and securely delete after retention expires." See `GUEST_LEGACY_EXCHANGE_RETIREMENT.md` for how collection is stopped.

## 1. Data map (current code)

| Data | Where | Notes |
|---|---|---|
| Identity document file | disk `local` (`storage/app/private`), directory `guest-kyc/`, column `guest_exchanges.id_document_path` | Stored with `storeAs('guest-kyc', <client original file name>)` (`GuestExchangeController.php:60`). |
| Payment proof file | disk `local`, directory `guest-proofs/`, column `guest_exchanges.payment_proof_path` | Same pattern (lines 65, 165). |
| `full_name`, `email`, `receiving_account_name` | `guest_exchanges`, plain text columns | Personal data. |
| `national_id_number` | `guest_exchanges.national_id_number` (text) | The model casts it as `encrypted` (Laravel app-key encryption), so rows written with the current model are ciphertext. `docs/security_issues.md` M-2 still lists it as plain text: **verify against production rows**, rows written before the cast may be plain text. Encryption with `APP_KEY` means key rotation or loss affects readability. |
| Link to requests | `exchange_requests.guest_exchange_id` | Admin exchange views load `guestExchange`. |
| Temp password hash | `guest_exchanges.temp_password_hash` | Only when `wants_account` was requested. |
| Logs | `guest.legacy_exchange.create` log line | PII-free by design and by test. |
| Backups | DB dumps and any file-system backups of `storage/app/private` | Not inventoried here. See section 7. |

Findings in the data map (not changed by this work):

1. **File names come from the client** (`getClientOriginalName()`). A name can embed personal data, and two guests uploading the same file name overwrite each other's stored file. This is a stored-data integrity and privacy issue in the legacy controller. Fixing it changes guest behavior (the controller is protected and not edited here). It is a reason to retire the endpoint rather than patch it. The inventory command never prints file names (hashed ids only).
2. No public-disk exposure found: documents are on the private `local` disk (`storage/app/private`), not `storage/app/public`. No signed or temporary URL is generated for them.

## 2. Access paths and CURRENT access control

All admin routes sit under `Route::prefix('admin')->middleware(['auth:sanctum', 'admin', 'throttle:admin'])` (`routes/api.php:279`). The `admin` alias maps to `EnsureUserIsAdmin` (flag `is_admin` or role `admin`). There is **no specific permission** on the routes below.

| Route | Handler | What it exposes | Specific permission today |
|---|---|---|---|
| `GET admin/kyc/guest-documents` | `Admin\KycController::guestDocuments` | list with `full_name`, `email`, document and proof URLs | none (admin alias only) **FINDING** |
| `GET admin/files/{disk}/{path}` (base64 path) | `Admin\FileServeController::serve` | any file on disks `local` or `private`, including `guest-kyc/` and `guest-proofs/` | none (admin alias only) **FINDING**. It also serves any other file on those disks to any admin. |
| `GET admin/exchange-requests...` | `Admin\ExchangeRequestController` | `guest_exchange` block with name, email, document URL | admin alias only (and any per-route permission the group has) |
| `GET api/v1/guest/exchange/{reference}` | `GuestExchangeController@show` | guest's own exchange status by reference (no token) | none, reference is the credential. Uses `GuestExchangeResource`, which hides the ID number. |

### Restriction added (opt-in, default unchanged)

- New permission name: `view-guest-identity-documents` (config `fintech.guest.identity_documents.access_permission`).
- Flag `fintech.guest.identity_documents.restrict_access` (env `GUEST_IDENTITY_DOCUMENTS_RESTRICT_ACCESS`), **default false**: access is exactly as before.
- When **true**: `guestDocuments` and `FileServeController` (only for paths under the configured document directories, other files are unaffected) answer 403 unless the user has the permission or the role `compliance_officer`, `super_admin` or `super-admin`. Class: `App\Services\IdentityDocuments\LegacyIdentityDocumentAccess`.
- Enabling it changes who can see documents today, so it is an **owner decision**. The permission is not seeded by this change; create and grant it deliberately.
- Every document served and every list view is recorded in `guest_document_events` (`document_served`, `document_list_viewed`, hashed path, actor id, no PII). Logging failures never block the response.

## 3. Inventory method

`php artisan fintech:guest-documents-inventory` (read-only).

- Counts and byte sizes per directory (`guest-kyc`, `guest-proofs`), `guest_exchanges` rows with a document, orphan files (no row), rows pointing to a missing file, an age histogram (<30d, 30-90d, 90-365d, >365d, by file modification time) and the number older than retention (`retention undecided` while `retention_days` is null).
- Never prints names, ID numbers or file names (HMAC-hashed short ids only) and never opens file contents.
- Writes a counts-only JSON report to `storage/app/reports/guest-documents-inventory-<timestamp>.json` and `...-latest.json`, and one `inventory_summary` event.
- Result for this local environment: see the sign-off C report. Production counts need the owner to run the command there.

## 4. Retention model (UNDECIDED)

- `fintech.guest.identity_documents.retention_days` = `null`. The legal basis, duration and starting point (submission date, last transaction, relationship end) are for qualified counsel. Per-jurisdiction values go into `retention_by_jurisdiction` (empty placeholder; not used by any code yet).
- **Legal holds** block deletion: `fintech.guest.identity_documents.legal_holds` with `paths` (exact storage paths) and `guest_exchange_ids`. A held file is never eligible.
- Data-subject erasure requests versus legally required retention: not decided here. Counsel must rule per jurisdiction. The tools provide no erasure shortcut.

## 5. Encryption approach

- `fintech:guest-documents-encrypt` encrypts files **in place** with Laravel's `Encrypter` (AES-256-CBC with HMAC) using a **dedicated key**, not `APP_KEY`: `fintech.guest.identity_documents.encryption_key` (env `GUEST_IDENTITY_DOCUMENTS_ENCRYPTION_KEY`) with identifier `encryption_key_id`. Key creation, storage (vault/KMS) and rotation are owner/security decisions. No key is generated, printed or committed.
- Stored format: `AGIOENC1:<key_id>:<payload>`. Plain legacy files do not start with that marker and keep working.
- Method per file: read, SHA-256 of the plain content, write `<path>.enc-tmp`, read it back, decrypt, compare checksums. Only on a match the original is replaced and the temp file removed. Any failure deletes the temp file, leaves the original untouched and records `file_encrypt_failed`.
- The admin file route decrypts files with the marker transparently when the key is configured (additive; plain files unchanged). **Do not run execute mode before the key is in place and the read path is verified in staging**, otherwise admins would see ciphertext.
- Rollback: decrypt each file with the same key (`LegacyIdentityDocumentCrypto::decrypt`) and write it back. A rollback command is not provided; keep the key until retention ends.
- Honest limit: one key per `key_id` for all files. True per-object (envelope) keys, where each file has its own data key wrapped by a master key, would allow shredding single objects. That is the recommended target design if counsel requires object-level erasure; it needs a key-management service and an owner decision.

## 6. Secure deletion approach

- Overwriting a file is **not reliable** on journaled filesystems, copy-on-write storage, SSDs with wear levelling, snapshots or object storage. Do not claim secure erasure from a plain delete.
- Recommended: **crypto-shredding**. Encrypt, then destroy the key (per object, or per `key_id` batch) when retention ends. Backups holding only ciphertext become unreadable.
- `fintech:guest-documents-purge` deletes files only. It never rewrites database rows. `national_id_number`, `full_name`, `email` and `id_document_path` need a **separate documented procedure** approved by counsel (for example nulling or pseudonymising columns under a reviewed script). No code that rewrites them exists in this change.

## 7. Backups

Documents and `guest_exchanges` rows exist in every backup and replica taken before deletion. Deleting live files does not delete backup copies. Retention must cover backup expiry, or backups must hold only ciphertext whose key is destroyed. Backup inventory and expiry are not covered here: owner/operations decision.

## 8. Tooling safety model

| Command | Default | Mutating mode |
|---|---|---|
| `fintech:guest-documents-inventory` | read-only | none |
| `fintech:guest-documents-encrypt` | dry-run plan (counts, prints a confirm token) | `--execute --confirm=<token>` and `tools_enabled=true` and a configured key |
| `fintech:guest-documents-purge` | dry-run (eligible, held and not-due counts) | `--execute --confirm=<token>` and `tools_enabled=true` and `retention_days` not null, file older than retention, not under legal hold |

The token is an HMAC of the tool and its plan counts: a changed plan invalidates it. `tools_enabled` (`GUEST_IDENTITY_DOCUMENTS_TOOLS_ENABLED`) defaults to false.

Append-only table `guest_document_events` (migration `2027_05_01_000001`): tool, event, mode (`dry_run`, `execute`, `access`), hashed subject, actor id, summary counts. UPDATE, DELETE and TRUNCATE triggers raise `immutable`. `down()` refuses while rows exist. A privileged DBA can bypass triggers (same limitation as the other audit tables).

Rollback of the change: set nothing (all flags default off); `php artisan migrate:rollback --path=database/migrations/2027_05_01_000001_create_guest_document_events_table.php` only works while the table is empty, otherwise export the rows first.

## 9. Decisions needed from the owner / counsel

1. Retention duration, start point and per-jurisdiction rules (counsel). Legal basis for keeping or erasing.
2. Whether `restrict_access` is enabled, and who holds `view-guest-identity-documents`.
3. Key management for document encryption (vault/KMS, rotation, per-object keys or per-batch key), then enabling `tools_enabled`.
4. Procedure for `national_id_number`, name, email and path columns after retention.
5. Treatment of backups and replicas.
6. Handling of the client-name and overwrite finding (retire the endpoint vs patching the protected controller).
7. Data-subject erasure request handling versus mandatory retention.
