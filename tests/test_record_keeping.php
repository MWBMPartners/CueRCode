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

// 🗓️ Without a database nothing is known, so no date is written and nothing fails.
assertEquals(null, recordColumnReady('tblUsers', 'expiredAt'), 'no database: cannot tell');
assertEquals(['', '', '', '', ['column' => '', 'value' => '']], [recordSwitchDateSql('tblQRRedirects', false), recordSwitchDateSql('tblQRRedirects', true), recordLinkEndSql('tblPasswordResets', 'used'), recordDetailsRemovedSql('tblUserSessions'), recordCreatedAtSql('tblHumanCheckState')], 'then the pieces are empty and the change itself still goes ahead');
assertEquals(null, recordUnconfirmedKeepDays(), 'nor is the time for unconfirmed accounts, which is never taken to be the default');
assertEquals(['done' => 0, 'more' => false, 'failed' => 0], recordUnconfirmedRun(microtime(true) + 5, 10), 'so no account is emptied');
assertTrue(in_array('unconfirmed_account_keep_days', siteCopySettingSharedKeys(), true), 'the time for unconfirmed accounts is changed on live only');

// 🧱 The two upgrades only add things, and no new date has a value of its own:
//    that would put a false date on every record made before.
requireFn('fn_migrations.php');
foreach (['0062_record_dates', '0063_ended_sign_ins'] as $rkKey) {
    $rkUpgrade = require $rkSite . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . $rkKey . '.php';
    foreach ($rkUpgrade['steps'] as $rkAt => $rkStep) {
        assertEquals([], migrationValidateStep($rkStep, $rkAt + 1), $rkKey . ': step ' . ($rkAt + 1) . ' is allowed');
        assertTrue(in_array($rkStep['type'], ['add_column', 'add_index'], true) && stripos($rkStep['sql'], 'DEFAULT') === false && stripos($rkStep['sql'], 'NOT NULL') === false, $rkKey . ': ' . $rkStep['name'] . ' on ' . $rkStep['table'] . ' starts empty');
    }
}

// 🚫 A linked sign-in that has ended (decision 0121).
requireFn('fn_oauth.php');
assertFalse(oauthLinkHasEnded(['oauthID' => 1]), 'before upgrade 0063 no link can have ended');
assertFalse(oauthLinkHasEnded(['oauthID' => 1, 'endedAt' => null]), 'a link with no end date works');
assertTrue(oauthLinkHasEnded(['oauthID' => 1, 'endedAt' => '2026-12-24 10:00:00']), 'one with an end date does not');
// 🛡️ Every statement that READS linked sign-ins or passkeys must see the flag.
$rkReaders = [];
foreach (glob(CUERCODE_FUNCTIONS_DIR . '*.php') as $rkFile) {
    preg_match_all('/SELECT[^;]{0,200}?FROM `(?:tblUserOAuth|tblWebAuthnCredentials)`/', (string) file_get_contents($rkFile), $rkSeen);
    foreach ($rkSeen[0] as $rkOne) {
        $rkReaders[] = basename($rkFile) . ': ' . substr($rkOne, 0, 12);
    }
}
assertEquals(['fn_oauth.php: SELECT `o`.*', 'fn_oauth.php: SELECT * FRO'], $rkReaders, 'only two statements read linked sign-ins, both whole rows and both checked by oauthLinkHasEnded(); a new one must do the same');

// 🗣️ "Not known" is said, never guessed.
requireFn('fn_admin_plans.php');
assertEquals('', adminPlansOffWords(null, 4, 'Europe/London'), 'off sale: nothing to say');
assertEquals('', adminPlansOffWords([5 => null], 4, 'Europe/London'), 'nor about one that is on sale');
assertEquals('Taken off sale: date not known.', adminPlansOffWords([4 => null], 4, 'Europe/London'), 'an old one says its date is not known');
assertContains('24 Dec 2026', adminPlansOffWords([4 => '2026-12-24 10:00:00'], 4, 'Europe/London'), 'a dated one says when');
