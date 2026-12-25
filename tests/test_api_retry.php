<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Sending an API request again: the parts without a database (#236)
 * ==============================================================================
 *
 * Path: tests/test_api_retry.php
 *
 * The whole path, 20 calls at once included, is proved on a real database by
 * tests/integration/api_retry_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         web/CueRCode.net/_functions/fn_api_retry.php
 */

require_once __DIR__ . '/bootstrap.php';
requireFn('fn_api_retry.php');
requireFn('fn_site_copy_values.php');
requireFn('fn_openapi_render.php');

// ==============================================================================
// 🏷️ The label
// ==============================================================================
foreach ([['a', true], ['7f0c2a52-2f0e-4d53-9a5f-0c1f5a4f8b11', true], [str_repeat('x', 255), true], ['', false], [str_repeat('x', 256), false], ["a\nb", false], ["a\n", false], ['é', false], ["\x7F", false]] as [$arLabel, $arExpected]) {
    assertEquals($arExpected, apiRetryLabelIsValid($arLabel), 'label: ' . json_encode($arLabel, JSON_PARTIAL_OUTPUT_ON_ERROR));
}

$arAda  = ['userID' => 5, 'apiKeyID' => 1];
$arHash = apiRetryLabelHash($arAda, 'live', 'x', 'k');
assertMatches('/^[0-9a-f]{64}$/', $arHash, 'a label is kept as 64 hex characters');
assertEquals($arHash, apiRetryLabelHash(['userID' => 5, 'apiKeyID' => 2], 'live', 'x', 'k'), 'the label is the account\'s, whichever key sends it');
foreach ([[['userID' => 6, 'apiKeyID' => 1], 'live', 'x', 'k'], [['userID' => null, 'apiKeyID' => 5], 'live', 'x', 'k'], [$arAda, 'alpha', 'x', 'k'], [$arAda, 'live', 'X', 'k'], [$arAda, 'live', 'x', 'K']] as $arOther) {
    assertTrue($arHash !== apiRetryLabelHash(...$arOther), 'another account, key without an account, copy, label or secret gives another value');
}

// ==============================================================================
// 🔏 The request
// ==============================================================================
$arRequest = ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => 1], 'list' => [1, 2]];
$arPrint   = apiRetryRequestHash($arHash, 'generate', $arRequest, 'k');
assertEquals($arPrint, apiRetryRequestHash($arHash, 'generate', ['list' => [1, 2], 'input' => ['n' => 1, 'url' => 'https://example.com/'], 'type' => 'url'], 'k'), 'the order of named fields makes no difference');
$arOthers = [
    ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => 1], 'list' => [2, 1]],
    ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => '1'], 'list' => [1, 2]],
    ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => true], 'list' => [1, 2]],
    ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => null], 'list' => [1, 2]],
    ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'n' => 1, 'list' => [1, 2]],
    ['type' => 'url', 'input' => ['url' => 'https://example.com/', 'n' => 1], 'list' => [1, 2], 'keep_days' => 3],
];
foreach ($arOthers as $arAt => $arOther) {
    assertTrue($arPrint !== apiRetryRequestHash($arHash, 'generate', $arOther, 'k'), 'a different request, ' . $arAt);
}
assertTrue($arPrint !== apiRetryRequestHash($arHash, 'barcode', $arRequest, 'k'), 'the other endpoint is a different request');
assertTrue(apiRetryRequestHash($arHash, 'generate', ['a' => 'b', 'c' => 'd'], 'k') !== apiRetryRequestHash($arHash, 'generate', ['a' => 'btext:1:ctext:1:d'], 'k'), 'text cannot imitate a field');

// ==============================================================================
// ⚖️ What a label's row means
// ==============================================================================
$arRow = ['isOver' => 0, 'requestHash' => $arPrint, 'codeID' => 9, 'deletedAt' => null, 'completedAt' => '2026-12-24 10:00:00', 'qrFilePath' => 'qrcodes/x.png', 'codeOwner' => null];
foreach ([
    ['repeat', [], 'finished'],
    ['repeat', ['codeOwner' => 5], 'saved by the same account since'],
    ['gone', ['codeOwner' => 6], 'saved by somebody else'],
    ['gone', ['deletedAt' => '2026-12-24 11:00:00'], 'deleted'],
    ['gone', ['codeID' => null], 'no record of the code'],
    ['different', ['requestHash' => $arHash], 'another request'],
    ['different', ['requestHash' => null], 'no fingerprint'],
    ['expired', ['isOver' => 1, 'requestHash' => $arHash], 'its time is up, whatever is asked'],
    ['repeat', ['completedAt' => null], 'only the last step was lost'],
    ['interrupted', ['completedAt' => null, 'codeID' => null, 'qrFilePath' => null], 'stopped before a code was made'],
    ['interrupted', ['completedAt' => null, 'qrFilePath' => null], 'stopped before the picture was kept'],
    ['interrupted', ['completedAt' => null, 'deletedAt' => '2026-12-24 11:00:00'], 'set aside before it was handed over'],
] as [$arExpected, $arChange, $arWhat]) {
    assertEquals($arExpected, apiRetryJudge(array_merge($arRow, $arChange), $arPrint, 5), 'a label\'s row: ' . $arWhat);
}

// ==============================================================================
// ⚙️ The setting, the upgrade and the clean-up
// ==============================================================================
assertTrue(in_array(CUERCODE_SETTING_API_RETRY_LABEL_HOURS, siteCopySettingSharedKeys(), true), 'the number of hours is changed on live only');
assertTrue(strlen(CUERCODE_API_RETRY_LOCK_PREFIX) + 40 <= 64, 'the lock\'s name fits');
assertEquals(['done' => 0, 'more' => false], apiRetryEndDue(microtime(true) + 1, 10), 'without the upgrade the clean-up does nothing');
assertFalse(apiRetryIsActive(), 'a request without a label is not under one');

$arUpgrade = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0061_api_retry_labels.php';
assertEquals(['create_table'], array_column($arUpgrade['steps'], 'type'), 'the upgrade only adds a table');
assertContains('UNIQUE KEY `uq_retry_active_label` (`activeLabel`)', $arUpgrade['steps'][0]['sql'], 'the table itself refuses one label twice');
foreach (CUERCODE_API_RETRY_END_REASONS as $arReason) {
    assertContains($arReason, $arUpgrade['steps'][0]['sql'], 'the table\'s own notes name the reason ' . $arReason);
}

// ==============================================================================
// 🔗 Where it is used
// ==============================================================================
$arGenerate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
foreach (['generate', 'barcode'] as $arEndpoint) {
    assertEquals(1, substr_count($arGenerate, "apiRetryBegin('" . $arEndpoint . "', \$requestData, \$store"), $arEndpoint . ' looks the label up once');
}
assertEquals(1, substr_count($arGenerate, 'apiRetryFinish($store);'), 'barcode says when it is done');
assertEquals(1, substr_count($arGenerate, 'apiRetryFinish($store, $usesLink);'), 'so does generate, and whether the code holds a short link (#27)');
$arSave = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_generate.php');
assertTrue(strpos($arSave, 'getDB()->begin_transaction();') < strpos($arSave, 'apiRetryAttachCode(') && strpos($arSave, 'apiRetryAttachCode(') < strpos($arSave, 'getDB()->commit();'), 'the code and its label are saved in one transaction');
foreach (['index.php', '.htaccess'] as $arFile) {
    assertContains('Idempotency-Key', (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . $arFile), 'allowed websites may send the header: ' . $arFile);
}

// 📖 The reference page shows a shared parameter, not a gap.
$arSpec = (array) json_decode((string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), true);
foreach (['/generate', '/barcode'] as $arPath) {
    assertContains('Idempotency-Key', oapiRenderParameters($arSpec['paths'][$arPath]['post']['parameters'], $arSpec), 'the reference page lists the header for ' . $arPath);
}
