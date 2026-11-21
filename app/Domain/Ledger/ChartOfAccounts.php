<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\AccountTypeNotEnabledException;
use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Domain\Ledger\Exceptions\MappingNotApprovedException;
use App\Models\Currency;
use App\Models\LedgerAccount;
use App\Models\LedgerAccountMapping;
use App\Models\LedgerAccountType;
use Illuminate\Support\Facades\DB;

/**
 * Configurable chart of accounts: validates and creates v2 ledger accounts and resolves
 * posting-rule mappings. Nothing here is called by a live flow (FE-M02 shadow build).
 *
 * Policy is data: account types and mappings come from ledger_account_types and
 * ledger_account_mappings. PROPOSED rows are inert until a human approves and enables them.
 */
class ChartOfAccounts
{
    private const SIDE_BY_CLASS = [
        'ASSET' => 'D', 'EXPENSE' => 'D', 'LIABILITY' => 'C', 'EQUITY' => 'C', 'REVENUE' => 'C',
    ];

    private const MAX_PARENT_DEPTH = 5;

    /**
     * Insert the PROPOSED defaults from config as disabled rows. Idempotent: existing rows
     * (including approved ones) are never modified.
     *
     * @return array{types:int, mappings:int} rows newly inserted
     */
    public function syncProposedDefaults(): array
    {
        $config = (array) config('fintech.ledger.chart_of_accounts', []);
        $types = (array) ($config['types'] ?? []);
        $mappings = (array) ($config['mappings'] ?? []);
        $now = now();

        foreach ($types as $code => [$class, $side, $owners, $allowNegative]) {
            $this->assertTypeDefinition((string) $code, $class, $side, $owners);
        }
        foreach ($mappings as [$event, $role, $side, $typeCode, $scope]) {
            if (! in_array($side, ['D', 'C'], true) || ! array_key_exists($typeCode, $types)) {
                throw new InvalidAccountException("Invalid proposed mapping {$event}/{$role}.");
            }
        }

        $insertedTypes = 0;
        foreach ($types as $code => [$class, $side, $owners, $allowNegative]) {
            $insertedTypes += DB::table('ledger_account_types')->insertOrIgnore([
                'code'                   => $code,
                'account_class'          => $class,
                'normal_side'            => $side,
                'allowed_owner_types'    => json_encode(array_values($owners)),
                'allow_negative_default' => $allowNegative,
                'status'                 => 'PROPOSED',
                'enabled'                => false,
                'notes'                  => 'PROPOSED default. Needs accounting review (Q32/G1) before enabling.',
                'created_at'             => $now,
                'updated_at'             => $now,
            ]);
        }

        $insertedMappings = 0;
        foreach ($mappings as [$event, $role, $side, $typeCode, $scope]) {
            $insertedMappings += DB::table('ledger_account_mappings')->insertOrIgnore([
                'event_type'        => $event,
                'leg_role'          => $role,
                'side'              => $side,
                'account_type_code' => $typeCode,
                'owner_scope'       => $scope,
                'status'            => 'PROPOSED',
                'enabled'           => false,
                'notes'             => 'PROPOSED posting rule. Needs accounting review (Q32/G1) before enabling.',
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);
        }

        return ['types' => $insertedTypes, 'mappings' => $insertedMappings];
    }

    /** Structural validation of a type definition (class, side, owner scopes). */
    public function assertTypeDefinition(string $code, mixed $class, mixed $side, mixed $owners): void
    {
        if (! preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $code)) {
            throw new InvalidAccountException("Invalid account type code {$code}.");
        }
        if (! is_string($class) || ! in_array($class, LedgerAccountType::CLASSES, true)) {
            throw new InvalidAccountException("Invalid account class for {$code}.");
        }
        if ($side !== self::SIDE_BY_CLASS[$class]) {
            throw new InvalidAccountException("Normal side of {$code} does not match class {$class}.");
        }
        if (! is_array($owners) || $owners === [] || array_diff($owners, LedgerAccountType::OWNER_TYPES) !== []) {
            throw new InvalidAccountException("Invalid owner types for {$code}.");
        }
    }

    /**
     * Create (or fetch) a v2 account. Race-safe: INSERT ... ON CONFLICT DO NOTHING, then select.
     * The caller never supplies the code, class or normal side.
     *
     * @throws AccountTypeNotEnabledException type unknown, PROPOSED or disabled
     * @throws InvalidAccountException        any other validation failure
     */
    public function createOrGetAccount(
        string $ownerType,
        ?int $ownerId,
        int $currencyId,
        string $typeCode,
        ?string $purpose = null,
        ?int $parentId = null,
        ?bool $allowNegative = null,
        ?Dimensions $dimensions = null,
    ): LedgerAccount {
        $type = LedgerAccountType::query()->find($typeCode);
        if ($type === null || ! $type->isUsable()) {
            throw new AccountTypeNotEnabledException("Account type {$typeCode} is unknown, PROPOSED or disabled.");
        }

        if (! in_array($ownerType, (array) $type->allowed_owner_types, true)) {
            throw new InvalidAccountException("Owner type {$ownerType} is not allowed for {$typeCode}.");
        }
        if ($ownerType === 'platform' && $ownerId !== null) {
            throw new InvalidAccountException('A platform account has no owner id.');
        }
        if ($ownerType !== 'platform' && ($ownerId === null || $ownerId <= 0)) {
            throw new InvalidAccountException("Owner type {$ownerType} needs a positive owner id.");
        }

        $currency = Currency::query()->find($currencyId);
        if ($currency === null || $currency->status !== 'active' || $currency->asset_key === null) {
            throw new InvalidAccountException('Currency must exist, be active and have an asset key.');
        }
        if ($currency->legacy_pooled && $purpose !== 'pooled_legacy') {
            throw new InvalidAccountException('A legacy pooled currency needs purpose pooled_legacy.');
        }

        if ($purpose !== null && ! preg_match('/^[a-z0-9_]{1,40}$/', $purpose)) {
            throw new InvalidAccountException('Invalid account purpose.');
        }

        $negative = $allowNegative ?? $type->allow_negative_default;
        if ($negative && ! $type->allow_negative_default) {
            throw new InvalidAccountException("{$typeCode} accounts cannot be set to allow negative balances.");
        }

        if ($parentId !== null) {
            $this->assertParent($parentId, $currencyId, $type);
        }

        $dims = $dimensions ?? new Dimensions();
        $code = $this->buildCode($ownerType, $ownerId, (string) $currency->asset_key, $typeCode, $purpose);
        $now = now();

        DB::table('ledger_accounts')->insertOrIgnore([
            'code'              => $code,
            'name'              => $typeCode . ' ' . $ownerType . ($ownerId ? ":{$ownerId}" : '') . ' ' . $currency->asset_key,
            'owner_type'        => $ownerType,
            'owner_id'          => $ownerId,
            'currency_id'       => $currencyId,
            'account_type'      => $this->legacyEnumFor($type),
            'allow_negative'    => $negative,
            'active'            => true,
            'account_type_code' => $typeCode,
            'account_class'     => $type->account_class,
            'normal_side'       => $type->normal_side,
            'parent_id'         => $parentId,
            'purpose'           => $purpose,
            'engine'            => 'v2',
            'dim_provider_id'   => $dims->providerId,
            'dim_treasury_id'   => $dims->treasuryId,
            'dim_exchange_id'   => $dims->exchangeId,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $account = LedgerAccount::query()
            ->where('engine', 'v2')
            ->where('owner_type', $ownerType)
            ->when($ownerId === null, fn ($q) => $q->whereNull('owner_id'), fn ($q) => $q->where('owner_id', $ownerId))
            ->where('currency_id', $currencyId)
            ->where('account_type_code', $typeCode)
            ->when($purpose === null, fn ($q) => $q->whereNull('purpose'), fn ($q) => $q->where('purpose', $purpose))
            ->first();

        if ($account === null) {
            throw new InvalidAccountException('Account could not be created (code collision with a different account).');
        }

        return $account;
    }

    /**
     * Resolve the account type for a business event leg. Only APPROVED and enabled mappings whose
     * account type is also usable are returned.
     *
     * @throws MappingNotApprovedException
     */
    public function resolveMapping(string $eventType, string $legRole, string $side): LedgerAccountType
    {
        $mapping = LedgerAccountMapping::query()
            ->where('event_type', $eventType)
            ->where('leg_role', $legRole)
            ->where('side', $side)
            ->first();

        if ($mapping === null || $mapping->enabled !== true || $mapping->status !== 'APPROVED') {
            throw new MappingNotApprovedException("No approved mapping for {$eventType}/{$legRole}/{$side}.");
        }

        $type = $mapping->accountType;
        if ($type === null || ! $type->isUsable()) {
            throw new MappingNotApprovedException("Mapped account type {$mapping->account_type_code} is not enabled.");
        }

        return $type;
    }

    private function assertParent(int $parentId, int $currencyId, LedgerAccountType $type): void
    {
        $parent = LedgerAccount::query()->find($parentId);
        if ($parent === null || ! $parent->isV2()) {
            throw new InvalidAccountException('Parent account must be an existing v2 account.');
        }
        if ((int) $parent->currency_id !== $currencyId) {
            throw new InvalidAccountException('Parent account must have the same currency.');
        }
        if ($parent->account_class !== $type->account_class) {
            throw new InvalidAccountException('Parent account must have a compatible class.');
        }

        $depth = 1;
        $cursor = $parent;
        while ($cursor->parent_id !== null) {
            if (++$depth > self::MAX_PARENT_DEPTH) {
                throw new InvalidAccountException('Account hierarchy is too deep.');
            }
            $cursor = LedgerAccount::query()->findOrFail($cursor->parent_id);
        }
    }

    private function buildCode(string $ownerType, ?int $ownerId, string $assetKey, string $typeCode, ?string $purpose): string
    {
        $slug = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $assetKey), '-'));

        return strtoupper($ownerType) . ($ownerId !== null ? "-{$ownerId}" : '')
            . '-' . $slug . '-' . $typeCode
            . ($purpose !== null ? '-' . strtoupper($purpose) : '');
    }

    /**
     * The legacy account_type enum column is NOT NULL and cannot be extended. v2 accounts store
     * a neutral legacy placeholder; the authoritative classification is account_type_code.
     * The placeholder is never read by v2 code and never implies a legacy sign convention.
     */
    private function legacyEnumFor(LedgerAccountType $type): string
    {
        return 'suspense';
    }
}
