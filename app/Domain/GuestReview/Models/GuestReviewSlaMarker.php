<?php

declare(strict_types=1);

namespace App\Domain\GuestReview\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per (case, SLA type): marks that an sla_breach was already emitted. */
class GuestReviewSlaMarker extends Model
{
    public const TYPE_INITIAL_REVIEW = 'initial_review';

    public const TYPE_RESOLUTION = 'resolution';

    public const TYPES = [self::TYPE_INITIAL_REVIEW, self::TYPE_RESOLUTION];

    public $timestamps = false;

    protected $table = 'guest_review_sla_markers';

    protected $guarded = ['id'];

    protected $casts = ['emitted_at' => 'datetime'];
}
