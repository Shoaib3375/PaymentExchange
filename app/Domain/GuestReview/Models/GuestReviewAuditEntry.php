<?php

declare(strict_types=1);

namespace App\Domain\GuestReview\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model of guest_review_audit_entries. Rows are written only by GuestReviewAuditWriter. */
class GuestReviewAuditEntry extends Model
{
    public $timestamps = false;

    protected $table = 'guest_review_audit_entries';

    protected $guarded = ['id'];

    protected $casts = ['metadata' => 'array', 'created_at' => 'datetime'];
}
