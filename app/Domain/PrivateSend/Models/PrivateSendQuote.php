<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Reverse quote. Never holds a recipient address. access_token_hash is hidden.
 *
 * @property int $id
 * @property string $uuid
 */
class PrivateSendQuote extends Model
{
    protected $table = 'private_send_quotes';

    protected $guarded = [];

    protected $hidden = ['access_token_hash', 'provider_rate_id', 'ip_bucket_hash'];

    protected function casts(): array
    {
        return [
            'provider_valid_until' => 'datetime',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
