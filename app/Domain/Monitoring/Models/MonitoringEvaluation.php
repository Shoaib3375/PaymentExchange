<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model for monitoring_evaluations. Written only by MonitoringEvaluator. */
class MonitoringEvaluation extends Model
{
    protected $table = 'monitoring_evaluations';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_guest' => 'boolean',
            'triggered' => 'boolean',
            'evidence' => 'array',
            'evaluated_at' => 'datetime',
        ];
    }
}
