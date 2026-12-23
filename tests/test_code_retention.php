<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - How long codes are kept: the rules, without a database (#232)
 * ==============================================================================
 *
 * Path: tests/test_code_retention.php
 *
 * The deletions themselves are tested against a real database in
 * tests/integration/code_retention_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

requireFn('fn_code_retention.php');
requireFn('fn_admin_settings.php');

// 🔢 A number of days is only what is written the plain way.
foreach (['1' => 1, '30' => 30, '3650' => 3650, ' 30 ' => 30] as $crText => $crDays) {
    assertEquals($crDays, codeKeepParseDays((string) $crText), 'days: "' . $crText . '"');
}
foreach (['', '0', '-1', '030', '30.5', '1e3', '3651', '99999', 'thirty', '30 days', '+5'] as $crText) {
    assertEquals(null, codeKeepParseDays($crText), 'not days: "' . $crText . '"');
}
assertEquals(null, codeKeepParseDays(null), 'no value is not days');
assertEquals(-1, codeKeepParseDays('-1', true), '-1 is "until deleted" where that is allowed');

// 📖 No row means the default; a row that makes no sense means "cannot tell".
$crDefaults = codeKeepSettingsFromRows([]);
assertEquals([30, 30, 1, 3650, 1], array_column($crDefaults, 'value'), 'decisions 0108 and 0109: 30 days for both by default');
assertEquals([false, false, false, false, false], array_column($crDefaults, 'stored'), 'and none counts as saved');
foreach (['', '0', '-1', 'x', null] as $crBad) {
    $crRead = codeKeepSettingsFromRows(['code_keep_anonymous_days' => $crBad]);
    assertEquals(['value' => null, 'stored' => true], $crRead['code_keep_anonymous_days'], 'a value that makes no sense is never read as the default: ' . json_encode($crBad));
}

// 🧠 Which date a new code gets.
$crWith = static function (array $crRows): array {
    return codeKeepSettingsFromRows($crRows);
};
$crCases = [
    'no account'                         => [['anonymous', 30], 'url', false, $crDefaults, null],
    'no account, another time'           => [['anonymous', 7], 'url', false, $crWith(['code_keep_anonymous_days' => '7']), null],
    'an account'                         => [['account', 30], 'url', true, $crDefaults, null],
    'an account, until deleted'          => [['account', null], 'url', true, $crWith(['code_keep_account_days' => '-1']), null],
    'its own choice'                     => [['account', 90], 'url', true, $crDefaults, 90],
    'a choice below the shortest'        => [['account', 10], 'url', true, $crWith(['code_keep_shortest_days' => '10']), 2],
    'a choice above the longest'         => [['account', 60], 'url', true, $crWith(['code_keep_longest_days' => '60']), 400],
    'a choice of until deleted'          => [['account', null], 'url', true, $crDefaults, -1],
    'until deleted no longer allowed'    => [['account', 3650], 'url', true, $crWith(['code_keep_until_deleted_allowed' => '0']), -1],
    'a dynamic code\'s picture'          => [['dynamic', null], 'dynamic_url', true, $crDefaults, 5],
    'settings that could not be read'    => [[null, null], 'url', false, null, null],
    'an account, settings not read'      => [[null, null], 'url', true, null, 30],
    'a nonsense time'                    => [[null, null], 'url', false, $crWith(['code_keep_anonymous_days' => 'abc']), null],
    'a nonsense limit'                   => [[null, null], 'url', true, $crWith(['code_keep_longest_days' => '']), 30],
    'a choice of nought'                 => [[null, null], 'url', true, $crDefaults, 0],
];
foreach ($crCases as $crName => $crCase) {
    $crGot = codeKeepWorkOut($crCase[1], $crCase[2], $crCase[3], $crCase[4]);
    assertEquals($crCase[0], [$crGot['rule'], $crGot['days']], 'the date of a new code: ' . $crName);
}

// 🔎 What may be deleted, and whose.
$crDue = codeRetentionDueSql();
foreach (['`keepUntil` IS NOT NULL', '`userID` IS NULL', "IN ('anonymous', 'account', 'chosen')", "`typeName` = 'dynamic_url'", 'NOT EXISTS (SELECT 1 FROM `tblQRRedirects`'] as $crPart) {
    assertContains($crPart, $crDue, 'a code is deleted only when: ' . $crPart);
}
assertEquals('', codeRetentionOwnSql('live')['sql'], 'live acts for every copy');
assertEquals(['alpha'], codeRetentionOwnSql('alpha')['params'], 'a test copy only for its own');
assertContains('1 = 0', codeRetentionOwnSql('unknown')['sql'], 'a copy that cannot tell which it is, for none');
assertEquals('copy_unknown', codeRetentionRun(false, 'unknown')['skipped'], 'and its job stops before the database is asked anything');
assertEquals('not_live', codeRetentionSweepStrayFiles('alpha')['skipped'], 'the stray-file sweep is live only');
assertFalse(codeRetentionSweepIsDue('alpha'), 'and never due elsewhere');

$crSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php');
assertEquals(1, substr_count($crSource, 'DELETE FROM `tblQRCodes`'), 'there is one delete statement');
$crDelete = substr($crSource, (int) strpos($crSource, 'DELETE FROM `tblQRCodes`'), 400);
assertContains('codeRetentionDueSql()', $crDelete, 'and it carries every condition itself');
assertContains('`qrFilePath` IS NULL', $crDelete, 'and waits until the pictures are gone');
assertTrue(!str_contains(php_strip_whitespace(CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php'), 'getConfig('), 'no keeping time is read through getConfig(), which answers a failed read with a default');

// 🗣️ What the job says.
$crZero = ['ok' => true, 'skipped' => '', 'due' => 0, 'forward' => 0, 'deleted' => 0, 'stuck' => 0, 'kept' => 0, 'clockGap' => 0];
assertEquals(['lines' => [], 'problems' => []], codeRetentionLines($crZero), 'nothing done, nothing said');
assertContains('3 code(s) whose time had passed were deleted', implode(' ', codeRetentionLines(array_merge($crZero, ['deleted' => 3]))['lines']), 'deletions are counted');
assertContains('2 code(s) could not be deleted', implode(' ', codeRetentionLines(array_merge($crZero, ['stuck' => 2]))['problems']), 'stuck ones are a problem');
assertContains('5 code(s) would be deleted now', implode(' ', codeRetentionLines(array_merge($crZero, ['due' => 5]), true)['lines']), 'a dry run counts');
// 🕰️ Clocks that disagree.
foreach ([0 => false, 3600 => false, -3600 => false, 3601 => true, -3601 => true, 86400 => true] as $crGap => $crWrong) {
    assertEquals($crWrong, codeRetentionClockIsWrong($crGap), 'clocks ' . $crGap . ' seconds apart');
}
$crSaid = codeRetentionLines(array_merge($crZero, ['skipped' => 'clock', 'clockGap' => 7200]));
assertContains('nothing was deleted, because the database\'s clock is 120 minutes ahead of', implode(' ', $crSaid['problems']), 'the job says that it stopped, why, and by how much');
assertContains('120 minutes behind', codeRetentionClockWords(-7200), 'and which way');
assertContains('nothing was deleted', implode(' ', codeRetentionLines(array_merge($crZero, ['skipped' => 'clock', 'clockGap' => 7200]), true)['problems']), 'a dry run says so too');

// 🛑 How many files with no record are too many to be leftovers.
$crShares = [
    'none'                                       => [false, 10, 0],
    'no files at all'                            => [false, 0, 0],
    'one file, unknown'                          => [true, 1, 1],
    'every file'                                 => [true, 400, 400],
    'half of a few'                              => [true, 4, 2],
    'one lone stray among three'                 => [false, 3, 1],
    'five of eleven'                             => [false, 11, 5],
    'six of a hundred'                           => [true, 100, 6],
    'six of 120 (exactly the share)'             => [false, 120, 6],
    'six of 119'                                 => [true, 119, 6],
    'fifty of many'                              => [false, 100000, 50],
    'a day\'s codes missing from a big database' => [true, 100000, 51],
];
foreach ($crShares as $crName => $crShare) {
    assertEquals($crShare[0], codeRetentionSweepLooksWrong($crShare[1], $crShare[2]), 'looks like the wrong database: ' . $crName);
}

assertContains('upgrade 0047', implode(' ', codeRetentionLines(array_merge($crZero, ['skipped' => 'upgrade']))['lines']), 'before the upgrade it says so');

// 🎚️ The settings screen.
foreach (array_keys($crDefaults) as $crKey) {
    assertTrue(in_array($crKey, siteCopySettingSharedKeys(), true), $crKey . ' is changed on live only');
}
$crRegistry = adminSettingsRegistry();
$crState    = static function (array $crSaved) use ($crRegistry): array {
    $crNow = [];
    foreach ($crRegistry as $crKey => $crField) {
        $crHas = array_key_exists($crKey, $crSaved);
        $crNow[$crKey] = ['exists' => $crHas, 'hasValue' => $crHas, 'value' => $crSaved[$crKey] ?? '', 'updatedAt' => null, 'type' => $crField['type']];
    }
    return $crNow;
};
$crBoxes = ['code_keep_anonymous_days' => '30', 'code_keep_account_days' => '30', 'code_keep_shortest_days' => '1', 'code_keep_longest_days' => '3650', 'code_keep_until_deleted_allowed' => '1'];
$crPost  = static function (array $crChanged, array $crConfirm = [], array $crSaved = []) use ($crBoxes, $crState): array {
    return adminSettingsProcessSection('code-keeping', ['f' => array_merge($crBoxes, $crChanged), 'confirm' => $crConfirm], $crState($crSaved));
};
assertEquals([], $crPost([])['errors'], 'the times as they are: nothing wrong');
assertContains('Tick the box to confirm', $crPost(['code_keep_anonymous_days' => '10'])['errors']['code_keep_anonymous_days'] ?? '', 'a shorter time for codes without an account asks first, because it deletes codes');
assertEquals([], $crPost(['code_keep_anonymous_days' => '10'], ['code_keep_anonymous_days' => '1'])['errors'], 'and is accepted with the tick');
assertEquals([], $crPost(['code_keep_anonymous_days' => '60'])['errors'], 'a longer one needs no tick');
assertContains('Tick the box', $crPost(['code_keep_anonymous_days' => '60'], [], ['code_keep_anonymous_days' => 'x'])['errors']['code_keep_anonymous_days'] ?? '', 'nor may a nonsense one be replaced without it');
assertTrue(isset($crPost(['code_keep_shortest_days' => '40', 'code_keep_longest_days' => '35'])['errors']['code_keep_longest_days']), 'the longest is not shorter than the shortest');
assertTrue(isset($crPost(['code_keep_longest_days' => '20'])['errors']['code_keep_account_days']), 'the account time lies between them');
assertEquals([], $crPost(['code_keep_account_days' => '-1'])['errors'], 'an account time of -1 is allowed');
assertTrue(isset($crPost(['code_keep_account_days' => '-1', 'code_keep_until_deleted_allowed' => '0'])['errors']['code_keep_account_days']), 'but not while "until deleted" is not');
foreach (['0', '-2', '030', '3651', ''] as $crBad) {
    assertTrue(isset($crPost(['code_keep_account_days' => $crBad], [], ['code_keep_account_days' => '30'])['errors']['code_keep_account_days']), 'refused as an account time: "' . $crBad . '"');
}
$crOff = array_column($crPost(['code_keep_until_deleted_allowed' => '0'])['changes'], 'value', 'key');
assertEquals('0', $crOff['code_keep_until_deleted_allowed'] ?? null, 'a switch that is on by default can be turned off');
