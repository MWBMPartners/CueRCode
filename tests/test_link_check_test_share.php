<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The test sites' share of the daily link checks (#210, 0088)
 * ==============================================================================
 *
 * Path: tests/test_link_check_test_share.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. Decision 0088: the test sites together may use a share of the daily
 *      link-safety checks: 10% by default, a Global Admin setting (0 to 50),
 *      kept with the shared settings so only the live site can change it.
 *   2. The count: on a test site one database statement adds the check to
 *      the day's share AND to the test sites' count, only while both have
 *      room, so requests at the same moment can never go past either; the
 *      rest of the day is always kept for live. Live's own statement is the
 *      same as before. Before upgrade 0044 a test site makes no check.
 *      Each member's own allowance is counted exactly as before.
 *   3. Reports: on a test site a report may be about a test account's code or
 *      a code made on that test site (decision 0078); the page and the
 *      storing both ask the same rule.
 *   4. Upgrade 0044 only adds a column with a default, so a test site may
 *      apply it.
 *
 *   NO DATABASE IS OPENED (tests/integration/site_copy_values_real_mysql.php,
 *   scenario V, proves the counting and the reports against a real server).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         web/CueRCode.net/_functions/fn_link_checks.php - linkCheckBudget()
 * @see         docs/decisions/0088-test-sites-get-a-small-share-of-the-daily-link-checks.md
 */

requireFn('fn_link_checks.php');
requireFn('fn_site_copy_values.php');
requireFn('fn_migrations.php');
requireFn('fn_admin_settings.php');

$lsConfig = static function (array $values): callable {
    return static function (string $key, mixed $default = null) use ($values): mixed {
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }
        return $default;
    };
};

// ==============================================================================
// 1️⃣ The setting
// ==============================================================================
$lsDefault = linkCheckSettings($lsConfig([]));
assertEquals(10, $lsDefault['testSitesSharePercent'], 'the test sites\' share starts at 10% (decision 0088)');
assertEquals(300, $lsDefault['testSitesLimit'], '...which is 300 of the default 3000 checks a day');
assertEquals(2700, $lsDefault['dailyCap'] - $lsDefault['testSitesLimit'], '...so at least 2700 are always kept for live');
$lsSet = linkCheckSettings($lsConfig(['link_check_cap_per_day' => '1000', 'link_check_test_sites_share_percent' => '25']));
assertEquals(250, $lsSet['testSitesLimit'], 'a Global Admin\'s 25% of 1000 is 250');
assertEquals(0, linkCheckSettings($lsConfig(['link_check_test_sites_share_percent' => '0']))['testSitesLimit'], '0% gives the test sites no checks at all');
assertEquals(10, linkCheckSettings($lsConfig(['link_check_test_sites_share_percent' => '51']))['testSitesSharePercent'], 'more than 50% is not accepted (the default applies)');
assertEquals(10, linkCheckSettings($lsConfig(['link_check_test_sites_share_percent' => 'lots']))['testSitesSharePercent'], 'a value that is not a number: the default');
assertEquals($lsDefault['directLimit'], linkCheckSettings($lsConfig(['link_check_test_sites_share_percent' => '50']))['directLimit'], 'the share changes nothing about live\'s own numbers');
assertTrue(in_array(CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE, siteCopySettingSharedKeys(), true), 'the share is a shared setting: changed on live only (decision 0083)');
$lsField = null;
foreach (adminSettingsRegistry() as $lsCandidate) {
    if ($lsCandidate['key'] === CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE) {
        $lsField = $lsCandidate;
    }
}
assertTrue(is_array($lsField) && $lsField['min'] === 0 && $lsField['max'] === 50 && $lsField['default'] === 10 && $lsField['section'] === 'dynamic', 'a Global Admin sets it on /admin/settings/ (Dynamic QR codes), 0 to 50, default 10');

// ==============================================================================
// 2️⃣ The count (source: one statement, live's unchanged)
// ==============================================================================
$lsSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php');
assertContains("'UPDATE `tblLinkCheckUsage` SET ' . \$column . ' = ' . \$column . ' + 1, `testChecks` = `testChecks` + 1 WHERE `usageDate` = ? AND ' . \$column . ' < ? AND `testChecks` < ?'", $lsSource, 'a test site\'s check is counted in ONE statement, only while the day\'s share and the test sites\' share both have room');
assertContains("'UPDATE `tblLinkCheckUsage` SET ' . \$column . ' = ' . \$column . ' + 1 WHERE `usageDate` = ? AND ' . \$column . ' < ?'", $lsSource, 'live\'s statement is exactly as before');
$lsBudgetAt = (int) strpos($lsSource, 'function linkCheckBudget(');
$lsGroupAt  = strpos($lsSource, 'if ($testGroup && !linkCheckUpgrade0044Ready()) {', $lsBudgetAt);
$lsMemberAt = strpos($lsSource, '// 👤 1. The member\'s own allowance', $lsBudgetAt);
assertTrue($lsGroupAt !== false && $lsMemberAt !== false && $lsGroupAt < $lsMemberAt, 'before upgrade 0044 a test site counts nothing, not even the member\'s allowance');
assertEquals('live', linkCheckActingCopy(), 'this checkout acts as live (the tests set it so)');

// ==============================================================================
// 3️⃣ Reports on a test site
// ==============================================================================
requireFn('fn_abuse_reports.php');
assertEquals('', abuseReportCopyRefusal('Anything1', 'live'), 'live: every report is taken, as before');
$lsReports = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_abuse_reports.php');
assertContains('if (abuseReportCopyRefusal($report[\'code\']) !== \'\') {', $lsReports, 'storing a report asks the copy rule first');
assertContains('siteCopyCodeActionRefusal(', $lsReports, '...which is the rule for acting on a code on a test site (decision 0078, round 28 L2)');
$lsPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'report' . DIRECTORY_SEPARATOR . 'index.php');
assertContains('abuseReportCopyRefusal($reportInput[\'code\'])', $lsPage, 'the report page asks the same rule and says why');

// ==============================================================================
// 4️⃣ Upgrade 0044
// ==============================================================================
$lsUpgrade = include CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0044_link_check_test_sites_share.php';
assertEquals([], migrationValidateDefinition($lsUpgrade, '0044_link_check_test_sites_share'), 'upgrade 0044 passes every rule');
assertEquals([], migrationAddOnlyProblems($lsUpgrade), 'upgrade 0044 only adds, so a test site may apply it (decision 0074)');
