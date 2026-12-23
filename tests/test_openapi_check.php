<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The answer checker itself (#230)
 * ==============================================================================
 *
 * Path: tests/test_openapi_check.php
 *
 * tests/integration/api_contract_real_mysql.php trusts oaCheck()
 * (tests/lib/openapi_check.php). A checker that lets everything through would
 * pass quietly, so this proves it reports each kind of difference.
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'openapi_check.php';

$ocSpec = ['components' => ['schemas' => ['Thing' => [
    'type'       => 'object',
    'required'   => ['id'],
    'properties' => [
        'id'    => ['type' => 'integer'],
        'name'  => ['type' => 'string', 'nullable' => true],
        'at'    => ['type' => 'string', 'format' => 'date-time'],
        'state' => ['type' => 'string', 'enum' => ['on', 'off']],
        'bag'   => ['type' => 'object'],
        'list'  => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
]]]];
$ocRef = ['$ref' => '#/components/schemas/Thing'];
$ocRun = static function (string $json) use ($ocSpec, $ocRef): array {
    return oaCheck($ocSpec, $ocRef, json_decode($json), 'x');
};

assertEquals([], $ocRun('{"id":1,"name":null,"at":"2026-12-23T10:00:00+00:00","state":"on","bag":{"any":1},"list":["a"]}'), 'checker: a matching answer has no differences');
assertEquals(['x.more: is not declared'], $ocRun('{"id":1,"more":2}'), 'checker: a field that is not listed');
assertEquals(['x.id: is string, declared integer'], $ocRun('{"id":"1"}'), 'checker: a wrong type');
assertEquals(['x.id: is null, and is not declared nullable'], $ocRun('{"id":null}'), 'checker: a null where none is allowed');
assertEquals(['x.id: is required and missing'], $ocRun('{}'), 'checker: a required field missing');
assertEquals(['x.bag: is array, declared object'], $ocRun('{"id":1,"bag":[]}'), 'checker: "[]" is not an empty object');
assertEquals(['x.at: "2026-12-23 10:00:00" is not a date-time'], $ocRun('{"id":1,"at":"2026-12-23 10:00:00"}'), 'checker: a date in the database\'s shape');
assertEquals(['x.state: ""maybe"" is not one of the listed values'], $ocRun('{"id":1,"state":"maybe"}'), 'checker: a value that is not listed');
assertEquals(['x.list[0]: is integer, declared string'], $ocRun('{"id":1,"list":[1]}'), 'checker: a wrong item in a list');
assertEquals(
    ['x.other: is not declared'],
    oaCheck($ocSpec, ['allOf' => [$ocRef, ['type' => 'object', 'properties' => ['extra' => ['type' => 'boolean']]]]], json_decode('{"id":1,"extra":true,"other":1}'), 'x'),
    'checker: "allOf" adds its parts\' fields together'
);
