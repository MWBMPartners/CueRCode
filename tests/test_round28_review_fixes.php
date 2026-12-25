<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round twenty-eight review fixes (#210)
 * ==============================================================================
 *
 * Path: tests/test_round28_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), from .claude/plans/launch-round28-review-report.md:
 *
 *   L1  No program older than e0455dd is uploaded (it cannot tell which copy
 *       wrote a row once upgrade 0042 is applied); the rule is written down.
 *   L2  A code made on a test site can be suspended, lifted, settled (held
 *       or reported) and its cooling-off ended ON THAT TEST SITE, so it is
 *       never stuck; live's held list says where such a code is settled.
 *   L4  A test copy's email job that stops before upgrade 0042 says only
 *       that, not also "could not start ... auth_creds.php".
 *   Info  Live's watch counts a test site's held and still-being-made codes;
 *         one copy's failed count does not stop the others; a daily run with
 *         no link-safety key does not count as having re-checked.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 round 28)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_site_copy_rows.php');
requireFn('fn_dynamic_qr_takedown.php');

$r28Root = dirname(CUERCODE_FUNCTIONS_DIR, 3) . DIRECTORY_SEPARATOR;
$r28Site = dirname(CUERCODE_FUNCTIONS_DIR) . DIRECTORY_SEPARATOR;
$r28Real = siteCopyAccountFactsFromRow(['userID' => 7, 'roleID' => 3, 'status' => 'active', 'isTestAccount' => 0, 'testerSites' => 'alpha']);
$r28Test = siteCopyAccountFactsFromRow(['userID' => 8, 'roleID' => 3, 'status' => 'active', 'isTestAccount' => 1, 'testerSites' => '']);

// ==============================================================================
// L2: a test site's own codes are settled there
// ==============================================================================
assertEquals('', siteCopyCodeActionRefusalFor('alpha', 'alpha', $r28Real), 'L2: alpha may act on a code made on alpha, even a real member\'s (it exists only there)');
assertEquals('', siteCopyCodeActionRefusalFor('rc', 'rc', null), 'L2: ... even when the owner cannot be read');
assertContains('decision 0078', siteCopyCodeActionRefusalFor('alpha', 'live', $r28Real), 'L2: alpha still refuses a live code of a real member');
assertContains('decision 0078', siteCopyCodeActionRefusalFor('alpha', 'beta', $r28Real), 'L2: ... and another test site\'s code');
assertEquals('', siteCopyCodeActionRefusalFor('alpha', 'live', $r28Test), 'L2: a test account\'s live code may be acted on from alpha (decision 0078)');
assertContains('decision 0078', siteCopyCodeActionRefusalFor('beta', '', $r28Real), 'L2: a code that cannot be read counts as not this site\'s');
assertEquals('', siteCopyCodeActionRefusalFor('live', 'alpha', $r28Real), 'L2: live is unchanged here (its own foreign-copy rule refuses another copy\'s code later)');
assertEquals('', siteCopyCodeActionRefusal(123, 'live'), 'L2: live reads nothing');
$r28CodeCalls = 0;
foreach (['fn_dynamic_qr_held.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_changes.php', 'fn_abuse_reports.php'] as $r28File) {
    $r28CodeCalls += substr_count((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $r28File), '$memberRefusal = siteCopyCodeActionRefusal(');
}
assertEquals(6, $r28CodeCalls, 'L2: held codes, suspend, lift, block one more address (#225), cooling-off and report status use the code rule');
$r28Held = (string) file_get_contents($r28Site . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'held-codes' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(str_contains($r28Held, '$heldForeign  = ($heldMadeOn !== siteCopyValuesCopy());') && str_contains($r28Held, 'It is not stuck: it waits for that site.'), 'L2: the held list says where another copy\'s code is settled, and offers no buttons for it');

// ==============================================================================
// L4: the email job's early stop says only what happened
// ==============================================================================
$r28Runner = (string) file_get_contents($r28Site . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
$r28Block  = substr($r28Runner, (int) strpos($r28Runner, 'if ($siteCopyDatabaseRefusal !== \'\') {'), 900);
$r28ExitAt = strpos($r28Block, 'exit(1);');
assertTrue($r28ExitAt !== false && (int) strpos($r28Block, "define('CUERCODE_EMAIL_RUNNER_READY', true);") < $r28ExitAt && (int) strpos($r28Block, "define('CUERCODE_EMAIL_RUNNER_FINISHED', true);") < $r28ExitAt && strpos($r28Block, "define('CUERCODE_EMAIL_RUNNER_READY'") !== false, 'L4: both flags are set before the early exit, so the "could not start" message does not follow');

// ==============================================================================
// L1: never upload a program older than e0455dd
// ==============================================================================
$r28Deploy = (string) file_get_contents($r28Root . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'sftp-deploy.sh');
assertTrue(str_contains($r28Deploy, "grep -q 'function siteCopyRowTag(' \"\${ROW_TAG_FILE}\"") && str_contains($r28Deploy, 'older than e0455dd'), 'L1: the upload refuses a program without the row tags');
assertTrue(strpos($r28Deploy, 'older than e0455dd') < strpos($r28Deploy, 'SFTP_KNOWN_HOSTS has no entry'), 'L1: ... before it connects to the server');
assertContains('older than e0455dd', (string) file_get_contents($r28Root . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'test-sftp-deploy.sh'), 'L1: the upload test tries an old program');
assertContains('no copy of the site (live, alpha, beta or rc) may run program code older than commit `e0455dd`', (string) file_get_contents($r28Root . 'docs' . DIRECTORY_SEPARATOR . 'INSTALL.md'), 'L1: the release rule is written in INSTALL.md');

// ==============================================================================
// Info: the watch and the daily note
// ==============================================================================
$r28Lines = dynamicQrCopyJobsWatchLines('beta', ['takedowns' => 0, 'erasures' => 0, 'liveChecks' => 0, 'working' => 0, 'pending' => 2, 'held' => 3], 'stopped');
assertTrue(count($r28Lines) === 3 && str_contains($r28Lines[0], '3 dynamic code(s) are held') && str_contains($r28Lines[1], '2 dynamic code(s) there are still being made'), 'Info: held and still-being-made codes of a test site are reported (plus what to do)');
assertEquals([], dynamicQrCopyJobsWatchLines('beta', ['takedowns' => 0, 'erasures' => 0, 'liveChecks' => 0, 'working' => 0, 'pending' => 2, 'held' => 0], ''), 'Info: codes being made while the jobs run are normal: nothing to say');
$r28Takedown = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php');
$r28Watch = substr($r28Takedown, (int) strpos($r28Takedown, 'function dynamicQrCopyJobsWatch('), 6000);
assertTrue(str_contains($r28Watch, "logError('error', 'The watch on a test site\\'s codes could not count them'") && str_contains($r28Watch, "            continue;\n        }"), 'Info: one copy\'s failed count is logged and the watch carries on with the others');
$r28Daily = (string) file_get_contents($r28Site . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'dynamic_qr_daily.php');
assertContains("if (\$dailyRecheck['ok'] === true && \$dailyRecheck['skipped'] !== 'not_configured' && \$dailyRecheck['skipped'] !== 'copy_unknown') {", $r28Daily, 'Info: a daily run with no working link-safety key does not count as having re-checked');
