<?php
/**
 * ==============================================================================
 * 📬 CueRCode - Email Queue Runner (scheduled job, command line only)
 * ==============================================================================
 *
 * Path: _includes/cron/process_email_queue.php
 *
 * Sends the emails waiting in tblEmailQueue (sign-up verification, password
 * reset and so on). queueEmail() only ever writes a row; before #112 nothing
 * sent those rows, so no sign-up could ever be verified. A DreamHost panel
 * cron job runs this file every minute:
 *
 *     /usr/local/php84/bin/php /home/<user>/<path>/CueRCode.net/_includes/cron/process_email_queue.php --quiet
 *
 * (the PHP path and the menu names are not yet checked against the live
 * server - see DEV_NOTES.md, "Email queue runner"). It must be run with the
 * command-line `php`, not `./file`: the deploy does not keep execute
 * permissions.
 *
 * This file is only a thin wrapper. All of the logic - and its tests - live
 * in _functions/fn_email.php (emailQueueRunnerMain() and runEmailQueueBatch()),
 * which make sure two runs at the same time can never send the same email
 * twice.
 *
 * Usage:
 *     php process_email_queue.php [--quiet] [--limit=N]   send up to N emails (default 20, max 50)
 *     php process_email_queue.php --check                 test the set-up, send nothing
 *     php process_email_queue.php --help                  show the help
 *
 * Exit codes: 0 finished normally (including nothing to send, email switched off,
 * another run already working, AND an email that failed this time but will be
 * retried - so 0 does not mean everything was delivered; the summary line says
 * "will retry", and --quiet prints nothing for it) | 1 could not start or crashed | 2 bad option |
 * 3 database problem (including a failed clean-up, #122) | 4 sending blocked by settings/Microsoft Graph, or an
 * earlier run looks stuck | 5 gave up on at least one email | 255 PHP itself
 * stopped the run part-way (a fatal error such as running out of memory; the
 * runner prints a one-line note and any email it was sending is recovered
 * after 10 minutes).
 *
 * 🔒 COMMAND LINE ONLY. Three layers keep it off the web:
 *   1. it lives in _includes/, next to (not inside) public_html/, so it has no
 *      web address at all;
 *   2. _includes/.htaccess denies all web access, and that applies to this
 *      cron/ subfolder too - which is why there is deliberately NO separate
 *      .htaccess here (two copies of the same rule would drift apart);
 *   3. the very first statement below refuses any run that is not the
 *      command-line PHP, before anything else is loaded.
 *
 * Its own PRINTED output never includes an email address, a subject, an email
 * body, a one-time link, a secret or a setting value - only counts and
 * plain-English problems. (That is about what it prints. The activity log in
 * the database is separate and DOES keep the full recipient address of each
 * queued and sent email.) If writing the activity log to the database fails mid-run, the
 * site's shared activity logger falls back to PHP's error log, which on the
 * command line is the terminal (so the cron email). Since #126 that fallback
 * line hides every email address ("[address]"); it still includes the
 * subject, which is fixed text for sign-up and password-reset emails.
 *
 * It also sends again every takedown (suspended dynamic code) that Go2My.Link
 * has not confirmed yet (WP4e, #168, Step 9 below) - FIRST, before any other
 * dynamic-code step (#212 H1).
 *
 * It also runs the dynamic-code tidy step (WP4c, #166, Step 10 below).
 * #210 P5: it runs on EVERY copy, each on its own emails and codes (Steps 3b
 * and 6b; the clean-up and the alerts are the live copy's alone): which copy
 * this is comes from the copy's own folder name or marker file.
 * CUERCODE_SITE_COPY=live (or alpha, beta, rc) in front of the cron command
 * is optional; when present it must match:
 *
 *     CUERCODE_SITE_COPY=live /usr/local/php84/bin/php /home/<user>/<path>/CueRCode.net/_includes/cron/process_email_queue.php --quiet
 *
 * It also switches off the dynamic codes of deleted accounts when their time
 * comes (decision 0050, #184, Step 11 below).
 * It also deletes the codes whose keeping time has passed (#232, Step 16
 * below): on the live copy every copy's, on a test copy only its own.
 * It also encrypts codes stored before encryption was switched on, and moves
 * codes to a new content key (#232, Step 17 below).
 * Once a day it also empties the addresses in sessions and reset links that
 * ended long ago (#237, Step 18 below).
 * It also marks API keys that have ended (#236, Step 19 below), and emails
 * reminders before one ends (decision 0117, Step 20 below).
 * It also checks the destinations waiting for their link-safety check
 * (decisions 0052 and 0053, #185, Step 12 below).
 * It also compares a few dynamic codes with Go2My.Link each run (#209,
 * Step 13 below); every call to Go2My.Link is paced
 * (fn_go2mylink.php go2mylinkPaceTake()), so this job never starves members.
 * It also runs the queue clean-up (#122/#123) - see fn_email.php
 * runEmailQueueHousekeeping(): one-time links are removed once an email is
 * sent, emails whose link has expired are skipped, and old records are
 * deleted. That happens even while email sending is switched off.
 *
 * @package     CueRCode
 * @subpackage  Email
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-09-25 (#112)
 * @see         ../../_functions/fn_email.php - emailQueueRunnerMain(), runEmailQueueBatch()
 * @see         DEV_NOTES.md - "Email queue runner" (set-up steps, exit codes, re-send runbook)
 */

// ==============================================================================
// 🚫 Step 0: command line only - the FIRST statement, before loading anything
// ==============================================================================
// php-cgi (which a web server would use) also counts as "not the command
// line", on purpose: the cron job must use the command-line `php`.
// @see https://www.php.net/manual/en/reserved.constants.php (PHP_SAPI)
// ==============================================================================
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// ==============================================================================
// 📦 Step 1: load ONLY the email functions for now
// ==============================================================================
// That lets --help and a bad option be answered on a machine with no database,
// before anything tries to connect. fn_email.php needs nothing else at load
// time, and the start-up code loads the same file again later, which is a
// harmless no-op (the same real path is only ever included once).
// ==============================================================================
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_email.php';

// ==============================================================================
// 🧾 Step 2: read the options
// ==============================================================================
// $_SERVER['argv'] rather than the global $argv, so a wrapper script (such as
// the verification check in the plan) can supply its own options.
// ==============================================================================
$arguments = [];

if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    $arguments = $_SERVER['argv'];
}

$parsedArguments = parseEmailQueueRunnerArgs($arguments);

// ==============================================================================
// 📖 Step 3: a bad option, or --help, is answered here and nothing else runs
// ==============================================================================
// emailQueueRunnerMain() answers these two cases using only its output
// writers, so it is safe to call before the start-up code has loaded (it does
// not touch the database or the settings for them).
// ==============================================================================
if ($parsedArguments['ok'] !== true || $parsedArguments['help'] === true) {
    exit(emailQueueRunnerMain($parsedArguments, emailQueueProductionEnvironment()));
}

// ==============================================================================
// 🏷️ Step 3b (#210 P1, P5): a copy that cannot tell which copy it is runs nothing
// ==============================================================================
// Which copy this is comes from the copy's own folder name or marker file
// (fn_site_copy.php, loaded by fn_email.php above). A copy that cannot tell
// runs NOTHING and says why, so the cron email reaches the owner. Exit code
// 1, "could not start". #210 P5: every other copy runs this job on its OWN
// rows only (its own emails, takedowns, codes and waiting checks, with its
// own locks); the clean-up of old records and the alerts are the live
// copy's alone (siteCopyRunsSharedJobs()). A test copy also needs upgrade
// 0042 (Step 6b).
// ==============================================================================
$siteCopyRefusal = siteCopyJobRefusal(siteCopyCurrent());
if ($siteCopyRefusal !== '') {
    fwrite(STDERR, 'CueRCode email queue: ' . $siteCopyRefusal . PHP_EOL);
    exit(1);
}

// ==============================================================================
// 🆘 Step 4: a helpful message if the start-up code stops before we are ready
// ==============================================================================
// _includes/db_connect.php calls exit(1) inside the start-up code when the
// database credentials file is missing. Nothing can catch that, so a shutdown
// function is the only way to say something useful. The exit code stays 1.
// ==============================================================================
//
// The same shutdown function also covers the opposite case: the run STARTED
// but never reached its own exit. That only happens when PHP itself stops the
// script with a fatal error (for example running out of memory), which is not
// an exception, so neither the try/catch in Step 8 nor the crash handler in
// Step 7 ever sees it. PHP then exits with code 255 and, on a host whose PHP
// error log goes to a file, the cron email would otherwise be EMPTY - silence
// that looks like success. CUERCODE_EMAIL_RUNNER_FINISHED is defined on every
// normal way out (Step 7 and Step 8), so this message only appears when the
// run really was cut short. (Found by the #112 independent verification,
// 2026-09-25: a 16 MB memory limit and a 6 MB email reproduced exit 255 with
// no message.)
// ==============================================================================
register_shutdown_function(static function (): void {
    if (!defined('CUERCODE_EMAIL_RUNNER_READY')) {
        fwrite(
            STDERR,
            'CueRCode email queue: could not start - the site start-up code stopped before the runner could run'
            . ' (usually a missing or unreadable _auth_keys/auth_creds.php). Check the PHP error log.' . PHP_EOL
        );
    } else {
        if (!defined('CUERCODE_EMAIL_RUNNER_FINISHED')) {
            fwrite(
                STDERR,
                'CueRCode email queue: stopped part-way by a PHP fatal error (for example running out of memory)'
                . ' - check the PHP error log. Any email it was sending is put back automatically after 10 minutes.' . PHP_EOL
            );
        }
    }
});

// ==============================================================================
// ⏱️ Step 5: sensible database timeouts, set BEFORE connecting
// ==============================================================================
// PHP's default database read timeout is 86400 seconds (24 hours): one hung
// read would hold the queue lock, and stop all email, for a whole day. These
// values only apply to connections opened after these lines, which is why
// they come before the start-up code.
// ==============================================================================
ini_set('mysqlnd.net_read_timeout', (string) CUERCODE_EMAIL_RUNNER_DB_READ_TIMEOUT_SECONDS);
ini_set('default_socket_timeout', (string) CUERCODE_EMAIL_RUNNER_CONNECT_TIMEOUT_SECONDS);

// ==============================================================================
// 🚀 Step 6: the normal site start-up code (database, settings, logging)
// ==============================================================================
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

// ==============================================================================
// 🏷️ Step 6b (#210 P5): a test copy runs only once its rows can be told apart
// ==============================================================================
// Before upgrade 0042 none of a test copy's rows say which copy they are, so
// its job could only act on live's. It runs nothing and says why (exit 1).
// The live copy always runs, as before.
// ==============================================================================
$siteCopyDatabaseRefusal = siteCopyJobDatabaseRefusal();
if ($siteCopyDatabaseRefusal !== '') {
    fwrite(STDERR, 'CueRCode email queue: ' . $siteCopyDatabaseRefusal . PHP_EOL);
    // 🏁 Round 28 L4: a handled way out - the start-up code DID run, so the
    //    Step 4 shutdown message ("could not start ... auth_creds.php") must
    //    not follow this one.
    if (!defined('CUERCODE_EMAIL_RUNNER_READY')) {
        define('CUERCODE_EMAIL_RUNNER_READY', true);
    }
    if (!defined('CUERCODE_EMAIL_RUNNER_FINISHED')) {
        define('CUERCODE_EMAIL_RUNNER_FINISHED', true);
    }
    exit(1);
}
$siteCopyRunsShared = siteCopyRunsSharedJobs(siteCopyCurrent());

// ==============================================================================
// 🧯 Step 7: a plain-text crash handler
// ==============================================================================
// This replaces the web crash handler from fn_error_handler.php, which prints
// an HTML "Server Error" page - useless (and confusing) in a cron email.
// ==============================================================================
set_exception_handler(static function (\Throwable $exception): void {
    fwrite(
        STDERR,
        'CueRCode email queue: stopped by an unexpected error (' . get_class($exception) . ') - see the error log.' . PHP_EOL
    );

    if (function_exists('logError')) {
        logError('critical', 'Email queue runner crashed', $exception->getMessage());
    }

    // 🏁 A normal (handled) way out - see the Step 4 shutdown function.
    if (!defined('CUERCODE_EMAIL_RUNNER_FINISHED')) {
        define('CUERCODE_EMAIL_RUNNER_FINISHED', true);
    }

    exit(CUERCODE_EMAIL_RUNNER_EXIT_CRASH);
});

// ✅ From here on the "could not start" message is no longer appropriate.
define('CUERCODE_EMAIL_RUNNER_READY', true);

// ==============================================================================
// 📬 Step 8: run, and exit with the runner's code
// ==============================================================================
try {
    $exitCode = emailQueueRunnerMain($parsedArguments, emailQueueProductionEnvironment());
} catch (\Throwable $exception) {
    fwrite(
        STDERR,
        'CueRCode email queue: stopped by an unexpected error (' . get_class($exception) . ') - see the error log.' . PHP_EOL
    );

    if (function_exists('logError')) {
        logError('critical', 'Email queue runner crashed', $exception->getMessage());
    }

    $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_CRASH;
}

// ==============================================================================
// 🚫 Step 9 (WP4e, #168): takedowns Go2My.Link has not confirmed yet - FIRST
// ==============================================================================
// A suspended code is marked here first and then Go2My.Link is told to point
// its short address at the neutral /unavailable/ page. If Go2My.Link could
// not be reached, the owner's lock was busy, or an owner's change landed
// after the takedown, the takedown waits here and is sent again
// (dynamicQrApplyPendingSuspensions(), fn_dynamic_qr_takedown.php; at most 25
// a run). #212 H1: this step runs BEFORE every other dynamic-code step, and
// its calls use the share of each minute kept for takedowns (members and
// the other jobs can never use it), so nothing earlier in the run can use
// up the minute first. A suspended code still "pending" is settled by the
// tidy step below (pointing at the neutral page) and confirmed here next
// run. Not on --check. It only calls Go2My.Link when this copy of the site
// knows which copy it is (#210 P1). A database problem can turn a clean exit
// into 3; it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
        $takedownStep = dynamicQrApplyPendingSuspensions();
        foreach (dynamicQrApplyPendingLines($takedownStep) as $takedownLine) {
            if ($takedownStep['ok'] !== true || $takedownStep['skipped'] === 'copy_unknown') {
                fwrite(STDERR, $takedownLine . PHP_EOL);
            } elseif ($parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, $takedownLine . PHP_EOL);
            }
        }
        if ($takedownStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
        // 🚨 #212 round 23 M2: a takedown still not confirmed long after the
        //    suspension ("takedown_stuck_alert_minutes", 60 by default) emails
        //    every Global Admin, at most once every 6 hours, and is said here
        //    on the error output (so the cron email shows it too).
        // 🤝 #210 P5: the live copy's alone, about every copy's takedowns
        //    (a test copy whose job has stopped cannot send its own).
        $stuckAlert = ['stuck' => 0, 'sent' => 0];
        if ($siteCopyRunsShared) {
            $stuckAlert = dynamicQrStuckTakedownAlert();
        }
        if ($stuckAlert['sent'] > 0) {
            fwrite(STDERR, 'CueRCode takedowns: ' . (int) $stuckAlert['stuck'] . ' takedown(s) are still not confirmed by Go2My.Link after the alert time; ' . (int) $stuckAlert['sent'] . ' Global Admin(s) emailed.' . PHP_EOL);
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode takedowns: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Takedown step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🔒 #212 Info: Steps 10-14 one run at a time (per database)
// ==============================================================================
// The email sending above has its own lock, but the dynamic-code steps below
// used to run outside any lock: when a run took longer than a minute, the
// next one ran them at the same time (the comparison asking Go2My.Link about
// the same codes twice, two tidy steps looking up the same code). Now only
// one run at a time does them (dynamicQrJobLock(), named per database so
// alpha, beta and live never block each other); a run that finds an earlier
// one still busy leaves them to it. Takedowns (Step 9) are never held back
// by this: they are sent above, before it, and each is sent under its
// owner's lock. If the lock cannot be asked for (a database problem), the
// steps run as before and report their own problems.
// ==============================================================================
$dynamicStepsRun    = true;
$dynamicStepsLocked = false;
if ($parsedArguments['check'] !== true) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
        $dynamicStepsLocked = dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true);
        if (!$dynamicStepsLocked) {
            $dynamicStepsRun = false;
            if ($parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, 'CueRCode dynamic codes: an earlier run is still working on them, so this run leaves them to it (takedowns were still sent).' . PHP_EOL);
            }
            // 📣 #212 round 23 L3: when the lock STAYS busy (the steps have
            //    not run for 10 minutes) it is said on the error output, so
            //    a quiet cron line still shows it (at most once an hour).
            $dynamicBusyMessage = dynamicQrMinuteLockBusyMessage();
            if ($dynamicBusyMessage !== '') {
                fwrite(STDERR, $dynamicBusyMessage . PHP_EOL);
            }
        } else {
            dynamicQrMinuteStepsRan();
        }
    } catch (\Throwable $exception) {
        if (function_exists('logError')) {
            logError('warning', 'The every-minute job could not take its dynamic-code lock; the steps run without it', get_class($exception));
        }
    }
}

// ==============================================================================
// 🔗 Step 10 (WP4c, #166): the dynamic-code tidy step
// ==============================================================================
// Codes whose create answer from Go2My.Link was lost stay "pending" (they
// count towards the owner's limit and are never printed). After 10 minutes
// this step looks each one up and settles it - working, held for an admin,
// or not made (dynamicQrTidyPendingRows(), fn_api_redirects.php). Not on
// --check (which changes nothing). Like Step 9 it only calls Go2My.Link when
// this copy of the site knows which copy it is (Step 3b, #210 P1) and
// Go2My.Link is set up. A problem here can turn a clean exit into 3
// (database problem); it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
        $dynamicTidy = dynamicQrTidyPendingRows();
        foreach (dynamicQrTidyLines($dynamicTidy) as $dynamicTidyLine) {
            if ($dynamicTidy['ok'] !== true) {
                fwrite(STDERR, $dynamicTidyLine . PHP_EOL);
            } elseif ($parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, $dynamicTidyLine . PHP_EOL);
            }
        }
        if ($dynamicTidy['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode dynamic codes: the tidy step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Dynamic code tidy step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🔗 Step 10b (#27): short links of web-link codes that were never used or ended
// ==============================================================================
// A link that was started but never handed over is ended, and Go2My.Link is told
// to switch ended links off (webLinkTidy(), fn_web_links.php; a few a minute).
// Also while the switch is off, so links made before are still settled. Not on
// --check; only on a copy whose jobs run, as Step 10.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_web_links.php';
        $webLinkLine = webLinkTidyLine(webLinkTidy());
        if ($webLinkLine !== '' && $parsedArguments['quiet'] !== true) {
            fwrite(STDOUT, $webLinkLine . PHP_EOL);
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode web links: the tidy step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Web-link tidy step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🗑️ Step 11 (decision 0050, #184): codes of deleted accounts, when due
// ==============================================================================
// A member deleting their account chose what happens to their dynamic codes:
// switched off now, or kept working for 30 days, 90 days, 1 year or for ever.
// This step switches off every code whose time has come, including those
// Go2My.Link could not take at the moment of deletion (at most 25 a run;
// dynamicQrApplyErasureSwitchOffs(), fn_dynamic_qr_member.php). Not on
// --check. Like Steps 9 and 10 it only calls Go2My.Link when this copy knows
// which copy it is (#210 P1). A database problem can turn a clean exit into
// 3; it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';
        $erasureStep = dynamicQrApplyErasureSwitchOffs();
        foreach (dynamicQrApplyErasureSwitchOffLines($erasureStep) as $erasureLine) {
            if ($erasureStep['ok'] !== true || $erasureStep['skipped'] === 'copy_unknown') {
                fwrite(STDERR, $erasureLine . PHP_EOL);
            } elseif ($parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, $erasureLine . PHP_EOL);
            }
        }
        if ($erasureStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode deleted accounts: the switch-off step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Deleted-account switch-off step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🖼️ Step 11b: pictures of erased accounts that are still there
// ==============================================================================
// An erasure removes the account's picture files at once. A file that could
// not be removed then (permissions, the folder out of reach) keeps its path,
// and is tried again here (dynamicQrRetryErasedPictureFiles()). The uploads
// folder and the records are shared by every copy, so this is shared
// clean-up: the live copy's alone (#210 P5). It calls nobody. Not on
// --check. A file that stays stuck is logged once an hour.
// ==============================================================================
if ($parsedArguments['check'] !== true && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
        // 📌 Once an hour every waiting one, otherwise only recent ones.
        $pictureHourly = (gmdate('i') === '00');
        $pictureStep   = dynamicQrRetryErasedPictureFiles($pictureHourly, $pictureHourly);
        if ($pictureStep['removed'] > 0 && $parsedArguments['quiet'] !== true) {
            fwrite(STDOUT, 'CueRCode deleted accounts: ' . (int) $pictureStep['removed'] . ' leftover picture(s) removed.' . PHP_EOL);
        }
        if ($pictureStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        if (function_exists('logError')) {
            logError('error', 'Leftover picture step crashed', get_class($exception));
        }
    }
}

// ==============================================================================
// ⏳ Step 12 (decisions 0052 and 0053, #185): destinations waiting for their check
// ==============================================================================
// A destination that could not be checked at once - today's share of the
// daily cap was used up, or the link-safety service was not answering -
// waits in tblLinkCheckQueue. This step checks them (those already live
// first, then the oldest; at most 25 a run, within today's share, one run at
// a time) and applies each that passes, refuses each that fails (suspending a
// code that already sent people somewhere harmful) and emails the member
// (linkCheckProcessQueue(), fn_link_checks.php). Right after midnight (UTC)
// the share is new again, so everything waiting is checked then at the
// latest. Not on --check. Like Steps 9-11 it only calls Google or Go2My.Link
// when this copy knows which copy it is (#210 P1). A database problem
// can turn a clean exit into 3; it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
        $linkQueueStep = linkCheckProcessQueue();
        foreach (linkCheckProcessQueueLines($linkQueueStep) as $linkQueueLine) {
            if ($linkQueueStep['ok'] !== true || $linkQueueStep['skipped'] === 'copy_unknown') {
                fwrite(STDERR, $linkQueueLine . PHP_EOL);
            } elseif ($parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, $linkQueueLine . PHP_EOL);
            }
        }
        if ($linkQueueStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode link checks: the waiting-checks step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Waiting link-check step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🔍 Step 13 (#209 Medium): the comparison with Go2My.Link, a few codes a run
// ==============================================================================
// Each run compares at most "dynamic_compare_per_run" (10) working or
// suspended codes with Go2My.Link, within "dynamic_compare_per_day" (500) in
// any 24 hours and at most 20 seconds, the codes compared longest ago first
// (dynamicQrCompareWithGo2MyLink(), fn_dynamic_qr_monitor.php). Its calls
// are paced with every other call (they use only the scheduled jobs' share
// of each minute), so members are never starved, and the daily email
// reports what was found in the last 24 hours. Not on --check. Like Steps
// 9-12 it only calls Go2My.Link when this copy knows which copy it is
// (#210 P1). A database problem can turn a clean exit into 3; it
// never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php';
        $compareStep  = dynamicQrCompareWithGo2MyLink();
        $compareWords = dynamicQrCompareLines($compareStep);
        foreach ($compareWords['problems'] as $compareLine) {
            fwrite(STDERR, $compareLine . PHP_EOL);
        }
        if ($parsedArguments['quiet'] !== true) {
            foreach ($compareWords['lines'] as $compareLine) {
                fwrite(STDOUT, $compareLine . PHP_EOL);
            }
        }
        if ($compareStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode comparison with Go2My.Link: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Comparison step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🚨 Step 14 (#212 M1): tell the Global Admins about a long hold-up
// ==============================================================================
// When Go2My.Link has asked CueRCode to wait a long time (15 minutes or more,
// "go2mylink_pause_alert_minutes"), or the day's calls for members and the
// jobs are used up, every Global Admin is emailed - at most once every 6
// hours (dynamicQrGo2MyLinkPauseAlert(), fn_dynamic_qr_monitor.php). It
// only reads the count and queues an email; it calls nobody. Not on
// --check. A problem here is logged and never changes the exit code.
// ==============================================================================
if ($parsedArguments['check'] !== true && $dynamicStepsRun && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php';
        $pauseAlert = dynamicQrGo2MyLinkPauseAlert();
        if ($pauseAlert['sent'] > 0 && $parsedArguments['quiet'] !== true) {
            fwrite(STDOUT, 'CueRCode: calls to Go2My.Link are held up (' . $pauseAlert['why'] . '); ' . (int) $pauseAlert['sent'] . ' Global Admin(s) emailed.' . PHP_EOL);
        }
    } catch (\Throwable $exception) {
        if (function_exists('logError')) {
            logError('error', 'Go2My.Link hold-up alert step crashed', get_class($exception));
        }
    }
}

// ==============================================================================
// 👀 Step 15 (#210 P5): the live copy watches the test copies' own jobs
// ==============================================================================
// A test copy's codes are on its own Go2My.Link account, which only its own
// jobs can reach. When a test copy has a takedown, a deleted account's code
// or a live waiting check that is overdue, or working codes while its jobs
// have stopped, every Global Admin is emailed (at most once every 6 hours
// for each test copy) and it is said here on the error output
// (dynamicQrCopyJobsWatch(), fn_dynamic_qr_takedown.php). Live only; it
// reads and queues an email, it calls nobody. Not on --check.
// ==============================================================================
if ($parsedArguments['check'] !== true && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php';
        foreach (dynamicQrCopyJobsWatch()['lines'] as $watchLine) {
            fwrite(STDERR, $watchLine . PHP_EOL);
        }
    } catch (\Throwable $exception) {
        if (function_exists('logError')) {
            logError('error', 'The watch on the test copies\' jobs crashed', get_class($exception));
        }
    }
}

// ==============================================================================
// 🗓️ Step 16 (#232, decisions 0108 and 0109): codes whose keeping time has passed
// ==============================================================================
// Empties at most 200 codes, for at most 20 seconds, and removes each picture;
// the bare record stays, flagged as deleted (decision 0120)
// (codeRetentionRun(), fn_code_retention.php). Only a date written on the code
// itself can delete it. On EVERY copy: live handles every copy's codes, a
// test copy only those made on it. Once a day the live copy also removes
// leftover picture files. It calls nobody. Not on --check. A picture that
// stays stuck, or clocks that disagree (nothing is then deleted), are
// reported once an hour. A database problem can
// turn a clean exit into 3; it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
        $keepingStep  = codeRetentionRun();
        $keepingWords = codeRetentionLines($keepingStep);
        if ($keepingStep['ok'] !== true || gmdate('i') === '00') {
            foreach ($keepingWords['problems'] as $keepingLine) {
                fwrite(STDERR, $keepingLine . PHP_EOL);
            }
        }
        if ($parsedArguments['quiet'] !== true) {
            foreach ($keepingWords['lines'] as $keepingLine) {
                fwrite(STDOUT, $keepingLine . PHP_EOL);
            }
        }
        $keepingOk = $keepingStep['ok'];
        if ($siteCopyRunsShared && codeRetentionSweepIsDue()) {
            $sweepStep = codeRetentionSweepStrayFiles();
            if ($sweepStep['warning'] !== '') {
                fwrite(STDERR, 'CueRCode leftover pictures: ' . $sweepStep['warning'] . PHP_EOL);
            }
            if ($sweepStep['removed'] > 0 && $parsedArguments['quiet'] !== true) {
                fwrite(STDOUT, 'CueRCode leftover pictures: ' . (int) $sweepStep['removed'] . ' leftover picture file(s) removed.' . PHP_EOL);
            }
            if ($sweepStep['ok'] !== true) {
                $keepingOk = false;
            }
        }
        if ($keepingOk !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode keeping times: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Keeping-times step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🔁 Step 17 (#232, decisions 0106, 0111 and 0113): older codes are encrypted
// ==============================================================================
// Encrypts readable codes, their pictures and dynamic codes' styles, and moves
// what an older content key encrypted to the current one: at most 200 of each,
// for at most 20 seconds (contentResealRun(), fn_content_reseal.php). It
// changes nothing while the encryption switch is off, a key is missing, the
// copies use different keys or the clocks disagree; it then only notes which
// keys this copy holds, for /admin/code-encryption/. On EVERY copy: live
// handles every copy's codes, a test copy only its own. It calls nobody. Not
// on --check. What cannot be handled is reported once an hour. A database
// problem can turn a clean exit into 3; it never hides an email problem.
// ==============================================================================
if ($parsedArguments['check'] !== true) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';
        $sealingHourly = (gmdate('i') === '00');
        $sealingStep   = contentResealRun(null, CUERCODE_CONTENT_RESEAL_BATCH, $sealingHourly);
        $sealingWords  = contentResealLines($sealingStep);
        if ($sealingStep['ok'] !== true || $sealingHourly) {
            foreach ($sealingWords['problems'] as $sealingLine) {
                fwrite(STDERR, $sealingLine . PHP_EOL);
            }
        }
        if ($parsedArguments['quiet'] !== true) {
            foreach ($sealingWords['lines'] as $sealingLine) {
                fwrite(STDOUT, $sealingLine . PHP_EOL);
            }
        }
        if ($sealingStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode code encryption: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Code encryption step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 🗃️ Step 18 (#237, decision 0120): details in records that ended long ago
// ==============================================================================
// Records are kept, but the internet address and browser name in sessions, and
// the address in password-reset links, are emptied once they ended longer ago
// than the period for visitor details (90 days unless a Global Admin changed
// it; recordKeepingRun(), fn_record_keeping.php). Once a day, for at most 20
// seconds, and again the next minute while there is more to do. Live only:
// these records are shared by every copy. It calls nobody. Not on --check. A
// database problem can turn a clean exit into 3; it never hides an email
// problem.
// ==============================================================================
if ($parsedArguments['check'] !== true && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_record_keeping.php';
        if (recordKeepingIsDue()) {
            $recordStep  = recordKeepingRun();
            $recordWords = recordKeepingLines($recordStep);
            foreach ($recordWords['problems'] as $recordLine) {
                fwrite(STDERR, $recordLine . PHP_EOL);
            }
            if ($parsedArguments['quiet'] !== true) {
                foreach ($recordWords['lines'] as $recordLine) {
                    fwrite(STDOUT, $recordLine . PHP_EOL);
                }
            }
            if ($recordStep['ok'] !== true && $exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
                $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
            }
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode kept records: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'Kept-records step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// ⏳ Step 19 (#236, decision 0119): API keys that have ended
// ==============================================================================
// An ended key is refused the moment its date passes. This step marks it (when
// it ended and why) and switches it off for good, and stores the end date of
// keys that have none yet. Nothing is deleted. Every run, live only: keys are
// shared by every copy. It does nothing until upgrade 0060. It calls nobody.
// Not on --check.
// ==============================================================================
if ($parsedArguments['check'] !== true && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_expiry.php';
        $keyStep = apiKeyExpiryRun();
        if ($keyStep['marked'] > 0 && $parsedArguments['quiet'] !== true) {
            fwrite(STDOUT, 'CueRCode API keys: ' . $keyStep['marked'] . ' ended and marked.' . PHP_EOL);
        }
        if ($keyStep['skipped'] === 'clock') {
            fwrite(STDERR, 'CueRCode API keys: the clocks of the site and its database are far apart, so no key was marked as ended.' . PHP_EOL);
        } elseif ($keyStep['skipped'] === 'setting') {
            fwrite(STDERR, 'CueRCode API keys: the setting for unused keys could not be read or makes no sense, so no key was marked as ended.' . PHP_EOL);
        }
        if ($keyStep['ok'] !== true) {
            fwrite(STDERR, 'CueRCode API keys: marking ended keys stopped part-way - see the error log.' . PHP_EOL);
            if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
                $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
            }
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode API keys: the step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'API key end-date step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// ==============================================================================
// 📧 Step 20 (#236, decision 0117): reminders before an API key ends
// ==============================================================================
// Queues an email to the account owner and to the Global Admins (each can be
// switched off, and the days are a setting). Each reminder goes once; one that
// could not be queued is tried again on the next run. The next run of this job
// sends what is queued here. Live only: keys are shared by every copy, so a
// test site would send everything twice. Nothing while email is switched off.
// Not on --check.
// ==============================================================================
if ($parsedArguments['check'] !== true && $siteCopyRunsShared) {
    try {
        require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_reminders.php';
        $remindStep = apiKeyReminderRun();
        if (($remindStep['keys'] > 0 || $remindStep['admins'] > 0) && $parsedArguments['quiet'] !== true) {
            fwrite(STDOUT, 'CueRCode API keys: reminders for ' . $remindStep['keys'] . ' key(s); ' . $remindStep['admins'] . ' Global Admin(s) emailed.' . PHP_EOL);
        }
        if ($remindStep['skipped'] === 'setting') {
            fwrite(STDERR, 'CueRCode API keys: the reminder settings could not be read or make no sense, so no reminder was sent.' . PHP_EOL);
        }
        if ($remindStep['ok'] !== true) {
            fwrite(STDERR, 'CueRCode API keys: some reminders could not be queued; they are tried again on the next run - see the error log.' . PHP_EOL);
            if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
                $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
            }
        }
    } catch (\Throwable $exception) {
        fwrite(STDERR, 'CueRCode API keys: the reminder step stopped (' . get_class($exception) . ') - see the error log.' . PHP_EOL);
        if (function_exists('logError')) {
            logError('error', 'API key reminder step crashed', get_class($exception));
        }
        if ($exitCode === CUERCODE_EMAIL_RUNNER_EXIT_OK) {
            $exitCode = CUERCODE_EMAIL_RUNNER_EXIT_DATABASE;
        }
    }
}

// 🔓 #212 Info: let the dynamic-code steps' lock go (it also ends with the connection).
if ($dynamicStepsLocked) {
    dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, false);
}

// 🏁 The run reached its own end - the Step 4 shutdown function must NOT print
//    the "stopped part-way" message. Defined here, immediately before exit(),
//    so that anything which kills the script before this line still gets it.
define('CUERCODE_EMAIL_RUNNER_FINISHED', true);

exit($exitCode);
