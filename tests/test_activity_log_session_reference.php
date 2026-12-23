<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The activity log never stores a real session id (#227)
 * ==============================================================================
 *
 * Path: tests/test_activity_log_session_reference.php
 *
 *   1. In a child PHP process with a real session and a stand-in database,
 *      logActivity() binds a 16-character SHA-256 reference, never the id.
 *   2. The sign-in token in /account/sessions/{token}, and one-time link
 *      values in the address, are not stored in either log.
 * The clean-up of older rows is checked against a real database by
 * tests/integration/email_queue_real_mysql.php (scenario 12f).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#227)
 * @see         web/CueRCode.net/_functions/fn_activity_log.php
 */

requireFn('fn_log_mask.php');

// 👶 A child process: this run must never define dbQuery() itself.
$asrChild = <<<'PHP'
<?php
function dbQuery(string $sql, string $types = '', array $params = []): object
{
    $GLOBALS['asrParams'] = $params;
    return new class {
        public int $affected_rows = 1;
        public function close(): void
        {
        }
    };
}
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path($argv[2]);
require $argv[1] . 'fn_activity_log.php';
$_SERVER['REQUEST_URI'] = '/api/v1/account/sessions/' . str_repeat('ab', 32) . '?token=OneTimeSecret&page=2';
logActivity('asr_without_session', 'DELETE /api/v1/account/sessions/' . str_repeat('ab', 32), 'api', null, ['route' => 'account/sessions/' . str_repeat('ab', 32)]);
$without = $GLOBALS['asrParams'];
session_start();
$id = session_id();
$written = logActivityChecked('asr_with_session');
$with = $GLOBALS['asrParams'];
session_destroy();
echo json_encode(['id' => $id, 'written' => $written, 'with' => $with, 'without' => $without]);
PHP;

$asrDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_asr_' . bin2hex(random_bytes(4));
mkdir($asrDir, 0700);
$asrFile = $asrDir . DIRECTORY_SEPARATOR . 'child.php';
file_put_contents($asrFile, $asrChild);
$asrOutput = (string) shell_exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($asrFile) . ' '
    . escapeshellarg(CUERCODE_FUNCTIONS_DIR) . ' ' . escapeshellarg($asrDir)
);
foreach ((array) glob($asrDir . DIRECTORY_SEPARATOR . '*') as $asrLeft) {
    unlink((string) $asrLeft);
}
rmdir($asrDir);

$asrResult = json_decode($asrOutput, true);
assertTrue(is_array($asrResult) && $asrResult['id'] !== '', '#227: the child process started a session and answered: ' . substr($asrOutput, 0, 300));

if (is_array($asrResult)) {
    $asrReference = substr(hash('sha256', (string) $asrResult['id']), 0, 16);
    assertTrue($asrResult['written'], '#227: the line is written');
    assertTrue(in_array($asrReference, $asrResult['with'], true), '#227: the stored value is the hashed reference, as in the error log');
    assertFalse(str_contains((string) json_encode($asrResult['with']), (string) $asrResult['id']), '#227: the real session id is in no stored value');
    assertFalse(in_array($asrReference, $asrResult['without'], true), '#227: with no session, no reference is stored');
}

// ==============================================================================
// 🎫 Sign-in tokens and one-time links in addresses
// ==============================================================================
$asrToken = str_repeat('ab', 32);
$asrShort = substr(hash('sha256', $asrToken), 0, 16);

if (is_array($asrResult)) {
    $asrStored = (string) json_encode($asrResult['without'], JSON_UNESCAPED_SLASHES);
    assertFalse(str_contains($asrStored, $asrToken), '#227: the sign-in token is in no stored value (detail, address or extra data)');
    assertEquals(3, substr_count($asrStored, 'sessions/' . $asrShort), '#227: all three keep the hashed reference instead');
    assertFalse(str_contains($asrStored, 'OneTimeSecret'), '#227: a one-time link value is not kept in the address');
    assertContains('page=2', $asrStored, '#227: ...while the rest of the address is');
}

foreach (['/account/sessions/', '/account/sessions%2F', '"account\\/sessions\\/'] as $asrSpelling) {
    assertFalse(str_contains(maskLogSecrets($asrSpelling . $asrToken), $asrToken), '#227: the error log masks the token written as ' . $asrSpelling);
}
assertEquals(maskSessionTokensInPaths('sessions/' . $asrShort), 'sessions/' . $asrShort, '#227: masking again changes nothing');
assertEquals('download/' . $asrToken, maskSessionTokensInPaths('download/' . $asrToken), '#227: other addresses are left alone');
