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
// L1 Every person a request speaks for is judged
// ==============================================================================
$r30Facts = static function (int $roleID, string $sites, string $status = 'active'): ?array {
    return siteCopyAccountFactsFromRow(['userID' => 7, 'roleID' => $roleID, 'status' => $status, 'isTestAccount' => 0, 'testerSites' => $sites]);
};
$r30Admin  = $r30Facts(1, '');
$r30Tester = $r30Facts(3, 'alpha');
$r30Member = $r30Facts(3, '');
$r30Gate = [
    // copy, address, identities, let in?, what
    ['alpha', '/', [], false, 'nobody signed in and no key: refused'],
    ['alpha', '/', [$r30Admin], true, 'a Global Admin signed in: let in'],
    ['alpha', '/api/v1/qrcodes', [$r30Admin, $r30Member], false, 'a Global Admin signed in with a MEMBER\'s key: refused (the API acts for the key\'s owner)'],
    ['alpha', '/api/v1/qrcodes', [$r30Admin, null], false, 'a Global Admin signed in with a key that is not a working key: refused'],
    ['alpha', '/api/v1/qrcodes', [$r30Tester, $r30Admin], true, 'the tester signed in with a Global Admin\'s key: let in'],
    ['alpha', '/api/v1/auth/login', [$r30Admin, null], true, 'the sign-in route stays open'],
    ['beta', '/', [$r30Tester], false, 'the alpha tester on beta: refused'],
    ['live', '/api/v1/qrcodes', [$r30Member, null], true, 'live is not gated'],
];
foreach ($r30Gate as [$r30Copy, $r30Uri, $r30Who, $r30Allow, $r30What]) {
    assertEquals($r30Allow, siteCopyTesterGateDecisionForAll($r30Copy, $r30Uri, $r30Who)['allow'], 'L1: ' . $r30What);
}
assertEquals(
    siteCopyAccountMayEnterRefusal('alpha', $r30Member),
    siteCopyTesterGateDecisionForAll('alpha', '/api/v1/qrcodes', [$r30Admin, $r30Member])['reason'],
    'L1: the reason given is the refused person\'s'
);
$r30Accounts = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php');
$r30GateAt   = (int) strpos($r30Accounts, 'function siteCopyTesterGate(');
$r30GateBody = substr($r30Accounts, $r30GateAt, (int) strpos($r30Accounts, 'function siteCopyUnknownTestRefusal(') - $r30GateAt);
assertFalse(str_contains($r30GateBody, '} elseif (isset($_SERVER[\'HTTP_X_API_KEY\'])'), 'L1: the key is no longer looked at only when nobody is signed in');
assertContains('siteCopyTesterGateDecisionForAll($copy, $uri, $identities)', $r30GateBody, 'L1: the gate decides on everyone the request speaks for');

// ==============================================================================
// L2 More things that are not "only adding"
// ==============================================================================
$r30Def = static function (array $step): array {
    return ['key' => '0099_x', 'description' => 'x', 'steps' => [$step]];
};
$r30Waits = [
    'a bare KEY (the same as PRIMARY KEY)' => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT NULL KEY'],
    'a stored generated column'            => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT GENERATED ALWAYS AS (`a` + 1) STORED'],
    'a short generated column'             => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT AS (`a` * 2) VIRTUAL NULL'],
    'an index on a worked-out value'       => ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` ((`a` + 1))'],
];
foreach ($r30Waits as $r30What => $r30Step) {
    assertEquals([], migrationValidateDefinition($r30Def($r30Step), '0099_x'), 'L2: ' . $r30What . ' is a valid step (so only the add-only check can stop it)');
    assertTrue(migrationAddOnlyProblems($r30Def($r30Step)) !== [], 'L2: ' . $r30What . ' waits for the live site');
}
$r30Adds = [
    'key words only in a comment' => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT NULL COMMENT \'not a KEY, not GENERATED AS anything\''],
    'columns named `key` and `as`' => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'key', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `key` INT NULL AFTER `as`'],
    'an ordinary index'           => ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` (`a`, `b`)'],
];
foreach ($r30Adds as $r30What => $r30Step) {
    assertEquals([], migrationAddOnlyProblems($r30Def($r30Step)), 'L2: ' . $r30What . ' still only adds');
}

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

// ==============================================================================
// L4 A plain notice on a test site without its own human-check keys
// ==============================================================================
$r30NoKeys = ['choice' => 'auto', 'keys' => []];
foreach (array_keys(humanCheckProviders()) as $r30Provider) {
    $r30NoKeys['keys'][$r30Provider] = ['siteKey' => '', 'secret' => '', 'unreadable' => false];
}
assertContains('only Global Admins can sign in here', humanCheckTestSiteSignInNotice($r30NoKeys, 'alpha'), 'L4: alpha without keys says so');
assertEquals('', humanCheckTestSiteSignInNotice($r30NoKeys, 'live'), 'L4: live says nothing of the kind');
assertEquals('', humanCheckTestSiteSignInNotice(['choice' => 'none'] + $r30NoKeys, 'beta'), 'L4: nor a test site with the check switched off everywhere');
assertEquals('', humanCheckTestSiteSignInNotice($r30NoKeys, 'unknown'), 'L4: nor a copy that cannot tell which it is (its own message applies)');
$r30Login = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r30Ds . 'login' . $r30Ds . 'index.php');
assertContains('humanCheckTestSiteSignInNotice()', $r30Login, 'L4: the sign-in page shows it');

// ==============================================================================
// L5 The API documentation on a test site
// ==============================================================================
foreach (['alpha', 'beta', 'rc'] as $r30Copy) {
    assertEquals('/api/docs/openapi.php', siteCopyApiSpecUrl($r30Copy), 'L5: ' . $r30Copy . ' reads the description through the gated page');
}
foreach (['live', 'unknown'] as $r30Copy) {
    assertEquals('/api/v1/openapi.json', siteCopyApiSpecUrl($r30Copy), 'L5: ' . $r30Copy . ' reads the file itself, as before');
}
$r30SpecPage = CUERCODE_SITE_ROOT . 'public_html' . $r30Ds . 'api' . $r30Ds . 'docs' . $r30Ds . 'openapi.php';
assertTrue(is_file($r30SpecPage), 'L5: the gated description page exists');
$r30SpecText = (string) @file_get_contents($r30SpecPage);
assertContains("require_once __DIR__ . '/../../../_includes/bootstrap.php';", $r30SpecText, 'L5: it loads the start-up file, so the gate runs first');
assertContains("'openapi.json'", $r30SpecText, 'L5: it answers with the description file');
$r30Docs = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r30Ds . 'api' . $r30Ds . 'docs' . $r30Ds . 'index.php');
assertFalse(str_contains($r30Docs, "url: '/api/v1/openapi.json'"), 'L5: the docs page no longer names the file itself');
assertContains('siteCopyApiSpecUrl(', $r30Docs, 'L5: it asks which address to read');

// ==============================================================================
// Info A Global Admin must be active to pass the gate as one
// ==============================================================================
assertFalse($r30Facts(1, '', 'pending')['isGlobalAdmin'], 'Info: a Global Admin whose account is not active yet does not pass the gate as one');
assertTrue($r30Facts(1, '', 'active')['isGlobalAdmin'], 'Info: an active one does');

// ==============================================================================
// Docs The credentials template and the installer's last page
// ==============================================================================
$r30Template = (string) file_get_contents(CUERCODE_SITE_ROOT . '_auth_keys' . $r30Ds . 'auth_creds.example.php.dist');
assertContains("'live', 'alpha', 'beta' or 'rc'", $r30Template, 'Info: the template names all four copies');
assertFalse(str_contains($r30Template, 'When the copies share one file'), 'Info: it no longer describes copies sharing one credentials file');
assertContains('copying', $r30Template, 'Info: it warns about copying the file between copies');
$r30Installer = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r30Ds . 'install' . $r30Ds . 'index.php');
assertFalse(str_contains($r30Installer, 'Do not delete the folder: the next deploy puts it back.'), 'INSTALL: after a successful install the page no longer says the next upload puts the folder back (on alpha, with the lock written, it removes it)');
assertContains('first-admin', $r30Installer, 'INSTALL: its last page names the first-admin step');
