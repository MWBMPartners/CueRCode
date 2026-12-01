<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Opening the test sites to testers, safely (#210 P8)
 * ==============================================================================
 *
 * Path: tests/test_test_site_lock.php
 *
 * WHAT THIS PROVES (plain English), decisions 0073, 0077, 0085, 0086:
 *
 *   1. A copy that cannot tell which copy it is shows a "test copy" sign when
 *      its folder is a test folder, its marker names a test copy, a cron or
 *      credentials line names one, or its web folder carries the test-copy
 *      lock; live with a broken marker and a developer's checkout show none,
 *      so they keep their pages (0085, 0086). Round 30 M1: a folder named
 *      live shows none whatever else says "test", so the live site is never
 *      closed as a test site.
 *   2. The gate closes an unsure test copy to everyone, before it looks at
 *      anyone, and offers no sign-in link then.
 *   3. The upload: a test copy admits testers only when the program's gate
 *      can be relied on (each thing it looks for really is in the program)
 *      and no installer is uploaded; otherwise it is locked to everyone. The
 *      testers lock lets Apache serve only PHP pages, folders (listings off),
 *      addresses with no file, design files under /assets/ by type and four
 *      plain files; both locks carry the words the site reads, and live's
 *      own .htaccess never does.
 *
 *   Real Apache with PHP proves the same end to end, including a broken
 *   marker: tools/deploy/test-sftp-deploy.sh, section G. Uses only a
 *   throwaway folder, which it removes. No database.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         web/CueRCode.net/_functions/fn_site_copy.php - siteCopyTestHints()
 * @see         tools/deploy/sftp-deploy.sh - TEST_COPY_LOCK_TESTERS, GATE_READY
 */

requireFn('fn_site_copy.php');

$tlDs   = DIRECTORY_SEPARATOR;
$tlBase = sys_get_temp_dir() . $tlDs . 'cuercode_lock_test_' . bin2hex(random_bytes(6));

/**
 * 🏗️ A pretend copy folder: <base>/<name>/ with an optional marker and an
 *    optional public_html/.htaccess.
 *
 * @param string      $base     The throwaway folder
 * @param string      $name     The copy folder's name
 * @param string|null $marker   The marker file's text (null = none)
 * @param string|null $htaccess The web folder's .htaccess (null = none)
 * @return string The copy folder
 */
function testSiteLockCopy(string $base, string $name, ?string $marker, ?string $htaccess): string
{
    $root = $base . DIRECTORY_SEPARATOR . $name;
    $web  = $root . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . 'public_html';
    if (!is_dir($web)) {
        mkdir($web, 0700, true);
    }
    @unlink($root . DIRECTORY_SEPARATOR . '.cuercode-copy');
    @unlink($web . DIRECTORY_SEPARATOR . '.htaccess');
    if ($marker !== null) {
        file_put_contents($root . DIRECTORY_SEPARATOR . '.cuercode-copy', $marker);
    }
    if ($htaccess !== null) {
        file_put_contents($web . DIRECTORY_SEPARATOR . '.htaccess', $htaccess);
    }

    return $root;
}

// ==============================================================================
// 1️⃣ Signs of a test copy
// ==============================================================================
$tlLockText = "# 🔒 TEST COPY LOCK (#210) - written by tools/deploy/sftp-deploy.sh\nRequire all denied\n";
$tlCases = [
    // name, marker, htaccess, declared, expected copy, expected hints, what
    ['alpha', "beta\n", null, [], 'unknown', ['folder', 'marker'], 'alpha folder, marker says beta'],
    ['beta', "not-a-copy\n", null, [], 'unknown', ['folder'], 'beta folder, a broken marker'],
    ['rc', "Live\n", null, [], 'unknown', ['folder'], 'rc folder, marker says live'],
    ['alpha', null, null, ['credentials' => 'live'], 'unknown', ['folder'], 'alpha folder, credentials say live'],
    // 🟢 Round 30 M1: a folder named live is never a test copy, whatever its
    //    marker, cron line, credentials file or .htaccess say (0085, 0086).
    ['live', "alpha\n", null, [], 'unknown', [], 'live folder, marker says alpha: no sign, pages still show (round 30 M1)'],
    ['live', "garbage\n", null, [], 'unknown', [], 'live with a broken marker: no sign, pages still show (0085, 0086)'],
    ['live', null, null, ['cron' => 'beta'], 'unknown', [], 'live folder, a cron line naming beta: no sign (round 30 M1)'],
    ['live', null, null, ['credentials' => 'rc'], 'unknown', [], 'live folder, a copied credentials file naming rc: no sign (round 30 M1)'],
    ['live', "beta\n", $tlLockText, ['credentials' => 'alpha'], 'unknown', [], 'live folder, every other sign of a test copy: still none (round 30 M1)'],
    ['alpha-old', null, $tlLockText, [], 'unknown', ['lock'], 'a renamed test folder without its marker: the lock still says test'],
    ['alpha-old', "x\n", "Options -Indexes\n", [], 'unknown', [], 'a renamed folder with no lock and a broken marker: no sign'],
    ['web', null, "RewriteEngine On\n", [], 'unknown', [], 'a developer\'s checkout: no sign'],
    ['alpha', "alpha\n", $tlLockText, [], 'alpha', ['folder', 'marker', 'lock'], 'a correct alpha: known (the gate then checks testers)'],
];
foreach ($tlCases as [$tlName, $tlMarker, $tlHtaccess, $tlDeclared, $tlCopy, $tlHints, $tlWhat]) {
    $tlRoot = testSiteLockCopy($tlBase, $tlName, $tlMarker, $tlHtaccess);
    assertEquals($tlCopy, siteCopyWorkOut($tlRoot, $tlDeclared)['copy'], $tlWhat . ': which copy');
    assertEquals($tlHints, siteCopyTestHints($tlRoot, $tlDeclared), $tlWhat . ': the signs');
}
$tlLong = testSiteLockCopy($tlBase, 'renamed', null, str_repeat("# padding\n", 600) . $tlLockText);
assertEquals([], siteCopyTestHints($tlLong, []), 'only the start of .htaccess is read (the upload writes the lock first)');
assertEquals([], siteCopyUnknownTestHints(), 'this checkout (known as live for the tests) shows no sign');

// ==============================================================================
// 2️⃣ The gate closes an unsure test copy to everyone
// ==============================================================================
$tlAccounts = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php');
$tlGateAt   = (int) strpos($tlAccounts, 'function siteCopyTesterGate(');
$tlUnsureAt = strpos($tlAccounts, 'if (siteCopyUnknownTestHints() !== []) {', $tlGateAt);
$tlLookAt   = strpos($tlAccounts, 'currentUser()', $tlGateAt);
assertTrue($tlUnsureAt !== false && $tlLookAt !== false && $tlUnsureAt < $tlLookAt, 'the gate closes an unsure test copy before it looks at anyone');
assertContains("siteCopyTesterGateRefuse(siteCopyUnknownTestRefusal(), str_starts_with(\$uri, '/api/'), false);", $tlAccounts, '...closed to everyone, with no sign-in link');
requireFn('fn_site_copy_accounts.php');
assertFalse(str_contains(siteCopyUnknownTestRefusal(), '.cuercode-copy'), 'visitors are not told what is wrong on the server');

// ==============================================================================
// 3️⃣ The upload's two locks
// ==============================================================================
$tlScript = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'tools' . $tlDs . 'deploy' . $tlDs . 'sftp-deploy.sh');
preg_match("/^TEST_COPY_LOCK_TESTERS='(.*?)^'\$/ms", $tlScript, $tlTesters);
preg_match("/^TEST_COPY_LOCK_CLOSED='(.*?)^'\$/ms", $tlScript, $tlClosed);
assertTrue(isset($tlTesters[1], $tlClosed[1]), 'the upload has a testers lock and a closed lock');
$tlTestersText = $tlTesters[1] ?? '';
$tlClosedText  = $tlClosed[1] ?? '';
assertContains(CUERCODE_TEST_COPY_LOCK_WORDS, $tlTestersText, 'the testers lock carries the words the site reads');
assertContains(CUERCODE_TEST_COPY_LOCK_WORDS, $tlClosedText, 'so does the closed lock');
assertContains("    Require all denied\n", $tlClosedText, 'the closed lock refuses everyone');
assertFalse(str_contains($tlClosedText, 'Require expr'), '...with nothing let through');
assertContains('Header always set X-Robots-Tag "noindex, nofollow"', $tlTestersText, 'the testers lock keeps search engines out');
assertContains("Options -Indexes -MultiViews\n", $tlTestersText, 'and switches folder listings and MultiViews off (round 30 M2)');
preg_match('/^    Require expr "(.*)"$/m', $tlTestersText, $tlExpr);
$tlExprText = $tlExpr[1] ?? '';
assertEquals(
    "%{REQUEST_FILENAME} =~ /\\.php\$/ || -d %{REQUEST_FILENAME} || ! -e %{REQUEST_FILENAME} || %{REQUEST_URI} =~ m#^/assets/[A-Za-z0-9_/-][A-Za-z0-9._/-]*\\.(css|js|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf)\$# || %{REQUEST_URI} =~ m#^/(robots\\.txt|sw\\.js|manifest\\.json|offline\\.html)\$#",
    $tlExprText,
    'Apache serves only PHP pages, folders, addresses with no file, design files under /assets/ and four plain files'
);
assertFalse(preg_match('/Require (all granted|ip|host|valid-user)/i', $tlTestersText) === 1, 'the testers lock grants nothing else');
assertFalse(str_contains($tlTestersText, "'") || str_contains($tlClosedText, "'"), 'neither lock holds a single quote (the upload script writes each inside single quotes, so one would vanish and break the line)');
assertContains('if [[ "${GATE_READY}" == "yes" && "${INSTALLER}" != "yes" ]]; then', $tlScript, 'testers only when the gate can be relied on and no installer is uploaded');
assertContains('LOCK_TEXT="${TEST_COPY_LOCK_CLOSED}"', $tlScript, 'otherwise the closed lock');
assertContains('echo "lock=${LOCK}"', $tlScript, 'the workflow is told which lock was written');

// 🔍 What the upload looks for really is in the program, so the testers lock
//    is used for this program (and a program without it gets the closed lock,
//    proved by test-sftp-deploy.sh).
$tlSite = dirname(CUERCODE_FUNCTIONS_DIR) . $tlDs;
assertContains("grep -q 'siteCopyTesterGate();' \"\${STAGE}/CueRCode.net/_includes/bootstrap.php\"", $tlScript, 'the upload checks the start-up file runs the gate');
assertContains('siteCopyTesterGate();', (string) file_get_contents($tlSite . '_includes' . $tlDs . 'bootstrap.php'), '...and it does');
assertContains("grep -q 'function siteCopyUnknownTestHints('", $tlScript, 'the upload checks the program can see the signs');
assertContains('function siteCopyUnknownTestHints(', (string) file_get_contents($tlSite . '_functions' . $tlDs . 'fn_site_copy.php'), '...and it can');
assertContains("grep -q 'siteCopyUnknownTestHints() !== \\[\\]'", $tlScript, 'the upload checks the gate closes an unsure test copy');
assertContains('siteCopyUnknownTestHints() !== []', $tlAccounts, '...and it does');
assertFalse(str_contains((string) file_get_contents($tlSite . 'public_html' . $tlDs . '.htaccess'), CUERCODE_TEST_COPY_LOCK_WORDS), 'live\'s own .htaccess never carries the lock words');

// 🧹 Remove the throwaway folder.
$tlItems = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tlBase, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
foreach ($tlItems as $tlItem) {
    if ($tlItem->isDir() && !$tlItem->isLink()) {
        @rmdir($tlItem->getPathname());
    } else {
        @unlink($tlItem->getPathname());
    }
}
@rmdir($tlBase);
assertFalse(file_exists($tlBase), 'the throwaway folder is removed');
