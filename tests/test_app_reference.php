<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: an app's own reference on a code
 * ==============================================================================
 *
 * Path: tests/test_app_reference.php
 *
 * The parts that need no database: which references are allowed, what is said
 * and done before upgrade 0064, and that every place which empties a code
 * empties the reference too. The rest is in
 * tests/integration/app_reference_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         ../web/CueRCode.net/_functions/fn_app_reference.php
 */

require_once __DIR__ . '/bootstrap.php';
requireFn('fn_app_reference.php');
requireFn('fn_record_keeping.php');
requireFn('fn_migrations.php');

// ✅ What may be one.
foreach (['a', 'link:123', 'Link:123', 'a/b.c_d-e:F9', str_repeat('x', 100)] as $apGood) {
    assertTrue(appReferenceIsValid($apGood), 'allowed: ' . substr($apGood, 0, 20));
}
foreach (['', ' ', 'a b', ' a', "a\n", "\na", 'me@example.com', 'smörgås', 'a+b', 'a?b', 'a&b', 'a%20b', 'a#b', '<b>', "a\0", str_repeat('x', 101)] as $apBad) {
    assertFalse(appReferenceIsValid($apBad), 'refused: ' . json_encode(substr($apBad, 0, 20)));
}

// 🧱 Whether the column is there cannot be told here (no database): it is then
//    named all the same, so nothing is left behind and nothing is hidden.
recordColumnReady('', '', true);
if (appReferenceReady() === null) {
    assertEquals('`externalRef` = NULL, ', appReferenceBlankSql(), 'emptying names the column when it cannot be told whether it is there');
    assertEquals('`q`.`externalRef`, ', appReferenceSelectSql('q'), '...and so does reading');
}

// 🧽 Every way a code ends empties it.
foreach ([
    'fn_code_retention.php'  => ['codeRetentionBlankSql', 'appReferenceBlankSql()'],
    'fn_api_account.php'     => ['accountEraseCodeContent', 'appReferenceBlankSql()'],
    'fn_content_reseal.php'  => ['contentResealToClearSql', '`externalRef` IS NOT NULL'],
    'fn_record_keeping.php'  => ['recordKeepingRun', 'appReferenceClearDeleted('],
] as $apFile => [$apFunction, $apPiece]) {
    $apSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $apFile);
    $apStart  = strpos($apSource, 'function ' . $apFunction . '(');
    $apEnd    = strpos($apSource, "\n}\n", (int) $apStart);
    assertTrue($apStart !== false && str_contains(substr($apSource, (int) $apStart, $apEnd - $apStart), $apPiece), $apFunction . '() deals with the reference');
}

// 🧱 The upgrade only adds, so a test site may apply it (decision 0074).
$apUpgrade = require dirname(__DIR__) . '/web/CueRCode.net/_includes/sql/migrations/0064_app_reference.php';
assertEquals([], migrationAddOnlyProblems($apUpgrade), 'upgrade 0064 only adds');
assertEquals(['add_column', 'add_index', 'add_index'], array_column($apUpgrade['steps'], 'type'), '...one column and two indexes');
