<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Records are kept: the rules, without a database (#237)
 * ==============================================================================
 *
 * Path: tests/test_record_keeping.php
 *
 * Decision 0120: database records are flagged, not removed. The first part is a
 * GUARD: it lists every statement in the program that still removes rows. A new
 * one makes this test fail, and so does an old one that has gone (so the list
 * can only shrink, stage by stage: .claude/plans/keep-records-plan.md).
 *
 * The clean-ups themselves are tested against a real database in
 * tests/integration/record_keeping_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

requireFn('fn_code_retention.php');
requireFn('fn_record_keeping.php');

/**
 * 🔎 How many statements in one PHP file remove rows, by reading only its
 *    strings (comments do not count). Neighbouring strings are read one by
 *    one, so a statement split over lines is still counted once.
 *
 * @param string $rkSource The PHP text
 * @return int
 */
function rkRemovalsIn(string $rkSource): int
{
    $rkFound = 0;
    foreach (token_get_all($rkSource) as $rkToken) {
        if (!is_array($rkToken) || !in_array($rkToken[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
            continue;
        }
        // 📌 DELETE FROM x, DELETE `q` FROM x, TRUNCATE x, REPLACE INTO x and
        //    DROP TABLE/DATABASE x, where x is a name in backticks or tblSomething.
        $rkFound += (int) preg_match_all('/\b(?:DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*(?:`?\w+`?\s+)?FROM|TRUNCATE(?:\s+TABLE)?|REPLACE\s+INTO|DROP\s+(?:TABLE|DATABASE)(?:\s+IF\s+EXISTS)?)\s+(?:`|tbl)/i', $rkToken[1]);
    }

    return $rkFound;
}

// 🧪 The reader itself: it must see each shape, and not see comments or words.
foreach (['DELETE FROM `tblX` WHERE 1', "DELETE\n FROM tblX", 'DELETE `q` FROM `tblX` AS `q`', 'TRUNCATE TABLE `tblX`', 'TRUNCATE `tblX`', 'REPLACE INTO `tblX` VALUES (1)', 'DROP TABLE IF EXISTS `tblX`', 'delete from `tblX`'] as $rkSql) {
    assertEquals(1, rkRemovalsIn("<?php\n\$a = '" . $rkSql . "';"), 'the guard sees: ' . $rkSql);
}
assertEquals(1, rkRemovalsIn("<?php\n\$a = \"DELETE FROM `tblX` WHERE a = \$b\";"), 'the guard sees one inside a string with a variable');
foreach (["// DELETE FROM `tblX`", "/* TRUNCATE `tblX` */", "\$a = 'ON DELETE CASCADE';", "\$a = 'Delete from my account';", "\$a = 'UPDATE `tblX` SET a = 1';"] as $rkCode) {
    assertEquals(0, rkRemovalsIn("<?php\n" . $rkCode), 'the guard does not mind: ' . $rkCode);
}

// 🛡️ THE GUARD. Never add a line here to make the test pass: flag the record
//    instead (decision 0120). A line may only go.
$rkAllowed = [
    '_functions/fn_admin_plans.php'        => 2, // a plan or price nobody used (stage 5)
    '_functions/fn_api_account.php'        => 2, // erasure: linked sign-ins, passkeys (stage 4)
    '_functions/fn_api_auth.php'           => 1, // API rate marks (stage 5)
    '_functions/fn_auth.php'               => 2, // password reset: linked sign-ins, passkeys (stage 4)
    '_functions/fn_dynamic_qr_changes.php' => 1, // change history (stage 3)
    '_functions/fn_email.php'              => 5, // emails, activity log, error log (stage 3)
    '_functions/fn_go2mylink.php'          => 1, // call marks (stage 5)
    '_functions/fn_human_check.php'        => 1, // human-check marks (stage 5)
    '_functions/fn_link_checks.php'        => 3, // finished link checks (stage 3)
    '_functions/fn_no_script_route.php'    => 2, // emailed sign-ins (stage 3), form marks (stage 5)
    '_functions/fn_oauth.php'              => 1, // a member unlinks a sign-in (stage 4)
    '_functions/fn_site_copy_plans.php'    => 1, // a test site's own plan (stage 5)
    '_functions/fn_site_copy_values.php'   => 1, // a test site's own setting (stage 5)
    '_functions/fn_url_reputation.php'     => 1, // harmful-address records (stage 3)
];
$rkSite  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$rkFound = [];
$rkRead  = 0;
$rkFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rkSite, FilesystemIterator::SKIP_DOTS));
foreach ($rkFiles as $rkFile) {
    $rkPath = str_replace(DIRECTORY_SEPARATOR, '/', substr((string) $rkFile, strlen($rkSite)));
    if ($rkFile->getExtension() !== 'php' || str_starts_with($rkPath, '_libraries/')) {
        continue;
    }
    $rkRead++;
    $rkCount = rkRemovalsIn((string) file_get_contents((string) $rkFile));
    if ($rkCount > 0) {
        $rkFound[$rkPath] = $rkCount;
    }
}
ksort($rkFound);
assertTrue($rkRead > 150, 'the guard read the whole site (' . $rkRead . ' files)');
assertEquals($rkAllowed, $rkFound, 'decision 0120: records are flagged, not removed; no new statement that removes rows');

// 📋 What the daily clean-up empties: only personal parts, only once, and
//    never a live session.
$rkTasks = recordKeepingTasks();
assertEquals(['erased_sessions', 'erased_key_names', 'ended_sessions', 'ended_reset_links'], array_slice(array_keys($rkTasks), 0, 4), 'the daily clean-up\'s jobs');
assertFalse(recordKeepingIsDue('alpha'), 'the clean-up is never due on a test site');
assertFalse(recordKeepingIsDue('unknown'), 'nor on a copy that cannot tell which it is');
assertEquals('not_live', recordKeepingRun('beta')['skipped'], 'and does nothing there when called');

// 👋 Erasing an account ends its links in the same step, and removes neither
//    its sessions nor its keys.
$rkErase = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
assertContains('recordEndAccountLinks($userID', $rkErase, 'erasure ends the account\'s links');
assertFalse(str_contains($rkErase, "'DELETE FROM `tblPasswordResets`"), 'and keeps the records of them');
