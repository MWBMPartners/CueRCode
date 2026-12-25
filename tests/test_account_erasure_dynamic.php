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
// 🔒 #190 Medium 1: the lock is ALWAYS taken (not only with codes), and the
//    codes are counted only once it is held.
assertTrue($aePasswordAt < $aeLockAt && $aeLockAt < $aeCountAt && $aeCountAt < $aeUpgradeAt && $aeUpgradeAt < $aeBeginAt, 'after the password: the member\'s lock is taken, then the codes counted and the upgrade checked, all before the transaction (#190)');
assertFalse(str_contains(substr($aeErase, (int) $aePasswordAt, (int) $aeLockAt - (int) $aePasswordAt), 'if ($dynamicCodesHeld > 0) {'), 'the lock does not depend on the member already having codes (#190 Medium 1)');
assertTrue($aeBeginAt < $aeMarkAt && $aeMarkAt < $aeCommitAt, 'the codes are marked INSIDE the transaction (all of the erasure, or none)');
$aeFinallyRelease = strpos($aeErase, 'releaseDynamicCodeLimitLock($userID)', (int) $aeFinallyAt);
assertTrue($aeCommitAt < $aeFinallyAt && $aeFinallyRelease !== false, 'the lock is let go in a finally, whatever happened');
assertTrue(substr_count($aeErase, 'releaseDynamicCodeLimitLock($userID)') === 2 && $aeReleaseAt < $aeBeginAt, '...and also when the codes cannot be read or the upgrade is waiting (the only early way out after taking it)');
$aeReleaseAt = $aeFinallyRelease;

// 👤 #190 Medium 1: every step that makes or changes a code under the lock
//    reads the owner's account again first (the real race is section R of
//    tests/integration/dynamic_qr_real_mysql.php).
$aeApi = $aeRead('_functions/fn_api_redirects.php');
$aeReserve = aeFunctionBody($aeApi, 'dynamicQrReserveRow');
assertTrue(strpos($aeReserve, 'dynamicQrOwnerMayActNow($ownerUserId)') !== false && strpos($aeReserve, 'dynamicQrOwnerMayActNow($ownerUserId)') < strpos($aeReserve, 'INSERT INTO `tblQRRedirects`'), 'a create reads the account again under the lock, before any row is saved');
$aeChange = aeFunctionBody($aeApi, 'dynamicQrApplyChange');
assertTrue(strpos($aeChange, 'dynamicQrOwnerMayActNow($callerUserId)') !== false && strpos($aeChange, 'dynamicQrOwnerMayActNow($callerUserId)') < strpos($aeChange, 'go2mylinkUpdateDestination('), 'a change reads the account (and the code\'s deletion record) again under the lock, before Go2My.Link is called');
assertContains("dynamicQrErasureStateOf(\$redirectId) !== 'none'", $aeChange, '...and refuses a code whose owner has left');
$aeQueued = aeFunctionBody($aeRead('_functions/fn_link_checks.php'), 'linkCheckApplyWaitingCreate');
assertTrue(strpos($aeQueued, 'dynamicQrOwnerMayActNow($ownerId)') !== false && strpos($aeQueued, 'dynamicQrOwnerMayActNow($ownerId)') < strpos($aeQueued, "SET `syncState` = 'pending'"), 'a waiting new code is made only after its owner is read again under the lock');
assertContains('`ownerErasedAt` IS NULL', $aeQueued, '...and the claim refuses a code that records a deletion');
$aeTidy = aeFunctionBody($aeApi, 'dynamicQrTidyPendingRows');
// 🧩 #209: where a settled code points is worked out by dynamicQrSettleTargetFor(), shared with "Confirm it exists".
assertContains('dynamicQrSettleTargetFor($row)', $aeTidy, 'the tidy step asks where a settled code must point');
assertContains("\$erasure === 'due'", aeFunctionBody($aeApi, 'dynamicQrSettleTargetFor'), 'the tidy step settles a departed owner\'s due code at the neutral page');
assertContains('dynamicQrTidyMarkOff($redirectId)', $aeTidy, '...and marks it switched off');
$aeLift = aeFunctionBody($aeRead('_functions/fn_dynamic_qr_takedown.php'), 'dynamicQrRestoreLocked');
assertContains("\$ownerGone    = (dynamicQrErasureStateOf(\$redirectId) === 'due');", $aeLift, 'a lift reads the owner\'s deletion record under the lock');
assertContains("`destinationURL` = ''", $aeLift, '...and removes a departed owner\'s destination when it lifts (#190 Low 4)');

// 🧱 #190 Low 1: before upgrade 0007 the count is 0, not "unreadable".
$aeCount = aeFunctionBody($aeApi, 'dynamicQrCountHeldCodes');
assertContains('dynamicQrErrorMeansMissing($e)', $aeCount, 'the count answers 0 when the syncState column is confirmed missing (upgrade 0007 not applied; #195 L4: from the error number only)');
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
assertContains("<?php if (\$eraseHeldWords !== '') { ?>\n                        <?php /* 🔗 Decision 0050", $aePage, 'the screen offers the choice when the member has dynamic codes, or web-link codes with a short link');
assertContains('if ($dynamicCodesHeld !== null && $dynamicCodesHeld > 0) {' . "\n" . '    $eraseHeldPart = ', $aePage, '...and names the dynamic codes');
// 🔗 #27: the same choice covers the short links of web-link codes.
$aeLinksAt = strpos($aeErase, 'webLinkCountWorking($userID)');
assertTrue($aeLockAt < $aeLinksAt && $aeLinksAt < $aeBeginAt, 'the short links are counted under the lock, before the transaction');
assertContains('if ($dynamicCodesHeld === null || $webLinksHeld === null) {', $aeErase, '...and an account whose links cannot be read is not erased');
assertContains('webLinkEndErased($userId);', $aeMark, '...and are ended inside the transaction, with everything else');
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

// ==============================================================================
// 7. Round eleven (#190): Lows 2-4 and Infos 1-3
// ==============================================================================
$aeMember = $aeRead('_functions/fn_dynamic_qr_member.php');

// 🔁 Low 2: never-tried first, then the longest ago; a failed try is noted.
$aeApply = aeFunctionBody($aeMember, 'dynamicQrApplyErasureSwitchOffs');
assertContains("ORDER BY `erasureSwitchOffTriedAt` IS NOT NULL, `erasureSwitchOffTriedAt`, `erasureSwitchOffDueAt`, `redirectID`", $aeApply, 'Low 2: the switch-off step takes codes never tried first, then the ones tried longest ago');
assertContains('dynamicQrUpgrade0014Ready()', $aeApply, '...only once upgrade 0014 is applied (the old order before it)');
assertContains('dynamicQrNoteErasureTried($redirectId)', $aeApply, '...and notes each try that could not switch a code off');
$aeUpgrade14 = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0014_erasure_switch_off_retry_order.php';
assertEquals('0014_erasure_switch_off_retry_order', $aeUpgrade14['key'], 'upgrade 0014 has its key');
assertEquals(1, count($aeUpgrade14['steps']), 'upgrade 0014 has one step');
assertEquals('add_column:erasureSwitchOffTriedAt', $aeUpgrade14['steps'][0]['type'] . ':' . $aeUpgrade14['steps'][0]['name'], '...adding the try time');
assertContains('ALTER TABLE `tblQRRedirects` ADD COLUMN `erasureSwitchOffTriedAt` DATETIME NULL', $aeUpgrade14['steps'][0]['sql'], '...as an empty date column (nothing is changed for existing codes)');

// 🗣️ Low 3: the cron line points to where the stuck codes are really listed.
$aeStuck = implode(' ', dynamicQrApplyErasureSwitchOffLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 2]));
assertContains('listed in the next daily dynamic-codes email', $aeStuck, 'Low 3 (#209 L1): the cron line says a stuck code is listed in the NEXT daily email once due an hour, and points at /admin/held-codes/');
assertFalse(str_contains($aeStuck, '/admin/abuse/'), '...and no longer sends the admin to a screen that does not list them');
$aeMonitor = $aeRead('_functions/fn_dynamic_qr_monitor.php');
assertContains('$erasureSection = dynamicQrMonitorErasureSection();', aeFunctionBody($aeMonitor, 'dynamicQrMonitorReport'), 'Low 3: the daily email has the section');
assertContains('dynamicQrHeldLinkNote($row)', aeFunctionBody($aeMonitor, 'dynamicQrMonitorErasureSection'), '...with what a person must do for a held code not proved ours');

// 🗑️ Low 4 and Info 2: due now (database clock) for "switch off" and for
//    codes there is nothing to keep working for, whatever the choice.
$aeMarkBody = aeFunctionBody($aeMember, 'dynamicQrMarkOwnerErased');
assertContains("CASE WHEN ? = 1 OR (`isActive` = 0 AND `suspendedAt` IS NULL AND COALESCE(`disabledReason`, '') = 'owner') ", $aeMarkBody, 'Low 4: a code the member had switched off is due at once, whatever the choice');
assertContains("OR `syncState` NOT IN ('active', 'pending', 'unconfirmed') THEN UTC_TIMESTAMP() ELSE ? END", $aeMarkBody, '...and so is one never made or still waiting; "now" is the database clock (Info 2)');
$aeErase2 = aeFunctionBody($aeRead('_functions/fn_api_account.php'), 'eraseUserAccount');
assertContains('if ($dynamicReady && $dynamicCodesHeld > 0) {', $aeErase2, 'Low 4: the immediate switch-off runs for every choice (it only picks codes due now)');

// ⏱️ Info 3: the member never waits more than a few seconds for Go2My.Link.
assertTrue(CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET > 0 && CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET <= 10, 'Info 3: the waiting budget is a few seconds (' . CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET . ')');
assertContains("'timeBudget' => CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET", $aeErase2, '...the deletion passes it to its immediate switch-off');
assertContains("\$summary['problem']    = 'slow';", aeFunctionBody($aeMember, 'dynamicQrRefreshScanTotals'), '..."Update scan totals" stops at it and says the rest wait');

// 🧾 Info 1: a list posted as the choice never reaches a string conversion.
assertContains("if (is_string(\$_POST['erase_dynamic_codes'])) {", $aePage, 'Info 1: the screen only reads the choice when it is one word');
