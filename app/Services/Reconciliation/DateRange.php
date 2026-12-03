<?php

namespace App\Services\Reconciliation;

use Carbon\Carbon;

/**
 * FE-M08 — DateRange DTO.
 *
 * Represents an inclusive-from, exclusive-to date range used by all
 * reconciliation source fetchers.
 *
 * Convention: from <= record_time < to (half-open interval), consistent
 * with how the source queries use >= :from AND < :to.
 */
final class DateRange
{
    public function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
    ) {
        if ($this->from->greaterThanOrEqualTo($this->to)) {
            throw new \InvalidArgumentException(
                "DateRange: 'from' ({$this->from->toIso8601String()}) must be before " .
                "'to' ({$this->to->toIso8601String()})"
            );
        }
    }

    /**
     * Return true if the given timestamp falls within [from, to).
     */
    public function contains(Carbon $timestamp): bool
    {
        return $timestamp->greaterThanOrEqualTo($this->from)
            && $timestamp->lessThan($this->to);
    }

    /**
     * Return true if this range overlaps with another range.
     * Two ranges overlap if one starts before the other ends.
     */
    public function overlaps(DateRange $other): bool
    {
        return $this->from->lessThan($other->to)
            && $this->to->greaterThan($other->from);
    }

    /**
     * Return the duration in seconds.
     */
    public function durationSeconds(): int
    {
        return (int) $this->from->diffInSeconds($this->to);
    }

    /**
     * Create a DateRange covering an entire UTC day.
     */
    public static function forDay(Carbon $date): self
    {
        return new self(
            from: $date->copy()->startOfDay()->utc(),
            to:   $date->copy()->endOfDay()->utc()->addSecond(),
        );
    }

    public function toArray(): array
    {
        return [
            'from' => $this->from->toIso8601String(),
            'to'   => $this->to->toIso8601String(),
        ];
    }
}
