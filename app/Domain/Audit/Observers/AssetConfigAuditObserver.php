<?php

declare(strict_types=1);

namespace App\Domain\Audit\Observers;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Generic config-change observer for AssetNetwork, Currency (non-rate fields),
 * and Network models.
 *
 * Usage — register once per model class in AuditServiceProvider:
 *   AssetNetwork::observe(AssetConfigAuditObserver::class);
 *   Currency::observe(AssetConfigAuditObserver::class);  // for non-rate fields
 *   Network::observe(AssetConfigAuditObserver::class);
 *
 * The observer infers the action prefix from the model's short class name
 * (e.g. AssetNetwork → 'asset_network', Currency → 'currency', Network → 'network').
 *
 * Notes:
 *  - No PII. Only operational config fields (amounts as decimal strings).
 *  - getOriginal() captures pre-update values for before_state.
 *  - deleting fires before the row is removed so we can still read attributes.
 *
 * Design ref: m03-design.md §D.5.
 */
final class AssetConfigAuditObserver
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    public function created(Model $model): void
    {
        $this->write(
            model:  $model,
            action: $this->prefix($model) . '.created',
            before: null,
            after:  $this->safeAttributes($model),
        );
    }

    public function updated(Model $model): void
    {
        // Build before/after from dirty attributes only (less noise).
        $dirty = $model->getDirty();
        if (empty($dirty)) {
            return;
        }

        $before = [];
        $after  = [];
        foreach (array_keys($dirty) as $key) {
            $before[$key] = $this->castToString($model->getOriginal($key));
            $after[$key]  = $this->castToString($model->getAttribute($key));
        }

        $this->write(
            model:  $model,
            action: $this->prefix($model) . '.updated',
            before: $before,
            after:  $after,
        );
    }

    public function deleting(Model $model): void
    {
        $this->write(
            model:  $model,
            action: $this->prefix($model) . '.deleted',
            before: $this->safeAttributes($model),
            after:  null,
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function write(Model $model, string $action, ?array $before, ?array $after): void
    {
        $this->writer->write(new FinancialAuditEntry(
            action:        $action,
            entityType:    $model::class,
            entityId:      (string) $model->getKey(),
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            beforeState:   $before,
            afterState:    $after,
            sourceIp:      request()->ip(),
            requestId:     request()->header('X-Request-ID'),
            correlationId: request()->header('X-Correlation-ID'),
            streamId:      'config:' . now()->format('Y-m'),
        ));
    }

    /**
     * Derive a snake_case action prefix from the model's short class name.
     * e.g. AssetNetwork → 'asset_network', Currency → 'currency'.
     */
    private function prefix(Model $model): string
    {
        $class = class_basename($model);
        // Insert underscore before each uppercase letter that follows a lowercase letter.
        return strtolower((string) preg_replace('/(?<=[a-z])([A-Z])/', '_$1', $class));
    }

    /**
     * Return all non-hidden, non-PII attributes as string-cast key-value pairs.
     *
     * @return array<string,string|null>
     */
    private function safeAttributes(Model $model): array
    {
        $attrs = $model->attributesToArray();
        $result = [];
        foreach ($attrs as $key => $value) {
            $result[$key] = $this->castToString($value);
        }
        return $result;
    }

    private function castToString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (string) $value;
    }
}
