<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Database upgrades and the copies of the site (#210 P7)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_upgrades.php
 *
 * WHAT THIS PROVES (plain English), decisions 0074, 0082 and 0085:
 *
 *   1. An added column must allow empty or have a default; every existing
 *      upgrade still passes that rule.
 *   2. Which upgrades only add things (a test site may apply them) and which
 *      wait for the live site (they change existing rows or add rules).
 *   3. Who may apply: live as before; a test site only after a backup is
 *      confirmed (or the installer's first set-up of an empty database); an
 *      unknown copy never. The command line takes --backup-confirmed; the
 *      reports and exit codes say what happened.
 *   4. The setup page: live as before; a test site only on a completely
 *      empty database; an unknown copy never.
 *   5. The command-line tools follow the same copy rules (admin access,
 *      human check), and every caller passes what the engine needs.
 *
 *   NO DATABASE IS OPENED (tests/integration/site_copy_values_real_mysql.php,
 *   scenario T, proves the engine on a real server).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P7)
 * @see         web/CueRCode.net/_functions/fn_migrations.php
 */

requireFn('fn_migrations.php');
requireFn('fn_install_checks.php');
requireFn('fn_admin.php');
requireFn('fn_human_check.php');

$suSite = dirname(CUERCODE_FUNCTIONS_DIR) . DIRECTORY_SEPARATOR;

// ==============================================================================
// 1️⃣ Added columns allow empty or have a default
// ==============================================================================
$suStep = static function (string $sql): array {
    return ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => $sql];
};
$suErrors = migrationValidateStep($suStep('ALTER TABLE `tblX` ADD COLUMN `c` INT UNSIGNED NOT NULL'), 1);
assertTrue($suErrors !== [] && str_contains(implode(' ', $suErrors), 'decision 0074'), 'a NOT NULL column with no default is refused (decision 0074)');
assertEquals([], migrationValidateStep($suStep('ALTER TABLE `tblX` ADD COLUMN `c` INT UNSIGNED NOT NULL DEFAULT 0'), 1), 'NOT NULL with a default is fine');
assertEquals([], migrationValidateStep($suStep('ALTER TABLE `tblX` ADD COLUMN `c` VARCHAR(20) NULL'), 1), 'a column that may be empty is fine');
assertEquals([], migrationValidateStep($suStep("ALTER TABLE `tblX` ADD COLUMN `c` VARCHAR(20) NULL COMMENT 'was NOT NULL once'"), 1), 'the words inside a COMMENT do not count');
$suErrors = migrationValidateStep($suStep("ALTER TABLE `tblX` ADD COLUMN `c` VARCHAR(20) NOT NULL COMMENT 'DEFAULT is in the comment only'"), 1);
assertTrue($suErrors !== [], 'a DEFAULT only inside the COMMENT does not count');

$suLoaded = migrationLoadAll(migrationDefaultDirectory());
assertEquals([], $suLoaded['errors'], 'the upgrade folder reads cleanly');
$suFiles = 0;
foreach ($suLoaded['migrations'] as $suKey => $suMigration) {
    $suFiles++;
    assertEquals([], migrationValidateDefinition($suMigration['definition'], $suKey), $suKey . ' passes every rule, including "an added column allows empty or has a default"');
}
assertTrue($suFiles >= 30, 'every existing upgrade was checked (' . $suFiles . ')');

// ==============================================================================
// 2️⃣ Which upgrades only add things
// ==============================================================================
$suDef = static function (array $steps): array {
    return ['key' => '0099_x', 'description' => 'x', 'steps' => $steps];
};
assertEquals([], migrationAddOnlyProblems($suDef([
    ['type' => 'create_table', 'table' => 'tblX', 'sql' => 'CREATE TABLE IF NOT EXISTS `tblX` (`a` INT)'],
    ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT NULL'],
    ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` (`c`)'],
    ['type' => 'add_column', 'table' => 'tblX', 'name' => 'default', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `default` INT NULL COMMENT \'not UNIQUE, no CHECK\''],
    ['type' => 'create_table', 'table' => 'tblZ', 'sql' => 'CREATE TABLE IF NOT EXISTS `tblZ` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `u` INT NULL UNIQUE)'],
])), 'a new table (with its own keys), a new column (even one named `default`, with key words only in its comment) and an ordinary index only add things');
// 🧾 Round 29 M3: new rows only into allow-listed tables (none yet); never these.
foreach (['tblUsers', 'tblSettings', 'tblSiteCopyValues'] as $suNever) {
    assertFalse(in_array($suNever, migrationAddOnlyInsertTables(), true), 'round 29 M3: ' . $suNever . ' is never on the allow-list');
    assertTrue(migrationAddOnlyProblems($suDef([['type' => 'insert_if_missing', 'table' => $suNever, 'sql' => 'INSERT INTO `' . $suNever . '` (`a`) SELECT 1 ON DUPLICATE KEY UPDATE `a` = `a`']])) !== [], 'round 29 M3: adding rows to ' . $suNever . ' waits for the live site');
}
foreach (['UNIQUE', 'PRIMARY KEY', 'CHECK (`c` > 0)', 'REFERENCES `tblY` (`id`)', 'AUTO_INCREMENT', 'CONSTRAINT `k` CHECK (`c` > 0)'] as $suRule) {
    assertTrue(migrationAddOnlyProblems($suDef([['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT NULL ' . $suRule]])) !== [], 'round 29 M3: an added column with ' . $suRule . ' waits for the live site');
}
assertTrue(migrationAddOnlyProblems($suDef([['type' => 'create_table', 'table' => 'tblZ', 'sql' => 'CREATE TABLE IF NOT EXISTS `tblZ` (`c` INT, FOREIGN KEY (`c`) REFERENCES `tblUsers` (`userID`))']])) !== [], 'round 29 M3: a new table linked to an existing one waits for the live site');
assertEquals([], migrationValidateDefinition(['key' => '0099_x', 'description' => 'x', 'steps' => [['type' => 'add_column', 'table' => 'tblX', 'name' => 'default', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `default` INT NOT NULL DEFAULT 0']]], '0099_x'), 'round 29 M3: a column named `default` WITH a default is fine');
assertTrue(migrationValidateDefinition(['key' => '0099_x', 'description' => 'x', 'steps' => [['type' => 'add_column', 'table' => 'tblX', 'name' => 'default', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `default` INT NOT NULL']]], '0099_x') !== [], 'round 29 M3: a column named `default` with NO default is refused (its name is not a DEFAULT)');
$suCases = [
    'unique key'  => [['type' => 'add_index', 'table' => 'tblX', 'name' => 'u', 'sql' => 'ALTER TABLE `tblX` ADD UNIQUE KEY `u` (`c`)'], 'unique key'],
    'foreign key' => [['type' => 'add_foreign_key', 'table' => 'tblX', 'name' => 'f', 'sql' => 'ALTER TABLE `tblX` ADD CONSTRAINT `f` FOREIGN KEY (`c`) REFERENCES `tblY` (`id`)'], 'link between tables'],
    'update'      => [['type' => 'update_if_unchanged', 'table' => 'tblX', 'sql' => "UPDATE `tblX` SET `c` = 1 WHERE `c` = 0"], 'changes existing rows'],
    'widen'       => [['type' => 'widen_decimal_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` MODIFY COLUMN `c` DECIMAL(12,3) NOT NULL', 'expectComment' => ''], 'changes an existing column'],
    'plan row'    => [['type' => 'insert_if_missing', 'table' => 'tblSubscriptionPlans', 'sql' => 'INSERT INTO `tblSubscriptionPlans` (`a`) SELECT 1 ON DUPLICATE KEY UPDATE `a` = `a`'], 'live site would use'],
    'unknown'     => [['type' => 'something_new', 'table' => 'tblX', 'sql' => 'x'], 'not yet known'],
];
foreach ($suCases as $suName => $suCase) {
    $suProblems = migrationAddOnlyProblems($suDef([$suCase[0]]));
    assertTrue(count($suProblems) === 1 && str_contains($suProblems[0], $suCase[1]), 'a ' . $suName . ' step waits for the live site ("' . $suCase[1] . '")');
}
assertEquals([], migrationAddOnlyProblems($suLoaded['migrations']['0042_site_copy_row_tags']['definition']), 'upgrade 0042 (the row tags) only adds, so a test site may apply it');
assertTrue(migrationAddOnlyProblems($suLoaded['migrations']['0006_three_decimal_money_columns']['definition']) !== [], 'upgrade 0006 (wider money columns) waits for the live site');

// ==============================================================================
// 3️⃣ Who may apply, and what the tools say
// ==============================================================================
assertEquals('', migrationCopyApplyRefusal('apply', 'live', false, false), 'live applies as before (no new question)');
foreach (['status', 'dry-run'] as $suMode) {
    foreach (['live', 'alpha', 'unknown'] as $suCopy) {
        assertEquals('', migrationCopyApplyRefusal($suMode, $suCopy, false, false), $suCopy . ' may always look (' . $suMode . ')');
    }
}
foreach (['alpha', 'beta', 'rc'] as $suCopy) {
    assertContains('Confirm that a recent backup', migrationCopyApplyRefusal('apply', $suCopy, false, false), $suCopy . ' applies nothing without a confirmed backup');
    assertEquals('', migrationCopyApplyRefusal('apply', $suCopy, true, false), $suCopy . ' applies once a backup is confirmed');
    assertEquals('', migrationCopyApplyRefusal('apply', $suCopy, false, true), $suCopy . '\'s installer sets up an empty database without asking (decision 0082)');
}
assertContains('cannot tell which copy it is', migrationCopyApplyRefusal('apply', 'unknown', true, true), 'an unknown copy applies nothing, whatever it says');
assertEquals('alpha', migrationCopyFor(['copy' => 'alpha']), 'tests can name the copy');

assertEquals(['ok' => true, 'mode' => 'apply', 'error' => ''], migrationParseCliArgs(['migrate.php', '--apply', '--backup-confirmed']), 'the command line accepts --backup-confirmed');
assertTrue(migrationCliBackupConfirmed(['migrate.php', '--apply', '--backup-confirmed']), '... and reads it');
assertFalse(migrationCliBackupConfirmed(['--backup-confirmed', '--apply']), 'the script name itself never counts');
assertFalse(migrationCliBackupConfirmed(['migrate.php', '--apply']), 'no option, no confirmation');
assertContains('--backup-confirmed', implode("\n", migrationCliUsage()), 'the help explains it');

$suRefused = ['status' => 'copy_refused', 'error' => 'This is the alpha test site ...', 'migrations' => [], 'pending' => []];
assertEquals(CUERCODE_MIGRATE_EXIT_REFUSED, migrationExitCodeForResult('apply', $suRefused), 'a copy refusal exits with 2 (refused)');
assertContains('Refused: This is the alpha test site', implode("\n", migrationFormatReport('apply', $suRefused)), 'and says why');
$suPartial = [
    'status' => 'ok', 'pending' => ['0098_a', '0099_b'],
    'migrations' => [
        ['key' => '0098_a', 'outcome' => 'applied', 'stepsRun' => 1, 'stepsSkipped' => 0, 'problems' => []],
        ['key' => '0099_b', 'outcome' => 'waits_for_live', 'stepsRun' => 0, 'stepsSkipped' => 0, 'problems' => ['step 1 (update_if_unchanged tblX) changes existing rows']],
    ],
];
$suReport = implode("\n", migrationFormatReport('apply', $suPartial));
assertTrue(str_contains($suReport, 'Waits for the live site: 0099_b') && str_contains($suReport, 'changes existing rows') && str_contains($suReport, '1 upgrade(s) applied here; 1 wait for the live site'), 'a test site\'s report names what waits for live and why');
assertEquals(CUERCODE_MIGRATE_EXIT_OK, migrationExitCodeForResult('apply', $suPartial), 'applying what may be applied is a success');
$suLiveReport = migrationFormatReport('apply', ['status' => 'ok', 'pending' => ['0098_a'], 'migrations' => [['key' => '0098_a', 'outcome' => 'applied', 'stepsRun' => 1, 'stepsSkipped' => 0, 'problems' => []]]]);
assertEquals('Done - 1 upgrade(s) applied.', end($suLiveReport), 'live\'s report is worded exactly as before');

// ==============================================================================
// 4️⃣ The setup page (decision 0082)
// ==============================================================================
assertEquals('', installSiteCopyRefusal('live', 25), 'live\'s setup page behaves as before (its own checks decide)');
assertEquals('', installSiteCopyRefusal('alpha', 0), 'alpha may set up a completely empty database');
assertContains('decision 0082', installSiteCopyRefusal('alpha', 1), 'alpha refuses a database holding even one table');
assertContains('could not check', installSiteCopyRefusal('beta', null), 'a test site refuses when it cannot count the tables');
assertContains('decision 0085', installSiteCopyRefusal('unknown', 0), 'an unknown copy never sets anything up, even on an empty database');
$suInstaller = (string) file_get_contents($suSite . 'public_html' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php');
// 🧭 #216: the set-up wizard refuses an unknown copy before anything else,
//    and re-counts the tables inside the installer's lock before creating any.
assertTrue(strpos($suInstaller, 'if (!siteCopyIsKnown($setupCopy)) {') < strpos($suInstaller, '$setupKey = setupWizardEnsureKey($setupPaths);'), 'the wizard refuses a copy that cannot tell which it is before it even writes a key');
$suRecount = strpos($suInstaller, '$setupTablesNow = installCountDatabaseTables($setupDb);');
assertTrue($suRecount !== false && $suRecount > (int) strpos($suInstaller, '$setupLock = migrationDbAcquireInstallerLock($setupDb);') && $suRecount < (int) strpos($suInstaller, '$setupRun = setupWizardRunDatabase('), 'the wizard checks the database is still empty (or its own) inside its lock and before creating anything');
assertContains("\$upgradeOptions = ['freshInstall' => true];", (string) file_get_contents($suSite . '_functions' . DIRECTORY_SEPARATOR . 'fn_setup_wizard.php'), 'a test site\'s wizard marks its first set-up');

// ==============================================================================
// 5️⃣ The command-line tools and the admin page follow the same rules
// ==============================================================================
assertEquals('', adminCliCopyRefusal('grant', 'live'), 'live grants Global Admins as before');
assertEquals('', adminCliCopyRefusal('list', 'alpha'), 'any copy may list them (read only)');
assertContains('live site only', adminCliCopyRefusal('grant', 'alpha'), 'alpha cannot grant (a real account on the live site)');
assertContains('live site only', adminCliCopyRefusal('revoke', 'rc'), 'release-candidate cannot revoke');
assertContains('cannot tell which copy it is', adminCliCopyRefusal('grant', 'unknown'), 'an unknown copy cannot grant');
$suAdminCli = (string) file_get_contents($suSite . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'admin_access.php');
assertTrue(strpos($suAdminCli, 'adminCliCopyRefusal(') < strpos($suAdminCli, "dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php'"), 'the admin-access tool refuses before it connects');
foreach (['alpha', 'unknown'] as $suCopy) {
    siteCopyValuesPretend($suCopy);
    $suSaved = humanCheckCliSaveChoice('none', 'cli:test');
    assertTrue($suSaved['ok'] === false && str_contains($suSaved['message'], 'Nothing was changed'), 'the human-check tool cannot switch the check off from ' . $suCopy . ' (' . $suSaved['message'] . ')');
}
siteCopyValuesPretend(null);
$suMigrateCli = (string) file_get_contents($suSite . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'migrate.php');
assertContains("['backupConfirmed' => migrationCliBackupConfirmed(\$migrateArguments)]", $suMigrateCli, 'the upgrade tool passes --backup-confirmed to the engine');
$suAdminSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin.php');
assertContains("migrationApplyPending(getDB(), 'admin:' . (int) \$admin['userID'], false, ['backupConfirmed' => true])", $suAdminSource, 'the admin page (which requires the backup tick) confirms the backup to the engine');
$suUpgradesPage = (string) file_get_contents($suSite . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'upgrades' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(str_contains($suUpgradesPage, "isset(\$_POST['confirm_backup'])") && str_contains($suUpgradesPage, 'Waits for the live site: '), 'the upgrades page still requires the tick and shows what waits for live');
$suEngine = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php');
assertContains("\$appliedBy = \$copy . ':' . \$appliedBy;", $suEngine, 'the ledger\'s "applied by" names a test copy');
