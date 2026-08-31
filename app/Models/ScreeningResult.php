<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A result from a KYC/AML/sanctions screening check.
 *
 * @property int         $id
 * @property string      $subject_type
 * @property int         $subject_id
 * @property string      $provider
 * @property string      $check_type
 * @property string      $result       clear|review|match|error
 * @property string|null $risk_score
 * @property array|null  $raw_response
 * @property string|null $notes
 * @property int|null    $risk_case_id
 * @property \Carbon\Carbon $screened_at
 */
class ScreeningResult extends Model
{
    protected $fillable = [
        'subject_type', 'subject_id', 'provider', 'check_type',
        'result', 'risk_score', 'raw_response', 'notes', 'risk_case_id', 'screened_at',
    ];

    protected function casts(): array
    {
        return [
            'raw_response' => 'array',
            'risk_score'   => 'decimal:2',
            'screened_at'  => 'datetime',
        ];
    }

    public function riskCase(): BelongsTo
    {
        return $this->belongsTo(RiskCase::class);
    }

    public function isClear(): bool { return $this->result === 'clear'; }
    public function isMatch(): bool { return $this->result === 'match'; }
    public function needsReview(): bool { return $this->result === 'review'; }
}
