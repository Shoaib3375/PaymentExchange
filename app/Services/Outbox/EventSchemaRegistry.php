<?php

declare(strict_types=1);

namespace App\Services\Outbox;

/**
 * FE-M07 §8 — Event schema registry.
 *
 * A lightweight static registry that maps event_type → schema version metadata.
 * Schema definitions live in config/outbox_schemas.php.
 *
 * Rules:
 *   - currentVersion()   returns the authoritative schema version for a given event type.
 *   - isCompatible()     returns true when the supplied version is in the compatible_versions list.
 *   - allSchemas()       returns the full registry for introspection and testing.
 *   - Unknown event types return false from isCompatible() (strict unknown-rejection).
 *
 * This is NOT a Laravel service provider. It is a plain class with static methods
 * so it can be called from commands, jobs, and middleware without DI overhead.
 */
final class EventSchemaRegistry
{
    /**
     * Return the current (authoritative) schema version for the given event type.
     *
     * Returns '1.0' as a safe default for event types not found in the registry,
     * so pre-registry events are not silently broken.
     */
    public static function currentVersion(string $eventType): string
    {
        $schemas = static::allSchemas();

        return $schemas[$eventType]['current_version'] ?? '1.0';
    }

    /**
     * Check whether a given schema version is compatible with the event type.
     *
     * Returns false for unknown event types (strict rejection) and for schema
     * versions not listed in compatible_versions.
     */
    public static function isCompatible(string $eventType, string $schemaVersion): bool
    {
        $schemas = static::allSchemas();

        if (! isset($schemas[$eventType])) {
            return false;
        }

        return in_array($schemaVersion, $schemas[$eventType]['compatible_versions'] ?? [], true);
    }

    /**
     * Return the full schema registry array.
     *
     * Keys are event_type strings. Values are arrays with:
     *   - current_version:     string   — authoritative version for new events
     *   - compatible_versions: string[] — versions consumers must accept
     *   - description:         string   — human-readable purpose note
     */
    public static function allSchemas(): array
    {
        // Load from config (cached by Laravel's config loader after first access).
        return config('outbox_schemas', []);
    }
}
