<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Which copy of the site is this? (#210 P1)
 * ==============================================================================
 *
 * Path: tests/test_site_copy.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. A copy is known from its folder name (live, alpha, beta, rc), else from
 *      its .cuercode-copy marker file; a marker that is not a copy name, a
 *      marker that names another copy, or a cron line or credentials file
 *      naming another copy all make it "unknown"; so does finding nothing.
 *   2. The developer variable CUERCODE_DEV_SITE_COPY works only where the
 *      folder and marker say nothing, and only on the command line and PHP's
 *      own development server; the cron variable is never read for a web page.
 *   3. Nothing from a web request (headers, address) is read.
 *   4. Unknown copies save nothing and run no jobs; test copies save nothing
 *      and run no jobs yet (they share the live database, decision 0073).
 *   5. The real cron jobs stop, before connecting to anything, on an unknown
 *      or test copy; the page-shutdown email sending asks first too; the old
 *      guesses are gone; the version label follows the copy.
 *   6. An unmarked developer checkout is "unknown" unless the developer says
 *      otherwise (the test runners say "live").
 *
 *   NO DATABASE IS OPENED. The child processes stop before the start-up code.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P1)
 * @see         web/CueRCode.net/_functions/fn_site_copy.php
 */

requireFn('fn_site_copy.php');

// ==============================================================================
// 🧰 A throwaway folder per case: <tmp>/<name>/[.cuercode-copy]
// ==============================================================================
$scBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_site_copy_' . bin2hex(random_bytes(6));
mkdir($scBase, 0700);
$scMade = [];

/**
 * 📁 Make a copy folder called $name (inside its own case folder), with the
 *    marker text when given (null = no marker, true = a folder in its place).
 */
$scFolder = static function (string $name, string|bool|null $marker) use ($scBase, &$scMade): string {
    $case = $scBase . DIRECTORY_SEPARATOR . 'case' . count($scMade);
    $root = $case . DIRECTORY_SEPARATOR . $name;
    mkdir($root, 0700, true);
    if ($marker === true) {
        mkdir($root . DIRECTORY_SEPARATOR . '.cuercode-copy', 0700);
    } elseif (is_string($marker)) {
        file_put_contents($root . DIRECTORY_SEPARATOR . '.cuercode-copy', $marker);
    }
    $scMade[] = $case;
    return $root;
};

// ==============================================================================
// ✅ 1. Folder name, then marker; disagreement or nothing = unknown
// ==============================================================================
foreach (['live', 'alpha', 'beta', 'rc'] as $scName) {
    assertEquals(['copy' => $scName, 'reason' => 'folder'], siteCopyWorkOut($scFolder($scName, null), []), 'a copy folder named ' . $scName . ' is the ' . $scName . ' copy');
    assertEquals(['copy' => $scName, 'reason' => 'folder'], siteCopyWorkOut($scFolder($scName, $scName . "\n"), []), '...and its marker may agree');
}
assertEquals(['copy' => 'unknown', 'reason' => 'nothing'], siteCopyWorkOut($scFolder('web', null), []), 'a checkout folder ("web") with no marker is unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'nothing'], siteCopyWorkOut($scFolder('Live', null), []), 'folder names are exact (Live is not live)');
assertEquals(['copy' => 'beta', 'reason' => 'marker'], siteCopyWorkOut($scFolder('web', 'beta'), []), 'otherwise the marker file names the copy');
assertEquals(['copy' => 'alpha', 'reason' => 'marker'], siteCopyWorkOut($scFolder('renamed', "  alpha  \r\nanything else\n"), []), '...from its first line, spaces and line endings ignored');
// 🧾 Round 27 L1: capitals and a byte-order mark are tolerated; an empty
//    marker leaves a correct folder name in charge; a marker naming a
//    DIFFERENT copy still means unknown.
assertEquals(['copy' => 'alpha', 'reason' => 'marker'], siteCopyWorkOut($scFolder('web', 'Alpha'), []), 'round 27 L1: a marker in capitals names that copy');
assertEquals(['copy' => 'beta', 'reason' => 'marker'], siteCopyWorkOut($scFolder('web', "\xEF\xBB\xBFbeta\n"), []), 'round 27 L1: a marker with a byte-order mark names that copy');
assertEquals(['copy' => 'live', 'reason' => 'folder'], siteCopyWorkOut($scFolder('live', "\xEF\xBB\xBFLIVE\r\n"), []), 'round 27 L1: a live folder with a byte-order-marked "LIVE" marker is live');
assertEquals(['copy' => 'live', 'reason' => 'folder'], siteCopyWorkOut($scFolder('live', ''), []), 'round 27 L1: a correctly named folder wins over an empty marker');
assertEquals(['copy' => 'rc', 'reason' => 'folder'], siteCopyWorkOut($scFolder('rc', "  \n"), []), 'round 27 L1: ...also one holding only spaces');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_disagrees'], siteCopyWorkOut($scFolder('live', 'Beta'), []), 'round 27 L1: a marker naming a different copy (in any capitals) still means unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_not_a_copy'], siteCopyWorkOut($scFolder('web', ''), []), 'an empty marker is not a copy name');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_not_a_copy'], siteCopyWorkOut($scFolder('web', 'staging'), []), 'any other word is not a copy name');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_not_a_copy'], siteCopyWorkOut($scFolder('web', true), []), 'a folder where the marker should be is a mistake');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_not_a_copy'], siteCopyWorkOut($scFolder('live', 'nonsense'), []), 'a bad marker makes even a live folder unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_disagrees'], siteCopyWorkOut($scFolder('alpha', 'live'), []), 'a folder and marker naming different copies: unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'marker_not_a_copy'], siteCopyWorkOut($scFolder('web', str_repeat(' ', 70) . 'live'), []), 'only the first 64 bytes are read (a long first line is not a copy name)');

// 🔍 The optional declarations must agree.
$scAlpha = $scFolder('alpha', null);
assertEquals('alpha', siteCopyWorkOut($scAlpha, ['cron' => 'alpha', 'credentials' => 'alpha'])['copy'], 'a cron line and credentials naming the same copy agree');
assertEquals(['copy' => 'unknown', 'reason' => 'cron_disagrees'], siteCopyWorkOut($scAlpha, ['cron' => 'live']), 'a cron line naming another copy: unknown (an alpha path run by a live cron line)');
assertEquals(['copy' => 'unknown', 'reason' => 'cron_disagrees'], siteCopyWorkOut($scAlpha, ['cron' => 'ALPHA']), 'the cron line must name the copy exactly');
assertEquals(['copy' => 'unknown', 'reason' => 'credentials_disagree'], siteCopyWorkOut($scAlpha, ['credentials' => 'beta']), 'credentials naming another copy: unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'credentials_disagree'], siteCopyWorkOut($scAlpha, ['credentials' => '(not text)']), 'credentials whose value is not text: unknown');
assertEquals(['copy' => 'unknown', 'reason' => 'nothing'], siteCopyWorkOut($scFolder('web', null), ['cron' => 'live', 'credentials' => 'live']), 'declarations alone never decide the copy');

// ==============================================================================
// ✅ 2. The developer variable, and where declarations are read
// ==============================================================================
assertEquals(['copy' => 'live', 'reason' => 'developer'], siteCopyWorkOut($scFolder('web', null), [], 'live'), 'a developer checkout may say it is live');
assertEquals(['copy' => 'unknown', 'reason' => 'developer_not_a_copy'], siteCopyWorkOut($scFolder('web', null), [], 'staging'), '...but only with a copy name');
assertEquals(['copy' => 'beta', 'reason' => 'folder'], siteCopyWorkOut($scFolder('beta', null), [], 'live'), 'the developer variable never overrides a copy folder');
assertEquals(['copy' => 'alpha', 'reason' => 'marker'], siteCopyWorkOut($scFolder('web', 'alpha'), [], 'live'), '...nor a marker file');
assertEquals(['copy' => 'unknown', 'reason' => 'cron_disagrees'], siteCopyWorkOut($scFolder('web', null), ['cron' => 'alpha'], 'live'), '...and the declarations still have to agree with it');

$scCronBefore = getenv('CUERCODE_SITE_COPY');
putenv('CUERCODE_SITE_COPY=alpha');
assertTrue(!isset(siteCopyDeclarations(false)['cron']), 'the cron variable is never read for a web page');
$scDeclared = siteCopyDeclarations(true);
assertTrue(isset($scDeclared['cron']) && $scDeclared['cron'] === 'alpha', '...and is read on the command line');
putenv('CUERCODE_SITE_COPY=   ');
assertTrue(!isset(siteCopyDeclarations(true)['cron']), 'an empty cron variable counts as not set');
// 🔤 Round 22 L3: a cron line written in capitals still names the copy.
putenv('CUERCODE_SITE_COPY= Live ');
$scDeclared = siteCopyDeclarations(true);
assertTrue(isset($scDeclared['cron']) && $scDeclared['cron'] === 'live', 'L3: CUERCODE_SITE_COPY=Live is read as live');
assertEquals(['copy' => 'live', 'reason' => 'folder'], siteCopyWorkOut($scFolder('live', null), $scDeclared), 'L3: ...so the live copy is not turned into "unknown" by it');
// 📣 Round 22 L4: the advice for an unknown copy names every place to check.
assertContains('_auth_keys/auth_creds.php', siteCopyUnknownAdvice(), 'L4: the unknown-copy advice names the credentials file');
assertContains('CUERCODE_SITE_COPY=live', siteCopyUnknownAdvice(), 'L4: ...and the cron line');
if ($scCronBefore === false) {
    putenv('CUERCODE_SITE_COPY');
} else {
    putenv('CUERCODE_SITE_COPY=' . $scCronBefore);
}

// ==============================================================================
// ✅ 3. Never from the request
// ==============================================================================
$scSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy.php');
$scCode   = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $scSource);
assertEquals(0, preg_match('/HTTP_|getallheaders|apache_request_headers|\$_GET|\$_POST|\$_REQUEST|\$_COOKIE|REQUEST_URI|SERVER_NAME/', $scCode), 'fn_site_copy.php reads nothing a visitor sends');
assertEquals(2, substr_count($scCode, '$_SERVER'), '...$_SERVER appears only in the direct-access guard (SCRIPT_FILENAME)');
assertContains("if (\$sapi === 'cli' || \$sapi === 'cli-server') {", $scCode, 'the developer variable is read only on the command line and PHP\'s development server');

// ==============================================================================
// ✅ 4. What each copy may do
// ==============================================================================
assertTrue(siteCopyIsKnown('rc') && !siteCopyIsKnown('unknown') && !siteCopyIsKnown(''), 'rc is a copy; unknown and empty are not');
assertTrue(siteCopyIsTest('alpha') && siteCopyIsTest('beta') && siteCopyIsTest('rc') && !siteCopyIsTest('live') && !siteCopyIsTest('unknown'), 'alpha, beta and rc are the test copies');
assertTrue(siteCopyMayRunJobs('live'), 'the live copy runs the timed jobs');
foreach (['alpha', 'beta', 'rc'] as $scName) {
    // ⏱️ #210 P5: a test copy runs its jobs on its OWN rows (upgrade 0042,
    //    checked once the database is open: siteCopyJobDatabaseRefusal()).
    assertTrue(siteCopyMayRunJobs($scName), $scName . ': runs its own timed jobs (#210 P5)');
    assertFalse(siteCopyRunsSharedJobs($scName), $scName . ': ...but never the clean-ups, the daily email or the alerts (live only)');
    assertEquals($scName . ':job:dynamic_minute_ran', siteCopyScopedName('job:dynamic_minute_ran', $scName), $scName . ': its locks and notes have names of their own');
}
assertFalse(siteCopyMayRunJobs('unknown'), 'unknown: no timed jobs');
assertTrue(siteCopyRunsSharedJobs('live'), 'the live copy runs the clean-ups, the daily email and the alerts');
assertEquals('job:dynamic_minute_ran', siteCopyScopedName('job:dynamic_minute_ran', 'live'), 'live keeps every name it had');
foreach (['alpha', 'beta', 'rc', 'unknown'] as $scName) {
    assertTrue(siteCopySaveRefusal($scName) !== '', $scName . ': saving settings, plans, prices and limits is refused');
}
assertEquals('', siteCopySaveRefusal('live'), 'the live copy may save');
assertEquals('', siteCopyJobRefusal('live'), '...and run jobs');
assertContains('cannot tell which copy it is', siteCopySaveRefusal('unknown'), 'the unknown refusal says why');
assertContains('.cuercode-copy', siteCopySaveRefusal('unknown'), '...and how to fix it');
assertContains('release-candidate test site', siteCopySaveRefusal('rc'), 'a test copy\'s refusal names it in plain words');
assertContains('live site', siteCopySaveRefusal('beta'), '...and says where to make the change');
assertEquals('', siteCopyJobRefusal('beta'), 'a test copy passes the first gate (its database gate comes after the start-up code)');
assertContains('CUERCODE_SITE_COPY=live', siteCopyJobRefusal('unknown'), 'the unknown cron email names the cron variable the owner may have used');

// 🔌 Every place that saves or runs a job asks first.
$scRead = static function (string $file, string $function, int $length): string {
    $text = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $file);
    return substr($text, (int) strpos($text, 'function ' . $function . '('), $length);
};
$scSave = $scRead('fn_admin_settings.php', 'adminSaveSetting', 4000);
// 🧪 #210 P3: settings ask the per-copy rule (siteCopySettingSaveRefusal()), plans and limits the P1 rule.
assertTrue(strpos($scSave, 'siteCopySettingSaveRefusal($key)') !== false && strpos($scSave, 'siteCopySettingSaveRefusal($key)') < strpos($scSave, 'adminSettingsKeyIsLocked('), 'one setting: the copy is checked before anything else');
$scSection = $scRead('fn_admin_settings.php', 'adminSettingsSaveSection', 2000);
assertTrue(strpos($scSection, 'siteCopySettingSaveRefusal()') !== false && strpos($scSection, 'siteCopySettingSaveRefusal()') < strpos($scSection, 'begin_transaction()'), 'a settings section: checked before the transaction starts');
$scPlans = $scRead('fn_admin_plans.php', 'adminPlansInTransaction', 2000);
assertTrue(strpos($scPlans, 'siteCopyPlansSaveRefusal()') !== false && strpos($scPlans, 'siteCopyPlansSaveRefusal()') < strpos($scPlans, 'begin_transaction()'), 'every plan and price save: checked before the transaction starts (#210 package B: a test copy saves into its own rows)');
$scLimits = $scRead('fn_admin_limits.php', 'adminSetUserLimitOverride', 3000);
assertTrue(strpos($scLimits, 'siteCopyMemberLimitRefusal(null, $userID)') !== false && strpos($scLimits, 'siteCopyMemberLimitRefusal(null, $userID)') < strpos($scLimits, 'adminTableExists('), 'a person\'s own limit: checked before the database is touched (decision 0078 on a test copy)');
$scShutdown = $scRead('fn_email.php', 'maybeProcessEmailQueueOnShutdown', 4000);
assertTrue(strpos($scShutdown, 'siteCopyMayRunJobs(siteCopyCurrent())') !== false && strpos($scShutdown, 'siteCopyMayRunJobs(siteCopyCurrent())') < strpos($scShutdown, 'register_shutdown_function('), 'the page-shutdown email sending asks before it registers');
$scNav = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'admin_nav.php');
assertContains('siteCopySaveRefusal()', $scNav, 'every admin page shows the red notice when saving is switched off');

// ==============================================================================
// ✅ 5. The real cron jobs stop first; the old guesses are gone
// ==============================================================================
$scCheckoutMarker = CUERCODE_TEST_REPO_ROOT . 'web' . DIRECTORY_SEPARATOR . '.cuercode-copy';
$scRunChild = static function (array $command, array $env): array {
    $pipes   = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        return ['exit' => -1, 'out' => '', 'err' => ''];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'out' => $out, 'err' => $err];
};
// ⚠️ Only when this checkout has NO marker file: then, without the developer
//    variable, the copy is certainly "unknown" (or "alpha" when set so), and
//    both jobs stop before the start-up code - no database, no email.
if (!file_exists($scCheckoutMarker)) {
    $scBareEnv  = ['PATH' => (string) getenv('PATH')];
    $scAlphaEnv = $scBareEnv + ['CUERCODE_DEV_SITE_COPY' => 'alpha'];
    $scCron     = CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR;
    foreach (['process_email_queue.php' => 'CueRCode email queue: ', 'dynamic_qr_daily.php' => 'CueRCode daily dynamic-code job: '] as $scJob => $scPrefix) {
        $scResult = $scRunChild([PHP_BINARY, $scCron . $scJob, '--quiet'], $scBareEnv);
        assertEquals(1, $scResult['exit'], $scJob . ': an unmarked checkout (unknown copy) stops with exit 1');
        assertContains($scPrefix . 'Nothing was run, because this copy of the site cannot tell which copy it is', $scResult['err'], $scJob . ': ...and says why on the error output');
        // ⏱️ #210 P5: a test copy passes the first gate and goes on to the
        //    start-up code (here it stops there: no credentials file); its
        //    database gate is proved in site_copy_jobs_real_mysql.php.
        $scResult = $scRunChild([PHP_BINARY, $scCron . $scJob, '--quiet'], $scAlphaEnv);
        assertFalse(str_contains($scResult['err'], 'cannot tell which copy it is'), $scJob . ': a test copy is not stopped as unknown');
        assertContains('Database credentials not found', $scResult['err'], $scJob . ': ...it goes on to the start-up code'); 
        $scResult = $scRunChild([PHP_BINARY, $scCron . $scJob, '--help'], $scBareEnv);
        assertEquals(0, $scResult['exit'], $scJob . ': --help still works on any copy');
    }

    // 🧑‍💻 6. How an unmarked developer checkout behaves.
    $scProbe = '$_SERVER["SCRIPT_FILENAME"] = "probe"; require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy.php', true) . '; echo json_encode(siteCopyDetails());';
    $scResult = $scRunChild([PHP_BINARY, '-r', $scProbe], $scBareEnv);
    assertEquals('{"copy":"unknown","reason":"nothing"}', trim($scResult['out']), 'an unmarked developer checkout is unknown');
    $scResult = $scRunChild([PHP_BINARY, '-r', $scProbe], $scBareEnv + ['CUERCODE_DEV_SITE_COPY' => 'live']);
    assertEquals('{"copy":"live","reason":"developer"}', trim($scResult['out']), '...and live when the developer (or a test runner) says so');
    $scResult = $scRunChild([PHP_BINARY, '-r', $scProbe], $scBareEnv + ['CUERCODE_DEV_SITE_COPY' => 'live', 'CUERCODE_SITE_COPY' => 'alpha']);
    assertEquals('{"copy":"unknown","reason":"cron_disagrees"}', trim($scResult['out']), '...and unknown when a cron variable disagrees');

    // 🏷️ The version label follows the copy.
    $scVersion = '$app = []; include ' . var_export(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'infoAppVer.php', true) . '; echo json_encode($app["Application"]["Version"]["Development"]["Status"]);';
    foreach (['alpha' => '"Alpha"', 'beta' => '"Beta"', 'rc' => '"Release Candidate"', 'live' => 'null'] as $scName => $scLabel) {
        $scResult = $scRunChild([PHP_BINARY, '-r', $scVersion], $scBareEnv + ['CUERCODE_DEV_SITE_COPY' => $scName]);
        assertEquals($scLabel, trim($scResult['out']), 'infoAppVer.php: the ' . $scName . ' copy is labelled ' . $scLabel);
    }
} else {
    assertTrue(true, 'child-process checks skipped: this checkout has its own web/.cuercode-copy');
}

$scGo2 = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php');
assertFalse(str_contains($scGo2, 'function go2mylinkTestCopyName(') || str_contains($scGo2, 'function go2mylinkSiteCopyMarker('), 'the old guesses (web folder name, site address, cron variable alone) are gone');
$scVersionSource = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'infoAppVer.php');
assertFalse(str_contains($scVersionSource, "strpos(__DIR__, 'public_html_dev_alpha')"), 'infoAppVer.php no longer guesses from the web folder name');

// ==============================================================================
// 🧹 Remove the throwaway folders (made above only)
// ==============================================================================
$scIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($scBase, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($scIterator as $scItem) {
    if ($scItem->isDir()) {
        rmdir($scItem->getPathname());
    } else {
        unlink($scItem->getPathname());
    }
}
rmdir($scBase);
