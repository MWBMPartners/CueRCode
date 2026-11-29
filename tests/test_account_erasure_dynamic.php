<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Deleting an account: what happens to its dynamic codes (decision 0050, #184)
 * ==============================================================================
 *
 * Path: tests/test_account_erasure_dynamic.php
 *
 * Covers, without a database:
 *   1. The five choices: only the exact words are accepted; the labels.
 *   2. When codes are switched off for each choice ("1 year" is a calendar year).
 *   3. What the switch-off step does with each kind of code: suspended (left
 *      suspended), being set up (waits for the tidy step), held and not proved
 *      ours (waits for an admin), working (sent to the neutral page), never
 *      made (nothing to send).
 *   4. The cron output lines (counts and words only).
 *   5. Source checks for the order that cannot run here: the choice is checked
 *      before anything else, the member's lock is held around the transaction
 *      and always let go, the codes are marked INSIDE the transaction, Go2My.Link
 *      is only called after it; the cron step; the JSON route; the screen;
 *      nobody is emailed at a deleted account's placeholder address.
 *   6. openapi.json and upgrade 0011.
 * The real-database behaviour is section P of
 * tests/integration/dynamic_qr_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decision 0050, #184)
 * @see         web/CueRCode.net/_functions/fn_dynamic_qr_member.php
 * @see         web/CueRCode.net/_functions/fn_api_account.php - eraseUserAccount()
 */

requireFn('fn_dynamic_qr_member.php');

$aeRead = static function (string $aePath): string {
    return (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $aePath));
};

/**
 * ✂️ The body of one function in a source text ('' when not found).
 *
 * @param string $aeSource
 * @param string $aeName
 * @return string
 */
function aeFunctionBody(string $aeSource, string $aeName): string
{
    $aeStart = strpos($aeSource, 'function ' . $aeName . '(');
    if ($aeStart === false) {
        return '';
    }
    $aeBody = substr($aeSource, $aeStart);
    $aeEnd  = strpos($aeBody, "\n}\n");
    if ($aeEnd === false) {
        return $aeBody;
    }
    return substr($aeBody, 0, $aeEnd);
}

// ==============================================================================
// 1. The five choices
// ==============================================================================
assertEquals(['switch_off', 'keep_30_days', 'keep_90_days', 'keep_1_year', 'keep_forever'], array_keys(CUERCODE_ERASURE_DYNAMIC_CHOICES), 'the five choices of decision 0050, "switch off" first');
assertEquals('switch_off', CUERCODE_ERASURE_DYNAMIC_DEFAULT, 'the default is "switched off" (decision 0050)');
foreach (array_keys(CUERCODE_ERASURE_DYNAMIC_CHOICES) as $aeChoice) {
    assertEquals($aeChoice, dynamicQrErasureChoiceFrom($aeChoice), 'accepted: ' . $aeChoice);
}
foreach (['SWITCH_OFF', ' switch_off', 'switch_off ', 'keep_2_years', '', 'off', 1, true, null, ['switch_off']] as $aeBad) {
    assertEquals(null, dynamicQrErasureChoiceFrom($aeBad), 'refused (only the exact words): ' . json_encode($aeBad));
}
$aeLabels = dynamicQrErasureChoiceLabels();
assertEquals(array_keys(CUERCODE_ERASURE_DYNAMIC_CHOICES), array_keys($aeLabels), 'every choice has words on the screen, in the same order');
assertContains('Nobody will be able to change where they go', $aeLabels['keep_forever']['help'], '"for ever" says nobody can change or switch them off afterwards');

// ==============================================================================
// 2. When codes are switched off
// ==============================================================================
$aeNow = gmmktime(19, 12, 58, 7, 10, 2026);
assertEquals('2026-07-10 19:12:58', dynamicQrErasureDueAt('switch_off', $aeNow), 'switch off: due at the moment of deletion');
assertEquals('2026-08-09 19:12:58', dynamicQrErasureDueAt('keep_30_days', $aeNow), '30 days later');
assertEquals('2026-10-08 19:12:58', dynamicQrErasureDueAt('keep_90_days', $aeNow), '90 days later');
assertEquals('2027-07-10 19:12:58', dynamicQrErasureDueAt('keep_1_year', $aeNow), 'a calendar year later');
assertEquals(null, dynamicQrErasureDueAt('keep_forever', $aeNow), 'for ever: never due');
assertEquals('2029-03-01 00:00:00', dynamicQrErasureDueAt('keep_1_year', gmmktime(0, 0, 0, 2, 29, 2028)), '"1 year" from 29 February is 1 March (never earlier than a year)');
assertEquals('2026-07-10 19:12:58', dynamicQrErasureDueAt('not-a-choice', $aeNow), 'an unknown word never keeps codes working (it means switch off)');

// ==============================================================================
// 3. What the switch-off step does with each kind of code
// ==============================================================================
$aeRow = static function (array $aeChanges): array {
    return array_merge(['syncState' => 'active', 'lastSyncError' => null, 'suspendedAt' => null, 'disabledReason' => null, 'isActive' => 1, 'shortCode' => 'Ab3dE9x'], $aeChanges);
};
assertEquals('send', dynamicQrErasureActionFor($aeRow([])), 'working: Go2My.Link is pointed at the neutral page');
assertEquals('send', dynamicQrErasureActionFor($aeRow(['isActive' => 0, 'disabledReason' => 'owner'])), 'switched off by its owner: sent again anyway (confirms where Go2My.Link points)');
assertEquals('suspended', dynamicQrErasureActionFor($aeRow(['suspendedAt' => '2026-07-01 10:00:00'])), 'suspended: stays suspended, nothing sent');
assertEquals('suspended', dynamicQrErasureActionFor($aeRow(['disabledReason' => 'abuse', 'isActive' => 0])), 'switched off for abuse the older way: treated as suspended');
assertEquals('suspended', dynamicQrErasureActionFor($aeRow(['syncState' => 'pending', 'suspendedAt' => '2026-07-01 10:00:00'])), 'suspended while still being set up: suspended (the tidy step settles it at the neutral page)');
assertEquals('wait', dynamicQrErasureActionFor($aeRow(['syncState' => 'pending'])), 'being set up: waits for the tidy step');
assertEquals('send', dynamicQrErasureActionFor($aeRow(['syncState' => 'unconfirmed', 'lastSyncError' => 'domain_unconfirmed'])), 'held, link proved ours: sent');
assertEquals('admin', dynamicQrErasureActionFor($aeRow(['syncState' => 'unconfirmed', 'lastSyncError' => 'link_not_proven'])), 'held, link not proved ours: never sent (it may be someone else\'s), an admin deals with it');
assertEquals('admin', dynamicQrErasureActionFor($aeRow(['syncState' => 'unconfirmed', 'lastSyncError' => 'code_not_kept'])), 'held under another short code: an admin deals with it');
assertEquals('done', dynamicQrErasureActionFor($aeRow(['syncState' => 'failed'])), 'never made: nothing to send');
assertEquals('done', dynamicQrErasureActionFor($aeRow(['syncState' => 'unlinked'])), 'never linked: nothing to send');

// ==============================================================================
// 4. The cron output lines
// ==============================================================================
$aeBase = ['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 0];
assertEquals([], dynamicQrApplyErasureSwitchOffLines($aeBase), 'nothing to do: nothing printed');
$aeLines = dynamicQrApplyErasureSwitchOffLines(array_merge($aeBase, ['skipped' => 'copy_unknown', 'looked' => 2, 'waiting' => 2]));
assertContains('CUERCODE_SITE_COPY=live', implode(' ', $aeLines), 'no declared copy: says how to declare it');
assertContains('still send people to their destinations', implode(' ', $aeLines), '...and says plainly that those codes still work');
assertContains('2 code(s) due to be switched off are waiting for the tidy step or an admin', implode(' ', dynamicQrApplyErasureSwitchOffLines(array_merge($aeBase, ['stuck' => 2]))), 'codes that cannot move on by themselves are counted');
assertContains('could not be read', implode(' ', dynamicQrApplyErasureSwitchOffLines(array_merge($aeBase, ['ok' => false]))), 'a database problem is said');
foreach (dynamicQrApplyErasureSwitchOffLines(array_merge($aeBase, ['looked' => 3, 'off' => 1, 'failed' => 2, 'stuck' => 1])) as $aeLine) {
    assertFalse(str_contains($aeLine, 'http') || str_contains($aeLine, '@'), 'the cron lines hold counts and words only, never an address');
}

// ==============================================================================
// 5. Source checks: the order of the protections
// ==============================================================================
$aeAccount = $aeRead('_functions/fn_api_account.php');
$aeErase   = aeFunctionBody($aeAccount, 'eraseUserAccount');
$aeChoiceAt   = strpos($aeErase, 'dynamicQrErasureChoiceFrom($dynamicCodesChoice) === null');
$aePasswordAt = strpos($aeErase, 'verifyPassword($currentPassword, $storedHash)');
$aeCountAt    = strpos($aeErase, 'dynamicQrCountHeldCodes($userID)');
$aeUpgradeAt  = strpos($aeErase, "'errorCode' => 'UPGRADE_WAITING'");
$aeLockAt     = strpos($aeErase, 'acquireDynamicCodeLimitLock($userID)');
$aeBeginAt    = strpos($aeErase, '$db->begin_transaction();');
$aeMarkAt     = strpos($aeErase, 'dynamicQrMarkOwnerErased($userID, $dynamicCodesChoice, $erasedAtTime)');
$aeCommitAt   = strpos($aeErase, '$db->commit();');
$aeFinallyAt  = strpos($aeErase, '} finally {');
$aeReleaseAt  = strpos($aeErase, 'releaseDynamicCodeLimitLock($userID)');
$aeSwitchAt   = strpos($aeErase, 'dynamicQrApplyErasureSwitchOffs(');
foreach (['choice' => $aeChoiceAt, 'password' => $aePasswordAt, 'count' => $aeCountAt, 'upgrade' => $aeUpgradeAt, 'lock' => $aeLockAt, 'begin' => $aeBeginAt, 'mark' => $aeMarkAt, 'commit' => $aeCommitAt, 'finally' => $aeFinallyAt, 'release' => $aeReleaseAt, 'switch' => $aeSwitchAt] as $aeWhat => $aeAt) {
    assertTrue($aeAt !== false, 'eraseUserAccount() has its decision 0050 step: ' . $aeWhat);
}
assertTrue($aeChoiceAt < $aePasswordAt, 'the choice is checked before the password (a bad choice changes nothing)');
assertTrue($aePasswordAt < $aeCountAt && $aeCountAt < $aeUpgradeAt && $aeUpgradeAt < $aeLockAt && $aeLockAt < $aeBeginAt, 'after the password: the codes are counted, the upgrade checked, then the member\'s lock taken, all before the transaction');
assertTrue($aeBeginAt < $aeMarkAt && $aeMarkAt < $aeCommitAt, 'the codes are marked INSIDE the transaction (all of the erasure, or none)');
assertTrue($aeCommitAt < $aeFinallyAt && $aeFinallyAt < $aeReleaseAt, 'the lock is let go in a finally, whatever happened');
assertTrue($aeReleaseAt < $aeSwitchAt, 'Go2My.Link is only called after the transaction and the lock');
assertEquals(1, substr_count($aeErase, 'dynamicQrApplyErasureSwitchOffs('), '...and only there');
$aeSwitchCall = substr($aeErase, (int) $aeSwitchAt - 300, 600);
assertContains('try {', $aeSwitchCall, 'the immediate switch-off is inside its own try (it can never undo or fail the erasure)');
assertContains("'stopAtFirstFailure' => true", $aeSwitchCall, '...stops at the first code Go2My.Link cannot take');
assertContains("'batch' => CUERCODE_ERASURE_SWITCH_OFF_AT_ONCE", $aeSwitchCall, '...and does only a few while the member waits');
$aeMark = aeFunctionBody($aeRead('_functions/fn_dynamic_qr_member.php'), 'dynamicQrMarkOwnerErased');
assertFalse(str_contains($aeMark, 'go2mylink') || str_contains($aeMark, 'try {'), 'the mark inside the transaction never calls Go2My.Link and never swallows a database error');
assertContains('`previousDestinationURL` = NULL', $aeMark, 'the earlier destination copy is removed at deletion');
assertContains('SET `q`.`deletedAt` = NOW()', $aeMark, 'the codes\' pictures are set aside at deletion');

$aeLocked = aeFunctionBody($aeRead('_functions/fn_dynamic_qr_member.php'), 'dynamicQrApplyErasureSwitchOffLocked');
assertContains("if (\$action === 'suspended') {\n        dynamicQrErasureMarkSwitchedOff(\$redirectId, false, false);", $aeLocked, 'a suspended code keeps its destination (the abuse record) and nothing is sent');
$aeSendAt   = strpos($aeLocked, 'go2mylinkUpdateDestination(');
$aeMarkedAt = strrpos($aeLocked, 'dynamicQrErasureMarkSwitchedOff($redirectId, true, ((string)');
assertTrue($aeSendAt !== false && $aeMarkedAt !== false && $aeSendAt < $aeMarkedAt, 'a working code is marked switched off here only after Go2My.Link confirmed it');
$aeApply = aeFunctionBody($aeRead('_functions/fn_dynamic_qr_member.php'), 'dynamicQrApplyErasureSwitchOffs');
assertContains('dynamicQrCronCopyProblem($options)', $aeApply, 'the cron step calls Go2My.Link only when the run declares its site copy');
assertContains('acquireDynamicCodeLimitLock($ownerId)', $aeApply, 'each code is switched off under its owner\'s lock (never at the same moment as a lift or takedown)');

$aeHandler = aeFunctionBody($aeAccount, 'handleAccountErase');
assertContains("if (array_key_exists('dynamic_codes', \$requestBody)) {", $aeHandler, 'the JSON route reads "dynamic_codes"');
assertContains("errorResponse('Field \"dynamic_codes\" must be one of: switch_off, keep_30_days, keep_90_days, keep_1_year, keep_forever.', 400, 'INVALID_DYNAMIC_CODES_CHOICE');", $aeHandler, '...refusing a value that is not text with 400');
assertContains('eraseUserAccount($currentUserId, $currentPassword, $confirm, $dynamicCodesChoice)', $aeHandler, '...and passes the choice on');
$aeConfirmAt = strpos($aeHandler, '$confirm = isset($requestBody[\'confirm\'])');
assertTrue($aeConfirmAt !== false && strpos($aeHandler, "'dynamic_codes'") > $aeConfirmAt, 'the route still checks the password and the explicit confirmation first');

$aeTakedown = aeFunctionBody($aeRead('_functions/fn_dynamic_qr_takedown.php'), 'dynamicQrAccountEmail');
assertContains("AND `status` <> 'deleted'", $aeTakedown, 'nobody is emailed at a deleted account\'s placeholder address (reports, suspensions, lifts about a kept code)');

$aeCron = $aeRead('_includes/cron/process_email_queue.php');
$aeStepAt = strpos($aeCron, '$erasureStep = dynamicQrApplyErasureSwitchOffs();');
assertTrue($aeStepAt !== false && strrpos(substr($aeCron, 0, $aeStepAt), "if (\$parsedArguments['check'] !== true) {") !== false, 'the every-minute cron job runs the switch-off step (not on --check)');
assertTrue($aeStepAt < strpos($aeCron, "define('CUERCODE_EMAIL_RUNNER_FINISHED', true);\n\nexit("), '...before the run ends');

$aePage = $aeRead('public_html/account/index.php');
assertContains("eraseUserAccount(\$currentUserId, \$erasePassword, true, \$eraseDynamicChoice)", $aePage, 'the screen passes the member\'s choice');
assertContains('<?php if ($dynamicCodesHeld !== null && $dynamicCodesHeld > 0) { ?>' . "\n" . '                        <?php /* 🔗 Decision 0050', $aePage, 'the screen offers the choice when the member has dynamic codes');
assertContains('<?php if ($eraseChoiceKey === CUERCODE_ERASURE_DYNAMIC_DEFAULT) { ?>checked<?php } ?>', $aePage, '..."switch off" ticked by default');
assertContains('name="erase_dynamic_codes"', $aePage, '...as radio buttons in a fieldset with a legend');

// ==============================================================================
// 6. openapi.json and upgrade 0011
// ==============================================================================
$aeSpec = json_decode($aeRead('public_html/api/v1/openapi.json'), true);
$aeField = $aeSpec['components']['schemas']['AccountEraseRequest']['properties']['dynamic_codes'];
assertEquals(array_keys(CUERCODE_ERASURE_DYNAMIC_CHOICES), $aeField['enum'], 'openapi.json: dynamic_codes lists exactly the five choices');
assertEquals('switch_off', $aeField['default'], 'openapi.json: the default is switch_off');
assertFalse(in_array('dynamic_codes', $aeSpec['components']['schemas']['AccountEraseRequest']['required'], true), 'openapi.json: the field is optional');
assertTrue(isset($aeSpec['components']['schemas']['AccountEraseResponse']['properties']['data']['properties']['dynamic_codes']['properties']['switch_off_at']), 'openapi.json: the answer says when the codes are switched off');
foreach (['INVALID_DYNAMIC_CODES_CHOICE', 'UPGRADE_WAITING'] as $aeCode) {
    assertTrue(in_array($aeCode, $aeSpec['components']['schemas']['ErrorResponse']['x-error-codes'], true), 'openapi.json: the error code is catalogued: ' . $aeCode);
}

$aeUpgrade = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0011_account_deletion_dynamic_codes.php';
assertEquals('0011_account_deletion_dynamic_codes', $aeUpgrade['key'], 'upgrade 0011 has its key');
$aeSteps = [];
foreach ($aeUpgrade['steps'] as $aeStep) {
    $aeSteps[] = $aeStep['type'] . ':' . $aeStep['name'];
    assertContains('ALTER TABLE `tblQRRedirects` ADD ', $aeStep['sql'], 'upgrade 0011 only adds to tblQRRedirects');
}
assertEquals(['add_column:ownerErasedAt', 'add_column:erasureChoice', 'add_column:erasureSwitchOffDueAt', 'add_column:erasureSwitchedOffAt', 'add_index:idx_redirect_erasure_due'], $aeSteps, 'upgrade 0011: four columns and the index the cron step reads');
