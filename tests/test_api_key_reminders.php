<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Reminders before an API key ends, and the admin list: the parts
 *    without a database (#236, decision 0117)
 * ==============================================================================
 *
 * Path: tests/test_api_key_reminders.php
 *
 * Sending, retrying and the screens are proved on a real database by
 * tests/integration/api_key_reminders_real_mysql.php. This file also proves
 * that every "are you sure?" tick on the settings screen is really asked for.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         web/CueRCode.net/_functions/fn_api_key_reminders.php
 */

require_once __DIR__ . '/bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_auth.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_reminders.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_values.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_api_keys.php';

// ==============================================================================
// 🧮 The list of days
// ==============================================================================
foreach (['30, 7, 1, 0' => [30, 7, 1, 0], '1 7,30' => [30, 7, 1], '7, 7' => [7], 'none' => [], ' NONE ' => [], '0' => [0], '365' => [365]] as $akrText => $akrDays) {
    $akrParsed = apiKeyReminderParseDays((string) $akrText);
    assertTrue($akrParsed['ok'], 'days accepted: ' . $akrText);
    assertEquals($akrDays, $akrParsed['days'], 'days, each once and the longest first: ' . $akrText);
}
foreach (['', ' ', '366', '-1', '07', '7.5', 'seven', '30, none', '1,2,3,4,5,6,7,8,9,10,11', "7\n;1"] as $akrText) {
    assertFalse(apiKeyReminderParseDays($akrText)['ok'], 'days refused: ' . var_export($akrText, true));
}
assertEquals('30, 7, 1, 0', apiKeyReminderDaysText(apiKeyReminderParseDays('0 1 7 30')['days']), 'stored tidily');
assertEquals('none', apiKeyReminderDaysText([]), 'no days are stored as the word none');
assertEquals([30, 7, 1, 0], apiKeyReminderParseDays(CUERCODE_API_KEY_REMINDER_DAYS_DEFAULT)['days'], 'the default is 30, 7 and 1 days before, and when it has ended');

// ==============================================================================
// ⏰ Which reminder is due
// ==============================================================================
$akrDay    = 86400;
$akrDays   = [30, 7, 1, 0];
$akrStages = [
    [null, 31 * $akrDay, null, 12, 'nothing 31 days before'],
    [30, 30 * $akrDay, null, 12, 'the first at 30 days'],
    [null, 20 * $akrDay, 30 * $akrDay, 12, 'not again while the next has not come'],
    [7, 7 * $akrDay, 30 * $akrDay, 12, 'the second at 7 days'],
    [7, 3 * $akrDay, 30 * $akrDay, 12, 'the second still goes when the job missed some days'],
    [1, 3600, null, 12, 'after a long gap only the latest goes'],
    [null, 3600, $akrDay, 12, '...once'],
    [0, 0, $akrDay, 12, 'it has ended'],
    [0, -5 * $akrDay, 3600, 12, 'it ended some days ago and nobody was told'],
    [null, -5 * $akrDay, 0, 12, '...told already'],
    [null, -5 * $akrDay, -60, 12, '...told already, a minute after the end'],
    [30, 30 * $akrDay, 365 * $akrDay, 12, 'a reminder from the round before does not count'],
    [null, 30 * $akrDay, null, 1, 'a month without use and 30 days: never, or each use would set it off'],
    [7, 7 * $akrDay, null, 1, '...7 days is fine'],
    [30, 30 * $akrDay, null, null, 'a fixed end date has no such rule'],
];
foreach ($akrStages as [$akrExpected, $akrLeft, $akrBefore, $akrMonths, $akrLabel]) {
    assertEquals($akrExpected, apiKeyReminderStage($akrLeft, $akrBefore, $akrDays, $akrMonths), 'due: ' . $akrLabel);
}
assertEquals(null, apiKeyReminderStage(-60, null, [30, 7, 1], 12), 'without 0 nothing is said after the end, least of all "1 day left"');
assertEquals(null, apiKeyReminderStage(60, null, [], 12), 'no days, no reminders');

$akrSettings = ['days' => $akrDays, 'overlapDays' => 1, 'unusedMonths' => 12, 'owner' => true, 'admins' => true, 'adminHours' => 24];
$akrRow      = [
    'apiKeyID' => 7, 'apiKeyPrefix' => 'cuercode_abc', 'apiKeyName' => 'Till <b>one</b>', 'userID' => 5, 'lastUsedAt' => '2026-01-24 10:00:00',
    'replacedByKeyID' => null, 'endsAt' => '2027-01-24 10:00:00', 'endCause' => 'unused', 'secondsLeft' => 7 * $akrDay, 'remindedBefore' => null, 'oldStillUsed' => 0,
];
$akrOld      = array_merge($akrRow, ['replacedByKeyID' => 9, 'endCause' => 'overlap_ended', 'secondsLeft' => 3600, 'oldStillUsed' => 1]);
assertTrue(apiKeyReminderIsDue($akrRow, $akrSettings), 'a key 7 days before its end');
assertTrue(apiKeyReminderIsDue($akrOld, $akrSettings), 'an old secret still in use, an hour before it stops');
foreach ([['oldStillUsed' => 0], ['secondsLeft' => 2 * $akrDay], ['secondsLeft' => 0], ['remindedBefore' => 7200]] as $akrChange) {
    assertFalse(apiKeyReminderIsDue(array_merge($akrOld, $akrChange), $akrSettings), 'an old secret: nothing with ' . json_encode($akrChange));
}
assertFalse(apiKeyReminderIsDue($akrOld, array_merge($akrSettings, ['overlapDays' => 0])), 'an old secret: switched off');

// ==============================================================================
// ✉️ The words
// ==============================================================================
$akrEnded  = array_merge($akrRow, ['apiKeyID' => 8, 'secondsLeft' => -60]);
$akrEmail  = apiKeyReminderOwnerEmail([$akrRow]);
$akrJson   = (string) json_encode($akrEmail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
assertContains('ends soon', $akrEmail['subject'], 'owner: the subject says what it is about');
assertFalse(str_contains($akrEmail['subject'], 'Till') || str_contains($akrEmail['subject'], 'cuercode_'), 'owner: the subject (kept in the email log) names no key');
assertContains('24 Jan 2027 10:00', $akrJson, 'owner: the date');
assertContains('use it at least once before then', $akrJson, 'owner: what to do');
assertContains('fixed end date', (string) json_encode(apiKeyReminderOwnerEmail([array_merge($akrRow, ['endCause' => 'end_date'])])), 'owner: a fixed end is not put off by using it');
assertContains('has ended', apiKeyReminderOwnerEmail([$akrEnded])['subject'], 'owner: ended');
assertContains('some end soon or have ended', apiKeyReminderOwnerEmail([$akrRow, $akrEnded])['subject'], 'owner: both kinds in one email');
assertContains('Give that program the new secret', (string) json_encode(apiKeyReminderOwnerEmail([$akrOld])), 'owner: an old secret still in use');
assertContains('Last used: never', (string) json_encode(apiKeyReminderOwnerEmail([array_merge($akrRow, ['lastUsedAt' => null])])), 'owner: never used');
$akrAdmin = apiKeyReminderAdminEmail([$akrRow, $akrEnded]);
$akrJson  = (string) json_encode($akrAdmin);
assertContains('account 5', $akrJson, 'admins: the account number');
assertFalse(str_contains($akrJson, 'Till'), 'admins: not the name somebody gave a key');
assertEquals(['Ending soon (1)', 'Ended (1)'], array_column($akrAdmin['sections'], 'title'), 'admins: two lists');
$akrMany = apiKeyReminderAdminEmail(array_fill(0, 60, $akrRow));
assertEquals(CUERCODE_API_KEY_REMINDER_ADMIN_LINES + 1, count($akrMany['sections'][0]['lines']), 'admins: a long list is cut short');
assertContains('and 10 more', (string) end($akrMany['sections'][0]['lines']), '...and says by how many');
[, $akrHtml] = renderEmailTemplate('dynamic_qr_notice', array_merge($akrEmail, ['heading' => $akrEmail['subject'], 'linkUrl' => 'https://example.test/account/', 'linkLabel' => 'Open']));
assertContains('Till &lt;b&gt;one&lt;/b&gt;', $akrHtml, 'a name with HTML in it is shown as text');
assertFalse(str_contains($akrHtml, 'dynamic QR'), 'the shared notice says nothing about dynamic codes');

// ==============================================================================
// ⚙️ The settings: live only, and every "are you sure?" tick is asked for
// ==============================================================================
$akrKeys = [
    CUERCODE_SETTING_API_KEY_REMINDER_DAYS, CUERCODE_SETTING_API_KEY_OVERLAP_REMINDER_DAYS, CUERCODE_SETTING_API_KEY_REMIND_OWNER,
    CUERCODE_SETTING_API_KEY_REMIND_ADMINS, CUERCODE_SETTING_API_KEY_REMINDER_ADMIN_HOURS,
];
foreach ($akrKeys as $akrKey) {
    assertTrue(in_array($akrKey, siteCopySettingSharedKeys(), true), $akrKey . ' is changed on live only');
    assertTrue(isset(adminSettingsRegistry()[$akrKey]), $akrKey . ' is on the settings screen');
}
$akrSaved = adminSettingsProcessSection('api-keys', ['f' => [CUERCODE_SETTING_API_KEY_REMINDER_DAYS => '1, 14']], []);
assertEquals('14, 1', $akrSaved['changes'][0]['value'], 'other days are saved tidily');
assertEquals([], adminSettingsProcessSection('api-keys', ['f' => [CUERCODE_SETTING_API_KEY_REMINDER_DAYS => '']], [])['changes'], 'an empty box keeps the default');
assertTrue(isset(adminSettingsProcessSection('api-keys', ['f' => [CUERCODE_SETTING_API_KEY_REMINDER_DAYS => 'soon']], [])['errors'][CUERCODE_SETTING_API_KEY_REMINDER_DAYS]), 'days that make no sense are refused');
$akrOff = adminSettingsProcessSection('api-keys', ['f' => [CUERCODE_SETTING_API_KEY_REMIND_ADMINS => '0', CUERCODE_SETTING_API_KEY_REMIND_OWNER => '1']], []);
assertEquals([['key' => CUERCODE_SETTING_API_KEY_REMIND_ADMINS, 'action' => 'update', 'value' => '0']], $akrOff['changes'], 'a switch that is on by default can be switched off');

$akrTicks = 0;
foreach (adminSettingsRegistry() as $akrKey => $akrField) {
    if ($akrField['confirmText'] === '' || $akrField['kind'] !== 'int') {
        continue;
    }
    $akrTicks++;
    $akrStored = [$akrKey => ['exists' => true, 'hasValue' => true, 'value' => '100']];
    $akrPost   = ['f' => [$akrKey => '50']];
    $akrNo     = adminSettingsProcessSection($akrField['section'], $akrPost, $akrStored);
    assertTrue(isset($akrNo['errors'][$akrKey]) && $akrNo['changes'] === [], $akrKey . ': shorter without the tick is refused');
    $akrYes = adminSettingsProcessSection($akrField['section'], $akrPost + ['confirm' => [$akrKey => '1']], $akrStored);
    assertFalse(isset($akrYes['errors'][$akrKey]), $akrKey . ': ...with it, it is accepted');
    $akrLonger = adminSettingsProcessSection($akrField['section'], ['f' => [$akrKey => '110']], $akrStored);
    assertFalse(isset($akrLonger['errors'][$akrKey]), $akrKey . ': longer needs no tick');
}
assertEquals(3, $akrTicks, 'the three numbers with a tick were all tried');
$akrUnconfirmed = CUERCODE_SETTING_UNCONFIRMED_ACCOUNT_KEEP_DAYS;
assertTrue(isset(adminSettingsProcessSection('email-records', ['f' => [$akrUnconfirmed => '30']], [])['errors'][$akrUnconfirmed]), 'unconfirmed accounts: shorter than the default of 90 asks too, with nothing saved');
assertEquals([], adminSettingsProcessSection('email-records', ['f' => [$akrUnconfirmed => '120']], [])['errors'], '...longer does not');
$akrOdd = [$akrUnconfirmed => ['exists' => true, 'hasValue' => true, 'value' => 'soon']];
assertTrue(isset(adminSettingsProcessSection('email-records', ['f' => [$akrUnconfirmed => '3650']], $akrOdd)['errors'][$akrUnconfirmed]), '...and while a value that makes no sense stops the clean-up, any number asks, because it starts it');

// ==============================================================================
// 🔑 The admin list
// ==============================================================================
foreach (array_keys(adminApiKeysViews()) as $akrView) {
    assertTrue(adminApiKeysViewSql($akrView, 12) !== '' && !str_contains(adminApiKeysViewSql($akrView, 12), 'apiKeyHash'), 'view: ' . $akrView);
}
foreach (CUERCODE_KEY_OFF_REASONS as $akrReason) {
    assertFalse(str_contains(adminApiKeyReasonWords($akrReason, true), 'not recorded'), 'the screen has words for: ' . $akrReason);
}
assertContains('not recorded', adminApiKeyReasonWords(null, true), 'a key switched off before reasons were kept');
assertTrue(in_array(CUERCODE_ADMIN_API_KEY_END_REASON, CUERCODE_KEY_OFF_REASONS, true), 'the reason is one the date-and-reason piece accepts');
assertFalse(adminApiKeyReasonCheck('  ')['ok'] || adminApiKeyReasonCheck("a\nb")['ok'] || adminApiKeyReasonCheck(str_repeat('a', 501))['ok'], 'a reason is needed, on one line, not too long');
assertEquals('Leaked', adminApiKeyReasonCheck(' Leaked ')['reason'], 'a reason');
assertFalse(str_contains((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_api_keys.php'), 'apiKeyHash'), 'the fingerprint of a key is never read for the screen');
$akrSpec = json_decode((string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html/api/v1/openapi.json'), true);
foreach (CUERCODE_KEY_OFF_REASONS as $akrReason) {
    assertTrue(in_array($akrReason, $akrSpec['components']['schemas']['ApiKeyInfo']['properties']['ended_reason']['enum'], true), 'the API description knows: ' . $akrReason);
}

// 🔄 The account page and its script say the same.
$akrPage   = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html/account/index.php');
$akrScript = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html/assets/js/cuercode-account-dashboard.js');
foreach ([' by CueRCode. Contact us if you did not expect this', ' in the last 24 hours', 'A program still tried it on ', ', after it had stopped'] as $akrWords) {
    assertTrue(str_contains($akrPage, $akrWords) && str_contains($akrScript, $akrWords), 'the page and its script both say: ' . $akrWords);
}
