<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The log clean-up fits its columns and no one row blocks it (#227)
 * ==============================================================================
 *
 * Path: tests/test_log_scrub_rows.php
 *
 *   1. A full-length (2,048 character) page address ending "&code=x" is still
 *      no longer than the column after masking, in both logs.
 *   2. Older error-log rows get the same masking as new ones.
 *   3. JSON is masked by its values, so it stays valid JSON.
 *   4. In a child PHP process with a stand-in database: a row the database
 *      refuses the value of is emptied or passed over and later rows are still
 *      cleaned; any other database error changes nothing and stops the run,
 *      keeping what was done.
 * The same is checked against a real database by
 * tests/integration/email_queue_real_mysql.php (scenario 12f).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#227)
 * @see         web/CueRCode.net/_functions/fn_email.php - scrubOldLogSecrets()
 */

requireFn('fn_email.php');

// ==============================================================================
// ✂️ 1. A full-length address, both logs
// ==============================================================================
$lsrStart = 'https://x.test/p?q=';
$lsrLong  = $lsrStart . str_repeat('a', 2048 - strlen($lsrStart) - strlen('&code=x')) . '&code=x';
assertEquals(2048, strlen($lsrLong), '#227: set-up: the address fills the column');

foreach (['tblActivityLog', 'tblErrorLog'] as $lsrTable) {
    $lsrClean = (string) scrubbedLogValue($lsrTable, 'requestURL', $lsrLong);
    assertEquals(2048, mb_strlen($lsrClean), '#227: ' . $lsrTable . ': masked, then cut to the column');
    assertFalse(str_ends_with($lsrClean, '&code=x'), '#227: ' . $lsrTable . ': the one-time value is gone');
    assertEquals($lsrClean, scrubbedLogValue($lsrTable, 'requestURL', $lsrClean), '#227: ' . $lsrTable . ': a second look changes nothing');
}

// 📏 Every other size-limited column, with a value that grows when masked.
foreach (['errorTitle' => 500, 'userAgent' => 500] as $lsrColumn => $lsrSize) {
    $lsrValue = str_repeat('a', $lsrSize - 4) . ' a@b';
    assertEquals($lsrSize, mb_strlen((string) scrubbedLogValue('tblErrorLog', $lsrColumn, $lsrValue)), '#227: ' . $lsrColumn . ' fits its column');
}
foreach (['errorDetail', 'errorBacktrace', 'requestHeaders'] as $lsrColumn) {
    // 📌 TEXT counts bytes, and "é" is two of them.
    $lsrValue = str_repeat('é', 32765) . ' a@b';
    $lsrClean = (string) scrubbedLogValue('tblErrorLog', $lsrColumn, $lsrValue);
    assertTrue(strlen($lsrClean) <= 65535 && mb_check_encoding($lsrClean, 'UTF-8') && !str_contains($lsrClean, 'a@b'), '#227: ' . $lsrColumn . ' fits its 65,535 bytes');
}

// ==============================================================================
// 🙈 2. Older error-log rows are masked like new ones
// ==============================================================================
foreach (['errorTitle', 'errorDetail', 'errorBacktrace', 'requestURL', 'requestHeaders', 'userAgent', 'additionalData'] as $lsrColumn) {
    $lsrValue = '{"Referer":"https://x.test/reset?token=OneTimeSecret","to":"bob@example.org"}';
    $lsrClean = (string) scrubbedLogValue('tblErrorLog', $lsrColumn, $lsrValue);
    assertFalse(str_contains($lsrClean, 'OneTimeSecret') || str_contains($lsrClean, 'bob@'), '#227: old error-log ' . $lsrColumn . ' loses one-time values and addresses');
}
assertEquals('To: bob@example.org', scrubbedLogValue('tblActivityLog', 'activityDetail', 'To: bob@example.org'), '#227: the activity log keeps its address (#129 removes it later)');

// ==============================================================================
// 🧾 3. JSON stays JSON
// ==============================================================================
$lsrJson  = (string) json_encode(['url' => 'see "/r?token=abc" now', 'note' => "x\nbob@example.org", 'empty' => new \stdClass()], JSON_UNESCAPED_SLASHES);
$lsrClean = (string) scrubbedLogValue('tblErrorLog', 'additionalData', $lsrJson);
assertTrue(json_decode($lsrClean) !== null && str_contains($lsrClean, '"empty":{}'), '#227: masked extra data is still valid JSON: ' . $lsrClean);
assertFalse(str_contains($lsrClean, 'token=abc') || str_contains($lsrClean, 'bob@'), '#227: ...and holds neither value');
assertEquals('{"a": 1}', scrubbedLogValue('tblErrorLog', 'additionalData', '{"a": 1}'), '#227: untouched JSON is not rewritten');

// ==============================================================================
// 🚧 4. A row that fails (child process: this run must never define dbQuery())
// ==============================================================================
$lsrChild = <<<'PHP'
<?php
$GLOBALS['fault']  = [];
$GLOBALS['writes'] = [];
$GLOBALS['logs']   = [];
function logError(string $severity, string $title, string $detail = ''): void
{
    $GLOBALS['logs'][] = $title . ' | ' . $detail;
}
function dbQuery(string $sql, string $types = '', array $params = []): object
{
    $rows = [];
    if (str_starts_with($sql, 'UPDATE')) {
        $id = (int) end($params);
        $rule = $GLOBALS['fault'][$id] ?? null;
        // "data": refuses the cleaned text only. "always": every attempt.
        if ($rule === 'data' && $params[0] !== null) {
            throw new mysqli_sql_exception('refused', 1406);
        }
        if ($rule === 'always') {
            throw new mysqli_sql_exception('refused', 4025);
        }
        // "other": an error that says nothing about the value.
        if ($rule === 'other') {
            throw new mysqli_sql_exception('unexpected', 1644);
        }
        if ($rule === 'wait') {
            throw new mysqli_sql_exception('locked', 1205);
        }
        $GLOBALS['writes'][$id] = array_slice($params, 0, -1);
    } elseif (str_starts_with($sql, 'INSERT')) {
        $GLOBALS['mark'] = $params[1];
    } elseif (str_contains($sql, 'AS `rowNumber`')) {
        foreach ([1, 2, 3, 4] as $id) {
            $rows[] = ['rowNumber' => $id, 'isSettled' => 1, 'requestURL' => '/r?token=secret' . $id];
        }
    }
    return new class ($rows) {
        public function __construct(private array $rows)
        {
        }
        public function get_result(): object
        {
            return $this;
        }
        public function fetch_assoc(): ?array
        {
            return null;
        }
        public function fetch_all(int $mode = 0): array
        {
            return $this->rows;
        }
        public function close(): void
        {
        }
    };
}
require $argv[1] . 'fn_email.php';
$run = static function (array $fault): array {
    $GLOBALS['fault']  = $fault;
    $GLOBALS['writes'] = [];
    $GLOBALS['logs']   = [];
    $GLOBALS['mark']   = null;
    $result = scrubOneLogForSecrets('tblErrorLog', 'errorID', 'k', ['requestURL'], 10);
    return ['result' => $result, 'writes' => $GLOBALS['writes'], 'mark' => $GLOBALS['mark'], 'logs' => $GLOBALS['logs']];
};
echo json_encode(['data' => $run([2 => 'data']), 'always' => $run([2 => 'always']), 'wait' => $run([3 => 'wait']), 'other' => $run([2 => 'other'])]);
PHP;

$lsrFile = testTempPath('cuercode_lsr_', '.php');
file_put_contents($lsrFile, $lsrChild);
$lsrOutput = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($lsrFile) . ' ' . escapeshellarg(CUERCODE_FUNCTIONS_DIR));
$lsrResult = json_decode($lsrOutput, true);
assertTrue(is_array($lsrResult), '#227: the child process answered: ' . substr($lsrOutput, 0, 300));

if (is_array($lsrResult)) {
    $lsrRun = $lsrResult['data'];
    assertTrue($lsrRun['result'] === 4 && $lsrRun['mark'] === '4', '#227: a refused row does not stop the later ones');
    assertTrue(array_key_exists(2, $lsrRun['writes']) && $lsrRun['writes'][2] === [null], '#227: ...and its secret column is emptied');

    $lsrRun = $lsrResult['always'];
    assertTrue($lsrRun['result'] === 3 && $lsrRun['mark'] === '4' && isset($lsrRun['writes'][4]), '#227: a row that cannot be changed at all is passed over');
    assertContains('tblErrorLog row 2', implode("\n", $lsrRun['logs']), '#227: ...and reported by number');
    assertFalse(str_contains(implode("\n", $lsrRun['logs']), 'secret'), '#227: ...without its text');

    $lsrRun = $lsrResult['other'];
    assertTrue($lsrRun['result'] === null && $lsrRun['mark'] === '1' && !isset($lsrRun['writes'][2]), '#227: any other error changes nothing: no column is emptied, and the run stops');

    $lsrRun = $lsrResult['wait'];
    assertTrue($lsrRun['result'] === null && $lsrRun['mark'] === '2' && !isset($lsrRun['writes'][3]), '#227: a locked row stops the run, keeping the progress before it');
}
