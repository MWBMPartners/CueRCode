<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests for the FIRST Global Admin on a new shared database (#210)
 * ==============================================================================
 *
 * Path: tests/test_first_admin.php
 *
 * The gap: on a brand-new shared database (set up once from alpha, decision
 * 0082) nobody could become the first Global Admin. `grant` needs an account
 * that already exists and works on the live copy only, a test site's sign-up
 * is closed to people not already let in, and the live copy cannot be
 * uploaded until `main` holds the new program. The fix is a server-only
 * command, `admin_access.php first-admin <email>`, that makes a NEW account
 * and makes it the first Global Admin, and that works ONLY while no account
 * at all holds the Global Admin role. These checks need no database:
 *
 *   1. The command line: `first-admin <email>` parses; every wrong form is
 *      refused (no email, two emails, --activate, --yes, no password option).
 *   2. Which copy may run it: any copy that knows which copy it is (live,
 *      alpha, beta, rc); an unsure copy never (decision 0085). `grant` and
 *      `revoke` stay live-only.
 *   3. The decision: refused when the count could not be read, when ANY
 *      account holds the role (whatever its status), or when the email
 *      address already has an account.
 *   4. The name typed by the owner: required, at most 100 characters, no
 *      control or invisible formatting characters.
 *   5. adminCliCreateFirstAdmin() refuses plain text instead of a hash, and a
 *      bad name, before the database is touched.
 *   6. Static guards on the wrapper and the database function (the order of
 *      the questions, the lock, the locking reads, no password option).
 *   7. The real admin_access.php in a child process: an unsure copy refuses
 *      `first-admin` before any database code is loaded.
 *   8. docs/INSTALL.md: checklist step 14 and section 5 describe the
 *      command; the "known gap" and a stale sentence in section 3 are gone.
 *
 * The real-database part (the account, the audit row, two runs at once, a
 * forced failure, the pretend terminal) is in
 * tests/integration/first_admin_real_mysql.php.
 *
 * ⚠️ House rules (this file runs in the same global scope as every other
 *    test file): every variable starts with $fa; it never defines dbQuery(),
 *    getDB(), getConfig(), logError() or logActivity(); it never starts
 *    admin_access.php in a way that could reach a database.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210)
 * @see         web/CueRCode.net/_functions/fn_admin.php
 * @see         web/CueRCode.net/_includes/cli/admin_access.php
 */

requireFn('fn_admin.php');
requireFn('fn_site_copy.php');
requireFn('fn_password.php');

// ==============================================================================
// ✅ 1. The command line
// ==============================================================================

$faParse = adminCliParseArgs(['admin_access.php', 'first-admin', ' Owner@Example.COM ']);
assertTrue($faParse['ok'] === true, 'first-admin <email> parses');
assertEquals('first-admin', $faParse['command'], 'the command is first-admin');
assertEquals('owner@example.com', $faParse['email'], 'the email is trimmed and lower-cased, as sign-up stores it');
assertEquals('first-admin', adminCliParseArgs(['x', 'FIRST-ADMIN', 'a@b.co'])['command'], 'the command word is not case-sensitive (like the others)');

foreach ([
    'no email'            => ['x', 'first-admin'],
    'two emails'          => ['x', 'first-admin', 'a@b.co', 'c@d.co'],
    'not an email'        => ['x', 'first-admin', 'not-an-email'],
    'with --activate'     => ['x', 'first-admin', 'a@b.co', '--activate'],
    'with --yes'          => ['x', 'first-admin', 'a@b.co', '--yes'],
    'a password option'   => ['x', 'first-admin', 'a@b.co', '--password=Secret123!'],
] as $faWhy => $faArgv) {
    $faParse = adminCliParseArgs($faArgv);
    assertFalse($faParse['ok'], 'first-admin refused: ' . $faWhy);
    assertTrue($faParse['error'] !== '', 'first-admin refusal explains itself: ' . $faWhy);
    assertFalse(str_contains($faParse['error'], 'Secret123!'), 'first-admin refusal never repeats a value given after "=" (' . $faWhy . ')');
}

$faUsage = implode("\n", adminCliUsage());
assertContains('first-admin <email>', $faUsage, 'the help text shows the first-admin command');
assertContains('no account holds the Global Admin role', $faUsage, 'the help text says it works only while there is no Global Admin at all');

// ==============================================================================
// ✅ 2. Which copy may run it
// ==============================================================================

foreach (['live', 'alpha', 'beta', 'rc'] as $faCopy) {
    assertEquals('', adminCliCopyRefusal('first-admin', $faCopy), 'first-admin works on the ' . $faCopy . ' copy (the shared database has no Global Admin yet, wherever it is run from)');
}
assertContains('cannot tell which copy it is', adminCliCopyRefusal('first-admin', 'unknown'), 'an unsure copy never runs first-admin (decision 0085)');
assertContains('live site only', adminCliCopyRefusal('grant', 'alpha'), 'grant is still refused on a test site (unchanged)');
assertContains('live site only', adminCliCopyRefusal('revoke', 'beta'), 'revoke is still refused on a test site (unchanged)');
assertEquals('', adminCliCopyRefusal('grant', 'live'), 'grant still works on live (unchanged)');

// ==============================================================================
// ✅ 3. The decision
// ==============================================================================

$faOk = adminFirstAdminDecision(0, []);
assertTrue($faOk['ok'] === true && $faOk['code'] === 'ok', 'no Global Admin and a new email: allowed');

$faCountFailed = adminFirstAdminDecision(-1, []);
assertTrue($faCountFailed['ok'] === false && $faCountFailed['code'] === 'count_failed', 'the Global Admin count could not be read: refused (fail closed)');

foreach ([1, 2, 17] as $faHolders) {
    $faExists = adminFirstAdminDecision($faHolders, []);
    assertTrue($faExists['ok'] === false && $faExists['code'] === 'admin_exists', $faHolders . ' account(s) holding the role: refused');
}
$faExists = adminFirstAdminDecision(1, []);
assertContains('Nothing was changed', $faExists['message'], 'the "already exists" refusal says nothing was changed');
assertContains('grant', $faExists['message'], 'the "already exists" refusal points at grant for further Global Admins');

$faTaken = adminFirstAdminDecision(0, [['userID' => 3, 'status' => 'pending']]);
assertTrue($faTaken['ok'] === false && $faTaken['code'] === 'email_taken', 'an account already has that email address: refused (never take over an existing account)');
assertContains('Nothing was changed', $faTaken['message'], 'the "email taken" refusal says nothing was changed');
assertEquals('admin_exists', adminFirstAdminDecision(1, [['userID' => 3]])['code'], 'an existing Global Admin is the first reason given');

// ==============================================================================
// ✅ 4. The name typed by the owner
// ==============================================================================

$faName = adminCliDisplayNameCheck("  Lance Example \n");
assertTrue($faName['ok'] === true && $faName['name'] === 'Lance Example', 'a name is accepted, spaces and the line ending removed');
assertEquals('Zoë Ünïcode', adminCliDisplayNameCheck('Zoë Ünïcode')['name'], 'accented letters are kept');
assertTrue(adminCliDisplayNameCheck(str_repeat('n', 100))['ok'], 'a name of 100 characters is accepted (the column holds 100)');
foreach ([
    'nothing read (input ended)' => false,
    'null'                       => null,
    'empty'                      => '',
    'only spaces'                => "   \n",
    '101 characters'             => str_repeat('n', 101),
    'a terminal escape'          => "Evil\x1b[2J",
    'a right-to-left override'   => "Name\u{202E}gnp",
    'a line break inside'        => "Two\nLines",
    'not UTF-8'                  => "\xff\xfe",
] as $faWhy => $faTyped) {
    $faCheck = adminCliDisplayNameCheck($faTyped);
    assertTrue($faCheck['ok'] === false && $faCheck['error'] !== '', 'name refused: ' . $faWhy);
}

// ==============================================================================
// ✅ 5. Refused before the database is touched
// ==============================================================================

$faPlain = adminCliCreateFirstAdmin('owner@example.com', 'Owner', 'cli:test', 'not-a-hash-' . bin2hex(random_bytes(4)), 'alpha');
assertTrue($faPlain['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_FAILED && str_contains($faPlain['message'], 'stored (hashed) form'), 'plain text instead of a password hash is refused (exit 1, nothing touched)');
$faHash = hashPassword('Correct-Horse-' . bin2hex(random_bytes(4)));
$faBadName = adminCliCreateFirstAdmin('owner@example.com', "Bad\x1bName", 'cli:test', $faHash, 'alpha');
assertTrue($faBadName['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'a bad name handed straight to the function is refused (exit 2)');
$faBadEmail = adminCliCreateFirstAdmin('not-an-email', 'Owner', 'cli:test', $faHash, 'alpha');
assertTrue($faBadEmail['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'an address that is not an email address is refused (exit 2)');
$faUnsure = adminCliCreateFirstAdmin('owner@example.com', 'Owner', 'cli:test', $faHash, 'unknown');
assertTrue($faUnsure['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_REFUSED && str_contains($faUnsure['message'], 'cannot tell which copy it is'), 'an unsure copy is refused by the function itself too (exit 2)');
$faNoDatabase = adminCliCreateFirstAdmin('owner@example.com', 'Owner', 'cli:test', $faHash, 'alpha');
assertTrue($faNoDatabase['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_FAILED && str_contains($faNoDatabase['message'], 'Nothing was changed'), 'no database loaded: exit 1, nothing changed');
foreach ([$faPlain, $faBadName, $faBadEmail, $faUnsure, $faNoDatabase] as $faAnswer) {
    assertFalse(str_contains($faAnswer['message'], $faHash), 'no answer ever contains the password hash');
}

// ==============================================================================
// ✅ 6. Static guards
// ==============================================================================

$faCli = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'admin_access.php');
$faFirstAt = strpos($faCli, "=== 'first-admin'");
assertTrue($faFirstAt !== false, 'admin_access.php has a first-admin branch');
$faBranch = substr($faCli, (int) $faFirstAt);
$faPositions = [
    'the decision is made first'          => strpos($faBranch, 'adminFirstAdminDecision('),
    'then the terminal is checked'        => strpos($faBranch, 'adminCliHiddenInputProblem('),
    'then the name is asked'              => strpos($faBranch, 'Your name'),
    'then the email is typed again'       => strpos($faBranch, 'Type the email address again'),
    'then the password (hidden, twice)'   => strpos($faBranch, 'adminCliAskNewPasswordHash('),
    'then the account is made'            => strpos($faBranch, 'adminCliCreateFirstAdmin('),
];
$faLast = -1;
foreach ($faPositions as $faWhat => $faAt) {
    assertTrue($faAt !== false && $faAt > $faLast, 'first-admin order: ' . $faWhat);
    if ($faAt !== false) {
        $faLast = $faAt;
    }
}
assertFalse(str_contains($faCli, "getenv('CUERCODE_ADMIN_PASSWORD"), 'no password is ever read from the environment');
assertTrue(strpos($faCli, 'adminCliCopyRefusal(') < strpos($faCli, "dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php'"), 'the copy check runs before the database is connected');

$faFn = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin.php');
$faCreateAt = strpos($faFn, 'function adminCliCreateFirstAdmin(');
assertTrue($faCreateAt !== false, 'adminCliCreateFirstAdmin() exists');
// 🧩 #216: the body is the shared core adminCreateFirstGlobalAdmin(), which
//    the command-line wrapper calls (the set-up wizard calls it too).
$faCreate = substr($faFn, (int) $faCreateAt, 16000);
assertContains("return adminCreateFirstGlobalAdmin(\$email, \$displayName, ['actorType' => 'cli', 'actorLabel' => \$actorLabel, 'via' => 'cli']", $faCreate, 'the command-line wrapper hands over to the shared core as the command line');
assertContains("(\$via === 'cli' && PHP_SAPI === 'cli')", $faCreate, 'the core lets in the command line only from the command line');
assertContains("(\$via === 'setup-wizard' && function_exists('setupWizardIsProven') && setupWizardIsProven())", $faCreate, 'and the set-up wizard only once it has proved access to the server');
assertContains('GET_LOCK(', $faCreate, 'one first-admin run at a time (a database named lock)');
assertContains('migrationLockNameSqlExpression()', $faCreate, 'the lock name is the shared per-database one (fn_migrations.php)');
assertContains('adminCountGlobalAdminRoleHolders(true)', $faCreate, 'the Global Admin count is read again, locked, inside the transaction');
assertContains('adminCliFindAccounts($email, true)', $faCreate, 'the email address is looked up again, locked, inside the transaction');
assertContains("'admin.grant'", $faCreate, 'the audit row uses the existing admin.grant action');
assertContains('RELEASE_LOCK(', $faCreate, 'the lock is released afterwards');
assertContains("if (PHP_SAPI !== 'cli') {", $faCreate, 'adminCliCreateFirstAdmin() itself refuses anything but the command line');

// 🌐 No web page (or anything else in the site) calls it: only the command-line wrapper.
$faCallers = [];
$faSiteFiles = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(CUERCODE_SITE_ROOT, \FilesystemIterator::SKIP_DOTS));
foreach ($faSiteFiles as $faSiteFile) {
    if (!$faSiteFile->isFile() || $faSiteFile->getExtension() !== 'php') {
        continue;
    }
    $faPath = $faSiteFile->getPathname();
    if (str_contains((string) file_get_contents($faPath), 'adminCliCreateFirstAdmin(')) {
        $faCallers[] = substr($faPath, strlen(CUERCODE_SITE_ROOT));
    }
}
sort($faCallers);
assertEquals(['_functions' . DIRECTORY_SEPARATOR . 'fn_admin.php', '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'admin_access.php'], $faCallers, 'adminCliCreateFirstAdmin() is named only in fn_admin.php and the command-line tool (no web page reaches it)');

$faCountAt = strpos($faFn, 'function adminCountGlobalAdminRoleHolders(');
assertTrue($faCountAt !== false, 'adminCountGlobalAdminRoleHolders() exists');
$faCount = substr($faFn, (int) $faCountAt, 1500);
assertFalse(str_contains($faCount, "`status` = 'active'"), 'every account holding the role counts, whatever its status');

// ==============================================================================
// ✅ 7. The real admin_access.php: an unsure copy refuses before the database
// ==============================================================================

$faEnv = getenv();
unset($faEnv['CUERCODE_SITE_COPY']);
$faEnv['CUERCODE_DEV_SITE_COPY'] = 'not-a-copy';
$faPipes = [];
$faProcess = proc_open(
    [PHP_BINARY, CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'admin_access.php', 'first-admin', 'owner@example.com'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $faPipes,
    null,
    $faEnv
);
assertTrue(is_resource($faProcess), 'the real admin_access.php starts');
if (is_resource($faProcess)) {
    fclose($faPipes[0]);
    $faOut = (string) stream_get_contents($faPipes[1]);
    $faErr = (string) stream_get_contents($faPipes[2]);
    fclose($faPipes[1]);
    fclose($faPipes[2]);
    $faExit = proc_close($faProcess);
    assertEquals(2, $faExit, 'first-admin on an unsure copy: exit 2 (refused)');
    assertContains('cannot tell which copy it is', $faErr, 'first-admin on an unsure copy: says why (decision 0085)');
    assertFalse(str_contains($faOut . $faErr, 'could not start'), 'first-admin on an unsure copy: refused before the site start-up code is loaded');
}

// ==============================================================================
// ✅ 8. docs/INSTALL.md
// ==============================================================================

$faDoc = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'docs' . DIRECTORY_SEPARATOR . 'INSTALL.md');
$faStep14At = strpos($faDoc, '- [ ] 14.');
$faStep15At = strpos($faDoc, '- [ ] 15.');
assertTrue($faStep14At !== false && $faStep15At !== false && $faStep15At > $faStep14At, 'INSTALL.md has checklist steps 14 and 15');
$faStep14 = substr($faDoc, (int) $faStep14At, (int) $faStep15At - (int) $faStep14At);
assertFalse(str_contains($faStep14, 'Known gap'), 'step 14 no longer describes a known gap');
assertContains('first-admin', $faStep14, 'step 14 names the first-admin command');
assertContains('CUERCODE_SITE_COPY=alpha', $faStep14, 'step 14 runs it in the alpha copy, saying which copy it is');
$faSection5 = substr($faDoc, (int) strpos($faDoc, '## 5.'), (int) strpos($faDoc, '## 6.') - (int) strpos($faDoc, '## 5.'));
assertContains('admin_access.php first-admin', $faSection5, 'section 5 gives the first-admin command');
assertContains('no account holds the Global Admin role', $faSection5, 'section 5 says when it works');
assertFalse(str_contains($faDoc, 'the installer does not yet refuse a database that already holds tables'), 'section 3 no longer says the installer accepts a database that holds tables (it refuses them on a test site)');
