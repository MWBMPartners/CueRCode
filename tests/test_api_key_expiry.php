<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - When an API key ends: the parts without a database (#236)
 * ==============================================================================
 *
 * Path: tests/test_api_key_expiry.php
 *
 * The rule itself is proved on a real database by
 * tests/integration/api_key_expiry_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         web/CueRCode.net/_functions/fn_api_key_expiry.php
 */

require_once __DIR__ . '/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_expiry.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_values.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_response.php';

// ==============================================================================
// 🔢 The two settings
// ==============================================================================
foreach ([['12', 12], [1, 1], ['120', 120], ['0', null], ['121', null], ['', null], ['12.5', null], ['twelve', null], [null, null], ['-3', null]] as [$akeStored, $akeExpected]) {
    assertEquals(
        $akeExpected,
        apiKeySettingNumber($akeStored, CUERCODE_API_KEY_UNUSED_MONTHS_MIN, CUERCODE_API_KEY_UNUSED_MONTHS_MAX),
        'months: ' . var_export($akeStored, true)
    );
}
assertEquals(0, apiKeySettingNumber('0', 0, CUERCODE_API_KEY_OVERLAP_DAYS_MAX), 'days: 0 is a real choice (stop at once)');
assertEquals(12, CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT, 'decision 0107: 12 months');
assertEquals(7, CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT, 'decision 0107: 7 days');
foreach ([CUERCODE_SETTING_API_KEY_UNUSED_MONTHS, CUERCODE_SETTING_API_KEY_OVERLAP_DAYS] as $akeSetting) {
    assertTrue(in_array($akeSetting, siteCopySettingSharedKeys(), true), $akeSetting . ' is changed on live only');
}

// ==============================================================================
// 🚦 What a key's row means
// ==============================================================================
$akeGood = [
    'apiKeyID' => 1, 'userID' => 5, 'isActive' => 1, 'accountStatus' => 'active', 'isExpired' => 0,
    'expiredAt' => null, 'replacedByKeyID' => null, 'survivorActive' => null,
];
$akeStates = [
    ['ok', [], 'a working key'],
    ['ok', ['userID' => null, 'accountStatus' => null], 'a key with no account'],
    ['ok', ['replacedByKeyID' => 9, 'survivorActive' => 1], 'an old secret in its last days'],
    ['off', ['isActive' => 0], 'a revoked key'],
    ['off', ['isActive' => 0, 'isExpired' => 1], 'a revoked key whose time has passed too: never "expired"'],
    ['off', ['replacedByKeyID' => 9, 'survivorActive' => 0], 'an old secret whose key was revoked'],
    ['off', ['replacedByKeyID' => 9, 'survivorActive' => null], 'an old secret whose key is missing'],
    ['account', ['accountStatus' => 'suspended'], 'a suspended account'],
    ['account', ['accountStatus' => 'suspended', 'isExpired' => 1], 'a suspended account is told nothing about its key'],
    ['account', ['accountStatus' => null], 'an account that does not exist'],
    ['expired', ['isExpired' => 1], 'a key whose date has passed'],
    ['expired', ['isExpired' => null], 'a key whose date cannot be told'],
    ['expired', ['isActive' => 0, 'expiredAt' => '2026-01-01 00:00:00'], 'a marked key'],
    ['expired', ['isActive' => 1, 'expiredAt' => '2026-01-01 00:00:00'], 'a marked key switched on by hand: still ended'],
];
foreach ($akeStates as [$akeExpected, $akeChange, $akeLabel]) {
    assertEquals($akeExpected, apiKeyRowState(array_merge($akeGood, $akeChange)), 'state: ' . $akeLabel);
}
assertTrue(apiKeyRowState([]) !== 'ok', 'state: an empty row never works');
assertTrue(apiKeyRowState(['isActive' => 1]) !== 'ok', 'state: a row that does not say whether it ended never works');

// ==============================================================================
// 🗣️ What the holder is told
// ==============================================================================
assertContains('not used for a long time', apiKeyExpiredMessage('unused'), 'message: unused');
assertContains('end date has passed', apiKeyExpiredMessage('end_date'), 'message: a fixed end');
assertContains('Use the new key', apiKeyExpiredMessage('overlap_ended'), 'message: replaced');
assertTrue(apiRefusalIsRoutine(401, 'API_KEY_EXPIRED'), 'an ended key in use does not fill the error log');

// ==============================================================================
// 🧱 The pieces of SQL and the upgrade
// ==============================================================================
$akeEnd = apiKeyEndSql('k', 12);
assertContains('INTERVAL 12 MONTH', $akeEnd, 'the number of months is in the statement');
assertContains('WHEN `k`.`replacedByKeyID` IS NOT NULL THEN `k`.`expiresAt`', $akeEnd, 'an old secret ends at its fixed end only');
assertContains('<= NOW(), 1)', apiKeyHasEndedSql('k', 12), 'a date that cannot be worked out counts as ended');

$akeUpgrade = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0060_api_key_expiry.php';
assertEquals('0060_api_key_expiry', $akeUpgrade['key'], 'the upgrade names itself');
foreach ($akeUpgrade['steps'] as $akeStep) {
    assertTrue(in_array($akeStep['type'], ['add_column', 'add_index'], true), 'the upgrade only adds: ' . $akeStep['name']);
}
$akeLast = end($akeUpgrade['steps']);
assertEquals('lastRefusedAt', $akeLast['name'], 'the column that means "the whole upgrade is in place" is the last step');

// ==============================================================================
// 🔗 One rule for every place
// ==============================================================================
$akeGate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php');
assertContains('apiKeyLookup(hashAPIKey($apiKey))', $akeGate, 'the test sites\' gate uses the same look-up as the API');
assertFalse(str_contains($akeGate, 'FROM `tblAPIKeys`'), '...and has no check of its own');

// 🔄 The page and the script say the same.
$akePage   = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'account' . DIRECTORY_SEPARATOR . 'index.php');
$akeScript = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-account-dashboard.js');
foreach (['Stop the old key now. Choose this if someone else may have it', 'so you have time to change your program', 'Old key, still working', ', because it had not been used', 'What should happen to the old key?', 'The old key has ended and will not work again.'] as $akeWords) {
    assertTrue(str_contains($akePage, $akeWords) && str_contains($akeScript, $akeWords), 'the page and its script both say: ' . $akeWords);
}
assertContains('name="old_key" value="keep" checked', $akePage, 'the choice starts on keeping the old key for a few days');
