<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-one check findings (#212): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round21_review_fixes.php
 *
 *   H1  Takedowns have calls of each minute that nobody else may use (kind
 *       "priority"), the every-minute job sends takedowns before anything
 *       else, and a member's scan totals are limited per hour (both numbers
 *       are Global Admin settings).
 *   M1  A day-long "wait" from Go2My.Link holds a takedown at most a few
 *       minutes (then gently), CueRCode keeps under a daily number with a
 *       share kept for takedowns, and the Global Admins are emailed about
 *       a long hold-up.
 *
 * The database parts are proved by section F of
 * tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (round twenty-one, #212)
 */

requireFn('fn_dynamic_qr_monitor.php');
requireFn('fn_dynamic_qr_member.php');

$r21Getter = static function (array $r21Values): callable {
    return static function (string $r21Key, mixed $r21Default) use ($r21Values): mixed {
        if (array_key_exists($r21Key, $r21Values)) {
            return $r21Values[$r21Key];
        }
        return $r21Default;
    };
};

// ==============================================================================
// ✅ H1: takedowns' own calls, the job's order, a member's scan totals
// ==============================================================================
$r21Pace = go2mylinkPaceSettings($r21Getter([]));
assertTrue($r21Pace['priorityReserve'] === 5 && $r21Pace['member'] === 45 && $r21Pace['background'] === 25, 'H1: by default 5 calls of the 50 a minute are kept for takedowns; members may use 45, the jobs 25');
assertEquals(['perMinute' => 2, 'priorityReserve' => 1, 'memberReserve' => 0, 'member' => 1, 'background' => 1], go2mylinkPaceLimits(2, 5, 5), 'H1: every reserve is clamped so the kind below keeps at least one call a minute');
assertEquals(['perMinute' => 1, 'priorityReserve' => 0, 'memberReserve' => 0, 'member' => 1, 'background' => 1], go2mylinkPaceLimits(1, 5, 5), 'H1: one call a minute is shared by everyone');
assertEquals('priority', go2mylinkPaceKind(['paceKind' => 'priority']), 'H1: a takedown\'s call is "priority" (it used to be counted as an ordinary scheduled job\'s)');
assertEquals('background', go2mylinkPaceKind(['paceKind' => 'anything']), 'H1: an unknown kind is never priority');

$r21Takedown = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php');
$r21Locked   = substr($r21Takedown, (int) strpos($r21Takedown, 'function dynamicQrApplySuspensionLocked('), 4000);
assertTrue(strpos($r21Locked, "\$go2Options['paceKind'] = 'priority';") !== false && strpos($r21Locked, "\$go2Options['paceKind'] = 'priority';") < strpos($r21Locked, 'go2mylinkUpdateDestination('), 'H1: every takedown is sent as "priority", before its first call');

$r21Minute = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
$r21At = static function (string $r21Needle) use ($r21Minute): int {
    $r21Found = strpos($r21Minute, $r21Needle);
    if ($r21Found === false) {
        return PHP_INT_MAX;
    }
    return $r21Found;
};
$r21Takedowns = $r21At('dynamicQrApplyPendingSuspensions()');
foreach (['dynamicQrTidyPendingRows()', 'dynamicQrApplyErasureSwitchOffs()', 'linkCheckProcessQueue()', 'dynamicQrCompareWithGo2MyLink()'] as $r21Step) {
    assertTrue($r21Takedowns < $r21At($r21Step), 'H1: the every-minute job sends takedowns before ' . $r21Step);
}

$r21Settings = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php');
foreach (['CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE', 'CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR'] as $r21Key) {
    assertContains("'key' => " . $r21Key . ',', $r21Settings, 'H1: a Global Admin can set ' . $r21Key);
}
assertEquals(50, dynamicQrScanTotalsHourlyLimit(), 'H1: a member may update 50 scan totals an hour by default');
$r21Member = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php');
$r21Refresh = substr($r21Member, (int) strpos($r21Member, 'function dynamicQrRefreshScanTotals('), 5000);
assertTrue(strpos($r21Refresh, 'dynamicQrTakeScanTotalPlace(') !== false && strpos($r21Refresh, 'dynamicQrTakeScanTotalPlace(') < strpos($r21Refresh, 'go2mylinkScanTotal('), 'H1: a place in the member\'s hour is taken before each scan-total call');

// ==============================================================================
// ✅ M1: a long "wait", the day's number, the admins' email
// ==============================================================================
assertEquals(['perDay' => 4500, 'priorityPerDay' => 250, 'takedownMaxWait' => 300], go2mylinkPaceDaySettings($r21Getter([])), 'M1: by default 4,500 calls a day (under Go2My.Link\'s 5,000), 250 of them kept for takedowns, and a takedown waits at most 5 minutes');
assertEquals(['perDay' => 100, 'priorityPerDay' => 99, 'takedownMaxWait' => 3600], go2mylinkPaceDaySettings($r21Getter(['go2mylink_calls_per_day' => '100', 'go2mylink_priority_reserve_per_day' => '500', 'go2mylink_takedown_max_wait_minutes' => '60'])), 'M1: the takedowns\' daily share always leaves members one call; the longest wait is at most an hour');
assertEquals(300, go2mylinkPaceDaySettings($r21Getter(['go2mylink_takedown_max_wait_minutes' => '0']))['takedownMaxWait'], 'M1: a takedown never waits forever (0 is not usable: the default applies)');
$r21Never = static function (string $r21Key, int $r21Gap): bool {
    return false;
};
assertEquals(['sent' => 0, 'why' => ''], dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 50, 'pauseLength' => 60, 'pauseUntil' => '', 'dayUsed' => 10, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15]), 'M1: a one-minute wait on an ordinary day says nothing');
assertEquals(['sent' => 0, 'why' => 'pause'], dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 86000, 'pauseLength' => 86400, 'pauseUntil' => '2026-12-01 10:00:00', 'dayUsed' => null, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15]), 'M1: a day-long wait is worth an email (none now: one was sent in the last 6 hours)');
assertEquals('day', dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 0, 'pauseLength' => 0, 'pauseUntil' => '', 'dayUsed' => 4250, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15])['why'], 'M1: the day\'s calls for members used up is worth an email too');
$r21Paced = substr((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php'), (int) strpos((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php'), 'function go2mylinkPaceTake('), 6000);
assertTrue(strpos($r21Paced, "\$day['takedownMaxWait']") !== false && strpos($r21Paced, 'go2mylinkPaceDayUsed()') !== false, 'M1: the pacing reads the takedowns\' longest wait and the day\'s count');
assertTrue($r21At('dynamicQrGo2MyLinkPauseAlert()') !== PHP_INT_MAX, 'M1: the every-minute job emails the admins about a long hold-up');
foreach (['CUERCODE_SETTING_GO2MYLINK_PER_DAY', 'CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY', 'CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT', 'CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT'] as $r21Key) {
    assertContains("'key' => " . $r21Key . ',', $r21Settings, 'M1: a Global Admin can set ' . $r21Key);
}
