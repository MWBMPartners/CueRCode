<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-four check findings (#214): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round24_review_fixes.php
 *
 *   M1  The upload dates each file by the last commit ON ITS BRANCH that
 *       changed it, merges included, so a file changed only by a merge is
 *       sent (tools/deploy/sftp-deploy.sh; proved on a real SFTP server by
 *       tools/deploy/test-sftp-deploy.sh, section J).
 *   M2  Upgrade 0041 passes the upgrade runner's checks; before it (and with
 *       no database) the takedown clock is the suspension, as before.
 *   M4  The upload refuses a service folder that is a symlink and treats an
 *       unseen copy folder as new only on the server's "No such file".
 *   L1  The .htaccess check (the awk program inside the upload script) is run
 *       here, on this machine's awk, against split words, unusual whitespace
 *       and a byte-order mark.
 *   L2  The upload refuses file names holding a control character.
 *   L3, L4 and the rest of M2 need a database: section H of
 *       tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#214 round twenty-four)
 * @see         .claude/plans/launch-round24-review-report.md
 */

requireFn('fn_migrations.php');
requireFn('fn_dynamic_qr_takedown.php');

$r24Root   = dirname(__DIR__);
$r24Deploy = (string) file_get_contents($r24Root . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'sftp-deploy.sh');

// ==============================================================================
// 🔀 M1, M4, L2 and Info: what the upload script says it does
// ==============================================================================
assertContains("log --no-renames --first-parent --diff-merges=first-parent --format='@@when@@%ct' --name-only -- web", $r24Deploy, 'M1: files are dated along the branch, each merge compared with the branch before it');
assertContains('SFTP_SERVICE_PATH is a symlink on the server', $r24Deploy, 'M4: a service folder that is a symlink stops the upload');
assertContains('did not appear as a folder in the server\'s own listing', $r24Deploy, 'M4: a service folder missing from its own listing stops the upload');
assertContains('echo "cls -ld \"${TARGET}\""', $r24Deploy, 'M4: an unseen copy folder is asked about directly');
assertContains('is on the server but did not appear in the listing of the service folder', $r24Deploy, 'M4: ...and found there after all, the upload stops');
assertContains('line break or another control character', $r24Deploy, 'L2: a file name with a control character is refused before anything is sent');
assertContains('set xfer:temp-file-name .cuercode-partial.*.tmp', $r24Deploy, 'Info: part-written files end in .tmp and are removed by the next upload');

// ==============================================================================
// 🚪 L1 and Info: run the upload's .htaccess check on this machine's awk
// ==============================================================================
$r24Awk = '';
if (preg_match("/^HTACCESS_CHECK='\\n(.*?)'\\n/ms", $r24Deploy, $r24Match) === 1) {
    $r24Awk = $r24Match[1];
}
assertTrue($r24Awk !== '', 'L1: the .htaccess check is found in the upload script');

/**
 * 🚪 Run the upload's .htaccess check on one file's text, the way the script
 *    runs it (LC_ALL=C awk). Returns what it printed ('' = allowed).
 *
 * @param string $program The awk program
 * @param string $text    The .htaccess text
 * @return string|null Null when awk could not be run here
 */
function r24HtaccessCheck(string $program, string $text): ?string
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer214-' . bin2hex(random_bytes(6));
    if (!mkdir($folder, 0700)) {
        return null;
    }
    $file = $folder . DIRECTORY_SEPARATOR . '.htaccess';
    file_put_contents($file, $text);
    $output = [];
    $status = 0;
    exec('env LC_ALL=C awk ' . escapeshellarg($program) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
    unlink($file);
    rmdir($folder);
    if ($status !== 0) {
        return null;
    }

    return implode("\n", $output);
}

$r24Cases = [
    // text => true when the upload must stop
    "Requ\\\nire all granted\n"            => true,
    "Require all \\\ngranted\n"            => true,
    "Require\vall\vgranted\n"              => true,
    "Require\fall granted\n"               => true,
    "\xEF\xBB\xBFRequire all granted\n"    => true,
    "Require\tall\tgranted\r\n"            => true,
    "Require all denied\n"                 => false,
    "\xEF\xBB\xBFRequire all denied\n"     => false,
    "Require\vall\vdenied\n"               => false,
    "# Require all granted\n"              => false,
    "# a comment that runs on \\\nRequire all granted\n" => false,
];
foreach ($r24Cases as $r24Text => $r24MustStop) {
    $r24Said = r24HtaccessCheck($r24Awk, $r24Text);
    $r24Name = 'L1: ' . json_encode($r24Text, JSON_INVALID_UTF8_SUBSTITUTE) . ' is ' . ($r24MustStop ? 'refused' : 'allowed');
    assertTrue($r24Said !== null, $r24Name . ' (awk ran)');
    assertEquals($r24MustStop, $r24Said !== null && $r24Said !== '', $r24Name);
}

// ==============================================================================
// ⏱️ M2: upgrade 0041 and the takedown clock with no database
// ==============================================================================
$r24Definition = require CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0041_takedown_waiting_since.php';
assertEquals([], migrationValidateDefinition($r24Definition, '0041_takedown_waiting_since'), 'M2: upgrade 0041 passes the runner\'s checks');
assertEquals('add_column', $r24Definition['steps'][0]['type'], 'M2: upgrade 0041 only adds a column (decision 0074: a test copy may apply it)');
assertContains('DATETIME NULL', $r24Definition['steps'][0]['sql'], 'M2: the new column starts empty for every code');
assertEquals('`suspendedAt`', dynamicQrTakedownClockSql(), 'M2: before upgrade 0041 the back-off counts from the suspension, as before');
assertEquals('1 = 1', dynamicQrTakedownDueSql()['sql'], 'M2: before upgrade 0009 every takedown is due, as before');
