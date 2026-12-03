<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

/**
 * Minimal JSON Schema validator for the FE-M11.2 contract tests (no external dependency).
 * Supports: type (string or list), properties, required, additionalProperties=false, items,
 * pattern, maxLength. The v1 schema files only use these keywords.
 */
final class MiniJsonSchema
{
    /** @return list<string> validation errors, empty when the value conforms */
    public static function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $errors = [];

        if (isset($schema['type']) && ! self::typeMatches($value, (array) $schema['type'])) {
            return ["{$path}: expected " . implode('|', (array) $schema['type']) . ', got ' . self::typeOf($value)];
        }

        if (is_string($value)) {
            if (isset($schema['pattern']) && preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/', $value) !== 1) {
                $errors[] = "{$path}: '{$value}' does not match pattern {$schema['pattern']}";
            }
            if (isset($schema['maxLength']) && strlen($value) > $schema['maxLength']) {
                $errors[] = "{$path}: longer than {$schema['maxLength']}";
            }
        }

        if (is_array($value) && self::isObject($value)) {
            foreach ($schema['required'] ?? [] as $key) {
                if (! array_key_exists($key, $value)) {
                    $errors[] = "{$path}: missing required property {$key}";
                }
            }
            foreach ($value as $key => $child) {
                if (isset($schema['properties'][$key])) {
                    array_push($errors, ...self::validate($child, $schema['properties'][$key], "{$path}.{$key}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$path}: unexpected property {$key}";
                }
            }
        }

        if (is_array($value) && ! self::isObject($value) && isset($schema['items'])) {
            foreach ($value as $i => $child) {
                array_push($errors, ...self::validate($child, $schema['items'], "{$path}[{$i}]"));
            }
        }

        return $errors;
    }

    /** @param list<string> $types */
    private static function typeMatches(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'string'  => is_string($value),
                'integer' => is_int($value),
                'number'  => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null'    => $value === null,
                'array'   => is_array($value) && ! self::isObject($value),
                'object'  => is_array($value) && self::isObject($value),
                default   => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private static function isObject(array $value): bool
    {
        return $value === [] ? false : array_keys($value) !== range(0, count($value) - 1);
    }

    private static function typeOf(mixed $value): string
    {
        return get_debug_type($value);
    }
}
