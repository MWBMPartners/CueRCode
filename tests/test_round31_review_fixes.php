<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-thirty-one check findings (#217)
 * ==============================================================================
 *
 * Path: tests/test_round31_review_fixes.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   L1  The add-only upgrade check also catches an index whose worked-out
 *       part is not the first one, and a SERIAL column (both are rules every
 *       existing row must follow, so they wait for the live site).
 *   L2  A folder named "Live" (capital L) is not the live folder: a copy
 *       that cannot tell which it is, in such a folder, with signs of a test
 *       copy, is closed like any other unsure test copy. Only "live" itself
 *       keeps its pages.
 *   L3  The test-site gate reads "//x/login/" as "/x/login/" (what Apache
 *       serves), not as the open sign-in page "/login/".
 *   L4  The README's first-admin command is the server one.
 *
 *   Uses only a throwaway folder, which it removes. NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#217 round 31)
 */

requireFn('fn_migrations.php');
requireFn('fn_site_copy.php');
requireFn('fn_site_copy_accounts.php');

$r31Ds = DIRECTORY_SEPARATOR;

// ==============================================================================
// L1 An index's later worked-out part, and SERIAL
// ==============================================================================
$r31Def = static function (array $step): array {
    return ['key' => '0099_x', 'description' => 'x', 'steps' => [$step]];
};
$r31Waits = [
    'an index whose SECOND part is worked out' => ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` (`a`, (`b` + 1))'],
    'an index whose third part is worked out'  => ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` (`a`,`b`,(LOWER(`c`)))'],
    'a SERIAL column'                          => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` SERIAL'],
    'an integer column with SERIAL DEFAULT VALUE' => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT SERIAL DEFAULT VALUE'],
];
foreach ($r31Waits as $r31What => $r31Step) {
    assertEquals([], migrationValidateDefinition($r31Def($r31Step), '0099_x'), 'L1: ' . $r31What . ' is a valid step (so only the add-only check can stop it)');
    assertTrue(migrationAddOnlyProblems($r31Def($r31Step)) !== [], 'L1: ' . $r31What . ' waits for the live site');
}
$r31Adds = [
    'an index with a prefix length'     => ['type' => 'add_index', 'table' => 'tblX', 'name' => 'i', 'sql' => 'ALTER TABLE `tblX` ADD INDEX `i` (`a`(10), `b`)'],
    'a column named `serial`'           => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'serial', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `serial` INT NULL'],
    'SERIAL only in a comment'          => ['type' => 'add_column', 'table' => 'tblX', 'name' => 'c', 'sql' => 'ALTER TABLE `tblX` ADD COLUMN `c` INT NULL COMMENT \'serial number\''],
];
foreach ($r31Adds as $r31What => $r31Step) {
    assertEquals([], migrationAddOnlyProblems($r31Def($r31Step)), 'L1: ' . $r31What . ' still only adds');
}

// ==============================================================================
// L2 "Live" is not the live folder
// ==============================================================================
// 🗂️ Each folder gets its own throwaway parent: a Mac's disk ignores
//    capitals, so "Live" and "live" cannot sit side by side.
$r31Base = sys_get_temp_dir() . $r31Ds . 'cuercode_r31_' . bin2hex(random_bytes(6));
$r31Made = [];
$r31Copy = static function (string $name) use ($r31Base, $r31Ds, &$r31Made): string {
    $root = $r31Base . $r31Ds . bin2hex(random_bytes(4)) . $r31Ds . $name;
    mkdir($root, 0700, true);
    $r31Made[] = $root;
    return $root;
};
$r31Capital = $r31Copy('Live');
assertEquals('unknown', siteCopyWorkOut($r31Capital, ['cron' => 'alpha'])['copy'], 'L2: a "Live" folder with no marker and a cron line naming alpha cannot tell which copy it is');
assertEquals(['cron'], siteCopyTestHints($r31Capital, ['cron' => 'alpha']), 'L2: ...and the cron line is a sign of a test copy, so it is closed');
assertEquals(['credentials'], siteCopyTestHints($r31Capital, ['credentials' => 'beta']), 'L2: the same for a credentials file naming beta');
$r31Lower = $r31Copy('live');
assertEquals([], siteCopyTestHints($r31Lower, ['cron' => 'alpha']), 'L2: the real live folder still shows no sign (round 30 M1)');
assertEquals('live', siteCopyWorkOut($r31Lower, [])['copy'], 'L2: "live" is the live copy');
assertEquals('unknown', siteCopyWorkOut($r31Capital, [])['copy'], 'L2: "Live" alone is not (the two checks now agree)');

foreach ($r31Made as $r31Folder) {
    @rmdir($r31Folder);
    @rmdir(dirname($r31Folder));
}
@rmdir($r31Base);

// ==============================================================================
// L3 The gate's reading of the request path
// ==============================================================================
$r31Paths = [
    '//x/login/'                  => '/x/login/',
    '//login/'                    => '/login/',
    '/admin//users/?a=//login/'   => '/admin/users/',
    '/x/?next=/login/'            => '/x/',
    '/x/#/login/'                 => '/x/',
    'https://alpha.example/x/y/'  => '/x/y/',
    '/%2F%2Fx/login/'             => '/x/login/',
];
foreach ($r31Paths as $r31Uri => $r31Want) {
    assertEquals($r31Want, siteCopyTesterRequestPath($r31Uri), 'L3: ' . $r31Uri . ' is read as ' . $r31Want);
}
assertFalse(siteCopyTesterGateDecisionForAll('alpha', '//x/login/', [])['allow'], 'L3: "//x/login/" is not the open sign-in page on a test site');
assertTrue(siteCopyTesterGateDecisionForAll('alpha', '/login/', [])['allow'], 'L3: the real sign-in page stays open');

// ==============================================================================
// L4 The README's command
// ==============================================================================
$r31Readme = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'README.md');
assertFalse(str_contains($r31Readme, 'php web/CueRCode.net/_includes/cli/admin_access.php first-admin'), 'L4: the README no longer gives the checkout path for first-admin');
assertContains('/usr/local/php84/bin/php ~/cuercode/alpha/CueRCode.net/_includes/cli/admin_access.php first-admin', $r31Readme, 'L4: it gives the same server command as docs/INSTALL.md');
