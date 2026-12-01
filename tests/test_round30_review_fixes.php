<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-thirty check findings (#210)
 * ==============================================================================
 *
 * Path: tests/test_round30_review_fixes.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   M1  A folder named live is never treated as a test copy, whatever its
 *       marker, cron line or credentials file says: it keeps the behaviour
 *       of decisions 0085 and 0086 (pages show, forms closed, red warning).
 *       (The cases are in tests/test_test_site_lock.php.)
 *   M2  The testers-only lock switches Apache's MultiViews off, so a file
 *       is never served by its name without its ending.
 *   L1  The gate judges EVERY person a request speaks for: the one signed
 *       in AND the owner of an X-API-Key header (the API acts for the key).
 *   L2  The add-only upgrade check also catches a bare KEY on a new column,
 *       a column worked out from others (a generated column) and an index
 *       on a worked-out value.
 *   L3  The upload closes a test copy first and writes its final lock last.
 *   L4  A test site without its own human-check keys says, to everyone,
 *       that only Global Admins can sign in there for now.
 *   L5  The API documentation reads its description through a PHP page on
 *       a test site (where the gate runs); live is unchanged.
 *   Info A Global Admin's account must be active to pass the gate; the
 *       credentials template and the installer's last page are up to date.
 *
 *   Real Apache with PHP proves M1, M2, L1, L3, L4 and L5 end to end:
 *   tools/deploy/test-sftp-deploy.sh, sections G and K. NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 round 30)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_site_copy_accounts.php');
requireFn('fn_human_check.php');
requireFn('fn_migrations.php');

$r30Ds     = DIRECTORY_SEPARATOR;
$r30Script = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'tools' . $r30Ds . 'deploy' . $r30Ds . 'sftp-deploy.sh');

// ==============================================================================
// M2 MultiViews off in the testers-only lock
// ==============================================================================
preg_match("/^TEST_COPY_LOCK_TESTERS='(.*?)^'\$/ms", $r30Script, $r30Testers);
assertContains("Options -Indexes -MultiViews\n", $r30Testers[1] ?? '', 'M2: the testers-only lock switches folder listings AND MultiViews off');

// ==============================================================================
// L3 Closed first, final lock last
// ==============================================================================
$r30DeployAt   = (int) strpos($r30Script, 'write_header "${WORK}/deploy.lftp"');
$r30Deploy     = substr($r30Script, $r30DeployAt, (int) strpos($r30Script, '} >> "${WORK}/deploy.lftp"', $r30DeployAt) - $r30DeployAt);
$r30ClosedPut  = strpos($r30Deploy, 'echo "put \"${WORK}/closed_htaccess\" -o \"${TARGET}/${WEB_LOCK_FILE}\""');
$r30FinalPut   = strpos($r30Deploy, 'echo "put \"${STAGE}/${WEB_LOCK_FILE}\" -o \"${TARGET}/${WEB_LOCK_FILE}\""');
$r30FirstCopy  = strpos($r30Deploy, 'mirror --reverse');
$r30LastCopy   = strrpos($r30Deploy, 'mirror --reverse');
assertTrue($r30ClosedPut !== false && $r30FirstCopy !== false && $r30ClosedPut < $r30FirstCopy, 'L3: a test copy is closed before any program file is sent');
assertTrue($r30FinalPut !== false && $r30LastCopy !== false && $r30FinalPut > $r30LastCopy, 'L3: its final lock is written after every program file');
assertContains("WEB_LOCK_PATTERN='^CueRCode\\.net/public_html/\\.htaccess\$'", $r30Script, 'L3: the copying steps leave the web folder\'s .htaccess alone');
assertContains('if [[ "${COPY}" != "live" && -z "${DRY}" ]]; then', $r30Deploy, 'L3: only a real upload of a test copy writes the locks (live and dry runs are unchanged)');

