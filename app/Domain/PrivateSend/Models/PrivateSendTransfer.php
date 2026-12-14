<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Models;

use App\Domain\PrivateSend\Casts\PrivateSendEncrypted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Transfer. Every _enc column is hidden and encrypted with the dedicated Private Send key.
 *
 * @property int $id
 * @property string $uuid
 * @property string $state
 */
class PrivateSendTransfer extends Model
{
    protected $table = 'private_send_transfers';

    protected $guarded = [];

    protected $hidden = [
        'recipient_address_enc', 'recipient_extra_id_enc', 'refund_address_enc', 'refund_extra_id_enc',
        'payin_address_enc', 'payin_extra_id_enc', 'payin_txid_enc', 'payout_txid_enc', 'refund_txid_enc',
        'access_token_hash', 'recipient_hash', 'refund_hash', 'payin_address_hash', 'request_fingerprint',
        'ip_bucket_hash',
    ];

    protected function casts(): array
    {
        return [
            'recipient_address_enc' => PrivateSendEncrypted::class,
            'recipient_extra_id_enc' => PrivateSendEncrypted::class,
            'refund_address_enc' => PrivateSendEncrypted::class,
            'refund_extra_id_enc' => PrivateSendEncrypted::class,
            'payin_address_enc' => PrivateSendEncrypted::class,
            'payin_extra_id_enc' => PrivateSendEncrypted::class,
            'payin_txid_enc' => PrivateSendEncrypted::class,
            'payout_txid_enc' => PrivateSendEncrypted::class,
            'refund_txid_enc' => PrivateSendEncrypted::class,
            'needs_review' => 'boolean',
            'state_changed_at' => 'datetime',
            'create_attempted_at' => 'datetime',
            'create_completed_at' => 'datetime',
            'deposit_deadline_at' => 'datetime',
            'compliance_checked_at' => 'datetime',
            'next_sync_at' => 'datetime',
            'sync_locked_until' => 'datetime',
            'last_synced_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(PrivateSendQuote::class, 'quote_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PrivateSendTransferEvent::class, 'transfer_id')->orderBy('seq');
    }
}
