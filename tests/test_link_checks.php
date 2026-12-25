<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The daily link-check cap, the waiting queue and trusted members: the parts with no database (#185)
 * ==============================================================================
 *
 * Path: tests/test_link_checks.php
 *
 *   1. The settings: the daily cap, the re-check's share, the trust numbers,
 *      their defaults (decisions 0052, 0053) and bounds.
 *   2. What a member is told when a link waits, and the cron lines.
 *   3. A code as the API shows it: the new state "awaiting_check" and the
 *      "pending_check" field; the member page's words.
 *   4. With no database, everything answers the safe way (nothing is trusted,
 *      no check is counted, nothing waits).
 *   5. Source checks on the order that keeps an untrusted member's links
 *      unreachable until checked, and the cap counted before anything is
 *      sent: the hook, the create and change flows, the lift, the
 *      suspension, the account deletion, the queue job, the cron step, the
 *      admin screen and upgrade 0013.
 *
 * The database parts (the cap under requests at the same moment, the queue,
 * trust and its pause, the cron rules) are proved by
 * tests/integration/link_checks_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#185)
 * @see         web/CueRCode.net/_functions/fn_link_checks.php
 */

requireFn('fn_link_checks.php');
requireFn('fn_migrations.php');
requireFn('fn_dynamic_qr_member.php');

$lcConfig = static function (array $lcValues): callable {
    return static function (string $lcKey, mixed $lcDefault) use ($lcValues): mixed {
        if (array_key_exists($lcKey, $lcValues)) {
            return $lcValues[$lcKey];
        }
        return $lcDefault;
    };
};

// ==============================================================================
// ✅ Section 1: the settings
// ==============================================================================
$lcDefaults = linkCheckSettings($lcConfig([]));
assertEquals(['dailyCap' => 3000, 'recheckShare' => 50, 'recheckLimit' => 1500, 'newLimit' => 1500, 'queueReservePercent' => 20, 'queueReserve' => 300, 'directLimit' => 1200, 'testSitesSharePercent' => 10, 'testSitesLimit' => 300, 'allowanceTrusted' => 100, 'allowanceMember' => 25, 'allowanceVisitor' => 10, 'changesPerDay' => 10, 'failureLimit' => 3, 'failureWindowDays' => 30, 'waitingMax' => 20, 'extraLivePerDay' => 20, 'queueKeepDays' => 7], $lcDefaults, 'defaults: 3,000 checks a day (decision 0052), half for the daily re-check, 20% of the rest kept for the queue, 100 a day for a trusted member, 25 for any other member and 10 for a signed-out visitor (decision 0057) and 10 address changes a code a day (#193), 3 failed links in 30 days pause trust (decision 0053), 20 live-and-waiting links for a trusted member, and 20 extra go-live-first links a day past their own allowance (decision 0067)');
$lcMine = linkCheckSettings($lcConfig(['link_check_cap_per_day' => '1000', 'link_check_recheck_share_percent' => '30', 'link_check_queue_reserve_percent' => '0', 'link_check_allowance_trusted_per_day' => '70', 'link_check_allowance_member_per_day' => '7', 'link_check_allowance_visitor_per_day' => '1', 'dynamic_code_changes_per_day' => '3', 'link_trust_failure_limit' => '5', 'link_trust_failure_window_days' => '60', 'link_trust_waiting_max' => '4', 'link_trust_extra_live_per_day' => '0']));
assertEquals(['dailyCap' => 1000, 'recheckShare' => 30, 'recheckLimit' => 300, 'newLimit' => 700, 'queueReservePercent' => 0, 'queueReserve' => 0, 'directLimit' => 700, 'testSitesSharePercent' => 10, 'testSitesLimit' => 100, 'allowanceTrusted' => 70, 'allowanceMember' => 7, 'allowanceVisitor' => 1, 'changesPerDay' => 3, 'failureLimit' => 5, 'failureWindowDays' => 60, 'waitingMax' => 4, 'extraLivePerDay' => 0, 'queueKeepDays' => 7], $lcMine, 'a Global Admin\'s numbers are used, and the two shares always add up to the daily number');
$lcBad = linkCheckSettings($lcConfig(['link_check_cap_per_day' => '9', 'link_check_recheck_share_percent' => '95', 'link_check_queue_reserve_percent' => '91', 'link_check_allowance_trusted_per_day' => '0', 'link_check_allowance_member_per_day' => '100001', 'link_check_allowance_visitor_per_day' => '-1', 'dynamic_code_changes_per_day' => '1001', 'link_trust_failure_limit' => '0', 'link_trust_failure_window_days' => '366', 'link_trust_waiting_max' => 'x', 'link_trust_extra_live_per_day' => '1001']));
assertEquals($lcDefaults, $lcBad, 'a number outside its bounds means the default (a cap below 10 or a share of 95% could starve one kind of check)');
$lcSmallest = linkCheckSettings($lcConfig(['link_check_cap_per_day' => '10', 'link_check_recheck_share_percent' => '90']));
assertTrue($lcSmallest['recheckLimit'] >= 1 && $lcSmallest['newLimit'] >= 1, 'even at the smallest cap and the largest share, each kind keeps at least one check a day (neither can starve the other)');
foreach ([[10, 10], [10, 90], [999999, 10], [999999, 90], [3001, 33]] as $lcPair) {
    $lcShares = linkCheckSettings($lcConfig(['link_check_cap_per_day' => (string) $lcPair[0], 'link_check_recheck_share_percent' => (string) $lcPair[1]]));
    assertTrue($lcShares['recheckLimit'] + $lcShares['newLimit'] === $lcPair[0] && $lcShares['recheckLimit'] >= 1 && $lcShares['newLimit'] >= 1, 'cap ' . $lcPair[0] . ' with ' . $lcPair[1] . '%: the shares add up and both are at least 1');
}
foreach ([[10, 90, 90], [10, 10, 90], [999999, 50, 90], [11, 90, 50]] as $lcTriple) {
    $lcRoom = linkCheckSettings($lcConfig(['link_check_cap_per_day' => (string) $lcTriple[0], 'link_check_recheck_share_percent' => (string) $lcTriple[1], 'link_check_queue_reserve_percent' => (string) $lcTriple[2]]));
    assertTrue($lcRoom['directLimit'] >= 1 && $lcRoom['directLimit'] + $lcRoom['queueReserve'] === $lcRoom['newLimit'], '#193 M2: cap ' . $lcTriple[0] . ', ' . $lcTriple[1] . '% re-check, ' . $lcTriple[2] . '% kept for the queue: checks made at once keep at least one, and the two parts add up to the new-link share');
}

// ↩️ Decision 0059: the undo limits and the cooling-off.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
assertEquals(['undosPerDay' => 1, 'undoWindowHours' => 24, 'undosForCoolingOff' => 3, 'undoCountDays' => 30, 'coolingOffDays' => 7], dynamicQrChangeLimitSettings($lcConfig([])), 'decision 0059 defaults: one undo a day, an undo is back to an address of the last 24 hours, the third within 30 days starts a 7-day cooling-off');
assertEquals(['undosPerDay' => 2, 'undoWindowHours' => 48, 'undosForCoolingOff' => 5, 'undoCountDays' => 60, 'coolingOffDays' => 14], dynamicQrChangeLimitSettings($lcConfig(['dynamic_code_undos_per_day' => '2', 'dynamic_code_undo_window_hours' => '48', 'dynamic_code_undos_before_cooling_off' => '5', 'dynamic_code_undo_count_days' => '60', 'dynamic_code_cooling_off_days' => '14'])), 'decision 0059: every number is a Global Admin setting');
assertEquals(dynamicQrChangeLimitSettings($lcConfig([])), dynamicQrChangeLimitSettings($lcConfig(['dynamic_code_undos_per_day' => '0', 'dynamic_code_cooling_off_days' => '366', 'dynamic_code_undo_window_hours' => 'x'])), 'decision 0059: a number out of bounds means the default');
assertEquals('7 Dec 2026, 14:05 (UTC)', dynamicQrCoolingOffText('2026-12-07 14:05:09'), 'decision 0059: the end of a cooling-off in plain words, in UTC');

// ==============================================================================
// ✅ Section 2: the words
// ==============================================================================
$lcCreate = linkCheckQueuedMessage('create', 'cap_reached');
assertTrue(str_contains($lcCreate, 'waiting for its link-safety check') && str_contains($lcCreate, 'today\'s number of link-safety checks has been used up') && str_contains($lcCreate, 'cannot be scanned') && str_contains($lcCreate, 'email you'), 'a waiting new code: why, that it cannot be scanned yet, and that the member is emailed');
$lcChange = linkCheckQueuedMessage('change', 'timeout');
assertTrue(str_contains($lcChange, 'keeps sending people to its current destination') && str_contains($lcChange, 'not answering'), 'a waiting change: the code keeps its current destination; the service is not answering');
assertContains('stays switched off', linkCheckQueuedMessage('switch_on', 'cap_reached'), 'a waiting switch-on: the code stays off until then');
foreach ([$lcCreate, $lcChange] as $lcText) {
    assertFalse((bool) preg_match('/cap_reached|deferred|queue|Web Risk|HTTP|202/i', $lcText), 'the member\'s words have no technical terms: ' . substr($lcText, 0, 40));
}
$lcLines = implode(' ', linkCheckProcessQueueLines(['ok' => true, 'skipped' => 'copy_unknown', 'looked' => 0, 'applied' => 0, 'safe' => 0, 'unsafe' => 0, 'refused' => 0, 'cancelled' => 0, 'waiting' => 0, 'left' => 4, 'reason' => '']));
assertTrue(str_contains($lcLines, 'NOT checked') && str_contains($lcLines, 'CUERCODE_SITE_COPY=live'), 'the cron line says plainly when waiting checks were not made, and how to fix the cron line');
$lcLines = implode(' ', linkCheckProcessQueueLines(['ok' => true, 'skipped' => '', 'looked' => 3, 'applied' => 1, 'safe' => 1, 'unsafe' => 0, 'refused' => 0, 'cancelled' => 0, 'waiting' => 1, 'left' => 9, 'reason' => 'cap_reached']));
assertTrue(str_contains($lcLines, 'looked at 3') && str_contains($lcLines, '9 waiting in all') && str_contains($lcLines, 'after midnight (UTC)'), 'the cron line gives every count, and says when the share for new destinations is used up');
assertEquals([], linkCheckProcessQueueLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'applied' => 0, 'safe' => 0, 'unsafe' => 0, 'refused' => 0, 'cancelled' => 0, 'waiting' => 0, 'left' => 0, 'reason' => '']), 'nothing waiting: nothing printed');
assertContains('used up', urlReputationReasonText('cap_reached'), 'the reason word cap_reached has plain words for the admins');
$lcOwn = linkCheckQueuedMessage('create', 'member_allowance');
assertTrue(str_contains($lcOwn, 'your account has used today\'s number of link-safety checks') && !str_contains($lcOwn, 'member_allowance'), '#193 M2: past the member\'s own allowance they are told it is their account\'s checks, in plain words');
assertContains('own daily number', urlReputationReasonText('member_allowance'), '#193 M2: ...and the admins see the reason in plain words');
// 🤝 Decision 0067 (#203): a trusted member past their own checks AND today's extra links.
$lcExtraUsed = linkCheckQueuedMessage('change', CUERCODE_LINK_TRUST_EXTRA_LIVE_USED);
assertTrue(str_contains($lcExtraUsed, 'today\'s extra destinations that a trusted account may put live before their check') && !str_contains($lcExtraUsed, 'live_first_used'), 'decision 0067: past their own checks and today\'s extra links, a trusted member is told why their change waits, in plain words');
assertContains('decision 0067', urlReputationReasonText('live_first_used'), 'decision 0067: ...and the admins see the reason in plain words');
$lcNoteExtra = linkTrustLiveFirstNote(['kind' => 'extra', 'extraUsed' => 5], ['extraLivePerDay' => 20]);
assertTrue(str_contains($lcNoteExtra, 'one of the 20 extra destinations a day') && str_contains($lcNoteExtra, '(15 left today)'), 'decision 0067: a link that went live first as an extra one says how many extra are left today');
assertEquals(' Its destination is checked for safety as soon as the check is available.', linkTrustLiveFirstNote(['kind' => 'allowance', 'extraUsed' => 0], ['extraLivePerDay' => 20]), 'decision 0067: one that used the member\'s own check says only that it is checked soon');
assertEquals(1, dynamicQrSecondsToUtcMidnight(86399) + dynamicQrSecondsToUtcMidnight(0) - 86400, '#193 M2: the wait until the daily limits reset runs to midnight UTC (86400 seconds at midnight, 1 a second before)');

// ==============================================================================
// ✅ Section 3: a code as the API and the member page show it
// ==============================================================================
$lcRow = static function (array $lcOverride = []): array {
    return array_merge([
        'redirectID' => 7, 'redirectUUID' => '3fa85f64-5717-4562-b3fc-2c963f66afa6', 'shortCode' => 'Ab3dE9x', 'syncState' => 'active', 'lastSyncError' => null,
        'qrID' => null, 'ownerUserID' => 4, 'ownerOrgID' => null, 'destinationURL' => 'https://example.com/menu', 'previousDestinationURL' => null,
        'destinationUpdatedAt' => null, 'updatedByUserID' => null, 'isActive' => 1, 'disabledReason' => null, 'suspendedAt' => null, 'suspendedByUserID' => null,
        'scheduledStartAt' => null, 'expiresAt' => null, 'isDualFunction' => 0, 'hitCount' => 0, 'createdAt' => '2026-11-29 10:00:00', 'updatedAt' => '2026-11-29 10:00:00',
    ], $lcOverride);
};
$lcView = dynamicQrPublicView($lcRow());
assertTrue(array_key_exists('pending_check', $lcView) && $lcView['pending_check'] === null && $lcView['state'] === 'active', 'nothing waiting: pending_check is null');
$lcWaitChange = ['queueID' => 3, 'destinationURL' => 'https://example.com/new', 'occasion' => 'change', 'wantActive' => null, 'queuedAt' => '2026-11-29 11:00:00'];
$lcView = dynamicQrPublicView($lcRow(), $lcWaitChange);
assertTrue($lcView['state'] === 'active' && $lcView['destination_url'] === 'https://example.com/menu' && $lcView['pending_check'] === ['destination_url' => 'https://example.com/new', 'change' => 'change', 'switch_on' => null, 'queued_at' => '2026-11-29T11:00:00+00:00'], 'a waiting change: the code is still active on its OLD destination, and pending_check says what waits');
$lcView = dynamicQrPublicView($lcRow(['isActive' => 0, 'disabledReason' => 'owner']), ['queueID' => 4, 'destinationURL' => 'https://example.com/menu', 'occasion' => 'switch_on', 'wantActive' => 1, 'queuedAt' => '2026-11-29 11:00:00']);
assertTrue($lcView['state'] === 'switched_off' && $lcView['pending_check']['switch_on'] === true, 'a waiting switch-on: still switched off, switch_on true');
$lcWaitCreate = ['queueID' => 5, 'destinationURL' => 'https://example.com/menu', 'occasion' => 'create', 'wantActive' => null, 'queuedAt' => '2026-11-29 11:00:00'];
$lcView = dynamicQrPublicView($lcRow(['syncState' => 'unlinked']), $lcWaitCreate);
assertTrue($lcView['state'] === 'awaiting_check' && $lcView['short_url'] === null && $lcView['short_code'] === null, 'a new code waiting for its check: state awaiting_check, and no short address is ever given out');
assertEquals('not_ready', dynamicQrPublicView($lcRow(['syncState' => 'unlinked']))['state'], 'an "unlinked" code with nothing waiting is still "not_ready" (as before)');
assertEquals('suspended', dynamicQrPublicView($lcRow(['syncState' => 'unlinked', 'suspendedAt' => '2026-11-29 12:00:00']), $lcWaitCreate)['state'], 'a suspended code is "suspended" whatever waits');
assertFalse(dynamicQrRowIsPrintable($lcRow(['syncState' => 'unlinked'])), 'a code waiting for its check is never printable');
$lcFacts = dynamicQrMemberStateFacts($lcRow(['syncState' => 'unlinked']), 'We act within one working day.', 'abuse@cuercode.net', $lcWaitCreate);
assertTrue($lcFacts['state'] === 'awaiting_check' && $lcFacts['label'] === 'Waiting for its safety check' && $lcFacts['mayChange'] === false && $lcFacts['mayPicture'] === false && str_contains($lcFacts['explanation'], 'cannot be scanned'), 'the member page: "Waiting for its safety check", nothing to change or download, in plain words');

// ==============================================================================
// ✅ Section 4: with no database, the safe answer everywhere
// ==============================================================================
assertFalse(linkCheckUpgrade0013Ready(true), 'no database: upgrade 0013 is not there');
assertEquals('', linkCheckBudget('reserve', 'create'), 'no database: no check can be counted, so none is made (the destination waits)');
assertFalse(linkTrustIsTrusted(4), 'no database: nobody is trusted');
assertFalse(linkTrustMayGoLiveFirst(4, $lcDefaults), 'no database: nobody\'s link goes live before its check');
assertEquals([], linkCheckWaitingFor([7]), 'no database: nothing is shown as waiting');
assertEquals(null, linkCheckWaitingLiveCount(4), 'no database: the live-and-waiting count is unknown');
assertEquals(null, urlReputationBudget([]), 'no database at all (the pure tests): no cap is applied');

// ==============================================================================
// ✅ Section 5: source checks
// ==============================================================================
$lcBody = static function (string $lcSource, string $lcFunction): string {
    $lcStart = strpos($lcSource, 'function ' . $lcFunction . '(');
    if ($lcStart === false) {
        return '';
    }
    $lcNext = strpos($lcSource, "\nfunction ", $lcStart + 10);
    if ($lcNext === false) {
        return substr($lcSource, $lcStart);
    }
    return substr($lcSource, $lcStart, $lcNext - $lcStart);
};
$lcFn = static function (string $lcFile): string {
    return (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $lcFile);
};

// 🔢 The cap is counted BEFORE anything is sent, by one guarded statement.
$lcCheck = $lcBody($lcFn('fn_url_reputation.php'), 'urlReputationCheck');
assertTrue(strpos($lcCheck, "\$budget('reserve', \$occasion, '')") !== false && strpos($lcCheck, "\$budget('reserve', \$occasion, '')") < strpos($lcCheck, '$ask($url, $key'), 'urlReputationCheck(): a check is counted against the day\'s share BEFORE the provider is asked');
assertTrue(strpos($lcCheck, "'cap_reached'") !== false && strpos($lcCheck, "\$result['allowed'] = false;\n            \$result['reason']  = 'cap_reached';") !== false, '...and a share used up returns "cap_reached" with nothing sent, never allowed');
$lcBudget = $lcBody($lcFn('fn_link_checks.php'), 'linkCheckBudget');
assertContains("' + 1 WHERE `usageDate` = ? AND ' . \$column . ' < ?'", $lcBudget, 'linkCheckBudget(): one UPDATE adds one only while the share is not used up (requests at the same moment cannot pass the cap)');
assertContains('$count->affected_rows === 1', $lcBudget, '...and the check is made only when that UPDATE really added one');
assertContains("return '';", $lcBudget, '...and anything it cannot read means "no check" (the destination waits)');
assertTrue(strpos($lcBudget, "SET `checks` = `checks` + 1 WHERE `userID` = ? AND `usageDate` = ? AND `checks` < ?") !== false && strpos($lcBudget, '`checks` < ?') < strpos($lcBudget, "' + 1 WHERE `usageDate` = ? AND ' . \$column . ' < ?'"), '#193 M2: a member\'s own allowance is counted first, by one guarded statement, before the shared cap');
assertContains("if (\$occasion === 'queued') {", $lcBudget, '#193 M2: only a waiting check may use the room kept for the queue');
assertTrue(str_contains($lcBudget, "linkCheckMemberAllowance(\$memberId, linkTrustIsTrusted(\$memberId), \$settings)") && str_contains($lcBody($lcFn('fn_link_checks.php'), 'linkCheckMemberAllowance'), "if (\$trusted) {\n        \$allowance = (int) \$settings['allowanceTrusted'];"), 'decision 0057: a trusted member\'s own allowance is the trusted one; everyone else\'s (trust unreadable too) the member one');

// 🛡️ The hook: waiting is never a let-through.
$lcHook = $lcBody($lcFn('fn_redirects.php'), 'dynamicQrCheckDestinationSafety');
assertContains("'allowed'     => (\$check['allowed'] === true && !\$deferred)", $lcHook, 'the hook: a destination that waits is NOT allowed (a caller that does not handle waiting refuses it)');
assertContains("\$occasion !== 'restore'", $lcHook, 'the hook: an admin\'s lift never counts as the owner\'s failed link');
assertContains("\$check['fromCache'] !== true", $lcHook, '...nor an answer from the record (it was counted when first given)');

// ➕ Create: a waiting code is saved "unlinked" and queued together, and returns before Go2My.Link.
$lcApi = $lcFn('fn_api_redirects.php');
$lcCreate = $lcBody($lcApi, 'createDynamicRedirectForOwner');
assertTrue(strpos($lcCreate, "\$safety['deferred'] === true") < strpos($lcCreate, 'acquireDynamicCodeLimitLock(') && strpos($lcCreate, 'linkTrustMayGoLiveFirst(') === false, 'create: whether the check could be made is known before the lock; whether a trusted member\'s code goes live first is NOT decided there (#193 L2)');
assertTrue(strpos($lcCreate, 'if ($waitForCheck) {') < strpos($lcCreate, 'dynamicQrCreateOnGo2MyLink('), 'create: a waiting code returns BEFORE anything is sent to Go2My.Link');
$lcReserve = $lcBody($lcApi, 'dynamicQrReserveRow');
$lcTx = strpos($lcReserve, 'getDB()->begin_transaction();');
assertTrue($lcTx !== false && $lcTx < strpos($lcReserve, 'INSERT INTO `tblQRRedirects`') && strpos($lcReserve, 'INSERT INTO `tblQRRedirects`') < strpos($lcReserve, "linkCheckEnqueue(\$newId, \$destination, 'create', null, \$liveFirst, \$ownerUserId);") && strpos($lcReserve, 'linkCheckEnqueue(') < strpos($lcReserve, 'getDB()->commit();'), 'reserve: the waiting row and its place in the queue are saved in ONE transaction (never a code waiting for a check nobody will make)');
assertTrue(strpos($lcReserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)') !== false && strpos($lcReserve, 'dynamicQrOwnerMayActNow($ownerUserId)') < strpos($lcReserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)') && strpos($lcReserve, 'evaluateDynamicCodeQuota(') < strpos($lcReserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)'), '#193 L2: a trusted member\'s go-live-first is decided under the lock, and queued as live in the same transaction (simultaneous requests cannot pass the limit) - decision 0067: counted only once the code is allowed');
assertTrue(strpos($lcReserve, 'getDB()->begin_transaction();') < strpos($lcReserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)') && strpos($lcReserve, 'linkTrustTakeLiveFirstPlace($ownerUserId)') < strpos($lcReserve, 'INSERT INTO `tblQRRedirects`') && !str_contains($lcReserve, 'linkTrustGiveBackLiveFirstPlace('), 'decision 0067, #203 round-eighteen Low 2 (b): a go-live-first place is counted INSIDE the transaction that saves the code, so a code that is not saved is never counted (no separate give-back that a database fault could stop; the forced-failure run is in tests/integration/link_checks_real_mysql.php Z5)');

// ✏️ Change: an untrusted member's change waits, and nothing is sent.
$lcApply = $lcBody($lcApi, 'dynamicQrApplyChange');
$lcDefer = strpos($lcApply, "\$safety['deferred'] === true");
assertTrue($lcDefer !== false && $lcDefer < strpos($lcApply, 'go2mylinkUpdateDestination('), 'change: whether it waits is decided before Go2My.Link is called');
assertTrue(str_contains($lcApply, '$makesLive  = ($plan[\'remoteTarget\'] !== null && $plan[\'remoteTarget\'] === $plan[\'checkDestination\']);') && str_contains($lcApply, '$place = linkTrustTakeLiveFirstPlace($callerUserId);') && str_contains($lcApply, "if (!\$makesLive || \$place['ok'] !== true) {"), 'change: only a TRUSTED member\'s destination that the change makes live goes live first - decision 0061: also past their own daily allowance, within the live-and-waiting limit; decision 0067: counted against their own checks, then today\'s extra links; anything else waits');
assertTrue(strpos($lcApply, 'linkTrustGiveBackLiveFirstPlace($callerUserId, $place)') > strpos($lcApply, '} finally {') && str_contains($lcApply, "\$place['ok'] === true && \$progress['made'] !== true && \$progress['remoteMaybeChanged'] !== true"), 'decision 0067: a change that did not go live (and may not have) gives its go-live-first place back');
assertTrue(strpos($lcApply, 'linkCheckCountCodeChange($redirectId, null, $countedDay)') !== false && strpos($lcApply, 'linkCheckCountCodeChange($redirectId, null, $countedDay)') < strpos($lcApply, "dynamicQrCheckDestinationSafety(\$plan['checkDestination'], 'change'"), '#193 M2, decision 0059: a change of a code is counted against its daily limit BEFORE it is checked (a refused one uses no check)');
assertContains("'errorCode' => 'DAILY_CHANGES_LIMIT_REACHED'", $lcApply, '#193 M2: ...past it the answer is 429 DAILY_CHANGES_LIMIT_REACHED');
assertTrue(strpos($lcApply, 'dynamicQrChangeLimitCheck($row, $plan)') !== false && strpos($lcApply, 'dynamicQrChangeLimitCheck($row, $plan)') < strpos($lcApply, 'linkCheckCountCodeChange($redirectId, null, $countedDay)'), 'decision 0059: the cooling-off and the undo limit are decided before the daily count (a refused undo is not counted)');
assertTrue(strpos($lcApply, 'dynamicQrRecordMemberChange($row, $plan, $undo)') > strpos($lcApply, 'UPDATE `tblQRRedirects` SET'), 'decision 0059: a change goes into the history only once it is made');
$lcSafetyOptions = $lcBody($lcApi, 'dynamicQrSafetyOptions');
assertContains("\$safetyOptions['budgetMember'] = \$userId;", $lcSafetyOptions, '#193 M2: a member\'s own create or change counts against their daily allowance');
$lcQueueChange = $lcBody($lcApi, 'dynamicQrQueueChangeForCheck');
assertFalse(str_contains($lcQueueChange, 'go2mylinkUpdateDestination('), 'a waiting change sends nothing to Go2My.Link itself (the old, checked destination stays live)');
assertTrue(strpos($lcQueueChange, "['active' => false]") < strpos($lcQueueChange, 'linkCheckEnqueue('), '...switching OFF never waits: it is done first');
assertContains("'httpCode' => 202", $lcQueueChange, '...and the answer is 202 (accepted, waiting)');
assertContains("isset(\$options['checkedSafety'])", $lcApply, 'change: the queue job applies a destination with the answer of the check it just made (never unchecked)');

// 🗓️ #193 L5: nothing promises "by the next day at the latest" (a long queue,
//    an outage or a member's own allowance can make it later).
foreach (['_functions/fn_link_checks.php', '_functions/fn_dynamic_qr_member.php', '_functions/fn_admin_settings.php', 'public_html/terms.php', 'public_html/privacy.php', 'public_html/account/dynamic-codes/index.php', 'public_html/api/v1/openapi.json'] as $lcPromiseFile) {
    $lcPromiseText = (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $lcPromiseFile));
    assertFalse((bool) preg_match('/next day at the latest|\\(UTC\\) at the latest/i', $lcPromiseText), '#193 L5: ' . $lcPromiseFile . ' makes no "at the latest" promise about a waiting check');
}
assertContains('usually within a day', linkCheckQueuedMessage('change', 'cap_reached'), '#193 L5: the member is told "usually within a day" instead');
$lcPurge = $lcBody($lcFn('fn_link_checks.php'), 'linkCheckEmptyClosedEntries');
assertTrue(str_contains($lcPurge, "`destinationURL` = '' WHERE `destinationURL` > '' AND `status` <> 'waiting' AND `decidedAt` IS NOT NULL AND `decidedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)") && str_contains($lcPurge, 'linkCheckForgetClosedForErasedOwners($limit)'), '#193 L4: finished waiting-list entries lose their address after the keeping period, and a deleted account\'s at once; none still waiting');
assertContains('linkCheckForgetClosedForErasedOwners(5000, $userId);', $lcBody($lcFn('fn_dynamic_qr_member.php'), 'dynamicQrMarkOwnerErased'), '#193 L4: deleting an account empties its finished waiting-list entries in the same transaction');

// ↩️ Decision 0059 in the source.
$lcChanges = $lcFn('fn_dynamic_qr_changes.php');
$lcLimitCheck = $lcBody($lcChanges, 'dynamicQrChangeLimitCheck');
assertTrue(strpos($lcLimitCheck, "if (isset(\$locked[\$redirectId]) && !\$onlyOff) {") !== false && str_contains($lcLimitCheck, "\$onlyOff    = (\$plan['destinationChanged'] !== true && \$plan['activeChanged'] === true && \$plan['newActive'] === false);"), 'decision 0059: a cooling-off refuses everything but switching the code off');
assertContains("hash('sha256', (string) \$plan['newDestination'])", $lcLimitCheck, 'decision 0059: an undo is recognised from a fingerprint of the address, never a kept address');
assertFalse(str_contains($lcFn('fn_dynamic_qr_takedown.php'), 'dynamicQrChangeLimitCheck') || str_contains($lcFn('fn_dynamic_qr_member.php'), 'dynamicQrChangeLimitCheck('), 'decision 0059: suspensions, lifts and account deletion never pass through the change limits');
$lcQueueChangeBody = $lcBody($lcApi, 'dynamicQrQueueChangeForCheck');
assertTrue(strpos($lcQueueChangeBody, 'linkCheckEnqueue(') < strpos($lcQueueChangeBody, 'dynamicQrRecordMemberChange($before, $recordPlan, $undo)'), 'decision 0059: a change that waits for its check is recorded (an undo counted) once it is queued');
assertContains("\$replacesWaiting = (!isset(\$options['queuedApply']) || \$options['queuedApply'] !== true);", $lcApply, 'decision 0059, #193 M1: the queue job applying a waiting change is neither limited nor counted again');

// ↩️ The lift, 🚫 the suspension, 🗑️ the deletion.
$lcTakedown = $lcFn('fn_dynamic_qr_takedown.php');
$lcSuspend = $lcBody($lcTakedown, 'dynamicQrSuspend');
assertTrue(strpos($lcSuspend, 'getDB()->begin_transaction();') < strpos($lcSuspend, "linkCheckCancelWaiting('code', \$redirectId, 'suspended');") && strpos($lcSuspend, 'linkCheckCancelWaiting(') < strpos($lcSuspend, 'getDB()->commit();'), 'a suspension closes the code\'s waiting changes in its own transaction (they are never made afterwards)');
$lcRestore = $lcBody($lcTakedown, 'dynamicQrRestoreLocked');
assertTrue(str_contains($lcRestore, "if (\$safety['deferred'] === true) {") && str_contains($lcRestore, "linkCheckEnqueueQuietly(\$redirectId, \$target, 'restore', null, true, \$adminUserId);"), 'a lift that cannot be checked at once goes ahead (a person looked) and its check waits, already live');
assertTrue(strpos($lcRestore, "(string) \$row['syncState'] === 'unlinked' && !\$ownerGone") !== false && strpos($lcRestore, "linkCheckEnqueue(\$redirectId, (string) \$row['destinationURL'], 'create', null, false, \$neverMadeOwner);") !== false, '#193 L3: lifting a code that was never made puts it back in the queue as a new code waiting for its check (never left stuck)');
$lcRecheck = $lcBody($lcTakedown, 'dynamicQrRecheckSafety');
assertTrue(strpos($lcRecheck, "if (\$safety['reason'] === 'cap_reached') {") < strpos($lcRecheck, 'dynamicQrNoteSafety($redirectId'), 'the daily re-check stops at its share BEFORE marking the code checked, so it stays due and is first the next day');
$lcErase = $lcBody($lcFn('fn_dynamic_qr_member.php'), 'dynamicQrMarkOwnerErased');
assertTrue(str_contains($lcErase, "linkCheckCancelWaiting('owner', \$userId, 'account_deleted');") && str_contains($lcErase, "`status` = 'removed', `reason` = 'The account was erased', `changedByUserID` = NULL WHERE `subjectType` = 'user' AND `subjectID` = ?"), 'deleting an account closes its waiting changes and ends its trust (the record stays), inside the deletion\'s transaction');

// 🔁 The queue job.
$lcLinks = $lcFn('fn_link_checks.php');
$lcProcess = $lcBody($lcLinks, 'linkCheckProcessQueue');
assertTrue(strpos($lcProcess, 'dynamicQrCronCopyProblem($options)') < strpos($lcProcess, 'linkCheckQueueLock(true)') && strpos($lcProcess, 'linkCheckQueueLock(true)') < strpos($lcProcess, 'linkCheckProcessQueueLocked('), 'the queue job: the CUERCODE_SITE_COPY rule first, then one run at a time (a lock), then the work');
assertContains('linkCheckQueueLock(false);', $lcProcess, '...and the lock is let go');
$lcLocked = $lcBody($lcLinks, 'linkCheckProcessQueueLocked');
assertContains("ORDER BY `wentLive` DESC, COALESCE(`triedAt`, '1000-01-01 00:00:00'), `queuedAt`, `queueID` LIMIT ?", $lcLocked, '#193 L1: never-tried entries first, then the ones tried longest ago (an unanswered address goes to the back)');
assertTrue(str_contains($lcLocked, 'urlReputationReasonIsOutage($step[\'reason\'])') && str_contains($lcLocked, '$unansweredInARow < CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER') && CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER === 3, '#193 L1: an unanswered check does not stop the run at once; 3 in a row (a real outage) do');
$lcEntry = $lcBody($lcLinks, 'linkCheckProcessEntry');
assertTrue(strpos($lcEntry, 'validateRedirectDestination(') < strpos($lcEntry, "dynamicQrCheckDestinationSafety(\$destination, 'queued'"), 'each waiting destination meets today\'s rules before it is checked');
assertTrue(str_contains($lcEntry, "if (\$safety['deferred'] === true) {") && str_contains($lcEntry, "return \$answer('waiting', true, (string) \$safety['reason']);"), '...a check that cannot be made now stops the run and leaves it waiting');
assertTrue(strpos($lcEntry, "if (\$safety['reason'] === CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED) {\n            return \$answer('waiting');") !== false, '#193 M2: ...except when only that member\'s own allowance is used up: the run goes on for everybody else');
assertContains('return $answer(linkCheckLiveEntryFoundHarmful($entry, $safety, $options));', $lcEntry, '...a harmful one that already went live is decided by decision 0056\'s step');
$lcHarmful = $lcBody($lcLinks, 'linkCheckLiveEntryFoundHarmful');
assertTrue(strpos($lcHarmful, 'acquireDynamicCodeLimitLock($ownerId)') < strpos($lcHarmful, '$fresh = fetchRedirectRowById($redirectId);') && str_contains($lcHarmful, 'releaseDynamicCodeLimitLock($ownerId);'), 'decision 0056: the choice is made under the owner\'s lock, on the code read again');
assertContains("\$replaced = (\$current !== '' && !dynamicQrSameHarmfulPage(\$current, \$destination) && !dynamicQrRowIsSuspended(\$fresh));", $lcHarmful, 'decision 0056: only an address the code no longer uses (live or saved while switched off) counts as replaced - #196 M2, #203 L1: compared in the "same harmful page" form');
assertContains('urlReputationCachedHit($current) === null', $lcHarmful, 'decision 0056: ...and only when the newer address is not itself known to be harmful (never left live)');
assertTrue(str_contains($lcHarmful, "if (\$outcome === 'suspend') {\n        \$suspend(\$listed);") && str_contains($lcHarmful, 'linkCheckRefuseWaitingTo($row, $destination);') && str_contains($lcHarmful, "linkReviewFlagRaise(\$row, \$destination, \$queueId, \$safety, \$providerName, \$occasion === 'restore', \$currentState);"), 'decision 0056: otherwise suspended; when replaced, a waiting change to it is refused and the member flagged (not for a lift)');
assertContains("linkCheckRefuseWaiting(\$row, \$occasion, 'The link-safety check lists it as harmful", $lcEntry, '...a harmful one that waited is refused, and the member told');
assertContains("if ((int) \$entry['safeRecently'] === 1 && !\$wentLive && urlReputationCachedHit(\$destination) === null) {", $lcEntry, 'decision 0056: a "safe a moment ago" answer is never used for an address on record as harmful since');
$lcApplyWaiting = $lcBody($lcLinks, 'linkCheckApplyWaiting');
assertTrue(strpos($lcApplyWaiting, 'acquireDynamicCodeLimitLock($ownerId)') < strpos($lcApplyWaiting, "\"SELECT `status` FROM `tblLinkCheckQueue` WHERE `queueID` = ? LIMIT 1\"") && str_contains($lcApplyWaiting, 'releaseDynamicCodeLimitLock($ownerId);'), 'applying a passed destination happens under the owner\'s lock, after reading again that it still waits');
$lcCreateWaiting = $lcBody($lcLinks, 'linkCheckApplyWaitingCreate');
assertContains("SET `syncState` = 'pending', `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unlinked' AND `suspendedAt` IS NULL AND `destinationURL` = ?", $lcCreateWaiting, 'a waiting new code is claimed by one statement (made once, only if still waiting, not suspended, same destination)');
$lcPause = $lcBody($lcLinks, 'linkTrustNoteFailure');
assertContains("WHERE `subjectType` = 'user' AND `subjectID` = ? AND `status` = 'trusted'", $lcPause, 'a pause only changes a member still trusted (two at once pause it once)');
assertTrue(strpos($lcPause, 'getDB()->begin_transaction();') < strpos($lcPause, 'adminAuditWrite(') && strpos($lcPause, 'adminAuditWrite(') < strpos($lcPause, 'getDB()->commit();'), '...and it is written to the admin change log in the same transaction');
$lcAdminChange = $lcBody($lcLinks, 'adminLinkTrustChange');
assertContains("adminAccessDecision(['userID' => \$adminUserId], adminLoadAccessRow(\$adminUserId)) !== 'admin'", $lcAdminChange, 'granting or removing trust checks the Global Admin again, fresh from the database');
assertContains("\$reason === ''", $lcAdminChange, '...and needs a written reason');
assertContains("'link_trust.update'", $lcAdminChange, '...and is written to the admin change log');

// ⏳ The cron step, the screen, the upgrade.
$lcCron = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
assertTrue(str_contains($lcCron, 'linkCheckProcessQueue();') && strpos($lcCron, "if (\$parsedArguments['check'] !== true) {", (int) strpos($lcCron, 'Step 12')) < strpos($lcCron, 'linkCheckProcessQueue();'), 'the every-minute job checks what is waiting (Step 12), not on --check');
$lcPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'trust' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(strpos($lcPage, "\$adminUser = requireGlobalAdminPage('/admin/trust/');") < strpos($lcPage, "require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';"), '/admin/trust/: the Global Admin gate comes first');
assertContains("adminCheckPost(\$adminUser, (\$trustAction === 'grant' || \$trustAction === 'remove' || \$trustAction === 'end_cooling_off' || \$trustAction === 'flag_reviewed' || \$trustAction === 'already_short' || \$trustAction === 'not_already_short'))", $lcPage, '/admin/trust/: every change needs the form token, the same site and a fresh password');
assertContains("'trust'    => ['Trusted members',   '/admin/trust/',", (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'admin_nav.php'), 'the admin menu links to it');
$lcMigration = require CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0013_link_check_cap_queue_and_trust.php';
assertEquals([], migrationValidateDefinition($lcMigration, '0013_link_check_cap_queue_and_trust'), 'upgrade 0013 passes the upgrade checks');
assertEquals(['tblLinkCheckUsage', 'tblLinkCheckQueue', 'tblLinkTrust'], array_column($lcMigration['steps'], 'table'), 'upgrade 0013 makes the three tables (and changes nothing else)');
assertContains('UNIQUE KEY `uq_link_trust_subject` (`subjectType`, `subjectID`)', $lcMigration['steps'][2]['sql'], 'trust is kept per subject type and id, so organisations can be added later without a change of table (decision 0053)');
assertContains('`source` VARCHAR(16) NOT NULL DEFAULT \'admin\'', $lcMigration['steps'][2]['sql'], '...and per source, so automatic trust (#187) can be added later');
