<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Test accounts, testers and the test-site gate (#210 P8)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_accounts.php
 *
 * WHAT THIS PROVES (plain English), decisions 0073, 0076, 0077, 0078:
 *
 *   1. Reading an account's marks (test account, ticked test sites), and a
 *      suspended or deleted Global Admin counting as nobody.
 *   2. Who may open a test site: Global Admins always; an active person
 *      ticked for THAT test site; nobody else. Live is not gated.
 *   3. The gate's decision per request: the sign-in pages are open, a
 *      cleverly spelt path never sneaks through, registration is closed,
 *      and the API answers in JSON.
 *   4. Actions on members and deleting an account: on a test site only for
 *      test accounts; live unchanged; an unknown copy deletes nothing.
 *   5. SOURCE: the start-up file runs the gate after the session opens;
 *      every web entry point loads the start-up file; every member action
 *      names its member; deletion asks first; marks are set on live only,
 *      with a change-log row; the new upgrade only adds.
 *
 *   NO DATABASE IS OPENED (tests/integration/site_copy_values_real_mysql.php,
 *   scenario U, proves the same against a real server).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         web/CueRCode.net/_functions/fn_site_copy_accounts.php
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_migrations.php');

$saSite = dirname(CUERCODE_FUNCTIONS_DIR) . DIRECTORY_SEPARATOR;
$saFacts = static function (array $row): array {
    return (array) siteCopyAccountFactsFromRow(array_merge(['userID' => 5, 'roleID' => 3, 'status' => 'active', 'isTestAccount' => 0, 'testerSites' => ''], $row));
};

// ==============================================================================
// 1️⃣ Reading the marks
// ==============================================================================
assertEquals(['alpha', 'rc'], siteCopyTesterSitesFrom('alpha,rc'), 'ticked test sites are read');
assertEquals(['beta'], siteCopyTesterSitesFrom(' Beta ,live,gamma,beta'), 'only test-site names count (never live), each once');
assertEquals([], siteCopyTesterSitesFrom(null), 'nothing stored: no test sites');
assertTrue(siteCopyAccountFactsFromRow(null) === null, 'no account: no facts');
assertTrue($saFacts(['roleID' => 1])['isGlobalAdmin'], 'an active Global Admin');
assertFalse($saFacts(['roleID' => 1, 'status' => 'suspended'])['isGlobalAdmin'], 'a suspended Global Admin counts as nobody');
assertFalse($saFacts(['roleID' => 1, 'status' => 'deleted'])['isGlobalAdmin'], 'a deleted Global Admin counts as nobody');
assertTrue($saFacts(['isTestAccount' => 1])['isTestAccount'], 'a test account');
$saBefore0043 = siteCopyAccountFactsFromRow(['userID' => 5, 'roleID' => 3, 'status' => 'active']);
assertTrue($saBefore0043['isTestAccount'] === false && $saBefore0043['testerSites'] === [], 'before upgrade 0043 nobody is a tester or a test account');

// ==============================================================================
// 2️⃣ Who may open a test site (decision 0077)
// ==============================================================================
assertEquals('', siteCopyAccountMayEnterRefusal('live', null), 'live is not gated');
assertEquals('', siteCopyAccountMayEnterRefusal('unknown', null), 'an unknown copy is not gated here (decisions 0085, 0086 decide what it does)');
foreach (['alpha', 'beta', 'rc'] as $saCopy) {
    assertEquals('', siteCopyAccountMayEnterRefusal($saCopy, $saFacts(['roleID' => 1])), $saCopy . ': a Global Admin always gets in');
    assertEquals('', siteCopyAccountMayEnterRefusal($saCopy, $saFacts(['testerSites' => $saCopy])), $saCopy . ': a person ticked for it gets in');
    assertContains('only for named testers', siteCopyAccountMayEnterRefusal($saCopy, null), $saCopy . ': nobody signed in is refused');
    assertContains('has not been ticked', siteCopyAccountMayEnterRefusal($saCopy, $saFacts([])), $saCopy . ': an ordinary member is refused');
    assertContains('has not been ticked', siteCopyAccountMayEnterRefusal($saCopy, $saFacts(['isTestAccount' => 1])), $saCopy . ': a test account alone is not a tick');
}
assertContains('has not been ticked', siteCopyAccountMayEnterRefusal('beta', $saFacts(['testerSites' => 'alpha,rc'])), 'a tick for alpha does not open beta');
assertContains('has not been ticked', siteCopyAccountMayEnterRefusal('alpha', $saFacts(['testerSites' => 'alpha', 'status' => 'pending'])), 'a ticked account that is not active yet is refused');

// ==============================================================================
// 3️⃣ The gate, request by request
// ==============================================================================
$saTester = $saFacts(['testerSites' => 'alpha']);
// 🧭 Round 31 L3 (#217): "//login/" is the sign-in page (Apache merges the
//    slashes and serves /login/), and "//x/login/" is /x/login/, never the
//    sign-in page (before, the first was refused and the second let in).
$saCases = [
    ['/', null, false], ['/login/', null, true], ['/login', null, true], ['/login/confirm/?t=1', null, true],
    ['/auth/callback/?code=x', null, true], ['/api/v1/auth/login', null, true], ['/api/v1/auth/logout', null, true],
    ['/api/v1/auth/register', null, false], ['/register/', null, false], ['/api/v1/generate', null, false],
    ['/report/', null, false], ['/admin/', null, false], ['/account/', null, false],
    ['/login/../admin/', null, false], ['/login/%2e%2e/admin/', null, false], ['//login/', null, true], ['//x/login/', null, false], ['/LOGIN/', null, false],
    ['/api/v1/auth/login/extra', null, false], ['/error/403.php', null, true],
    ['/', $saTester, true], ['/api/v1/generate', $saTester, true], ['/admin/', $saTester, true],
];
foreach ($saCases as $saCase) {
    $saDecision = siteCopyTesterGateDecision('alpha', $saCase[0], $saCase[1]);
    $saWho = 'nobody';
    if ($saCase[1] !== null) {
        $saWho = 'a tester';
    }
    $saExpected = 'refused';
    if ($saCase[2]) {
        $saExpected = 'let in';
    }
    assertEquals($saCase[2], $saDecision['allow'], 'alpha, ' . $saWho . ', ' . $saCase[0] . ': ' . $saExpected);
}
assertTrue(siteCopyTesterGateDecision('alpha', '/api/v1/generate', null)['api'], 'an API refusal is answered in JSON');
assertTrue(siteCopyTesterGateDecision('live', '/admin/', null)['allow'], 'live is never gated');
assertTrue(siteCopyTesterRequestPath('relative/path') === null, 'a path that does not start with / is not trusted');

// ==============================================================================
// 4️⃣ Actions on members and deleting an account (decisions 0076, 0078)
// ==============================================================================
assertEquals('', siteCopyMemberActionRefusalFor('live', null), 'live acts on members as before');
assertEquals('', siteCopyMemberActionRefusalFor('alpha', $saFacts(['isTestAccount' => 1])), 'alpha may act on a test account');
assertContains('decision 0078', siteCopyMemberActionRefusalFor('alpha', $saFacts([])), 'alpha refuses a real member');
assertContains('decision 0078', siteCopyMemberActionRefusalFor('rc', null), 'with no member known, a test site refuses');
assertContains('decision 0078', siteCopyMemberActionRefusalFor('beta', $saFacts(['roleID' => 1, 'testerSites' => 'beta'])), 'being a Global Admin or a tester does not make an account a test account');
assertEquals('', siteCopyMemberActionRefusal('live', 12345), 'the live copy reads nothing and allows');
assertContains('decision 0078', siteCopyMemberActionRefusal('alpha', 12345), 'alpha refuses when the account cannot be read (no database here)');
assertEquals('', siteCopyAccountDeletionRefusalFor('live', null), 'live deletes as before');
assertEquals('', siteCopyAccountDeletionRefusalFor('beta', $saFacts(['isTestAccount' => 1])), 'beta may delete a test account');
assertContains('decision 0076', siteCopyAccountDeletionRefusalFor('beta', $saFacts([])), 'beta refuses to delete a real account, pointing at live');
assertContains('cannot tell which copy it is', siteCopyAccountDeletionRefusalFor('unknown', $saFacts(['isTestAccount' => 1])), 'an unknown copy deletes nothing');
assertEquals('', siteCopyAccountDeletionRefusal(5, 'live'), 'the live copy reads nothing and allows deletion');
siteCopyValuesPretend('alpha');
assertContains('live site only', siteCopyAccountSetTestMarks(['userID' => 1], 5, true, ['alpha'], 'testing')['message'], 'marks cannot be set from a test site');
siteCopyValuesPretend('unknown');
assertContains('cannot tell which copy it is', siteCopyAccountSetTestMarks(['userID' => 1], 5, true, [], 'testing')['message'], 'nor from an unknown copy');
siteCopyValuesPretend('live');
assertContains('Give a reason', siteCopyAccountSetTestMarks(['userID' => 1], 5, true, [], '  ')['message'], 'live needs a reason');
siteCopyValuesPretend(null);

// ==============================================================================
// 5️⃣ Source: wiring
// ==============================================================================
$saBootstrap = (string) file_get_contents($saSite . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php');
$saGateAt = strpos($saBootstrap, "    siteCopyTesterGate();");
assertTrue($saGateAt !== false && $saGateAt > (int) strrpos($saBootstrap, 'session_start();') && $saGateAt < (int) strpos($saBootstrap, 'maybeProcessEmailQueueOnShutdown();'), 'the start-up file runs the gate once the session is open, before any page work');
assertContains("'fn_site_copy_accounts.php',", $saBootstrap, 'the start-up file loads the gate');
$saEntries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($saSite . 'public_html', \FilesystemIterator::SKIP_DOTS));
$saOpen = [];
$saCount = 0;
foreach ($saEntries as $saFile) {
    if (!$saFile->isFile() || $saFile->getExtension() !== 'php' || str_contains($saFile->getPathname(), DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    $saCount++;
    $saRelative = str_replace($saSite . 'public_html' . DIRECTORY_SEPARATOR, '', $saFile->getPathname());
    $saText = (string) file_get_contents($saFile->getPathname());
    // 🧭 #216: the set-up wizard loads the start-up file only once its own
    //    database exists, and without the gate (its own rules: the setup
    //    key, an empty database, decision 0082), so it is listed as open.
    if ($saRelative === 'install' . DIRECTORY_SEPARATOR . 'index.php' || (!str_contains($saText, '_includes/bootstrap.php') && !str_contains($saText, "_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php"))) {
        $saOpen[] = $saRelative;
    }
}
sort($saOpen);
// 🧾 infoAppVer.php only fills a variable (it prints nothing); the setup page
//    has its own rule (decision 0082: an empty database only).
assertEquals(['infoAppVer.php', 'install' . DIRECTORY_SEPARATOR . 'index.php'], $saOpen, 'every other web entry point (' . $saCount . ' files) loads the start-up file, so the gate covers it');
$saSkippers = [];
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($saSite, \FilesystemIterator::SKIP_DOTS)) as $saFile) {
    if ($saFile->isFile() && $saFile->getExtension() === 'php' && str_contains((string) file_get_contents($saFile->getPathname()), "define('CUERCODE_SETUP_WIZARD'")) {
        $saSkippers[] = str_replace($saSite, '', $saFile->getPathname());
    }
}
assertEquals(['public_html' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php'], $saSkippers, '#216: only the set-up wizard defines CUERCODE_SETUP_WIZARD, the one thing that makes the start-up file leave out the gate');
assertContains("function_exists('siteCopyTesterGate') && !$bootstrapForSetupWizard", $saBootstrap, '#216: ...and the start-up file leaves the gate out only for it');
$saInfo = (string) file_get_contents($saSite . 'public_html' . DIRECTORY_SEPARATOR . 'infoAppVer.php');
assertFalse(str_contains($saInfo, 'echo') || str_contains($saInfo, 'print'), 'infoAppVer.php prints nothing');
$saAccount = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
$saEraseAt = strpos($saAccount, 'function eraseUserAccount(');
$saRefuseAt = strpos($saAccount, '$copyRefusal = siteCopyAccountDeletionRefusal($userID);', (int) $saEraseAt);
assertTrue($saRefuseAt !== false && $saRefuseAt < (int) strpos($saAccount, 'begin_transaction()', (int) $saEraseAt) && $saRefuseAt < (int) strpos($saAccount, 'verifyPassword(', (int) $saEraseAt), 'deleting an account asks the copy rule before anything else is read or changed');
$saWithMember = 0;
foreach (['fn_link_checks.php', 'fn_abuse_reports.php', 'fn_dynamic_qr_held.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_changes.php'] as $saFn) {
    $saWithMember += preg_match_all('/siteCopyMemberActionRefusal\(null, [^)]+\)/', (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $saFn));
}
// 🔗 Round 28 L2: the five code actions use siteCopyCodeActionRefusal() (tests/test_round28_review_fixes.php).
assertEquals(2, $saWithMember, 'trust and review flags name the member they act on');
assertContains("'user.test_marks'", (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin.php'), 'setting the marks is a known change-log action');
$saUpgrade = include $saSite . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0043_test_accounts_and_testers.php';
assertEquals([], migrationValidateDefinition($saUpgrade, '0043_test_accounts_and_testers'), 'upgrade 0043 passes every rule');
assertEquals([], migrationAddOnlyProblems($saUpgrade), 'upgrade 0043 only adds, so a test site may apply it');
