<?php
/**
 * ==============================================================================
 * 🛡️ CueRCode - The daily dynamic-code job (scheduled job, command line only)
 * ==============================================================================
 *
 * Path: _includes/cron/dynamic_qr_daily.php
 *
 * Run ONCE A DAY by a DreamHost panel cron job (WP4e, #168), for example at
 * 06:00, on EACH copy (#210 P5: a test copy re-checks and compares only its
 * own codes, once upgrade 0042 is applied; the clean-ups and the daily email
 * are the live copy's alone; a copy that cannot tell which copy it is runs
 * nothing). CUERCODE_SITE_COPY=live in front is optional; when present it
 * must name the copy the path points at:
 *
 *     CUERCODE_SITE_COPY=live /usr/local/php84/bin/php /home/<user>/<path>/CueRCode.net/_includes/cron/dynamic_qr_daily.php --quiet
 *
 * What it does, in order:
 *   1. The link-safety re-check (dynamicQrRecheckAllDue(),
 *      fn_dynamic_qr_takedown.php): every dynamic code in use is checked
 *      again with Google Web Risk, the oldest check first, 200 at a time
 *      until none is due (within 15 minutes; if that is not enough it says
 *      how many are left, #183 Medium 5); a destination now listed as unsafe
 *      is suspended automatically and its owner and the abuse mailbox are
 *      emailed. (Running it more than once a day is harmless: a code checked
 *      in the last 20 hours is skipped.)
 *   2. Old link-safety records (tblLinkSafetyHits) are deleted after the
 *      keeping period (link_safety_hits_retention_days, 90 by default; never
 *      sooner than the window a member's failed links are counted over,
 *      decision 0053), and today's use of the daily cap is reported (#185).
 *      The per-member and per-code daily counts of earlier days (#193) are
 *      deleted (only today's is ever read), and so is each code's change
 *      history older than the undo limits look back over (decision 0059);
 *      closed entries of the link-check waiting list go after their keeping
 *      period (7 days by default), and at once for deleted accounts (#193 L4).
 *      The re-check uses only its own share of the daily cap (decision 0052);
 *      when that is used up it stops, and the codes left are first the next day.
 *   3. The comparison with Go2My.Link (WP4g, #170, lead choice L5): working
 *      and suspended codes are looked up, differences are noted on each
 *      code, scan totals kept, and a suspended code Go2My.Link points
 *      elsewhere has its takedown sent again by the every-minute job. #209:
 *      it runs a few codes at a time - here once, and every minute in the
 *      email job - at most 500 a day (a Global Admin setting), every call
 *      paced with all the others; the email reports the last 24 hours.
 *   4. The daily monitoring email to every Global Admin and the abuse
 *      mailbox (dynamicQrMonitorReport(), fn_dynamic_qr_monitor.php): new and
 *      changed destinations, the busiest codes, link-safety hits, reports,
 *      suspensions and the differences. Sent even when nothing happened, at
 *      most once per 20 hours (--force sends again).
 *
 * Which copy of the site this is comes from the copy's own folder name or
 * marker file (fn_site_copy.php, #210 P1), never from the cron line alone.
 *
 * Usage:
 *     php dynamic_qr_daily.php [--quiet] [--force]   run (--force: send the email even if one went in the last 20 hours)
 *     php dynamic_qr_daily.php --help      show the help
 *
 * Exit codes: 0 finished (the lines say what was skipped) | 1 could not start
 * or crashed | 2 bad option | 3 database problem | 4 another run is working.
 * Its printed output never contains a destination, an email address or a key
 * - only counts and plain-English reasons.
 *
 * 🔒 COMMAND LINE ONLY: it lives in _includes/ (no web address; denied by
 *    _includes/.htaccess), and the first statement refuses anything else.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4e, #168)
 * @see         ../../_functions/fn_dynamic_qr_takedown.php
 * @see         ../../_functions/fn_url_reputation.php
 * @see         docs/INSTALL.md - the cron jobs
 */

// ==============================================================================
// 🚫 Step 0: command line only - the FIRST statement
// ==============================================================================
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// ==============================================================================
// 🧾 Step 1: the options
// ==============================================================================
$dailyArguments = [];
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    $dailyArguments = array_slice($_SERVER['argv'], 1);
}
$dailyQuiet = false;
$dailyForce = false;
foreach ($dailyArguments as $dailyArgument) {
    if ($dailyArgument === '--quiet') {
        $dailyQuiet = true;
    } elseif ($dailyArgument === '--force') {
        $dailyForce = true;
    } elseif ($dailyArgument === '--help') {
        fwrite(STDOUT, 'Usage: php dynamic_qr_daily.php [--quiet] [--force]' . PHP_EOL
            . 'The daily dynamic-code job: the link-safety re-check, the clean-up of old link-safety records,' . PHP_EOL
            . 'the comparison with Go2My.Link and the daily monitoring email (--force sends it even if one went in the last 20 hours).' . PHP_EOL
            . 'Each copy runs it on its own codes (its folder named live, alpha, beta or rc, or a .cuercode-copy file saying so); the clean-ups and the email are the live copy\'s.' . PHP_EOL
            . 'CUERCODE_SITE_COPY=live at the start of the cron line is optional; when present it must name that same copy.' . PHP_EOL);
        exit(0);
    } else {
        fwrite(STDERR, 'Unknown option. Use --help.' . PHP_EOL);
        exit(2);
    }
}

// ==============================================================================
// 🏷️ Step 1b (#210 P1, P5): a copy that cannot tell which copy it is runs nothing
// ==============================================================================
// Which copy this is comes from the copy's own folder name or marker file
// (fn_site_copy.php). A copy that cannot tell runs NOTHING and says why.
// Exit code 1, "could not start". A test copy runs on its own codes once
// upgrade 0042 is applied (checked after the start-up code, below).
// ==============================================================================
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_site_copy.php';
$dailyCopyRefusal = siteCopyJobRefusal(siteCopyCurrent());
if ($dailyCopyRefusal !== '') {
    fwrite(STDERR, 'CueRCode daily dynamic-code job: ' . $dailyCopyRefusal . PHP_EOL);
    exit(1);
}

// ==============================================================================
// ⏱️ Step 2: database timeouts before connecting, then the site start-up
// ==============================================================================
ini_set('mysqlnd.net_read_timeout', '60');
ini_set('default_socket_timeout', '10');

register_shutdown_function(static function (): void {
    if (!defined('CUERCODE_DYNAMIC_DAILY_FINISHED')) {
        fwrite(STDERR, 'CueRCode daily dynamic-code job: stopped before it finished (start-up problem or a PHP fatal error) - check the PHP error log.' . PHP_EOL);
    }
});

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php';

// 🏷️ #210 P5: a test copy runs only once upgrade 0042 lets it tell its own
//    rows from live's; then it re-checks and compares its OWN codes only.
//    The clean-ups (shared keeping periods) and the daily email are live's.
$dailyCopyDatabaseRefusal = siteCopyJobDatabaseRefusal();
if ($dailyCopyDatabaseRefusal !== '') {
    fwrite(STDERR, 'CueRCode daily dynamic-code job: ' . $dailyCopyDatabaseRefusal . PHP_EOL);
    define('CUERCODE_DYNAMIC_DAILY_FINISHED', true);
    exit(1);
}
$dailyRunsShared = siteCopyRunsSharedJobs(siteCopyCurrent());

set_exception_handler(static function (\Throwable $exception): void {
    fwrite(STDERR, 'CueRCode daily dynamic-code job: stopped by an unexpected error (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
    if (function_exists('logError')) {
        logError('critical', 'Daily dynamic-code job crashed', get_class($exception));
    }
    if (!defined('CUERCODE_DYNAMIC_DAILY_FINISHED')) {
        define('CUERCODE_DYNAMIC_DAILY_FINISHED', true);
    }
    exit(1);
});

// ==============================================================================
// 🔒 Step 3: one run at a time (a MySQL session lock, released at the end)
// ==============================================================================
// 🔒 #183 Low 3: the lock's name includes the database's, so the alpha, beta
//    and live jobs on one database server never block each other.
$dailyLocked = false;
try {
    $dailyLocked = dynamicQrDailyLock(true);
} catch (\Throwable $exception) {
    fwrite(STDERR, 'CueRCode daily dynamic-code job: the database could not be reached.' . PHP_EOL);
    define('CUERCODE_DYNAMIC_DAILY_FINISHED', true);
    exit(3);
}
if (!$dailyLocked) {
    fwrite(STDERR, 'CueRCode daily dynamic-code job: another run is still working; nothing was done.' . PHP_EOL);
    define('CUERCODE_DYNAMIC_DAILY_FINISHED', true);
    exit(4);
}

$dailyExit     = 0;
$dailyProblems = [];
$dailyLines    = [];

// ==============================================================================
// 🛡️ Step 4: the link-safety re-check
// ==============================================================================
$dailyRecheck = dynamicQrRecheckAllDue();
foreach (dynamicQrRecheckLines($dailyRecheck) as $dailyLine) {
    if ($dailyRecheck['ok'] !== true || $dailyRecheck['skipped'] === 'copy_unknown' || $dailyRecheck['skipped'] === 'not_configured' || $dailyRecheck['stoppedEarly'] === true || $dailyRecheck['timeUp'] === true) {
        $dailyProblems[] = $dailyLine;
    } else {
        $dailyLines[] = $dailyLine;
    }
}
if ($dailyRecheck['ok'] !== true) {
    $dailyExit = 3;
}

// ==============================================================================
// 🧹 Step 5: old link-safety records
// ==============================================================================
// 🤝 #185: they are also how a member's failed links are counted (decision
//    0053), so none is emptied while it is still inside that window.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
$dailyKeepDays = max(urlReputationHitsRetentionDays(), (int) linkCheckSettings()['failureWindowDays']);
if (!$dailyRunsShared) {
    $dailyLines[] = 'Clean-up of old records: done by the live copy only (the keeping periods are shared by every copy, #210).';
} else {
    $dailyPurged = urlReputationEmptyOldHits($dailyKeepDays, 1000);
    if ($dailyPurged === null) {
        $dailyProblems[] = 'Link-safety records: the old ones could not be emptied (database problem, see the error log).';
        $dailyExit = 3;
    } elseif ($dailyPurged > 0) {
        $dailyLines[] = 'Link-safety records: removed the address and account from ' . $dailyPurged . ' older than ' . $dailyKeepDays . ' days (the records are kept).';
}
// 🧹 Decision 0056: a reviewed flag loses its harmful address with the record.
if (linkReviewFlagsForgetOld($dailyKeepDays) === null) {
    $dailyProblems[] = 'Review flags: the old addresses could not be cleared (database problem, see the error log).';
    $dailyExit = 3;
}
// 🧹 #193 L4: closed waiting-list entries after their keeping period, and at
//    once for codes of deleted accounts.
if (linkCheckEmptyClosedEntries() === null) {
    $dailyProblems[] = 'Link-check waiting list: the addresses of closed entries could not be removed (database problem, see the error log).';
    $dailyExit = 3;
}
// 🧹 Decision 0132: encrypted link addresses nothing refers to any more.
try {
    abuseReportForgetSettledAddresses(); // 📣 #225 M3: any that were missed (never while the code is suspended, decision 0137).
    linkAddressTidy();
} catch (\Throwable $dailyError) {
    logError('error', 'Link addresses no longer used could not be emptied', get_class($dailyError));
    $dailyProblems[] = 'Link addresses: those no longer used could not be emptied (database problem, see the error log).';
    $dailyExit = 3;
}
// 🧹 Decision 0059: dynamic codes' change history older than any limit looks back.
if (dynamicQrEmptyOldChangeHistory() === null) {
    $dailyProblems[] = 'Dynamic-code change history: the old address fingerprints could not be removed (database problem, see the error log).';
    $dailyExit = 3;
}
}
// 🔢 #185: today's use of the daily cap and what is waiting, for the cron output.
foreach (linkCheckStatusLines() as $dailyLine) {
    $dailyLines[] = $dailyLine;
}

// ==============================================================================
// 🔍 Step 6: the comparison with Go2My.Link, then the daily email (WP4g, #170)
// ==============================================================================
// 🔍 #209: one run of the comparison (a few codes; the email job compares
//    a few every minute), then the email reports the last 24 hours.
$dailyCompare = dynamicQrCompareWithGo2MyLink();
$dailyCompareWords = dynamicQrCompareLines($dailyCompare);
foreach ($dailyCompareWords['problems'] as $dailyLine) {
    $dailyProblems[] = $dailyLine;
}
foreach ($dailyCompareWords['lines'] as $dailyLine) {
    $dailyLines[] = $dailyLine;
}
if ($dailyCompare['ok'] !== true) {
    $dailyExit = 3;
}

// 🤝 #210 P5: the daily email is about every copy's codes; live sends it.
$dailySend = ['sent' => -1, 'skipped' => 'not_live'];
if ($dailyRunsShared) {
    $dailyReport = dynamicQrMonitorReport(['recheck' => $dailyRecheck, 'compare' => $dailyCompare, 'copy' => dynamicQrCronCopyProblem([])]);
    if ($dailyReport['ok'] !== true) {
        $dailyExit = 3;
    }
    $dailySend = dynamicQrMonitorSend($dailyReport, $dailyForce);
}
if ($dailySend['skipped'] === 'not_live') {
    $dailyLines[] = 'Daily email: sent by the live copy only (it covers every copy, #210).';
} elseif ($dailySend['skipped'] === 'no_recipients') {
    $dailyProblems[] = 'Daily email: nobody to send it to (no active Global Admin and no valid abuse mailbox).';
} elseif ($dailySend['skipped'] === 'sent_recently') {
    $dailyLines[] = 'Daily email: one was already sent in the last 20 hours (use --force to send another).';
} elseif ($dailySend['sent'] === 0) {
    $dailyProblems[] = 'Daily email: it could not be queued (see the error log).';
    $dailyExit = 3;
} else {
    $dailyLines[] = 'Daily email: queued for ' . (int) $dailySend['sent'] . ' recipient(s) (the email job sends it).';
}

// ==============================================================================
// 🏁 Step 7: let the lock go, say what happened, exit
// ==============================================================================
dynamicQrDailyLock(false);

// 🕒 #210 P5: this copy's daily job has run (a test copy lets codes go live
//    only while its jobs run, siteCopyJobsRunningRefusal()). Noted only when
//    the re-check could read the codes. Round 28 Info: and only when it could
//    really check them - a run with no working link-safety key re-checked
//    nothing, so it does not count.
if ($dailyRecheck['ok'] === true && $dailyRecheck['skipped'] !== 'not_configured' && $dailyRecheck['skipped'] !== 'copy_unknown') {
    siteCopyJobNoteRan(CUERCODE_JOB_DAILY_RAN_KEY);
}

foreach ($dailyProblems as $dailyLine) {
    fwrite(STDERR, $dailyLine . PHP_EOL);
}
if (!$dailyQuiet) {
    foreach ($dailyLines as $dailyLine) {
        fwrite(STDOUT, $dailyLine . PHP_EOL);
    }
}

define('CUERCODE_DYNAMIC_DAILY_FINISHED', true);
exit($dailyExit);
