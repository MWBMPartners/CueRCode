<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - An API key works only while its account is active (#229)
 * ==============================================================================
 *
 * Path: tests/test_api_key_account_status.php
 *
 * Runs validateAPIKey() in a separate PHP with a stand-in database (the runner
 * shares one process, so dbQuery() cannot be defined here). The same rule is
 * checked against a real database in
 * tests/integration/qr_code_owner_real_mysql.php (part B2).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#229)
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';

$akReport = testRunPhpChild(<<<'PHP'
requireFn('fn_api_auth.php');

// Stand-ins: one key row, and a note of every statement run.
function hashAPIKey(string $apiKey): string { return 'hash'; }
class AkStatement
{
    public function __construct(private ?array $row) {}
    public function get_result(): self { return $this; }
    public function fetch_assoc(): ?array { return $this->row; }
    public function close(): void {}
}
function dbQuery(string $sql, string $types = '', array $params = []): AkStatement
{
    $GLOBALS['akSql'][] = $sql;
    return new AkStatement($GLOBALS['akRow']);
}

$cases = [
    'active'    => [7, 'active'],
    'suspended' => [7, 'suspended'],
    'pending'   => [7, 'pending'],
    'deleted'   => [7, 'deleted'],
    'missing'   => [7, null],
    'noAccount' => [null, null],
];
$out = [];
foreach ($cases as $name => $case) {
    $akSql = [];
    $akRow = [
        'apiKeyID' => 3, 'apiKeyHash' => 'hash', 'userID' => $case[0], 'accountStatus' => $case[1],
        'rateLimitPerMin' => 60, 'rateLimitPerDay' => 1000, 'isActive' => 1,
        'permissions' => '["generate"]', 'expiresAt' => null, 'isExpired' => 0,
    ];
    $answer = validateAPIKey('cuercode_' . str_repeat('a', 40));
    $writes = 0;
    foreach ($akSql as $sql) {
        if (str_starts_with($sql, 'UPDATE')) {
            $writes++;
        }
    }
    $out[$name] = [$answer['valid'], $writes];
}
echo '@@RESULT@@' . json_encode($out);
PHP, '128M', sys_get_temp_dir());

$akResult = $akReport['result'];
assertTrue(is_array($akResult), 'API key account status: the child process answered (' . $akReport['out'] . ')');

if (is_array($akResult)) {
    assertTrue($akResult['active'] === [true, 1], 'a key of an active account is accepted and its last use noted');
    foreach (['suspended', 'pending', 'deleted', 'missing'] as $akStatus) {
        assertTrue($akResult[$akStatus] === [false, 0], 'a key of a ' . $akStatus . ' account is refused and nothing is written');
    }
    assertTrue($akResult['noAccount'] === [true, 1], 'a key with no account behaves as before');
}
