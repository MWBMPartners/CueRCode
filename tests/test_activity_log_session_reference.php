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
 *   2. Upgrade 0045 passes the runner's rules, changes only long values, and
 *      is NOT add-only (it changes rows, so it waits for the live site).
 * The real SQL is checked by tests/integration/migrations_real_mysql.php
 * (scenario S), which needs a database server.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#227)
 * @see         web/CueRCode.net/_functions/fn_activity_log.php
 */

requireFn('fn_migrations.php');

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
logActivity('asr_without_session');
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
// 🧱 Upgrade 0045
// ==============================================================================
$asrKey     = '0045_hash_activity_log_session_ids';
$asrUpgrade = include CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . $asrKey . '.php';
assertEquals([], migrationValidateDefinition($asrUpgrade, $asrKey), 'upgrade 0045 passes every rule');
assertTrue(migrationAddOnlyProblems($asrUpgrade) !== [], 'upgrade 0045 changes rows, so it waits for the live site (decision 0074)');
assertContains('LEFT(SHA2(`sessionID`, 256), 16)', $asrUpgrade['steps'][0]['sql'], '#227: old rows get the same reference PHP makes');
assertContains('CHAR_LENGTH(`sessionID`) > 16', $asrUpgrade['steps'][0]['sql'], '#227: a second run changes nothing');
