<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - "store": false keeps nothing (retention plan, stage 1)
 * ==============================================================================
 *
 * Path: tests/test_store_false.php
 *
 * POST /generate, /barcode and /bulk-generate, each run in a child PHP (the
 * handlers exit) with a stand-in dbQuery() and logActivity() that write down
 * what they were asked to do, so no database is needed:
 *   - store = false records nothing, saves no picture file, answers a null id
 *     and download address with "stored": false, and logs no id;
 *   - anything but true or false is 400 INVALID_STORE;
 *   - a dynamic code with store = false is 400 STORE_REQUIRED;
 *   - leaving it out (or true) records and answers as before;
 *   - bulk items are never recorded.
 * The same against a real database: tests/integration/store_false_real_mysql.php.
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';

$sfTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_sf_' . bin2hex(random_bytes(6));
mkdir($sfTmp, 0700);

/**
 * ▶️ Run one handler call and report its answer, the record inserts it asked
 *    for, its log entries and any picture files that appeared (then removed).
 *
 * @param string $sfCall PHP code calling one handler
 * @return array<string, mixed>
 */
function sfRun(string $sfCall, string $sfTmp): array
{
    $sfCode = <<<'PHP'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT INTO `tblQRCodes`')) {
        $GLOBALS['sfInserts']++;
    }
    return new class {
        public int $insert_id = 7;
        public int $affected_rows = 1;
        public function get_result()
        {
            return new class {
                public function fetch_assoc(): ?array
                {
                    return ['typeID' => 1];
                }
            };
        }
        public function close(): bool
        {
            return true;
        }
    };
}
function logActivity(string $type, string $description, ?string $entityType = null, $entityId = null, array $details = []): void
{
    $GLOBALS['sfLogs'][] = ['type' => $type, 'entityId' => $entityId, 'details' => $details];
}
$GLOBALS['sfInserts'] = 0;
$GLOBALS['sfLogs']    = [];
requireFn('fn_response.php');
requireFn('fn_barcode_generate.php');
requireFn('fn_api_bulk.php');
$sfFolder = CUERCODE_SITE_ROOT . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*';
$sfBefore = (array) glob($sfFolder);
ob_start();
register_shutdown_function(static function () use ($sfFolder, $sfBefore): void {
    $body = (string) ob_get_clean();
    $new  = array_values(array_diff((array) glob($sfFolder), $sfBefore));
    foreach ($new as $file) {
        unlink($file);
    }
    $answer = json_decode($body, true);
    echo '@@RESULT@@' . json_encode([
        'answer'  => $answer,
        'zip'     => str_starts_with($body, "PK\x03\x04"),
        'pdf'     => str_starts_with($body, '%PDF'),
        'inserts' => $GLOBALS['sfInserts'],
        'logs'    => $GLOBALS['sfLogs'],
        'files'   => count($new),
    ]);
});
PHP;
    $sfRun = testRunPhpChild($sfCode . PHP_EOL . $sfCall . PHP_EOL, '256M', $sfTmp);
    if (!is_array($sfRun['result'])) {
        return ['failed' => $sfRun['out']];
    }
    return $sfRun['result'];
}

/**
 * 📋 True when no log entry names a record or a code id.
 *
 * @param array<string, mixed> $sfResult
 */
function sfLogsNameNothing(array $sfResult): bool
{
    foreach ($sfResult['logs'] ?? [] as $sfLog) {
        if ($sfLog['entityId'] !== null || array_key_exists('uuid', $sfLog['details'])) {
            return false;
        }
    }
    return true;
}

$sfMakers = [
    'generate' => '$r = ["type" => "url", "input" => ["url" => "https://example.com/sf"]]; handleGenerate($r + %s);',
    'barcode'  => '$r = ["symbology" => "code128", "data" => "SFDATA"]; handleBarcodeGenerate($r + %s);',
];

foreach ($sfMakers as $sfName => $sfCall) {
    // 🗄️ store = false.
    $sfGot  = sfRun(sprintf($sfCall, '["store" => false]'), $sfTmp);
    $sfData = $sfGot['answer']['data'] ?? [];
    assertTrue(($sfGot['answer']['success'] ?? false) === true && ($sfData['image'] ?? '') !== '', $sfName . ', store false: the picture comes back (' . json_encode($sfGot['failed'] ?? '') . ')');
    assertTrue(array_key_exists('uuid', $sfData) && $sfData['uuid'] === null, $sfName . ', store false: uuid is null');
    assertTrue(array_key_exists('download_url', $sfData) && $sfData['download_url'] === null, $sfName . ', store false: download_url is null');
    assertTrue(($sfData['stored'] ?? null) === false, $sfName . ', store false: stored is false');
    assertEquals(0, $sfGot['inserts'] ?? -1, $sfName . ', store false: no record is written');
    assertEquals(0, $sfGot['files'] ?? -1, $sfName . ', store false: no picture file is saved');
    assertTrue(count($sfGot['logs'] ?? []) >= 1 && sfLogsNameNothing($sfGot), $sfName . ', store false: it is logged, with no id');

    // 🗄️ Left out, and true: as before.
    foreach (['left out' => '[]', 'true' => '["store" => true]'] as $sfWhat => $sfExtra) {
        $sfGot  = sfRun(sprintf($sfCall, $sfExtra), $sfTmp);
        $sfData = $sfGot['answer']['data'] ?? [];
        assertTrue(is_string($sfData['uuid'] ?? null) && ($sfData['download_url'] ?? '') === '/api/v1/download/' . $sfData['uuid'], $sfName . ', store ' . $sfWhat . ': an id and its download address');
        assertFalse(array_key_exists('stored', $sfData), $sfName . ', store ' . $sfWhat . ': no "stored" field, as before');
        assertEquals(1, $sfGot['inserts'] ?? -1, $sfName . ', store ' . $sfWhat . ': one record');
        assertEquals(1, $sfGot['files'] ?? -1, $sfName . ', store ' . $sfWhat . ': one picture file');
    }

    // 🚫 Neither true nor false.
    foreach (['0', '1', '"false"', '"no"', 'null', '[]'] as $sfBad) {
        $sfGot = sfRun(sprintf($sfCall, '["store" => ' . $sfBad . ']'), $sfTmp);
        assertEquals('INVALID_STORE', $sfGot['answer']['error_code'] ?? null, $sfName . ', store ' . $sfBad . ': refused');
        assertEquals(0, ($sfGot['inserts'] ?? -1) + ($sfGot['files'] ?? -1), $sfName . ', store ' . $sfBad . ': nothing made');
    }
}

// 🔗 A dynamic code has to be stored.
foreach (['dynamic_url', 'Dynamic_URL'] as $sfType) {
    $sfGot = sfRun('handleGenerate(["type" => "' . $sfType . '", "input" => ["destination_url" => "https://example.com/"], "store" => false], []);', $sfTmp);
    assertEquals('STORE_REQUIRED', $sfGot['answer']['error_code'] ?? null, $sfType . ' with store false: refused');
    assertEquals(0, ($sfGot['inserts'] ?? -1) + ($sfGot['files'] ?? -1), $sfType . ' with store false: nothing made');
}

// 📦 Bulk: nothing is ever recorded, ZIP or label sheet, whatever "store" says.
$sfItems = '"items" => [["type" => "url", "input" => ["url" => "https://example.com/sf-bulk"]]]';
foreach (['left out' => '', 'true' => ', "store" => true', 'false' => ', "store" => false'] as $sfWhat => $sfExtra) {
    $sfGot = sfRun('handleBulkGenerate(["method" => "anonymous"], [' . $sfItems . $sfExtra . ']);', $sfTmp);
    assertTrue(($sfGot['zip'] ?? false) === true, 'bulk, store ' . $sfWhat . ': a ZIP comes back (' . json_encode($sfGot) . ')');
    assertEquals(0, ($sfGot['inserts'] ?? -1) + ($sfGot['files'] ?? -1), 'bulk, store ' . $sfWhat . ': no record, no file');
    assertTrue(sfLogsNameNothing($sfGot), 'bulk, store ' . $sfWhat . ': no log entry names an item');
}
$sfGot = sfRun('handleBulkGenerate(["method" => "anonymous"], [' . $sfItems . ', "customization" => ["format" => "pdf", "pdf_layout" => "avery_5160"]]);', $sfTmp);
assertTrue(($sfGot['pdf'] ?? false) === true && ($sfGot['inserts'] ?? -1) === 0 && ($sfGot['files'] ?? -1) === 0, 'bulk label sheet: no record, no file');
$sfGot = sfRun('handleBulkGenerate(["method" => "anonymous"], [' . $sfItems . ', "store" => "false"]);', $sfTmp);
assertEquals('INVALID_STORE', $sfGot['answer']['error_code'] ?? null, 'bulk: a "store" that is not true or false is refused');

// 🔒 A customisation can never switch storing on or off.
$sfGot = sfRun('handleGenerate(["type" => "url", "input" => ["url" => "https://example.com/c"], "customization" => ["store" => false]]);', $sfTmp);
assertEquals(1, $sfGot['inserts'] ?? -1, '"store" inside customization is ignored; only the top-level field counts');

array_map('unlink', (array) glob($sfTmp . DIRECTORY_SEPARATOR . '*'));
rmdir($sfTmp);
