<?php

declare(strict_types=1);

namespace App\Domain\Audit\Observers;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Writes financial_audit_entries when a Currency's rate_to_base changes.
 *
 * Notes:
 *  - The Currency model is used directly (ExchangeRateHistory is a separate
 *    append-only snapshot table, not updated in place).
 *  - Only fires when rate_to_base or conversion_rate actually changes.
 *  - Existing spatie activitylog call in CurrencyController::update is NOT removed.
 *  - No PII. Amounts are decimal strings from the decimal:8 cast.
 *
 * Design ref: m03-design.md §D.4.
 */
final class ExchangeRateAuditObserver
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    public function updated(Currency $model): void
    {
        $rateChanged = $model->wasChanged('rate_to_base')
            || $model->wasChanged('conversion_rate');

        if (! $rateChanged) {
            return;
        }

        $this->writer->write(new FinancialAuditEntry(
            action:        'exchange_rate.updated',
            entityType:    Currency::class,
            entityId:      (string) $model->id,
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            beforeState:   [
                'rate_to_base'    => (string) $model->getOriginal('rate_to_base'),
                'conversion_rate' => (string) ($model->getOriginal('conversion_rate') ?? ''),
                'code'            => $model->code,
            ],
            afterState:    [
                'rate_to_base'    => (string) $model->rate_to_base,
                'conversion_rate' => (string) ($model->conversion_rate ?? ''),
                'code'            => $model->code,
            ],
            sourceIp:      request()->ip(),
            requestId:     request()->header('X-Request-ID'),
            correlationId: request()->header('X-Correlation-ID'),
            streamId:      'config:' . now()->format('Y-m'),
        ));
    }

    public function created(Currency $model): void
    {
        $this->writer->write(new FinancialAuditEntry(
            action:     'exchange_rate.created',
            entityType: Currency::class,
            entityId:   (string) $model->id,
            actorId:    Auth::id(),
            actorType:  Auth::id() !== null ? User::class : 'System',
            afterState: [
                'rate_to_base'    => (string) $model->rate_to_base,
                'conversion_rate' => (string) ($model->conversion_rate ?? ''),
                'code'            => $model->code,
            ],
            sourceIp:   request()->ip(),
            requestId:  request()->header('X-Request-ID'),
            streamId:   'config:' . now()->format('Y-m'),
        ));
    }
}
