<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Pacing the calls to Go2My.Link: the parts with no database (#209 Medium)
 * ==============================================================================
 *
 * Path: tests/test_go2mylink_pacing.php
 *
 *   1. The pacing numbers: defaults (50 a minute, 5 kept for takedowns since
 *      #212, 20 more kept for members), bounds, and the jobs always keeping
 *      at least one call a minute.
 *   2. Which calls are paced (the site's real ones always; a test's stand-in
 *      only when it asks) and whose they are (command line = a scheduled job).
 *   3. A held-back call: nothing sent, reason "paced", a wait, nothing done;
 *      the member's answer is 429 LINK_SERVICE_BUSY; "try later" results.
 *   4. The comparison's numbers (500 a day, 10 a run), its words and lines.
 *   5. Source checks: every call goes through the pacing first; a 429 notes
 *      its Retry-After; the every-minute job runs the comparison; the jobs
 *      stop when held back; the settings page offers the four numbers.
 *
 * The database parts are proved by section D of
 * tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 * @see         web/CueRCode.net/_functions/fn_go2mylink.php - go2mylinkPaceTake()
 */

requireFn('fn_dynamic_qr_monitor.php');

// ==============================================================================
// ✅ Section 1: the pacing numbers
// ==============================================================================
$gpGetter = static function (array $gpValues): callable {
    return static function (string $gpKey, mixed $gpDefault) use ($gpValues): mixed {
        if (array_key_exists($gpKey, $gpValues)) {
            return $gpValues[$gpKey];
        }
        return $gpDefault;
    };
};
assertEquals(['perMinute' => 50, 'priorityReserve' => 5, 'stopReserve' => 2, 'memberReserve' => 20, 'member' => 43, 'background' => 23], go2mylinkPaceSettings($gpGetter([])), 'defaults: 50 a minute (under Go2My.Link\'s 60), 5 kept for takedowns (#212 H1), 2 for links a person has stopped (#225 M2), 20 more kept for members, 23 for the jobs');
assertEquals(['perMinute' => 40, 'priorityReserve' => 0, 'stopReserve' => 1, 'memberReserve' => 10, 'member' => 39, 'background' => 29], go2mylinkPaceSettings($gpGetter(['go2mylink_calls_per_minute' => '40', 'go2mylink_member_reserve_per_minute' => '10', 'go2mylink_priority_reserve_per_minute' => '0', 'go2mylink_stop_reserve_per_minute' => '1'])), 'admin numbers are used');
assertEquals(['perMinute' => 5, 'priorityReserve' => 0, 'stopReserve' => 2, 'memberReserve' => 2, 'member' => 3, 'background' => 1], go2mylinkPaceSettings($gpGetter(['go2mylink_calls_per_minute' => '5', 'go2mylink_member_reserve_per_minute' => '9', 'go2mylink_priority_reserve_per_minute' => '0'])), 'a reserve as large as the minute still leaves the jobs one call');
assertEquals(50, go2mylinkPaceSettings($gpGetter(['go2mylink_calls_per_minute' => '0']))['perMinute'], '0 a minute is not usable: the default applies');
assertEquals(50, go2mylinkPaceSettings($gpGetter(['go2mylink_calls_per_minute' => 'lots']))['perMinute'], 'a word is not usable: the default applies');

// ==============================================================================
// ✅ Section 2: which calls, and whose
// ==============================================================================
assertTrue(go2mylinkPaceApplies([]), 'a real call (no stand-in transport) is always paced');
assertFalse(go2mylinkPaceApplies(['transport' => 'strlen']), 'a test\'s stand-in is not paced unless it asks');
assertTrue(go2mylinkPaceApplies(['transport' => 'strlen', 'pace' => true]), '...and is when it asks');
assertEquals('background', go2mylinkPaceKind([]), 'on the command line (a cron job) a call is a scheduled job\'s');
assertEquals('member', go2mylinkPaceKind(['paceKind' => 'member']), 'a test may say it is a member\'s');

// ==============================================================================
// ✅ Section 3: a held-back call
// ==============================================================================
$gpReply = go2mylinkNormaliseReply(['ok' => false, 'paced' => true, 'retryAfter' => 17, 'sent' => false]);
assertTrue($gpReply['paced'] === true && $gpReply['sent'] === false, 'a held-back reply was never sent');
$gpResult = go2mylinkResultFromReply($gpReply, [200], true);
assertTrue($gpResult['reason'] === 'paced' && $gpResult['outcomeUnknown'] === false && $gpResult['retryAfter'] === 17 && $gpResult['httpCode'] === 429, 'held back: reason "paced", nothing done (even for a change), the wait kept');
assertEquals('failed', go2mylinkSyncStateFor($gpResult), 'a member\'s create held back makes nothing, so it takes no place');
$gpFacts = dynamicQrServiceErrorFacts($gpResult);
assertTrue($gpFacts['httpCode'] === 429 && $gpFacts['errorCode'] === 'LINK_SERVICE_BUSY' && $gpFacts['retryAfter'] === 17, 'the member gets 429 LINK_SERVICE_BUSY with the wait');
assertContains('busy just now', go2mylinkReasonFacts('paced')['message'], 'in plain words');
assertTrue(go2mylinkResultMeansTryLater($gpResult) && go2mylinkResultMeansTryLater(go2mylinkFailure('rate_limited', false)) && go2mylinkResultMeansTryLater(go2mylinkFailure('unreachable', false)), 'held back, 429 and no connection: try later');
assertFalse(go2mylinkResultMeansTryLater(go2mylinkFailure('timeout', true)), 'a lost answer is NOT "try later" (it may have been made)');
assertFalse(go2mylinkResultMeansTryLater(go2mylinkFailure('rejected', false)), 'a refused destination is not "try later"');

// ==============================================================================
// ✅ Section 4: the comparison's numbers and words
// ==============================================================================
assertEquals(['perDay' => 500, 'perRun' => 10], dynamicQrCompareSettings($gpGetter([])), 'the comparison: 500 a day, 10 a run, by default');
assertEquals(['perDay' => 0, 'perRun' => 100], dynamicQrCompareSettings($gpGetter(['dynamic_compare_per_day' => '0', 'dynamic_compare_per_run' => '100'])), '0 a day stops it; up to 100 a run');
foreach (['switched off on Go2My.Link', 'Go2My.Link sends scans somewhere else', 'missing on Go2My.Link'] as $gpWords) {
    assertEquals($gpWords, dynamicQrDifferenceWords((string) dynamicQrDifferenceCode($gpWords)), 'a kept difference reads back as: ' . $gpWords);
}
assertEquals(null, dynamicQrDifferenceCode(''), 'no difference keeps nothing');
$gpLines = dynamicQrCompareLines(['ok' => true, 'skipped' => '', 'compared' => 3, 'differences' => [], 'stoppedEarly' => false, 'reason' => 'paced', 'paced' => true]);
assertTrue(str_contains(implode(' ', $gpLines['lines']), 'compared 3 code(s)') && str_contains(implode(' ', $gpLines['lines']), 'used up'), 'the cron lines say what was compared and that it stopped for the minute');
assertEquals(1, count(dynamicQrCompareLines(['ok' => true, 'skipped' => 'copy_unknown'])['problems']), 'no declared site copy is a problem line');

// ==============================================================================
// ✅ Section 5: source checks
// ==============================================================================
$gpSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php');
$gpSend = substr($gpSource, (int) strpos($gpSource, 'function go2mylinkSend('), 2500);
assertTrue(strpos($gpSend, 'go2mylinkPaceTake(') !== false && strpos($gpSend, 'go2mylinkPaceTake(') < strpos($gpSend, 'go2mylinkHttpTransport('), 'every call takes its place in the count before anything is sent');
assertContains('go2mylinkPaceNoteRetryAfter(', $gpSend, 'a 429 records its Retry-After for every process');
assertEquals(1, substr_count($gpSource, 'go2mylinkHttpTransport($request'), 'go2mylinkSend() is the only place the real transport is called');
$gpMinute = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
assertTrue(strpos($gpMinute, 'dynamicQrCompareWithGo2MyLink()') > strpos($gpMinute, 'linkCheckProcessQueue()'), 'the every-minute job compares a few codes each run (Step 13)');
$gpSettings = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php');
foreach (['CUERCODE_SETTING_GO2MYLINK_PER_MINUTE', 'CUERCODE_SETTING_GO2MYLINK_MEMBER_RESERVE', 'CUERCODE_SETTING_COMPARE_PER_DAY', 'CUERCODE_SETTING_COMPARE_PER_RUN'] as $gpKey) {
    assertContains("'key' => " . $gpKey . ',', $gpSettings, 'a Global Admin can set ' . $gpKey);
}
$gpTakedown = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php');
assertContains("\$step['reason'] === 'paced'", $gpTakedown, 'the takedown step stops when held back');
$gpMember = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php');
assertContains("\$step['reason'] === 'paced'", $gpMember, 'the deleted-account step stops when held back');
