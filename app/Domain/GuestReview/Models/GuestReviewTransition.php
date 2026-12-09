<?php

declare(strict_types=1);

namespace App\Domain\GuestReview\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only state-change row (actor id and role at the time). Updates and deletes are rejected by the database. */
class GuestReviewTransition extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'guest_review_transitions';

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function case()
    {
        return $this->belongsTo(GuestReviewCase::class, 'case_id');
    }
}
