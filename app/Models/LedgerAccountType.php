<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chart-of-accounts type (configuration row). PROPOSED rows are inert until a human approves
 * and enables them (FE-M02, Q32/G1).
 *
 * @property string $code
 * @property string $account_class   ASSET|LIABILITY|EQUITY|REVENUE|EXPENSE
 * @property string $normal_side     D|C
 * @property array  $allowed_owner_types
 * @property bool   $allow_negative_default
 * @property string $status          PROPOSED|APPROVED
 * @property bool   $enabled
 */
class LedgerAccountType extends Model
{
    public const CLASSES = ['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE'];
    public const OWNER_TYPES = ['user', 'platform', 'provider', 'treasury', 'exchange'];

    protected $primaryKey = 'code';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'code', 'account_class', 'normal_side', 'allowed_owner_types', 'allow_negative_default',
        'legacy_account_type', 'status', 'enabled', 'approved_by', 'approved_at', 'approval_ref', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'allowed_owner_types'    => 'array',
            'allow_negative_default' => 'boolean',
            'enabled'                => 'boolean',
            'approved_at'            => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->enabled === true && $this->status === 'APPROVED';
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(LedgerAccount::class, 'account_type_code', 'code');
    }
}
