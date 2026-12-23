<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Check one real JSON value against openapi.json (#230)
 * ==============================================================================
 *
 * Path: tests/lib/openapi_check.php
 *
 * WHAT IT IS (plain English):
 *   Compares a JSON answer with the description of it in openapi.json and
 *   lists every difference. It understands only the parts of the OpenAPI
 *   language this project uses: $ref, type, nullable, properties, required,
 *   additionalProperties, items, enum, format (date-time, uuid), allOf,
 *   oneOf and anyOf.
 *
 * STRICTER THAN THE OPENAPI STANDARD ON PURPOSE: an object that lists its
 * properties may hold no others, unless it says additionalProperties. That is
 * what finds a field the code sends and the description forgot. An object
 * with no properties listed is free-form and may hold anything.
 *
 * The value must be decoded with json_decode($text) (objects as objects), so
 * that "{}" and "[]" stay different.
 *
 * Loading this file defines functions only.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#230)
 * @see         https://spec.openapis.org/oas/v3.0.3#schema-object
 */

/**
 * 🔗 Follow "$ref": "#/..." until a real description is reached.
 *
 * @param array<string, mixed> $spec The whole openapi.json
 * @param array<string, mixed> $node
 * @return array<string, mixed>
 */
function oaResolve(array $spec, array $node): array
{
    while (isset($node['$ref'])) {
        $target = $spec;
        foreach (explode('/', substr((string) $node['$ref'], 2)) as $part) {
            if (!isset($target[$part])) {
                throw new RuntimeException('openapi.json: unknown $ref ' . $node['$ref']);
            }
            $target = $target[$part];
        }
        $node = $target;
    }

    return $node;
}

/**
 * 🧩 One description with its "allOf" parts folded in, so a field listed by
 *    any part counts as declared.
 *
 * @param array<string, mixed> $spec
 * @param array<string, mixed> $schema
 * @return array<string, mixed>
 */
function oaFlatten(array $spec, array $schema): array
{
    $schema = oaResolve($spec, $schema);
    if (!isset($schema['allOf'])) {
        return $schema;
    }

    $parts = $schema['allOf'];
    unset($schema['allOf']);
    foreach ($parts as $part) {
        $schema = oaMerge($spec, $schema, oaFlatten($spec, $part));
    }

    return $schema;
}

/**
 * 🧩 Two descriptions of the same value put together. A property both list
 *    (an envelope's "data", say) is put together the same way.
 *
 * @param array<string, mixed> $spec
 * @param array<string, mixed> $one
 * @param array<string, mixed> $two
 * @return array<string, mixed>
 */
function oaMerge(array $spec, array $one, array $two): array
{
    $merged = array_merge($one, $two);
    if (isset($one['properties']) && isset($two['properties'])) {
        $properties = $one['properties'];
        foreach ($two['properties'] as $name => $property) {
            if (isset($properties[$name])) {
                $properties[$name] = oaMerge($spec, oaFlatten($spec, $properties[$name]), oaFlatten($spec, $property));
            } else {
                $properties[$name] = $property;
            }
        }
        $merged['properties'] = $properties;
    }
    if (isset($one['required']) || isset($two['required'])) {
        $merged['required'] = array_values(array_unique(array_merge($one['required'] ?? [], $two['required'] ?? [])));
    }

    return $merged;
}

/**
 * 🔎 Every way a value differs from its description.
 *
 * @param array<string, mixed> $spec   The whole openapi.json
 * @param array<string, mixed> $schema The description of this value
 * @param mixed                $value  As decoded by json_decode() (objects as stdClass)
 * @param string               $where  The path to this value, for the message
 * @return array<int, string> Empty when they agree
 */
function oaCheck(array $spec, array $schema, mixed $value, string $where = 'answer'): array
{
    $schema = oaFlatten($spec, $schema);

    $types = [];
    if (isset($schema['type'])) {
        $types = (array) $schema['type'];
    }

    // 🕳️ null is allowed only where the description says so.
    if ($value === null) {
        if (($schema['nullable'] ?? false) === true || in_array('null', $types, true) || ($types === [] && !isset($schema['oneOf']) && !isset($schema['anyOf']))) {
            return [];
        }
        return [$where . ': is null, and is not declared nullable'];
    }

    // 🔀 One of several shapes: it must match at least one of them.
    foreach (['oneOf', 'anyOf'] as $choice) {
        if (isset($schema[$choice])) {
            $closest = null;
            foreach ($schema[$choice] as $option) {
                $problems = oaCheck($spec, $option, $value, $where);
                if ($problems === []) {
                    return [];
                }
                if ($closest === null || count($problems) < count($closest)) {
                    $closest = $problems;
                }
            }
            return array_merge([$where . ': matches none of its ' . $choice . ' shapes'], (array) $closest);
        }
    }

    if ($value instanceof stdClass) {
        $actual = 'object';
    } elseif (is_array($value)) {
        $actual = 'array';
    } elseif (is_string($value)) {
        $actual = 'string';
    } elseif (is_int($value)) {
        $actual = 'integer';
    } elseif (is_float($value)) {
        $actual = 'number';
    } else {
        $actual = 'boolean';
    }

    if ($types !== [] && !in_array($actual, $types, true) && !($actual === 'integer' && in_array('number', $types, true))) {
        return [$where . ': is ' . $actual . ', declared ' . implode('|', $types)];
    }

    $problems = [];
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
        $problems[] = $where . ': "' . json_encode($value) . '" is not one of the listed values';
    }

    if ($actual === 'string' && isset($schema['format'])) {
        if ($schema['format'] === 'date-time' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            $problems[] = $where . ': "' . $value . '" is not a date-time';
        }
        if ($schema['format'] === 'uuid' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) !== 1) {
            $problems[] = $where . ': "' . $value . '" is not a uuid';
        }
    }

    if ($actual === 'array' && isset($schema['items'])) {
        foreach ($value as $index => $item) {
            $problems = array_merge($problems, oaCheck($spec, $schema['items'], $item, $where . '[' . $index . ']'));
        }
    }

    if ($actual === 'object') {
        $fields = get_object_vars($value);
        foreach ($schema['required'] ?? [] as $name) {
            if (!array_key_exists($name, $fields)) {
                $problems[] = $where . '.' . $name . ': is required and missing';
            }
        }
        $properties = $schema['properties'] ?? null;
        $extra      = $schema['additionalProperties'] ?? null;
        foreach ($fields as $name => $field) {
            if ($properties !== null && array_key_exists($name, $properties)) {
                $problems = array_merge($problems, oaCheck($spec, $properties[$name], $field, $where . '.' . $name));
            } elseif (is_array($extra)) {
                $problems = array_merge($problems, oaCheck($spec, $extra, $field, $where . '.' . $name));
            } elseif ($extra === false || ($extra === null && $properties !== null)) {
                $problems[] = $where . '.' . $name . ': is not declared';
            }
        }
    }

    return $problems;
}
