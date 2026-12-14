<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Reconciliation record (mutable workflow row). Details are redacted before insert.
 */
class PrivateSendReconciliationRecord extends Model
{
    protected $table = 'private_send_reconciliation_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(PrivateSendTransfer::class, 'transfer_id');
    }
}
