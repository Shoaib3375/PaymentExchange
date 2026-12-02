<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FE-M09a: Permission change history record.
 *
 * Append-only — no updates or soft-deletes.
 *
 * @property int         $id
 * @property int         $user_id
 * @property int|null    $changed_by
 * @property string      $action             GRANTED|REVOKED|ROLE_ASSIGNED|ROLE_REMOVED
 * @property string      $permission_or_role
 * @property string|null $reason
 * @property \Carbon\Carbon $created_at
 */
class PermissionChange extends Model
{
    public const UPDATED_AT = null; // append-only, no updated_at column

    protected $table = 'permission_changes';

    protected $fillable = [
        'user_id',
        'changed_by',
        'action',
        'permission_or_role',
        'reason',
        'ip_address',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
