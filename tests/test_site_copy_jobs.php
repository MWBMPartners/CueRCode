<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Each copy runs its own timed jobs (#210 P5)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_jobs.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. Every known copy runs its jobs; an unknown copy none; only live runs
 *      the jobs that act on everybody's rows (clean-ups, the daily email,
 *      the alerts). Locks and "last ran" notes have a name per copy, and
 *      live keeps the names it always had.
 *   2. When a test copy's jobs count as running (every-minute job within 10
 *      minutes, daily job within 26 hours), and what the watch says.
 *   3. SOURCE: each job reads only its own copy's rows (email sending,
 *      takedowns, settling, deleted accounts' codes, waiting checks, the
 *      comparison, the re-check - which on live also takes over a stopped
 *      copy's overdue codes); each step that calls Go2My.Link for one code
 *      leaves another copy's code alone; the clean-ups, the daily email and
 *      the alerts run on live only; a test copy's gateway clean-up does
 *      nothing; a test copy lets no code go live while its jobs are not
 *      running (switching off still works); CueRCode's own automatic
 *      suspension is not refused on a test copy (an admin's still is).
 *
 *   NO DATABASE IS OPENED (tests/integration/site_copy_jobs_real_mysql.php
 *   proves the same on a real server).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P5)
 * @see         web/CueRCode.net/_functions/fn_site_copy_rows.php
 */

requireFn('fn_site_copy_rows.php');

$sjFunctions = CUERCODE_FUNCTIONS_DIR;
$sjCron      = dirname(CUERCODE_FUNCTIONS_DIR) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR;

// ==============================================================================
// 1️⃣ Who runs what
// ==============================================================================
foreach (['live', 'alpha', 'beta', 'rc'] as $sjCopy) {
    assertTrue(siteCopyMayRunJobs($sjCopy), $sjCopy . ' runs its own jobs');
    assertEquals('', siteCopyJobRefusal($sjCopy), $sjCopy . ' passes the first gate');
}
assertFalse(siteCopyMayRunJobs('unknown'), 'an unknown copy runs nothing');
assertTrue(siteCopyRunsSharedJobs('live') && !siteCopyRunsSharedJobs('alpha') && !siteCopyRunsSharedJobs('unknown'), 'only live runs the jobs on everybody\'s rows');
assertEquals('cuercode_emailq:', siteCopyScopedName('cuercode_emailq:', 'live'), 'live\'s lock names are unchanged');
assertEquals('rc:cuercode_dynamic_minute:', siteCopyScopedName('cuercode_dynamic_minute:', 'rc'), 'a test copy\'s lock has its own name');
assertTrue(strlen(siteCopyScopedName('cuercode_dynamic_minute:', 'alpha')) + 32 <= 64, 'the longest lock name still fits MySQL\'s 64-character limit');
assertEquals('unknown:x', siteCopyScopedName('x', 'gamma'), 'anything else is "unknown"');
assertEquals('', siteCopyJobDatabaseRefusal('live'), 'live\'s jobs never wait for upgrade 0042');
assertContains('upgrade 0042', siteCopyJobDatabaseRefusal('beta'), 'a test copy\'s jobs wait for upgrade 0042 (no database here: not applied)');
assertContains('cannot tell which copy it is', siteCopyJobDatabaseRefusal('unknown'), 'an unknown copy is refused there too');

// ==============================================================================
// 2️⃣ Are a test copy's jobs running?
// ==============================================================================
assertEquals('', siteCopyJobsRunningFrom('alpha', 60, 3600), 'both jobs ran recently: running');
assertContains('every-minute job', siteCopyJobsRunningFrom('alpha', 11 * 60, 3600), 'the every-minute job 11 minutes ago: not running');
assertContains('daily job', siteCopyJobsRunningFrom('alpha', 60, 27 * 3600), 'the daily job 27 hours ago: not running');
assertContains('every-minute job', siteCopyJobsRunningFrom('beta', null, null), 'never ran: not running');
assertContains('switching a code off still works', siteCopyJobsRunningFrom('beta', null, null), '...and says what still works');
assertEquals('', siteCopyJobsRunningRefusal('live'), 'live is never held back (no database question at all)');
assertContains('cannot tell', siteCopyJobsRunningRefusal('unknown'), 'an unknown copy is');

requireFn('fn_api_redirects.php');
assertTrue(dynamicQrChangeIsOnlySwitchOff(['active' => false]), 'switching off alone is a switch-off');
assertFalse(dynamicQrChangeIsOnlySwitchOff(['active' => true]) || dynamicQrChangeIsOnlySwitchOff(['active' => false, 'destination_url' => 'https://example.com/']) || dynamicQrChangeIsOnlySwitchOff([]), 'a switch-on, a new destination with it, or nothing is not');

requireFn('fn_dynamic_qr_takedown.php');
$sjNone = ['takedowns' => 0, 'erasures' => 0, 'liveChecks' => 0, 'working' => 3];
assertEquals([], dynamicQrCopyJobsWatchLines('alpha', $sjNone, ''), 'the watch says nothing while a copy\'s jobs run and nothing is overdue');
$sjStopped = dynamicQrCopyJobsWatchLines('alpha', $sjNone, 'stopped');
assertTrue(count($sjStopped) === 2 && str_contains($sjStopped[0], '3 working dynamic code(s)'), 'jobs stopped with working codes: said, with what to do');
assertEquals([], dynamicQrCopyJobsWatchLines('alpha', ['takedowns' => 0, 'erasures' => 0, 'liveChecks' => 0, 'working' => 0], 'stopped'), 'jobs stopped but no codes: nothing to say');
$sjOverdue = dynamicQrCopyJobsWatchLines('rc', ['takedowns' => 1, 'erasures' => 2, 'liveChecks' => 4, 'working' => 0], '');
assertTrue(count($sjOverdue) === 4 && str_contains($sjOverdue[0], 'release-candidate test site') && str_contains($sjOverdue[1], '2 code(s) of deleted accounts') && str_contains($sjOverdue[2], '4 destination(s)'), 'overdue takedowns, switch-offs and live checks are always said');

// ==============================================================================
// 3️⃣ SOURCE
// ==============================================================================
/** 📄 The body of a function in a source text ('' when not found). */
$sjBody = static function (string $file, string $name): string {
    $text  = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $file);
    $start = strpos($text, 'function ' . $name . '(');
    if ($start === false) {
        return '';
    }
    $next = strpos($text, "\nfunction ", $start + 10);
    if ($next === false) {
        return substr($text, $start);
    }
    return substr($text, $start, $next - $start);
};

$sjOwn = [
    ['fn_email.php', 'findStuckEmailQueueRows', 'siteCopyRowOwnSql()'],
    ['fn_email.php', 'findDueEmailQueueIDs', 'siteCopyRowOwnSql()'],
    ['fn_email.php', 'claimEmailQueueRow', 'siteCopyRowOwnSql()'],
    ['fn_email.php', 'countDueEmailQueueRows', 'siteCopyRowOwnSql()'],
    ['fn_email.php', 'countOverdueEmailQueueRows', 'siteCopyRowOwnSql()'],
    ['fn_email.php', 'countEmailQueueRowsByStatus', 'siteCopyRowOwnSql()'],
    ['fn_dynamic_qr_takedown.php', 'dynamicQrApplyPendingSuspensions', 'siteCopyRowOwnSql()'],
    ['fn_dynamic_qr_takedown.php', 'dynamicQrRecheckSafety', 'dynamicQrRecheckCopySql()'],
    ['fn_api_redirects.php', 'dynamicQrTidyPendingRows', 'siteCopyRowOwnSql()'],
    ['fn_dynamic_qr_member.php', 'dynamicQrApplyErasureSwitchOffs', 'siteCopyRowOwnSql()'],
    ['fn_link_checks.php', 'linkCheckProcessQueueLocked', "siteCopyRowOwnRedirectSql('`redirectID`')"],
    ['fn_dynamic_qr_monitor.php', 'dynamicQrCompareWithGo2MyLink', 'siteCopyRowOwnSql()'],
];
foreach ($sjOwn as $sjCase) {
    assertContains($sjCase[2], $sjBody($sjCase[0], $sjCase[1]), $sjCase[1] . '() reads only this copy\'s rows');
}
assertContains("' AND (`siteCopy` = ? OR COALESCE(`safetyCheckedAt`, `createdAt`) <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR))'", $sjBody('fn_dynamic_qr_takedown.php', 'dynamicQrRecheckCopySql'), 'live\'s re-check also takes over another copy\'s long-overdue codes (the safest choice)');

foreach ([['fn_dynamic_qr_takedown.php', 'dynamicQrApplySuspensionLocked'], ['fn_dynamic_qr_member.php', 'dynamicQrApplyErasureSwitchOffLocked'], ['fn_link_checks.php', 'linkCheckProcessEntry'], ['fn_dynamic_qr_takedown.php', 'dynamicQrRestore']] as $sjCase) {
    assertContains('siteCopyRowForeignRefusal($row)', $sjBody($sjCase[0], $sjCase[1]), $sjCase[1] . '() leaves another copy\'s code to that copy');
}
foreach ([['fn_dynamic_qr_takedown.php', 'dynamicQrJobLock', 'siteCopyScopedName($prefix'], ['fn_link_checks.php', 'linkCheckQueueLock', 'siteCopyScopedName(CUERCODE_LINK_CHECK_QUEUE_LOCK_PREFIX'], ['fn_email.php', 'acquireEmailQueueRunLock', 'siteCopyScopedName(CUERCODE_EMAIL_QUEUE_LOCK_PREFIX'], ['fn_email.php', 'releaseEmailQueueRunLock', 'siteCopyScopedName(CUERCODE_EMAIL_QUEUE_LOCK_PREFIX']] as $sjCase) {
    assertContains($sjCase[2], $sjBody($sjCase[0], $sjCase[1]), $sjCase[1] . '(): one lock per copy');
}
assertContains('siteCopyJobNoteRan(CUERCODE_JOB_MINUTE_RAN_KEY)', $sjBody('fn_dynamic_qr_takedown.php', 'dynamicQrMinuteStepsRan'), 'the every-minute note is kept per copy');

requireFn('fn_email.php');
$sjGateway = $sjBody('fn_email.php', 'emailQueueDatabaseGateway');
assertTrue(strpos($sjGateway, 'siteCopyRunsSharedJobs(siteCopyValuesCopy())') !== false && strpos($sjGateway, "'emailQueueHousekeepingLiveOnly'") !== false, 'a test copy\'s email clean-up steps do nothing (live cleans every copy\'s rows)');
assertEquals(0, emailQueueHousekeepingLiveOnly('verification', 60, 'note', 5), '...they report "0 changed"');
assertEquals(8, count(emailQueueHousekeepingGatewayKeys()), 'all eight clean-up steps are covered');
assertContains('siteCopyJobDatabaseRefusal() !== \'\'', $sjBody('fn_email.php', 'maybeProcessEmailQueueOnShutdown'), 'the page-end sending waits for upgrade 0042 on a test copy');

$sjMinute = (string) file_get_contents($sjCron . 'process_email_queue.php');
$sjDaily  = (string) file_get_contents($sjCron . 'dynamic_qr_daily.php');
assertTrue(strpos($sjMinute, 'siteCopyJobDatabaseRefusal()') > strpos($sjMinute, "require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';") && strpos($sjMinute, 'siteCopyJobDatabaseRefusal()') < strpos($sjMinute, 'emailQueueRunnerMain($parsedArguments, emailQueueProductionEnvironment());' . PHP_EOL . '} catch'), 'the every-minute job asks the database gate after start-up and before anything runs');
assertContains('if ($siteCopyRunsShared) {' . PHP_EOL . '            $stuckAlert = dynamicQrStuckTakedownAlert();', $sjMinute, 'the stuck-takedown alert (every copy\'s) is live\'s alone');
assertContains("if (\$parsedArguments['check'] !== true && \$siteCopyRunsShared) {", $sjMinute, 'the watch on the test copies runs on live only');
assertContains('dynamicQrCopyJobsWatch()', $sjMinute, '...and is called');
assertTrue(strpos($sjDaily, 'siteCopyJobDatabaseRefusal()') !== false && strpos($sjDaily, 'siteCopyJobDatabaseRefusal()') < strpos($sjDaily, 'dynamicQrDailyLock(true)'), 'the daily job asks the database gate before it takes its lock');
assertTrue(strpos($sjDaily, 'if (!$dailyRunsShared) {') !== false && strpos($sjDaily, 'if (!$dailyRunsShared) {') < strpos($sjDaily, 'urlReputationPurgeOldHits(') && strpos($sjDaily, 'dynamicQrPurgeOldChangeHistory()') > strpos($sjDaily, '} else {'), 'the daily clean-ups run on live only');
assertTrue(strpos($sjDaily, 'if ($dailyRunsShared) {' . PHP_EOL . '    $dailyReport = dynamicQrMonitorReport(') !== false, 'the daily email is live\'s alone');
assertContains('siteCopyJobNoteRan(CUERCODE_JOB_DAILY_RAN_KEY)', $sjDaily, 'the daily job notes that it ran');

$sjCreate = $sjBody('fn_api_redirects.php', 'createDynamicRedirectForOwner');
assertTrue(strpos($sjCreate, 'siteCopyJobsRunningRefusal()') !== false && strpos($sjCreate, 'siteCopyJobsRunningRefusal()') < strpos($sjCreate, 'dynamicQrCheckDestinationSafety('), 'a test copy makes no code while its jobs are not running');
$sjChange = $sjBody('fn_api_redirects.php', 'dynamicQrChangeForOwner');
assertTrue(strpos($sjChange, 'if (!dynamicQrChangeIsOnlySwitchOff($body)) {') !== false && strpos($sjChange, 'siteCopyJobsRunningRefusal()') < strpos($sjChange, 'dynamicQrApplyChange('), '...nor a new destination or a switch-on (switching off still works)');
$sjSuspend = $sjBody('fn_dynamic_qr_takedown.php', 'dynamicQrSuspend');
assertContains("if (\$memberRefusal !== '' && \$actorType !== 'system') {", $sjSuspend, 'CueRCode\'s own automatic suspension is not refused on a test copy; an admin\'s still is (decision 0078)');
