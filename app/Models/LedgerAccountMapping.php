<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Posting-rule proposal: which account type a leg of a business event uses. PROPOSED and
 * disabled until accounting review; the resolver refuses anything else.
 *
 * @property string $event_type
 * @property string $leg_role
 * @property string $side  D|C
 * @property string $account_type_code
 * @property string $owner_scope
 * @property string $status
 * @property bool   $enabled
 */
class LedgerAccountMapping extends Model
{
    protected $fillable = [
        'event_type', 'leg_role', 'side', 'account_type_code', 'owner_scope', 'status', 'enabled',
        'approved_by', 'approved_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'enabled'     => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function accountType(): BelongsTo
    {
        return $this->belongsTo(LedgerAccountType::class, 'account_type_code', 'code');
    }
}
