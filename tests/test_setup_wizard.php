<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The set-up wizard's rules (#216, decisions 0092-0094)
 * ==============================================================================
 *
 * Path: tests/test_setup_wizard.php
 *
 * WHAT THIS PROVES (plain English), with no database and no web server:
 *
 *   1. The setup key: made from an alphabet with no look-alike letters, read
 *      back from its file, matched however it is typed (capitals, spaces,
 *      dashes), never matched when the file holds no usable key; its
 *      fingerprint changes when the key does.
 *   2. Failed tries are counted for everyone together and stop at ten in
 *      fifteen minutes, then free up again.
 *   3. Every step's permission, decided from the facts alone: nothing past
 *      the server check until it passes; nothing at all on a database the
 *      wizard did not start; the admin only while no Global Admin exists;
 *      settings and Finish only for a Global Admin signed in to the wizard;
 *      Finish only with the website address saved.
 *   4. HTTPS is believed only from the web server, never from a visitor's
 *      header; plain HTTP only when the credentials file allows it.
 *   5. The scheduled-job lines name the copy and its real folder.
 *   6. The state file keeps only what it should (no names, no secrets).
 *   7. Source: the key is never printed by the page, the first-admin core is
 *      called only after the proof, every form is checked on the server, no
 *      inline script or style, and the upload never sends or removes the
 *      wizard's files.
 *
 *   End to end on a real database: tests/integration/setup_wizard_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#216)
 */

requireFn('fn_setup_wizard.php');

$swuDs = DIRECTORY_SEPARATOR;

// ==============================================================================
// 1️⃣ The setup key
// ==============================================================================
$swuKey = setupWizardGenerateKey();
assertMatches('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){6}$/', $swuKey, 'a new key is seven groups of four letters and digits');
assertFalse((bool) preg_match('/[01OIL]/', $swuKey), 'with no 0, 1, O, I or L (easy to copy)');
assertTrue(setupWizardGenerateKey() !== $swuKey, 'two keys are never the same');
$swuFileKey = setupWizardKeyFromFileText(setupWizardKeyFileText($swuKey));
assertEquals(str_replace('-', '', $swuKey), $swuFileKey, 'the key is read back from its own file text (the notes are skipped)');
assertTrue(setupWizardKeyMatches(strtolower(str_replace('-', ' ', $swuKey)), $swuFileKey), 'typed in small letters with spaces: still matches');
assertTrue(setupWizardKeyMatches(' ' . $swuKey . "\n", $swuFileKey), 'with spaces around it: still matches');
assertFalse(setupWizardKeyMatches(substr($swuKey, 0, -1), $swuFileKey), 'one character short: no match');
assertFalse(setupWizardKeyMatches('', $swuFileKey), 'nothing typed: no match');
assertFalse(setupWizardKeyMatches('', ''), 'no usable key in the file: nothing ever matches, not even nothing');
assertEquals('', setupWizardKeyFromFileText("# only notes\n\n"), 'a file of notes holds no key');
assertEquals('', setupWizardKeyFromFileText("short\n"), 'a key under 24 characters is not usable');
assertEquals('ABCDEFGHJKMNPQRSTUVWXYZ234', setupWizardKeyFromFileText("abcdefghjkmnpqrstuvwxyz234\n"), 'a key the owner made by hand (24+ letters and digits) is usable');
assertEquals('', setupWizardKeyFromFileText("<?php echo 'x'; ?>\n"), 'anything but letters and digits is not a key');
assertTrue(setupWizardKeyFingerprint('AAAA') !== setupWizardKeyFingerprint('AAAB'), 'a new key gives a new fingerprint (old sessions stop working)');
assertFalse(str_contains(setupWizardKeyFingerprint($swuFileKey), $swuFileKey), 'the fingerprint does not hold the key');

// 📁 Making the key: once, and never replaced.
$swuTmp = sys_get_temp_dir() . $swuDs . 'cuercode_setup_unit_' . bin2hex(random_bytes(5));
mkdir($swuTmp . $swuDs . '_auth_keys', 0700, true);
$swuPaths = setupWizardPaths($swuTmp);
$swuFirst = setupWizardEnsureKey($swuPaths);
assertEquals('ready', $swuFirst['state'], 'the first visit makes a key file');
assertEquals('600', substr(sprintf('%o', fileperms($swuPaths['key'])), -3), '...readable by its owner only');
assertEquals($swuFirst['key'], setupWizardEnsureKey($swuPaths)['key'], 'a second visit reads the same key (never replaces it)');
file_put_contents($swuPaths['key'], "# emptied\n");
assertEquals('unusable', setupWizardEnsureKey($swuPaths)['state'], 'a key file with no usable key is reported, not silently replaced');
unlink($swuPaths['key']);
chmod($swuPaths['dir'], 0500);
if (!is_writable($swuPaths['dir'])) {
    assertEquals('unwritable', setupWizardEnsureKey($swuPaths)['state'], 'a folder the site cannot write: reported (the page then explains how to make the key by hand)');
}
chmod($swuPaths['dir'], 0700);

// ==============================================================================
// 2️⃣ Failed tries
// ==============================================================================
$swuNow = 1800000000;
assertTrue(setupWizardAttemptsDecision([], $swuNow)['allowed'], 'no failed tries: allowed');
$swuNine = array_fill(0, 9, $swuNow - 60);
assertTrue(setupWizardAttemptsDecision($swuNine, $swuNow)['allowed'], 'nine in the window: allowed');
$swuTen = array_merge($swuNine, [$swuNow - 30]);
$swuStopped = setupWizardAttemptsDecision($swuTen, $swuNow);
assertFalse($swuStopped['allowed'], 'ten in fifteen minutes: no more tries');
assertTrue($swuStopped['waitSeconds'] > 0 && $swuStopped['waitSeconds'] <= 900, '...for at most fifteen minutes');
assertTrue(setupWizardAttemptsDecision($swuTen, $swuNow + 900)['allowed'], 'after the window: allowed again');
assertTrue(setupWizardAttemptsDecision(['x', null, $swuNow + 99], $swuNow)['allowed'], 'nonsense in the file is ignored');
for ($swuTry = 0; $swuTry < 10; $swuTry++) {
    $swuLast = setupWizardAttempts($swuPaths, true, $swuNow);
}
assertFalse($swuLast['allowed'], 'the file count stops at the tenth failed try');
assertFalse(setupWizardAttempts($swuPaths, false, $swuNow + 10)['allowed'], '...and looking does not reset it');
assertTrue(setupWizardAttempts($swuPaths, false, $swuNow + 1000)['allowed'], '...until the window has passed');

// ==============================================================================
// 3️⃣ What each step may do
// ==============================================================================
$swuReady = ['requirementsOk' => true, 'databaseOk' => true, 'tableCount' => 0, 'stateOurs' => false, 'databaseDone' => false, 'roleHolders' => 0];
$swuCases = [
    // step, facts, allowed?, what
    ['requirements', [], true, 'the server check can always be looked at'],
    ['database', [], false, 'nothing known: the tables are refused'],
    ['database', ['requirementsOk' => false] + $swuReady, false, 'a failed server check: the tables are refused'],
    ['database', $swuReady, true, 'an EMPTY database: the tables may be created'],
    ['database', ['tableCount' => 3] + $swuReady, false, 'a database with tables the wizard did not create: refused (decision 0082)'],
    ['database', ['tableCount' => null] + $swuReady, false, 'tables that could not be counted: refused'],
    ['database', ['tableCount' => 40, 'stateOurs' => true, 'roleHolders' => 0] + $swuReady, true, 'the wizard\'s own interrupted set-up: may carry on'],
    ['database', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true] + $swuReady, false, 'already done: refused (nothing runs twice)'],
    ['admin', $swuReady, false, 'the admin before the tables: refused'],
    ['admin', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true] + $swuReady, true, 'the admin once the tables are in and nobody holds the role'],
    ['admin', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1] + $swuReady, false, 'a second admin: refused (only the very first)'],
    ['admin', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => -1] + $swuReady, false, 'the role holders could not be counted: refused'],
    ['address', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1] + $swuReady, false, 'a setting without the admin signed in to the wizard: refused'],
    ['address', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1, 'adminSignedIn' => true] + $swuReady, true, 'a setting with the admin signed in: allowed'],
    ['email', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 0, 'adminSignedIn' => true] + $swuReady, false, 'a setting before any admin exists: refused'],
    ['address', ['tableCount' => 40, 'stateOurs' => false, 'databaseDone' => true, 'roleHolders' => 1, 'adminSignedIn' => true] + $swuReady, false, 'a setting on a database the wizard did not start: refused, even for a signed-in admin'],
    ['finish', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1, 'adminSignedIn' => true] + $swuReady, false, 'Finish without the website address: refused'],
    ['finish', ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1, 'adminSignedIn' => true, 'addressSet' => true] + $swuReady, true, 'Finish with the address saved: allowed'],
    ['nonsense', $swuReady, false, 'an unknown step: refused'],
];
foreach ($swuCases as [$swuStep, $swuFacts, $swuAllowed, $swuWhat]) {
    assertEquals($swuAllowed, setupWizardStepRefusal($swuStep, $swuFacts) === '', $swuWhat);
}
$swuDone = ['tableCount' => 40, 'stateOurs' => true, 'databaseDone' => true, 'roleHolders' => 1, 'adminSignedIn' => true, 'steps' => ['address' => 'done', 'email' => 'skipped']] + $swuReady;
$swuStates = setupWizardStepStates($swuDone);
assertEquals(['done', 'done', 'done', 'done', 'skipped', 'todo', 'todo', 'locked'], array_column(array_values($swuStates), 'status'), 'the step list says what is done, left for later, to do and not yet possible');
assertEquals('human_check', setupWizardCurrentStep($swuStates, ''), 'with no step asked for, the first one still to do is shown');
assertEquals('human_check', setupWizardCurrentStep($swuStates, 'finish'), 'a step that is not yet possible is never shown');
assertEquals('address', setupWizardCurrentStep($swuStates, 'address'), 'a done step can be opened again');
$swuSignedOut = setupWizardStepStates(['adminSignedIn' => false] + $swuDone);
assertEquals('locked', $swuSignedOut['address']['status'], 'another browser, not signed in: even a done setting step is locked');

// ==============================================================================
// 4️⃣ HTTPS
// ==============================================================================
assertTrue(setupWizardRequestIsHttps(['HTTPS' => 'on']), 'HTTPS on: secure');
assertTrue(setupWizardRequestIsHttps(['SERVER_PORT' => '443']), 'port 443: secure');
assertFalse(setupWizardRequestIsHttps(['HTTPS' => 'off', 'SERVER_PORT' => '80']), 'HTTPS off: not secure');
assertFalse(setupWizardRequestIsHttps(['HTTP_X_FORWARDED_PROTO' => 'https']), 'a visitor\'s forwarded header is never believed');
assertTrue(setupWizardHttpAllowed(true), 'plain HTTP only when the credentials file says true');
assertFalse(setupWizardHttpAllowed('true') || setupWizardHttpAllowed(1) || setupWizardHttpAllowed(null), '...exactly true, nothing like it');

// ==============================================================================
// 5️⃣ The scheduled-job lines
// ==============================================================================
assertEquals('/usr/local/php84/bin/php', setupWizardCliPhpPath(80412), 'DreamHost\'s command-line PHP for 8.4');
assertEquals('/usr/local/php85/bin/php', setupWizardCliPhpPath(80500), '...and for 8.5');
$swuCron = setupWizardCronLines('alpha', '/usr/local/php84/bin/php', '/home/me/cuercode/alpha/CueRCode.net/');
assertEquals('CUERCODE_SITE_COPY=alpha /usr/local/php84/bin/php /home/me/cuercode/alpha/CueRCode.net/_includes/cron/process_email_queue.php --quiet', $swuCron[0]['line'], 'the email job line names the copy and its real folder (as docs/INSTALL.md section 7)');
assertEquals('CUERCODE_SITE_COPY=alpha /usr/local/php84/bin/php /home/me/cuercode/alpha/CueRCode.net/_includes/cron/dynamic_qr_daily.php --quiet', $swuCron[1]['line'], 'and the daily job line');
foreach ($swuCron as $swuLine) {
    assertTrue(is_file(CUERCODE_SITE_ROOT . str_replace('/', $swuDs, substr($swuLine['line'], strpos($swuLine['line'], '_includes/'), strpos($swuLine['line'], ' --quiet') - strpos($swuLine['line'], '_includes/')))), 'the job file named exists: ' . basename(strtok(substr($swuLine['line'], strpos($swuLine['line'], '_includes/')), ' ')));
}

// ==============================================================================
// 6️⃣ The state file
// ==============================================================================
$swuClean = setupWizardStateClean(['database' => str_repeat('a', 64), 'adminUserID' => 7, 'steps' => ['address' => 'done', 'email' => 'hacked', 'finish' => 'done'], 'password' => 'x']);
assertEquals(['database' => str_repeat('a', 64), 'databaseStartedAt' => '', 'adminUserID' => 7, 'adminEmailHash' => '', 'steps' => ['address' => 'done']], $swuClean, 'only known parts and values are kept');
assertEquals(setupWizardStateClean([]), setupWizardStateClean('not json'), 'a damaged file reads as a fresh start (which then needs an empty database)');
assertTrue(setupWizardDatabaseIdentity('db.example', 3306, 'cuer') !== setupWizardDatabaseIdentity('db.example', 3306, 'cuer2'), 'another database has another identity');
assertFalse(str_contains(setupWizardDatabaseIdentity('db.example', 3306, 'cuer'), 'cuer'), 'the identity does not hold the database name');
assertTrue(setupWizardUpdateState($swuPaths, static function (array $state): array {
    $state['steps']['jobs'] = 'done';
    return $state;
}), 'the state file is written under a file lock');
assertEquals(['jobs' => 'done'], setupWizardReadState($swuPaths)['steps'], '...and read back');
assertEquals([], setupWizardRemoveFiles($swuPaths), 'Finish deletes the key, state and failed-try files');
assertEquals([], glob($swuPaths['dir'] . $swuDs . 'setup-*'), '...all of them');
rmdir($swuPaths['dir']);
rmdir($swuTmp);
assertContains('Require all denied', setupWizardClosedHtaccess(), 'Finish closes the install folder again');

// ==============================================================================
// 7️⃣ Source
// ==============================================================================
$swuPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $swuDs . 'install' . $swuDs . 'index.php');
$swuFn   = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_setup_wizard.php');
assertFalse((bool) preg_match('/(echo|print)[^;]*\$setupKey\[/', $swuPage), 'the page never prints the key');
assertFalse((bool) preg_match('/error_log\([^;]*(\$setupKey|\$setupTyped|setup_key|password)/i', $swuPage), 'nor writes the key or a password to the log');
assertTrue(strpos($swuPage, 'if (!setupWizardIsProven()) {') < strpos($swuPage, '$setupConnection = installOpenDatabase('), 'nothing touches the database before the key is proved');
assertTrue(strpos($swuPage, 'if (installIsLocked($setupLockPaths)) {') < strpos($swuPage, 'setupWizardEnsureKey('), 'a finished set-up is closed before any key is made');
assertContains("['actorType' => 'system', 'actorLabel' => 'setup-wizard', 'via' => 'setup-wizard']", $swuPage, 'the admin is made by the shared first-admin core, as the set-up wizard');
foreach (['create_database' => 'database', 'create_admin' => 'admin', 'test_human_check' => 'human_check', 'finish' => 'finish'] as $swuAction => $swuStep) {
    $swuAt = strpos($swuPage, "if (\$setupAction === '" . $swuAction . "') {");
    assertTrue($swuAt !== false && strpos($swuPage, "setupRequireStep('" . $swuStep . "');", (int) $swuAt) === (int) strpos($swuPage, "\n", (int) $swuAt) + 9, 'the "' . $swuAction . '" form is checked on the server first');
}
assertContains('setupRequireStep($setupStep);', $swuPage, 'the settings, skip and jobs forms are checked on the server too');
assertTrue(strpos($swuPage, 'if (!setupWizardPostIsGenuine($_POST, $_SERVER)) {') < strpos($swuPage, "if (\$setupIsPost && \$setupAction === 'prove_key') {"), 'every form, the key form included, needs the form token');
assertFalse((bool) preg_match('/<script(?![^>]*\ssrc=)[^>]*>/i', $swuPage . $swuFn), 'no inline script (the policy forbids it)');
assertFalse((bool) preg_match('/<style|\sstyle="/i', $swuPage . $swuFn), 'no inline style');
assertFalse(str_contains(setupWizardCsp(false), "'unsafe-inline'"), 'the wizard\'s own policy allows no inline script or style (outside the human-check step)');
assertContains("frame-ancestors 'none'", setupWizardCsp(false), '...and the page cannot be framed');
$swuDeploy = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'tools' . $swuDs . 'deploy' . $swuDs . 'sftp-deploy.sh');
assertContains("'(^|/)_auth_keys/setup-[^/]*\$'", $swuDeploy, 'the upload never sends or removes the wizard\'s key, state and failed-try files');


// ==============================================================================
// 8️⃣ The form check, and the header that lets browsers pass it
// ==============================================================================
$swuSessionBefore = $_SESSION ?? null;
$_SESSION = ['setup_csrf' => 'token-216'];
assertTrue(setupWizardPostIsGenuine(['setup_csrf' => 'token-216'], ['HTTP_HOST' => 'alpha.cuercode.net']), 'the right token, no Origin header: genuine');
assertTrue(setupWizardPostIsGenuine(['setup_csrf' => 'token-216'], ['HTTP_HOST' => 'alpha.cuercode.net', 'HTTP_ORIGIN' => 'https://alpha.cuercode.net']), 'the right token from this site: genuine');
assertTrue(setupWizardPostIsGenuine(['setup_csrf' => 'token-216'], ['HTTP_HOST' => '127.0.0.1:8716', 'HTTP_ORIGIN' => 'http://127.0.0.1:8716']), '...a port is compared too');
assertFalse(setupWizardPostIsGenuine(['setup_csrf' => 'token-216'], ['HTTP_HOST' => 'alpha.cuercode.net', 'HTTP_ORIGIN' => 'https://evil.example']), 'from another site: refused');
assertFalse(setupWizardPostIsGenuine(['setup_csrf' => 'token-216'], ['HTTP_HOST' => 'alpha.cuercode.net', 'HTTP_ORIGIN' => 'null']), 'Origin "null": refused');
assertFalse(setupWizardPostIsGenuine(['setup_csrf' => 'wrong'], ['HTTP_HOST' => 'alpha.cuercode.net']), 'a wrong token: refused');
assertFalse(setupWizardPostIsGenuine([], ['HTTP_HOST' => 'alpha.cuercode.net']), 'no token: refused');
$_SESSION = $swuSessionBefore;
// 🔗 Found by the browser walk: with "Referrer-Policy: no-referrer" a browser
//    sends "Origin: null" on the page's own forms, so every form was refused.
assertContains("header('Referrer-Policy: same-origin');", $swuPage, 'the page keeps its origin for its own forms (same-origin, never no-referrer)');
