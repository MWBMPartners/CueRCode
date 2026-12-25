<?php
/**
 * ==============================================================================
 * 🔢 CueRCode - The daily link-check cap, the waiting queue and trusted members (#185)
 * ==============================================================================
 *
 * Path: _functions/fn_link_checks.php
 *
 * WHAT THIS IS (plain English):
 *   Every new or changed destination of a dynamic code is checked with a
 *   link-safety service (Google Web Risk, decisions 0029 and 0035) before it
 *   goes live, and every code in use is checked again each day. Google's
 *   check is free only up to a monthly number, so:
 *
 *   DECISION 0052 - A DAILY CAP (3,000 by default, a Global Admin setting),
 *   in two shares so neither kind can starve the other (the lead's choice,
 *   recorded in #185): the daily re-check of codes already in use may use
 *   its share (50% by default, a setting), and new or changed destinations
 *   (and the ones waiting) the rest. A check is counted BEFORE it is sent, by
 *   one statement that adds one only while the share is not used up, so
 *   requests at the same moment can never go past the cap; a check the
 *   service did not answer is given back. The cap resets at midnight UTC.
 *
 *   A destination that cannot be checked now - its share is used up, or the
 *   service is not answering - waits in tblLinkCheckQueue and is checked by
 *   the every-minute cron job as soon as it can be (after the reset at the
 *   latest), so every one is checked, even if late.
 *
 *   DECISION 0053 - TRUSTED MEMBERS (a Global Admin grants or removes trust,
 *   with a reason; earning it automatically is a later stage, #187): their
 *   waiting link goes LIVE at once and is checked when it can be. Everyone
 *   else's waits, and nothing of theirs is reachable before its check:
 *     - a new code is kept here, not made on Go2My.Link ("unlinked"), until
 *       its check passes;
 *     - a changed destination of a code already working is NOT sent: the
 *       old, checked destination stays in place until the new one passes;
 *     - switching a code on waits too (switching OFF never waits).
 *   Too many failed links (3 within 30 days by default, both settings) PAUSE
 *   a member's trust until a Global Admin looks at it. A trusted member may
 *   have only so many links live and waiting at once (20 by default, a
 *   setting); past that their links wait like everyone's, so one account
 *   cannot fill the queue with links that are already live.
 *
 *   DECISION 0067 (#203) - each link that goes live first is COUNTED, as it
 *   will need a check from the shared share later: against the member's own
 *   daily allowance while it lasts, then against at most 20 extra a day (a
 *   setting); past both it waits like anyone's (linkTrustTakeLiveFirstPlace()).
 *   Admin lifts of a suspension count as checked by a person: when the
 *   check cannot be made at once, the lift goes ahead and the check waits.
 *
 *   Trust is kept per "subject" (a member now, an organisation later) and
 *   per "source" (admin now, automatic later), so neither later stage needs
 *   a change of tables.
 *
 * House rules: full multi-line PHP; MySQLi prepared statements through
 * dbQuery(); every SQL name back-quoted. Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decisions 0052, 0053, #185)
 * @see         _includes/sql/migrations/0013_link_check_cap_queue_and_trust.php - the tables
 * @see         _functions/fn_url_reputation.php - urlReputationCheck(), which counts each check here
 * @see         _functions/fn_redirects.php - dynamicQrCheckDestinationSafety(), the one hook
 * @see         _functions/fn_api_redirects.php - the create and change flows
 * @see         public_html/admin/trust/index.php - the Global Admin screen
 * @see         docs/decisions/0052, 0053, 0061, 0067
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $linkChecksScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $linkChecksScriptFilename = '';
}
if (basename($linkChecksScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// 🧾 #208 M3: readers here note a failed database read (fn_read_failures.php),
//    so "Download my data" can tell a complete download from a partial one.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_read_failures.php';
// 🗓️ #237: the dates kept with records (upgrade 0062).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
// 🔐 Decision 0132: kinds of link, and encrypted addresses (upgrade 0065).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';
unset($linkChecksScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================
if (!function_exists('createDynamicRedirectForOwner')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
}
// 🧾 The admin change log (adminAuditWrite()) and the access check.
if (!function_exists('adminAuditWrite')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
}
// 🚫 dynamicQrSuspend(), dynamicQrQueueNotice() and the cron copy rule.
if (!function_exists('dynamicQrSuspend')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
}
// ⚙️ abuseReportNumberSetting(): one way to read a whole-number setting.
if (!function_exists('abuseReportNumberSetting')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
}

// ==============================================================================
// 🔧 Constants (every number here is only a DEFAULT: the settings decide)
// ==============================================================================

/** @var string tblSettings key - link-safety checks a day, both shares together (decision 0052; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_CHECK_DAILY_CAP')) {
    define('CUERCODE_SETTING_LINK_CHECK_DAILY_CAP', 'link_check_cap_per_day');
}
/** @var int The daily cap until a Global Admin saves another (decision 0052: "the recommended 3000/day"). */
if (!defined('CUERCODE_LINK_CHECK_DAILY_CAP_DEFAULT')) {
    define('CUERCODE_LINK_CHECK_DAILY_CAP_DEFAULT', 3000);
}
/** @var string tblSettings key - the daily re-check's share of the cap, in per cent (no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_CHECK_RECHECK_SHARE')) {
    define('CUERCODE_SETTING_LINK_CHECK_RECHECK_SHARE', 'link_check_recheck_share_percent');
}
/** @var int The re-check's share until an admin saves another (the lead's choice, #185). */
if (!defined('CUERCODE_LINK_CHECK_RECHECK_SHARE_DEFAULT')) {
    define('CUERCODE_LINK_CHECK_RECHECK_SHARE_DEFAULT', 50);
}
/** @var string tblSettings key - the test sites' share of the cap, all test sites together, in per cent (decision 0088; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE')) {
    define('CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE', 'link_check_test_sites_share_percent');
}
/** @var int The test sites' share until a Global Admin saves another (decision 0088: "starting at 10%"). */
if (!defined('CUERCODE_LINK_CHECK_TEST_SITES_SHARE_DEFAULT')) {
    define('CUERCODE_LINK_CHECK_TEST_SITES_SHARE_DEFAULT', 10);
}
/** @var string tblSettings key - failed links that pause a member's trust (decision 0053; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_TRUST_FAILURE_LIMIT')) {
    define('CUERCODE_SETTING_LINK_TRUST_FAILURE_LIMIT', 'link_trust_failure_limit');
}
/** @var int Failed links that pause trust (decision 0053: "3 failures pause"). */
if (!defined('CUERCODE_LINK_TRUST_FAILURE_LIMIT_DEFAULT')) {
    define('CUERCODE_LINK_TRUST_FAILURE_LIMIT_DEFAULT', 3);
}
/** @var string tblSettings key - the days failed links are counted over (no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_TRUST_FAILURE_WINDOW_DAYS')) {
    define('CUERCODE_SETTING_LINK_TRUST_FAILURE_WINDOW_DAYS', 'link_trust_failure_window_days');
}
/** @var int The days failed links are counted over (decision 0053, the lead's reading: 30). */
if (!defined('CUERCODE_LINK_TRUST_FAILURE_WINDOW_DEFAULT')) {
    define('CUERCODE_LINK_TRUST_FAILURE_WINDOW_DEFAULT', 30);
}
/** @var string tblSettings key - a trusted member's links that may be live and still waiting at once (no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_TRUST_WAITING_MAX')) {
    define('CUERCODE_SETTING_LINK_TRUST_WAITING_MAX', 'link_trust_waiting_max');
}
/** @var int A trusted member's links live and waiting at once, until an admin saves another (the lead's choice, #185). */
if (!defined('CUERCODE_LINK_TRUST_WAITING_MAX_DEFAULT')) {
    define('CUERCODE_LINK_TRUST_WAITING_MAX_DEFAULT', 20);
}
/** @var string tblSettings key - link-safety checks a TRUSTED member may use a day (decision 0057; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_ALLOWANCE_TRUSTED')) {
    define('CUERCODE_SETTING_LINK_ALLOWANCE_TRUSTED', 'link_check_allowance_trusted_per_day');
}
/** @var int A trusted member's daily allowance (decision 0057: "100/day for verified members"; verified = trusted). */
if (!defined('CUERCODE_LINK_ALLOWANCE_TRUSTED_DEFAULT')) {
    define('CUERCODE_LINK_ALLOWANCE_TRUSTED_DEFAULT', 100);
}
/** @var string tblSettings key - link-safety checks any other member (confirmed email) may use a day (decision 0057; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_ALLOWANCE_MEMBER')) {
    define('CUERCODE_SETTING_LINK_ALLOWANCE_MEMBER', 'link_check_allowance_member_per_day');
}
/** @var int Any other member's daily allowance (decision 0057: "25/day unverified signed-in members"). */
if (!defined('CUERCODE_LINK_ALLOWANCE_MEMBER_DEFAULT')) {
    define('CUERCODE_LINK_ALLOWANCE_MEMBER_DEFAULT', 25);
}
/** @var string The name of one member's own number on /admin/limits/ (linkCheckMemberAllowance()). */
if (!defined('CUERCODE_LIMIT_LINK_CHECKS_PER_DAY')) {
    define('CUERCODE_LIMIT_LINK_CHECKS_PER_DAY', 'link_checks_per_day');
}
/** @var string tblSettings key - short links a visitor without an account may make a day (decision 0057; webLinkVisitorBudget()). */
if (!defined('CUERCODE_SETTING_LINK_ALLOWANCE_VISITOR')) {
    define('CUERCODE_SETTING_LINK_ALLOWANCE_VISITOR', 'link_check_allowance_visitor_per_day');
}
/** @var int A signed-out visitor's daily allowance (decision 0057: "10/day un-signed-in users"; for their web-link codes). */
if (!defined('CUERCODE_LINK_ALLOWANCE_VISITOR_DEFAULT')) {
    define('CUERCODE_LINK_ALLOWANCE_VISITOR_DEFAULT', 10);
}
/** @var string tblSettings key - per cent of the new-link share kept for the waiting queue (#193 M2; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_CHECK_QUEUE_RESERVE')) {
    define('CUERCODE_SETTING_LINK_CHECK_QUEUE_RESERVE', 'link_check_queue_reserve_percent');
}
/** @var int The queue's kept room until an admin saves another (the lead's choice, #193). */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_RESERVE_DEFAULT')) {
    define('CUERCODE_LINK_CHECK_QUEUE_RESERVE_DEFAULT', 20);
}
/** @var string tblSettings key - times one code may be changed a day: a new address or a switch-on (decision 0059; no seeded row). */
if (!defined('CUERCODE_SETTING_CHANGES_PER_DAY')) {
    define('CUERCODE_SETTING_CHANGES_PER_DAY', 'dynamic_code_changes_per_day');
}
/** @var int A code's changes a day (decision 0059: "at most 10 changes per code per day"). */
if (!defined('CUERCODE_CHANGES_PER_DAY_DEFAULT')) {
    define('CUERCODE_CHANGES_PER_DAY_DEFAULT', 10);
}
/** @var string What linkCheckBudget() answers when the MEMBER's own allowance (not the shared cap) is used up. */
if (!defined('CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED')) {
    define('CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED', 'member_allowance');
}
/** @var string tblSettings key - extra links a trusted member may put live first a day past their own allowance (decision 0067; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_TRUST_EXTRA_LIVE_PER_DAY')) {
    define('CUERCODE_SETTING_LINK_TRUST_EXTRA_LIVE_PER_DAY', 'link_trust_extra_live_per_day');
}
/** @var int Extra go-live-first links a day until a Global Admin saves another (decision 0067: "20 a day extra"). */
if (!defined('CUERCODE_LINK_TRUST_EXTRA_LIVE_PER_DAY_DEFAULT')) {
    define('CUERCODE_LINK_TRUST_EXTRA_LIVE_PER_DAY_DEFAULT', 20);
}
/** @var string Why a trusted member's link waits: their own checks AND today's extra go-live-first links are used up (decision 0067). */
if (!defined('CUERCODE_LINK_TRUST_EXTRA_LIVE_USED')) {
    define('CUERCODE_LINK_TRUST_EXTRA_LIVE_USED', 'live_first_used');
}
/** @var string tblSettings key - days a CLOSED waiting-list entry (and its address) is kept (#193 L4; no seeded row). */
if (!defined('CUERCODE_SETTING_LINK_CHECK_QUEUE_KEEP_DAYS')) {
    define('CUERCODE_SETTING_LINK_CHECK_QUEUE_KEEP_DAYS', 'link_check_queue_keep_days');
}
/** @var int Days a closed waiting-list entry is kept until an admin saves another (the lead's choice, #193 L4). */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_KEEP_DAYS_DEFAULT')) {
    define('CUERCODE_LINK_CHECK_QUEUE_KEEP_DAYS_DEFAULT', 7);
}
/** @var int Waiting checks in a row the service could not answer before the run stops (#193 L1: one silent address never stops it). */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER')) {
    define('CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER', 3);
}
/** @var int Most waiting checks the every-minute job looks at in one run (bounds the calls). */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_BATCH')) {
    define('CUERCODE_LINK_CHECK_QUEUE_BATCH', 25);
}
/** @var string Fixed first part of the queue job's lock name; the rest is the database's (as the daily job's). */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_LOCK_PREFIX')) {
    define('CUERCODE_LINK_CHECK_QUEUE_LOCK_PREFIX', 'cuercode_link_queue:');
}
/** @var array<int, string> The words tblLinkCheckQueue.status may hold. */
if (!defined('CUERCODE_LINK_CHECK_QUEUE_STATUSES')) {
    define('CUERCODE_LINK_CHECK_QUEUE_STATUSES', ['waiting', 'safe', 'unsafe', 'not_checkable', 'not_allowed', 'superseded', 'cancelled']);
}
/** @var array<int, string> The occasions whose "unsafe" answers count as a member's failed links (not an admin's lift). */
if (!defined('CUERCODE_LINK_TRUST_FAILURE_OCCASIONS')) {
    define('CUERCODE_LINK_TRUST_FAILURE_OCCASIONS', ['create', 'change', 'queued', 'recheck']);
}

// ==============================================================================
// ⚙️ The settings
// ==============================================================================

/**
 * ⚙️ The cap and trust settings (Global Admin settings, /admin/settings/,
 *    "Dynamic QR codes"), each within its bounds or its default, and the two
 *    shares worked out from them. PURE given the reader.
 *
 *    #193 M2: the new-link share is split once more - the queue keeps a part
 *    (queueReserve) that checks made straight away may not use (directLimit
 *    is the rest), so the waiting queue is never starved - and each member's
 *    daily allowance and each code's daily address changes are read here too.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests)
 * @return array{dailyCap: int, recheckShare: int, recheckLimit: int, newLimit: int, queueReservePercent: int, queueReserve: int, directLimit: int, testSitesSharePercent: int, testSitesLimit: int, allowanceTrusted: int, allowanceMember: int, allowanceVisitor: int, changesPerDay: int, failureLimit: int, failureWindowDays: int, waitingMax: int, extraLivePerDay: int, queueKeepDays: int}
 */
function linkCheckSettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    $dailyCap     = abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_CHECK_DAILY_CAP, CUERCODE_LINK_CHECK_DAILY_CAP_DEFAULT, 10, 999999);
    $recheckShare = abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_CHECK_RECHECK_SHARE, CUERCODE_LINK_CHECK_RECHECK_SHARE_DEFAULT, 10, 90);
    $reservePct   = abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_CHECK_QUEUE_RESERVE, CUERCODE_LINK_CHECK_QUEUE_RESERVE_DEFAULT, 0, 90);

    // ✂️ The two shares: whole checks, and each at least one (the bounds
    //    above make sure of that).
    $recheckLimit = intdiv($dailyCap * $recheckShare, 100);
    $newLimit     = $dailyCap - $recheckLimit;

    // 🧺 #193 M2: the queue's kept room, rounded down, so at least one check
    //    is always left for checks made straight away (90% of n < n).
    $queueReserve = intdiv($newLimit * $reservePct, 100);

    // 🧪 Decision 0088 (#210): the most the test sites TOGETHER may use of
    //    the day's checks (new and re-check alike), rounded down. They draw
    //    on the same two shares as live, so the day's total never grows;
    //    the rest of the day is always live's. Changed on live only (a
    //    shared setting, decision 0083).
    $testSitesShare = abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_CHECK_TEST_SITES_SHARE, CUERCODE_LINK_CHECK_TEST_SITES_SHARE_DEFAULT, 0, 50);

    return [
        'dailyCap'             => $dailyCap,
        'recheckShare'         => $recheckShare,
        'recheckLimit'         => $recheckLimit,
        'newLimit'             => $newLimit,
        'queueReservePercent'  => $reservePct,
        'queueReserve'         => $queueReserve,
        'directLimit'          => $newLimit - $queueReserve,
        'testSitesSharePercent' => $testSitesShare,
        'testSitesLimit'       => intdiv($dailyCap * $testSitesShare, 100),
        // 👤 Decision 0057: each person's own daily allowance, by kind.
        'allowanceTrusted'     => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_ALLOWANCE_TRUSTED, CUERCODE_LINK_ALLOWANCE_TRUSTED_DEFAULT, 1, 100000),
        'allowanceMember'      => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_ALLOWANCE_MEMBER, CUERCODE_LINK_ALLOWANCE_MEMBER_DEFAULT, 1, 100000),
        'allowanceVisitor'     => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_ALLOWANCE_VISITOR, CUERCODE_LINK_ALLOWANCE_VISITOR_DEFAULT, 1, 100000),
        'changesPerDay'        => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_CHANGES_PER_DAY, CUERCODE_CHANGES_PER_DAY_DEFAULT, 1, 1000),
        'failureLimit'         => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_TRUST_FAILURE_LIMIT, CUERCODE_LINK_TRUST_FAILURE_LIMIT_DEFAULT, 1, 100),
        'failureWindowDays'    => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_TRUST_FAILURE_WINDOW_DAYS, CUERCODE_LINK_TRUST_FAILURE_WINDOW_DEFAULT, 1, 365),
        'waitingMax'           => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_TRUST_WAITING_MAX, CUERCODE_LINK_TRUST_WAITING_MAX_DEFAULT, 1, 1000),
        // 🤝 Decision 0067: past their own allowance, a trusted member may put
        //    at most this many more links live first a day (0 = none).
        'extraLivePerDay'      => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_TRUST_EXTRA_LIVE_PER_DAY, CUERCODE_LINK_TRUST_EXTRA_LIVE_PER_DAY_DEFAULT, 0, 1000),
        'queueKeepDays'        => abuseReportNumberSetting($configGetter, CUERCODE_SETTING_LINK_CHECK_QUEUE_KEEP_DAYS, CUERCODE_LINK_CHECK_QUEUE_KEEP_DAYS_DEFAULT, 1, 365),
    ];
}

/**
 * 🗂️ Which share an occasion uses: the daily re-check its own, everything
 *    else (create, change, switch on, a lift, a waiting check) the other. PURE.
 *
 * @param string $occasion
 * @return string 'recheck' or 'new'
 */
function linkCheckShareFor(string $occasion): string
{
    if ($occasion === 'recheck') {
        return 'recheck';
    }

    return 'new';
}

// ==============================================================================
// 🔎 Are the tables there yet (upgrade 0013)?
// ==============================================================================

/**
 * 🔎 Do upgrade 0013's tables exist? Remembered once they do.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function linkCheckUpgrade0013Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (?, ?, ?)',
            'sss',
            ['tblLinkCheckUsage', 'tblLinkCheckQueue', 'tblLinkTrust']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 3);

    return $ready;
}

/**
 * 🔎 Do upgrade 0016's tables exist (the per-member allowance and the
 *    per-code change count, #193 M2)? Remembered once they do. Before it,
 *    neither is counted (the shared cap still is).
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function linkCheckUpgrade0016Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (?, ?)',
            'ss',
            ['tblLinkCheckMemberUsage', 'tblLinkCheckCodeChanges']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 2);

    return $ready;
}

/**
 * 🔎 Has upgrade 0021 added tblLinkCheckMemberUsage.extraLiveFirst (the
 *    trusted member's extra go-live-first links a day, decision 0067)?
 *    Remembered once it has. Before it, a trusted member past their own
 *    allowance waits like anyone (the safe direction: nothing goes live
 *    that could not be counted).
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function linkCheckUpgrade0021Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery') || !linkCheckUpgrade0016Ready($forget)) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            ['tblLinkCheckMemberUsage', 'extraLiveFirst']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 1);

    return $ready;
}

/**
 * 🔎 Has upgrade 0044 added tblLinkCheckUsage.testChecks (the test sites'
 *    count of the day's checks, decision 0088)? Remembered once it has.
 *    Before it, a test site makes no check (the safe direction: the
 *    destination waits); live is unchanged.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function linkCheckUpgrade0044Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready($forget)) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            ['tblLinkCheckUsage', 'testChecks']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 1);

    return $ready;
}

/**
 * 🏷️ The copy a check is made for (decision 0088): siteCopyAccountsCopy()
 *    (which a command-line test can pretend), otherwise siteCopyCurrent(),
 *    otherwise 'live' (a script that does not know about copies at all).
 *    Anything but 'live' counts in the test sites' share.
 *
 * @return string
 */
function linkCheckActingCopy(): string
{
    if (function_exists('siteCopyAccountsCopy')) {
        return siteCopyAccountsCopy();
    }
    if (function_exists('siteCopyCurrent')) {
        return siteCopyCurrent();
    }

    return 'live';
}

/**
 * 📅 Today's date in UTC, from the database's clock (the one every count
 *    uses), or '' when it cannot be read.
 *
 * @return string Y-m-d or ''
 */
function linkCheckTodayUtc(): string
{
    try {
        $dayStmt = dbQuery('SELECT UTC_DATE() AS `today`', '', []);
        $dayRow  = $dayStmt->get_result()->fetch_assoc();
        $dayStmt->close();
    } catch (\Throwable $e) {
        return '';
    }
    if (!is_array($dayRow) || !is_string($dayRow['today'])) {
        return '';
    }

    return $dayRow['today'];
}

// ==============================================================================
// 🔢 The daily cap
// ==============================================================================

/**
 * 🔢 Count one check against today's share BEFORE it is sent ('reserve'), or
 *    give one back that the service did not answer ('release'). The default
 *    "budget" urlReputationCheck() uses.
 *
 *   reserve: one statement adds one only while the share is not used up, so
 *            requests at the same moment can never go past it (the row is
 *            locked while it is changed). Returns the day (UTC, Y-m-d) the
 *            check counts on, or '' when the share is used up or the count
 *            cannot be read (the safe direction: the destination waits).
 *            Before upgrade 0013 there is no cap: 'no_cap'.
 *   release: takes one off that day's share again (and the member's own
 *            count, when one was given); returns the day.
 *
 *   #193 M2 (round-twelve review): a check made straight away (anything but
 *   a waiting one, occasion "queued") may use only the share less the room
 *   kept for the queue (settings directLimit), so the queue is never
 *   starved. A check made for a MEMBER ($memberId) is also counted against
 *   their own daily allowance first (upgrade 0016), the same way; when that
 *   is used up the answer is CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED and
 *   nothing is counted against the shared cap.
 *
 *   Decision 0088 (#210): on a test site the check is ALSO counted in the
 *   test sites' own count (tblLinkCheckUsage.testChecks, upgrade 0044), in
 *   the same statement: it is counted only while the day's share AND the
 *   test sites' share (settings testSitesLimit) both have room, so requests
 *   at the same moment from any copy can never go past either, and the rest
 *   of the day is always kept for live. Before upgrade 0044 a test site
 *   counts nothing and its check waits. Live is counted exactly as before.
 *
 * @param string               $action   reserve | release
 * @param string               $occasion create, change, switch_on, restore, queued or recheck
 * @param string               $day      release: the day reserve gave
 * @param array<string, mixed> $settings linkCheckSettings() (tests)
 * @param int|null             $memberId The member the check is made for (their allowance); null = none
 *                                       (the daily re-check, an admin's lift, a link already live)
 * @return string
 */
function linkCheckBudget(string $action, string $occasion, string $day = '', ?array $settings = null, ?int $memberId = null): string
{
    if (!function_exists('dbQuery')) {
        return '';
    }
    if (!linkCheckUpgrade0013Ready()) {
        return 'no_cap';
    }
    if ($settings === null) {
        $settings = linkCheckSettings();
    }
    $countMember = ($memberId !== null && $memberId > 0 && linkCheckUpgrade0016Ready());

    // 🧪 Decision 0088: every copy but live counts in the test sites' share.
    $testGroup = (linkCheckActingCopy() !== 'live');
    if ($testGroup && !linkCheckUpgrade0044Ready()) {
        return '';
    }

    // 📌 The column is chosen from this fixed pair only (never from outside).
    $share  = linkCheckShareFor($occasion);
    $column = '`newChecks`';
    $limit  = (int) $settings['directLimit'];
    if ($occasion === 'queued') {
        // 🧺 #193 M2: a waiting check may also use the room kept for the queue.
        $limit = (int) $settings['newLimit'];
    }
    if ($share === 'recheck') {
        $column = '`recheckChecks`';
        $limit  = (int) $settings['recheckLimit'];
    }

    try {
        if ($action === 'release') {
            if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $day) !== 1) {
                return '';
            }
            $release = dbQuery('UPDATE `tblLinkCheckUsage` SET ' . $column . ' = ' . $column . ' - 1 WHERE `usageDate` = ? AND ' . $column . ' > 0', 's', [$day]);
            $release->close();
            if ($testGroup) {
                // 🧪 Decision 0088: and back to the test sites' share.
                $releaseTest = dbQuery('UPDATE `tblLinkCheckUsage` SET `testChecks` = `testChecks` - 1 WHERE `usageDate` = ? AND `testChecks` > 0', 's', [$day]);
                $releaseTest->close();
            }
            if ($countMember) {
                $releaseMember = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET `checks` = `checks` - 1 WHERE `userID` = ? AND `usageDate` = ? AND `checks` > 0', 'is', [$memberId, $day]);
                $releaseMember->close();
            }
            return $day;
        }

        $today = linkCheckTodayUtc();
        if ($today === '') {
            return '';
        }

        // 👤 1. The member's own allowance (one statement, as the cap):
        //    decision 0057 - a trusted member's (100 a day by default) or any
        //    other member's (25). Trust that cannot be read means "member".
        if ($countMember) {
            $allowance = linkCheckMemberAllowance($memberId, linkTrustIsTrusted($memberId), $settings);
            $ensureMember = dbQuery('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `usageDate` = `usageDate`', 'is', [$memberId, $today]);
            $ensureMember->close();
            $countMemberStmt = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET `checks` = `checks` + 1 WHERE `userID` = ? AND `usageDate` = ? AND `checks` < ?', 'isi', [$memberId, $today, $allowance]);
            $memberCounted = ($countMemberStmt->affected_rows === 1);
            $countMemberStmt->close();
            if (!$memberCounted) {
                return CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED;
            }
        }

        // 🔢 2. The shared cap.
        $ensure = dbQuery('INSERT INTO `tblLinkCheckUsage` (`usageDate`) VALUES (?) ON DUPLICATE KEY UPDATE `usageDate` = `usageDate`', 's', [$today]);
        $ensure->close();

        if ($testGroup) {
            // 🧪 Decision 0088: one statement, so the day's share and the
            //    test sites' share are both checked and counted together.
            $count = dbQuery('UPDATE `tblLinkCheckUsage` SET ' . $column . ' = ' . $column . ' + 1, `testChecks` = `testChecks` + 1 WHERE `usageDate` = ? AND ' . $column . ' < ? AND `testChecks` < ?', 'sii', [$today, $limit, (int) $settings['testSitesLimit']]);
        } else {
            $count = dbQuery('UPDATE `tblLinkCheckUsage` SET ' . $column . ' = ' . $column . ' + 1 WHERE `usageDate` = ? AND ' . $column . ' < ?', 'si', [$today, $limit]);
        }
        $counted = ($count->affected_rows === 1);
        $count->close();

        if (!$counted && $countMember) {
            // ↩️ The shared cap said no: the member's check is given back.
            $giveBack = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET `checks` = `checks` - 1 WHERE `userID` = ? AND `usageDate` = ? AND `checks` > 0', 'is', [$memberId, $today]);
            $giveBack->close();
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The daily link-check count could not be read or changed, so the check waits', get_class($e));
        }
        return '';
    }

    if (!$counted) {
        return '';
    }

    return $today;
}

/**
 * 👤 How many link checks this member may use in a day: the number for
 *    trusted members or for everybody else (decision 0057), or their own when
 *    that is higher. A Global Admin gives an account its own on /admin/limits/
 *    ("Link checks a day"), for example an app that makes many codes; a plan may
 *    name one too. Everybody's checks together still stay within the daily cap.
 *
 * @param int                  $memberId
 * @param bool                 $trusted
 * @param array<string, mixed> $settings linkCheckSettings()
 * @return int
 */
function linkCheckMemberAllowance(int $memberId, bool $trusted, array $settings): int
{
    if ($trusted) {
        $allowance = (int) $settings['allowanceTrusted'];
    } else {
        $allowance = (int) $settings['allowanceMember'];
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_features.php';
    $own = limitFor(CUERCODE_LIMIT_LINK_CHECKS_PER_DAY, $memberId);
    if ($own === -1) {
        // ♾️ "No limit" of their own: only the daily cap is left.
        return PHP_INT_MAX;
    }

    return max($allowance, $own);
}

/**
 * ✏️ #193 M2, decision 0059: count one change of a code (a new address, or
 *    switching it on) against today's limit for that code (a Global Admin
 *    setting, 10 a day by default), BEFORE it is checked: one statement that adds one only while the limit is not
 *    reached. Called while the owner's lock is held.
 *
 * @param int         $redirectId
 * @param array|null  $settings   linkCheckSettings() (tests)
 * @param string|null $countedDay Set to the day (UTC, Y-m-d) the change was counted on, '' when none
 *                                was counted (#196 L2: linkCheckUncountCodeChange() gives it back)
 * @return string 'ok' (counted, or nothing to count before upgrade 0016), 'limit' (today's limit reached)
 *                or 'unreadable' (the count could not be read or changed: the change is not made)
 */
function linkCheckCountCodeChange(int $redirectId, ?array $settings = null, ?string &$countedDay = null): string
{
    $countedDay = '';
    if (!function_exists('dbQuery') || !linkCheckUpgrade0016Ready()) {
        return 'ok';
    }
    if ($settings === null) {
        $settings = linkCheckSettings();
    }

    try {
        $today = linkCheckTodayUtc();
        if ($today === '') {
            return 'unreadable';
        }
        $ensure = dbQuery('INSERT INTO `tblLinkCheckCodeChanges` (`redirectID`, `changeDate`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `changeDate` = `changeDate`', 'is', [$redirectId, $today]);
        $ensure->close();
        $count = dbQuery('UPDATE `tblLinkCheckCodeChanges` SET `changes` = `changes` + 1 WHERE `redirectID` = ? AND `changeDate` = ? AND `changes` < ?', 'isi', [$redirectId, $today, (int) $settings['changesPerDay']]);
        $counted = ($count->affected_rows === 1);
        $count->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A code\'s address changes today could not be counted, so the change was not made', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return 'unreadable';
    }

    if (!$counted) {
        return 'limit';
    }
    $countedDay = $today;

    return 'ok';
}

/**
 * ↩️ #196 L2: give back one change counted by linkCheckCountCodeChange()
 *    when the change was NOT made (refused by the safety check, the link
 *    service refused it, a database problem), so failed changes do not use
 *    up the code's changes for the day. Only on the day it was counted, and
 *    never below 0. Never throws: a problem is logged (at worst the code has
 *    one change fewer that day).
 *
 * @param int    $redirectId
 * @param string $day The day linkCheckCountCodeChange() gave
 * @return void
 */
function linkCheckUncountCodeChange(int $redirectId, string $day): void
{
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $day) !== 1 || !function_exists('dbQuery')) {
        return;
    }

    try {
        $stmt = dbQuery('UPDATE `tblLinkCheckCodeChanges` SET `changes` = `changes` - 1 WHERE `redirectID` = ? AND `changeDate` = ? AND `changes` > 0', 'is', [$redirectId, $day]);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A change that was not made could not be given back to the code\'s daily count', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 📊 Today's use of the cap, for the admin screens and the daily email.
 *
 * @param array|null $settings linkCheckSettings() (tests)
 * @return array{day: string, newChecks: int, recheckChecks: int, newLimit: int, queueReserve: int, recheckLimit: int, dailyCap: int}|null Null when it cannot be read
 */
function linkCheckUsageToday(?array $settings = null): ?array
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return null;
    }
    if ($settings === null) {
        $settings = linkCheckSettings();
    }

    try {
        $stmt = dbQuery('SELECT UTC_DATE() AS `today`, COALESCE(MAX(`newChecks`), 0) AS `newChecks`, COALESCE(MAX(`recheckChecks`), 0) AS `recheckChecks` FROM `tblLinkCheckUsage` WHERE `usageDate` = UTC_DATE()', '', []);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return [
        'day'           => (string) $row['today'],
        'newChecks'     => (int) $row['newChecks'],
        'recheckChecks' => (int) $row['recheckChecks'],
        'newLimit'      => (int) $settings['newLimit'],
        'queueReserve'  => (int) $settings['queueReserve'],
        'recheckLimit'  => (int) $settings['recheckLimit'],
        'dailyCap'      => (int) $settings['dailyCap'],
    ];
}

// ==============================================================================
// 🤝 Trusted members (decision 0053)
// ==============================================================================

/**
 * 🤝 One subject's trust row (a member: 'user'), or null when there is none
 *    or it cannot be read.
 *
 * @param string $subjectType 'user' (organisations later)
 * @param int    $subjectId
 * @return array<string, mixed>|null
 */
function linkTrustRow(string $subjectType, int $subjectId): ?array
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `t`.`trustID`, `t`.`subjectType`, `t`.`subjectID`, `t`.`status`, `t`.`source`, `t`.`reason`, `t`.`changedByUserID`, `t`.`grantedAt`, `t`.`pausedAt`, `t`.`failuresCountAfter`, `t`.`updatedAt`, `a`.`email` AS `changedByEmail` '
            . 'FROM `tblLinkTrust` AS `t` LEFT JOIN `tblUsers` AS `a` ON `a`.`userID` = `t`.`changedByUserID` WHERE `t`.`subjectType` = ? AND `t`.`subjectID` = ? LIMIT 1',
            'si',
            [$subjectType, $subjectId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * ✅ Is this member trusted right now (not paused, not removed)? Anything that
 *    cannot be read means "no" (the safe direction: their links wait).
 *
 * @param int $userId
 * @return bool
 */
function linkTrustIsTrusted(int $userId): bool
{
    $row = linkTrustRow('user', $userId);

    return ($row !== null && $row['status'] === 'trusted');
}

/**
 * 🔢 How many of this member's links are live and still waiting for their
 *    check, or null when that cannot be read.
 *
 * @param int $userId
 * @return int|null
 */
function linkCheckWaitingLiveCount(int $userId): ?int
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return null;
    }

    try {
        $stmt = dbQuery("SELECT COUNT(*) AS `live` FROM `tblLinkCheckQueue` WHERE `requestedByUserID` = ? AND `status` = 'waiting' AND `wentLive` = 1", 'i', [$userId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['live'];
}

/**
 * 🚦 May this member's link that cannot be checked now go live first
 *    (decision 0053)? Only when they are trusted AND fewer of their links
 *    than the setting allows (20 by default) are already live and waiting.
 *    Anything unreadable means "no".
 *
 * @param int        $userId
 * @param array|null $settings linkCheckSettings() (tests)
 * @return bool
 */
function linkTrustMayGoLiveFirst(int $userId, ?array $settings = null): bool
{
    if (!linkTrustIsTrusted($userId)) {
        return false;
    }
    if ($settings === null) {
        $settings = linkCheckSettings();
    }

    $live = linkCheckWaitingLiveCount($userId);

    return ($live !== null && $live < (int) $settings['waitingMax']);
}

/**
 * 🎟️ Decision 0067 (#203): may this trusted member's link, which cannot be
 *    checked now, go live first - and if so, COUNT it. Called ONLY while the
 *    member's per-person lock is held, for a new code (inside the transaction
 *    that saves it, so a code that is not saved is never counted: #203
 *    round-eighteen check, Low 2 b) or a change that would put an unchecked
 *    address live; never by the queue job (so its retries never count anything).
 *
 *    Every link that goes live before its check is a check the shared daily
 *    share pays for later (the queue checks live links first, from the room
 *    kept for the queue). So each one is counted, in this order:
 *      1. the "live and still waiting" limit must have room (20 at once by
 *         default, linkTrustMayGoLiveFirst()), as before;
 *      2. ONE OF THE MEMBER'S OWN DAILY CHECKS, while they have any left
 *         (the case where the shared checks are used up, or the checking
 *         service is down: decisions 0053, 0058) - the check it will need is
 *         theirs, paid now;
 *      3. otherwise ONE OF TODAY'S EXTRA go-live-first links (decision 0067:
 *         20 a day by default, a Global Admin setting; 0 = none);
 *      4. otherwise it waits like anyone's (reason
 *         CUERCODE_LINK_TRUST_EXTRA_LIVE_USED).
 *    Each count is one statement that adds one only while there is room, on
 *    the database's own day (UTC), so requests at the same moment can never
 *    pass it. The day counted is returned so linkTrustGiveBackLiveFirstPlace()
 *    gives it back on THAT day even after midnight.
 *
 *    Before upgrade 0016 nothing is counted (as before). After 0016 but
 *    before 0021 there are no extra links: past their allowance it waits.
 *    Anything that cannot be read means "wait" (the safe direction).
 *
 * @param int        $userId
 * @param array|null $settings linkCheckSettings() (tests)
 * @return array{ok: bool, kind: string, day: string, reason: string, extraUsed: int}
 *         ok: it may go live first; kind: 'allowance', 'extra' or '' (nothing counted);
 *         day: the UTC day counted on ('' when none); reason: why it waits ('' = the
 *         "live and waiting" limit or no trust); extraUsed: today's extra links used after this one
 */
function linkTrustTakeLiveFirstPlace(int $userId, ?array $settings = null): array
{
    $place = ['ok' => false, 'kind' => '', 'day' => '', 'reason' => '', 'extraUsed' => 0];
    if ($settings === null) {
        $settings = linkCheckSettings();
    }

    // 🚦 1. Trusted, and room under the "live and still waiting" limit.
    if (!linkTrustMayGoLiveFirst($userId, $settings)) {
        return $place;
    }

    // 📜 Before upgrade 0016 there is no per-member count at all (as before).
    if (!linkCheckUpgrade0016Ready()) {
        $place['ok'] = true;
        return $place;
    }

    try {
        $today = linkCheckTodayUtc();
        if ($today === '') {
            return $place;
        }
        $ensure = dbQuery('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `usageDate` = `usageDate`', 'is', [$userId, $today]);
        $ensure->close();

        // 👤 2. One of their own daily checks, while any is left.
        $own = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET `checks` = `checks` + 1 WHERE `userID` = ? AND `usageDate` = ? AND `checks` < ?', 'isi', [$userId, $today, linkCheckMemberAllowance($userId, true, $settings)]);
        $ownCounted = ($own->affected_rows === 1);
        $own->close();
        if ($ownCounted) {
            return ['ok' => true, 'kind' => 'allowance', 'day' => $today, 'reason' => '', 'extraUsed' => 0];
        }

        // ➕ 3. One of today's extra go-live-first links (upgrade 0021).
        if (linkCheckUpgrade0021Ready() && (int) $settings['extraLivePerDay'] > 0) {
            $extra = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET `extraLiveFirst` = `extraLiveFirst` + 1 WHERE `userID` = ? AND `usageDate` = ? AND `extraLiveFirst` < ?', 'isi', [$userId, $today, (int) $settings['extraLivePerDay']]);
            $extraCounted = ($extra->affected_rows === 1);
            $extra->close();
            if ($extraCounted) {
                return ['ok' => true, 'kind' => 'extra', 'day' => $today, 'reason' => '', 'extraUsed' => linkTrustExtraLiveUsed($userId, $today, $settings)];
            }
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A trusted member\'s go-live-first link could not be counted, so it waits for its check', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return $place;
    }

    // ⏳ 4. Their own checks and today's extra links are used up.
    $place['reason'] = CUERCODE_LINK_TRUST_EXTRA_LIVE_USED;

    return $place;
}

/**
 * 🔢 #203 round-eighteen check, Low 2 (a): how many of today's extra
 *    go-live-first links this member has used, read AFTER one has been
 *    counted - only for the sentence they are told. Never throws: the place
 *    is already counted, so a read that fails must not turn it into "wait"
 *    (the place would then be used up with nothing going live, and never
 *    given back). Unreadable means "all used" (the member is then told none
 *    are left, never more than there are).
 *
 * @param int                  $userId
 * @param string               $day      The UTC day the place was counted on
 * @param array<string, mixed> $settings linkCheckSettings()
 * @return int
 */
function linkTrustExtraLiveUsed(int $userId, string $day, array $settings): int
{
    $used = (int) $settings['extraLivePerDay'];

    try {
        $stmt = dbQuery('SELECT `extraLiveFirst` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = ? LIMIT 1', 'is', [$userId, $day]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A trusted member\'s extra go-live-first links used today could not be read (the link still goes live; it is counted)', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return $used;
    }

    if (is_array($row)) {
        $used = (int) $row['extraLiveFirst'];
    }

    return $used;
}

/**
 * ↩️ Decision 0067 (#203): give back a place linkTrustTakeLiveFirstPlace()
 *    counted, when the link did NOT go live after all (the link service
 *    refused it, a database problem, the code was not made) - as the code's
 *    daily changes are given back (#196 L2). Only on the day it was counted,
 *    and never below 0. One the link service took, or may have taken, stays
 *    counted. Never throws: a problem is logged (at worst the member has one
 *    fewer that day).
 *
 * @param int                  $userId
 * @param array<string, mixed> $place From linkTrustTakeLiveFirstPlace()
 * @return void
 */
function linkTrustGiveBackLiveFirstPlace(int $userId, array $place): void
{
    if (!isset($place['ok'], $place['kind'], $place['day']) || $place['ok'] !== true || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', (string) $place['day']) !== 1 || !function_exists('dbQuery')) {
        return;
    }

    // 📌 The column is chosen from this fixed pair only (never from outside).
    $column = '';
    if ($place['kind'] === 'allowance') {
        $column = '`checks`';
    } elseif ($place['kind'] === 'extra') {
        $column = '`extraLiveFirst`';
    }
    if ($column === '') {
        return;
    }

    try {
        $stmt = dbQuery('UPDATE `tblLinkCheckMemberUsage` SET ' . $column . ' = ' . $column . ' - 1 WHERE `userID` = ? AND `usageDate` = ? AND ' . $column . ' > 0', 'is', [$userId, (string) $place['day']]);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A go-live-first link that did not go live could not be given back to the member\'s daily count', 'userID: ' . $userId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🗣️ Decision 0067: the sentence a trusted member is told when their link
 *    went live before its check (no technical words). PURE.
 *
 * @param array<string, mixed> $place    From linkTrustTakeLiveFirstPlace()
 * @param array<string, mixed> $settings linkCheckSettings()
 * @return string Starts with a space
 */
function linkTrustLiveFirstNote(array $place, array $settings): string
{
    $note = ' Its destination is checked for safety as soon as the check is available.';
    if (isset($place['kind']) && $place['kind'] === 'extra') {
        $perDay = (int) $settings['extraLivePerDay'];
        $left   = max(0, $perDay - (int) $place['extraUsed']);
        $note  .= ' Your account has used its link-safety checks for today, so this was one of the ' . $perDay
            . ' extra destinations a day that a trusted account may put live before their check (' . $left . ' left today).'
            . ' After those, new and changed destinations wait for their check until the next day.';
    }

    return $note;
}

/**
 * 🧮 This member's failed links within the window (decision 0053): the
 *    different destinations of theirs a link-safety service listed as
 *    harmful - when they were made or changed, while waiting, or by the
 *    daily re-check of their codes - since the window began and since their
 *    trust was last granted. Counted from tblLinkSafetyHits (the record the
 *    check already keeps, with the account), which the daily job keeps at
 *    least as long as the window. Null when it cannot be read.
 *
 * @param int         $userId
 * @param int         $windowDays
 * @param string|null $countAfter tblLinkTrust.failuresCountAfter (UTC), or null
 * @return int|null
 */
function linkTrustFailureCount(int $userId, int $windowDays, ?string $countAfter): ?int
{
    if (!function_exists('dbQuery') || !function_exists('urlReputationHitsTableReady') || !urlReputationHitsTableReady()) {
        return null;
    }

    $occasions    = CUERCODE_LINK_TRUST_FAILURE_OCCASIONS;
    $placeholders = implode(', ', array_fill(0, count($occasions), '?'));
    $afterSql     = '';
    $types        = 'ii' . str_repeat('s', count($occasions));
    $params       = array_merge([$userId, $windowDays], $occasions);
    if ($countAfter !== null && $countAfter !== '') {
        $afterSql = ' AND `createdAt` > ?';
        $types   .= 's';
        $params[] = $countAfter;
    }

    // 🧬 #196 M2: from upgrade 0020 one address spelt several ways counts
    //    once (its canonical fingerprint; older rows by their exact text).
    //    #203 L1, I2: from upgrade 0022 by the "same harmful page"
    //    fingerprint, which this member's older rows in the window are given
    //    first - so one address recorded before and after an upgrade (two
    //    different fingerprints) still counts once.
    $distinctSql = '`urlHash`';
    if (function_exists('urlReputationHitsPageReady') && urlReputationHitsPageReady()) {
        try {
            urlReputationFillPageHashes('member', $userId, $windowDays);
        } catch (\Throwable $e) {
            return null;
        }
        $distinctSql = 'COALESCE(`pageHash`, `canonicalHash`, `urlHash`)';
    } elseif (urlReputationHitsCanonicalReady()) {
        $distinctSql = 'COALESCE(`canonicalHash`, `urlHash`)';
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(DISTINCT ' . $distinctSql . ') AS `failed` FROM `tblLinkSafetyHits` WHERE `userID` = ? AND `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) '
            . 'AND `occasion` IN (' . $placeholders . ')' . $afterSql,
            $types,
            $params
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['failed'];
}

/**
 * ⏸️ A link of this member was just listed as harmful (called by the one
 *    hook, dynamicQrCheckDestinationSafety()). If they are trusted and their
 *    failed links within the window reach the limit (3 in 30 days by
 *    default), their trust is PAUSED until a Global Admin reviews it: one
 *    statement that only changes a row still "trusted" (so two at the same
 *    moment pause it once), its row in the admin change log in the same
 *    transaction (done by the system), and the abuse mailbox and the member
 *    are told in plain words. Never throws.
 *
 * @param int        $userId
 * @param array|null $settings linkCheckSettings() (tests)
 * @return bool True when this call paused their trust
 */
function linkTrustNoteFailure(int $userId, ?array $settings = null): bool
{
    try {
        $trust = linkTrustRow('user', $userId);
        if ($trust === null || $trust['status'] !== 'trusted') {
            return false;
        }
        if ($settings === null) {
            $settings = linkCheckSettings();
        }

        $failed = linkTrustFailureCount($userId, (int) $settings['failureWindowDays'], $trust['failuresCountAfter']);
        if ($failed === null || $failed < (int) $settings['failureLimit']) {
            return false;
        }

        $why = $failed . ' of their links were listed as harmful by the link-safety check within ' . (int) $settings['failureWindowDays'] . ' days (decision 0053).';

        getDB()->begin_transaction();
        $pause = dbQuery(
            "UPDATE `tblLinkTrust` SET `status` = 'paused', `pausedAt` = UTC_TIMESTAMP(), `reason` = ?, `changedByUserID` = NULL WHERE `subjectType` = 'user' AND `subjectID` = ? AND `status` = 'trusted'",
            'si',
            ['Paused automatically: ' . $why, $userId]
        );
        $paused = ($pause->affected_rows === 1);
        $pause->close();
        if (!$paused) {
            adminRollbackQuietly(getDB());
            return false;
        }

        $audited = adminAuditWrite([
            'actorType'   => 'system',
            'actorUserID' => null,
            'actorLabel'  => 'CueRCode (link-safety check)',
            'action'      => 'link_trust.pause',
            'entityType'  => 'user',
            'entityKey'   => (string) $userId,
            'outcome'     => 'success',
            'changes'     => ['status' => ['old' => 'trusted', 'new' => 'paused']],
            'reason'      => 'Paused automatically: ' . $why,
        ]);
        if (!$audited) {
            adminRollbackQuietly(getDB());
            return false;
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        if (function_exists('adminRollbackQuietly') && function_exists('getDB')) {
            adminRollbackQuietly(getDB());
        }
        if (function_exists('logError')) {
            logError('error', 'A member\'s trust could not be paused after failed links', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return false;
    }

    dynamicQrQueueNotice(dynamicQrAbuseMailbox(), 'CueRCode: a trusted member\'s trust was paused', [
        'The trust of account ' . $userId . ' was paused automatically: ' . $why,
        'Until a Global Admin reviews it, this member\'s new and changed destinations wait for the link-safety check before they go live.',
    ], [], dynamicQrSitePage('/admin/trust/?person=' . $userId), 'Review it on the trusted members screen');
    dynamicQrQueueNotice(dynamicQrAccountEmail($userId), 'Your CueRCode dynamic codes: changes now wait for a safety check', [
        'Some of the web addresses you used for your dynamic QR codes were listed as harmful by our link-safety check.',
        'Until our team has looked at this, a new or changed destination of yours goes live only after it has passed the check. That usually takes less than a day, but can take longer when many checks are waiting.',
        'Your codes that are working now keep working.',
    ]);

    return true;
}

/**
 * 🧑‍💼 A Global Admin grants a member trust, or removes it (decision 0053),
 *    with a written reason, in ONE transaction with its row in the admin
 *    change log ("link_trust.update"). The page checks the fresh password;
 *    this checks the admin again, fresh from the database.
 *
 *   grant  - trusted from now (also after a pause: the failed links before
 *            now no longer count, failuresCountAfter);
 *   remove - not trusted any more (the row is kept as "removed", for the
 *            record).
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param int                  $userId The member
 * @param string               $action grant | remove
 * @param string               $reason One line, up to 500 characters
 * @return array{ok: bool, message: string}
 */
function adminLinkTrustChange(array $admin, int $userId, string $action, string $reason): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyMemberActionRefusal(null, $userId);
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }

    if (!in_array($action, ['grant', 'remove'], true)) {
        return ['ok' => false, 'message' => 'That change was not understood, so nothing was saved.'];
    }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return ['ok' => false, 'message' => 'Write a reason on one line (up to 500 characters). It is kept in the admin change log.'];
    }
    if (!linkCheckUpgrade0013Ready() || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be saved yet.'];
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can change a member\'s trust, so nothing was saved.'];
    }

    try {
        getDB()->begin_transaction();
    } catch (\Throwable $e) {
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    try {
        $userStmt = dbQuery("SELECT `userID` FROM `tblUsers` WHERE `userID` = ? AND `status` <> 'deleted' LIMIT 1", 'i', [$userId]);
        $userRow  = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();
        if (!is_array($userRow)) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That member was not found, so nothing was saved.'];
        }

        $oldStmt = dbQuery("SELECT `status` FROM `tblLinkTrust` WHERE `subjectType` = 'user' AND `subjectID` = ? FOR UPDATE", 'i', [$userId]);
        $oldRow  = $oldStmt->get_result()->fetch_assoc();
        $oldStmt->close();
        $oldStatus = 'none';
        if (is_array($oldRow)) {
            $oldStatus = (string) $oldRow['status'];
        }

        $newStatus = 'trusted';
        if ($action === 'remove') {
            $newStatus = 'removed';
        }
        if ($oldStatus === $newStatus || ($action === 'remove' && $oldStatus === 'none')) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'Nothing was different, so nothing was saved.'];
        }

        // 🗓️ #237: when the trust was removed (upgrade 0062); emptied again
        //    when it is given back.
        $removedAt = recordColumnReady('tblLinkTrust', 'removedAt') === true;
        if ($action === 'grant') {
            $clearRemoved = '';
            if ($removedAt) {
                $clearRemoved = ', `removedAt` = NULL';
            }
            $write = dbQuery(
                "INSERT INTO `tblLinkTrust` (`subjectType`, `subjectID`, `status`, `source`, `reason`, `changedByUserID`, `grantedAt`, `failuresCountAfter`) "
                . "VALUES ('user', ?, 'trusted', 'admin', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) "
                . "ON DUPLICATE KEY UPDATE `status` = 'trusted', `source` = 'admin', `reason` = ?, `changedByUserID` = ?, `grantedAt` = UTC_TIMESTAMP(), `pausedAt` = NULL, `failuresCountAfter` = UTC_TIMESTAMP()" . $clearRemoved,
                'isisi',
                [$userId, $reason, $adminUserId, $reason, $adminUserId]
            );
        } else {
            $setRemoved = '';
            if ($removedAt) {
                $setRemoved = '`removedAt` = UTC_TIMESTAMP(), ';
            }
            $write = dbQuery(
                'UPDATE `tblLinkTrust` SET ' . $setRemoved . "`status` = 'removed', `reason` = ?, `changedByUserID` = ? WHERE `subjectType` = 'user' AND `subjectID` = ?",
                'sii',
                [$reason, $adminUserId, $userId]
            );
        }
        $write->close();

        $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'link_trust.update', 'user', (string) $userId, 'success', ['status' => ['old' => $oldStatus, 'new' => $newStatus]], $reason));
        if (!$audited) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was saved.'];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'A member\'s trust could not be changed', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    if ($action === 'grant') {
        return ['ok' => true, 'message' => 'Saved: this member is trusted. Their links that cannot be checked straight away go live first and are checked as soon as they can be.'];
    }

    return ['ok' => true, 'message' => 'Saved: this member is no longer trusted. Their new and changed destinations wait for the link-safety check.'];
}

/**
 * 👤 One member for the trust screen: the account, the trust row, failed
 *    links in the window and links waiting. Null when not found.
 *
 * @param int        $userId
 * @param array|null $settings linkCheckSettings() (tests)
 * @return array|null
 */
function adminLinkTrustPerson(int $userId, ?array $settings = null): ?array
{
    if ($settings === null) {
        $settings = linkCheckSettings();
    }

    try {
        $userStmt = dbQuery('SELECT `userID`, `email`, `status`, `emailVerifiedAt`, `createdAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userId]);
        $user     = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($user)) {
        return null;
    }

    $trust      = linkTrustRow('user', $userId);
    $countAfter = null;
    if ($trust !== null) {
        $countAfter = $trust['failuresCountAfter'];
    }

    $waiting = null;
    if (linkCheckUpgrade0013Ready()) {
        try {
            $waitStmt = dbQuery("SELECT COUNT(*) AS `all`, COALESCE(SUM(`wentLive`), 0) AS `live` FROM `tblLinkCheckQueue` WHERE `requestedByUserID` = ? AND `status` = 'waiting'", 'i', [$userId]);
            $waiting  = $waitStmt->get_result()->fetch_assoc();
            $waitStmt->close();
        } catch (\Throwable $e) {
            $waiting = null;
        }
    }

    return [
        'user'     => $user,
        'trust'    => $trust,
        'failures' => linkTrustFailureCount($userId, (int) $settings['failureWindowDays'], $countAfter),
        'waiting'  => $waiting,
    ];
}

/**
 * 📋 Every member trusted or paused, the paused first, newest change first
 *    (at most 200).
 *
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function adminLinkTrustList(): ?array
{
    if (!linkCheckUpgrade0013Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery(
            "SELECT `t`.`subjectID` AS `userID`, `t`.`status`, `t`.`reason`, `t`.`updatedAt`, `u`.`email` FROM `tblLinkTrust` AS `t` "
            . "INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `t`.`subjectID` WHERE `t`.`subjectType` = 'user' AND `t`.`status` IN ('trusted', 'paused') "
            . "ORDER BY `t`.`status` = 'trusted', `t`.`updatedAt` DESC, `t`.`subjectID` LIMIT 200",
            '',
            []
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}

// ==============================================================================
// ⏳ The queue
// ==============================================================================

/**
 * ➕ Put one destination in the queue. A destination that has NOT gone live
 *    replaces the code's earlier one that had not gone live either (only the
 *    newest can ever be applied, so the older is never checked); one that
 *    HAS gone live is always kept, so every address people were sent to is
 *    checked. Does not start a transaction (the caller may hold one).
 *    Throws on a database problem.
 *
 * @param int       $redirectId
 * @param string    $destination
 * @param string    $occasion    create, change, switch_on or restore
 * @param bool|null $wantActive  For a waiting change: switch on (true) or leave off (false); null = as it is
 * @param bool      $wentLive
 * @param int|null  $requestedBy
 * @return int The new queue row's number
 */
function linkCheckEnqueue(int $redirectId, string $destination, string $occasion, ?bool $wantActive, bool $wentLive, ?int $requestedBy): int
{
    if (!$wentLive) {
        $supersede = dbQuery(
            "UPDATE `tblLinkCheckQueue` SET `status` = 'superseded', `decidedAt` = UTC_TIMESTAMP(), `lastReason` = 'replaced' WHERE `redirectID` = ? AND `status` = 'waiting' AND `wentLive` = 0",
            'i',
            [$redirectId]
        );
        $supersede->close();
    }

    $wantActiveValue = null;
    if ($wantActive === true) {
        $wantActiveValue = 1;
    } elseif ($wantActive === false) {
        $wantActiveValue = 0;
    }
    $wentLiveValue = 0;
    if ($wentLive) {
        $wentLiveValue = 1;
    }

    // 🔐 Decision 0132: while encryption is on, a reference to the address.
    $insert = dbQuery(
        "INSERT INTO `tblLinkCheckQueue` (`redirectID`, `destinationURL`, `occasion`, `wantActive`, `wentLive`, `requestedByUserID`, `status`, `queuedAt`) VALUES (?, ?, ?, ?, ?, ?, 'waiting', UTC_TIMESTAMP())",
        'issiii',
        [$redirectId, linkAddressStore(substr($destination, 0, 2048), 'check', $redirectId, $requestedBy), $occasion, $wantActiveValue, $wentLiveValue, $requestedBy]
    );
    $queueId = (int) $insert->insert_id;
    $insert->close();

    return $queueId;
}

/**
 * ➕ linkCheckEnqueue() that never throws (for a link that already went
 *    live: if it cannot be queued, the daily re-check still checks it, and
 *    the problem is logged).
 *
 * @param int       $redirectId
 * @param string    $destination
 * @param string    $occasion
 * @param bool|null $wantActive
 * @param bool      $wentLive
 * @param int|null  $requestedBy
 * @return bool
 */
function linkCheckEnqueueQuietly(int $redirectId, string $destination, string $occasion, ?bool $wantActive, bool $wentLive, ?int $requestedBy): bool
{
    try {
        linkCheckEnqueue($redirectId, $destination, $occasion, $wantActive, $wentLive, $requestedBy);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A destination could not be put in the link-check queue (the daily re-check still checks it)', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return false;
    }

    return true;
}

/**
 * 🚫 Stop every waiting destination of a code (or of every code of one
 *    owner) that has NOT gone live: it is never applied (a suspension, the
 *    owner's account deleted). Those that went live are still checked. Does
 *    not start a transaction. Throws on a database problem.
 *
 * @param string $by     'code' or 'owner'
 * @param int    $id     The redirectID or the ownerUserID
 * @param string $reason A reason word: suspended | account_deleted
 * @return int How many were stopped
 */
function linkCheckCancelWaiting(string $by, int $id, string $reason): int
{
    if (!linkCheckUpgrade0013Ready()) {
        return 0;
    }

    if ($by === 'owner') {
        $stmt = dbQuery(
            "UPDATE `tblLinkCheckQueue` AS `q` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `q`.`redirectID` "
            . "SET `q`.`status` = 'cancelled', `q`.`decidedAt` = UTC_TIMESTAMP(), `q`.`lastReason` = ? WHERE `r`.`ownerUserID` = ? AND `q`.`status` = 'waiting' AND `q`.`wentLive` = 0",
            'si',
            [$reason, $id]
        );
    } else {
        $stmt = dbQuery(
            "UPDATE `tblLinkCheckQueue` SET `status` = 'cancelled', `decidedAt` = UTC_TIMESTAMP(), `lastReason` = ? WHERE `redirectID` = ? AND `status` = 'waiting' AND `wentLive` = 0",
            'si',
            [$reason, $id]
        );
    }
    $stopped = (int) $stmt->affected_rows;
    $stmt->close();

    return $stopped;
}

/**
 * 🔁 Round-twelve review, Medium 1 (#193): the member has just changed this
 *    code DIRECTLY (a new destination made at once, or the code switched off
 *    or on), so every change of theirs still waiting for its check and NOT
 *    live is replaced by it: an older waiting change must never be applied
 *    over a newer one (for example putting back an earlier address, or
 *    switching the code back on after the member switched it off). Ones that
 *    went live are kept (every address people were sent to is checked).
 *    Called while the owner's lock is held (the queue job applies a waiting
 *    change only under that lock, so it cannot cross this). Never throws: a
 *    problem is logged.
 *
 * @param int $redirectId
 * @return int How many waiting changes were replaced (0 also when it could not be done)
 */
function linkCheckSupersedeWaitingQuietly(int $redirectId): int
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return 0;
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblLinkCheckQueue` SET `status` = 'superseded', `decidedAt` = UTC_TIMESTAMP(), `lastReason` = 'direct_change' WHERE `redirectID` = ? AND `status` = 'waiting' AND `wentLive` = 0",
            'i',
            [$redirectId]
        );
        $replaced = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A waiting change could not be replaced by the member\'s direct change', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return 0;
    }

    return $replaced;
}

/**
 * 🧹 Round-twelve review, Low 4 (#193): the waiting list holds addresses
 *    only while they wait. A CLOSED entry (checked, refused, replaced or
 *    cancelled) loses its address after the keeping period (a Global Admin
 *    setting, 7 days by default), and at once - whatever its age - when
 *    its code's owner has deleted their account. The entry itself stays, with
 *    its outcome and dates (decision 0120, #237). An entry still waiting is
 *    never changed here (one that already went live is still checked after
 *    a deletion). At most $limit a run. Throws nothing.
 *
 * @param int        $limit
 * @param array|null $settings linkCheckSettings() (tests)
 * @return int|null Entries emptied, or null on a database problem
 */
function linkCheckEmptyClosedEntries(int $limit = 5000, ?array $settings = null): ?int
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return 0;
    }
    if ($settings === null) {
        $settings = linkCheckSettings();
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

    try {
        // 📌 `destinationURL` > '' finds only entries that still hold an address.
        $old = dbQuery(
            'UPDATE `tblLinkCheckQueue` SET ' . recordDetailsRemovedSql('tblLinkCheckQueue') . "`destinationURL` = '' WHERE `destinationURL` > '' AND `status` <> 'waiting' AND `decidedAt` IS NOT NULL AND `decidedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) LIMIT ?",
            'ii',
            [(int) $settings['queueKeepDays'], $limit]
        );
        $emptied = (int) $old->affected_rows;
        $old->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Old closed link-check entries could not be emptied', get_class($e));
        }
        return null;
    }

    $erased = linkCheckForgetClosedForErasedOwners($limit);
    if ($erased === null) {
        return null;
    }

    return $emptied + $erased;
}

/**
 * 🧽 #193 L4: take the address out of the CLOSED waiting-list entries of codes whose owner
 *    has deleted their account (upgrade 0011's mark), or of one owner just
 *    now ($ownerUserId, called inside the account deletion's transaction,
 *    after its waiting ones were cancelled). Entries still waiting (live
 *    ones being checked) stay until they are closed. Throws on a database
 *    problem when $ownerUserId is given (the deletion rolls back); otherwise
 *    null.
 *
 * @param int      $limit
 * @param int|null $ownerUserId
 * @return int|null
 */
function linkCheckForgetClosedForErasedOwners(int $limit = 5000, ?int $ownerUserId = null): ?int
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return 0;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
    $removedAt = recordDetailsRemovedSql('tblLinkCheckQueue');

    if ($ownerUserId !== null) {
        // 📌 Found by number first, then changed, so the date piece needs no
        //    table name. The owner's row is locked, so nothing is added.
        $stmt = dbQuery(
            "SELECT `q`.`queueID` FROM `tblLinkCheckQueue` AS `q` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `q`.`redirectID` WHERE `r`.`ownerUserID` = ? AND `q`.`status` <> 'waiting' AND `q`.`destinationURL` > ''",
            'i',
            [$ownerUserId]
        );
        $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'queueID'));
        $stmt->close();
        $emptied = 0;
        foreach (array_chunk($ids, 500) as $group) {
            $stmt = dbQuery('UPDATE `tblLinkCheckQueue` SET ' . $removedAt . "`destinationURL` = '' WHERE `status` <> 'waiting' AND `queueID` IN (" . implode(', ', array_fill(0, count($group), '?')) . ')', str_repeat('i', count($group)), $group);
            $emptied += (int) $stmt->affected_rows;
            $stmt->close();
        }
        return $emptied;
    }

    if (!function_exists('dynamicQrUpgrade0011Ready') || !dynamicQrUpgrade0011Ready()) {
        return 0;
    }
    try {
        $idsStmt = dbQuery(
            "SELECT `q`.`queueID` FROM `tblLinkCheckQueue` AS `q` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `q`.`redirectID` WHERE `r`.`ownerErasedAt` IS NOT NULL AND `q`.`status` <> 'waiting' AND `q`.`destinationURL` > '' LIMIT ?",
            'i',
            [$limit]
        );
        $ids = array_map('intval', array_column($idsStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'queueID'));
        $idsStmt->close();
        if ($ids === []) {
            return 0;
        }
        $stmt = dbQuery('UPDATE `tblLinkCheckQueue` SET ' . $removedAt . "`destinationURL` = '' WHERE `status` <> 'waiting' AND `queueID` IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')', str_repeat('i', count($ids)), $ids);
        $emptied = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Closed link-check entries of deleted accounts could not be emptied', get_class($e));
        }
        return null;
    }

    return $emptied;
}

/**
 * 🔎 The destination of each code that is still waiting and has NOT gone
 *    live (what the member is waiting for), by code. Codes with none are
 *    left out; an empty list when the queue cannot be read.
 *
 * @param array<int, int> $redirectIds
 * @return array<int, array{queueID: int, destinationURL: string, occasion: string, wantActive: int|null, queuedAt: string}>
 */
function linkCheckWaitingFor(array $redirectIds): array
{
    $ids = [];
    foreach ($redirectIds as $redirectId) {
        if (is_int($redirectId) && $redirectId > 0) {
            $ids[] = $redirectId;
        }
    }
    if ($ids === [] || !function_exists('dbQuery') || !linkCheckUpgrade0013Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery(
            "SELECT `queueID`, `redirectID`, `destinationURL`, `occasion`, `wantActive`, `queuedAt` FROM `tblLinkCheckQueue` WHERE `status` = 'waiting' AND `wentLive` = 0 "
            . 'AND `redirectID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY `queueID`',
            str_repeat('i', count($ids)),
            $ids
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL']);
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return [];
    }

    $waiting = [];
    foreach ($rows as $row) {
        $wantActive = null;
        if ($row['wantActive'] !== null) {
            $wantActive = (int) $row['wantActive'];
        }
        $waiting[(int) $row['redirectID']] = [
            'queueID'        => (int) $row['queueID'],
            'destinationURL' => (string) $row['destinationURL'],
            'occasion'       => (string) $row['occasion'],
            'wantActive'     => $wantActive,
            'queuedAt'       => (string) $row['queuedAt'],
        ];
    }

    return $waiting;
}

/**
 * 🗣️ What a member is told when their link has to wait (no technical
 *    words). PURE.
 *
 * @param string $what   create | change | switch_on
 * @param string $reason The check's reason word (cap_reached, member_allowance, live_first_used, or an outage word)
 * @return string
 */
function linkCheckQueuedMessage(string $what, string $reason): string
{
    $because = 'the link-safety service is not answering just now';
    if ($reason === 'cap_reached' || $reason === 'budget_unreadable') {
        $because = 'today\'s number of link-safety checks has been used up';
    } elseif ($reason === CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED) {
        // 👤 #193 M2: the member's own allowance, not everybody's.
        $because = 'your account has used today\'s number of link-safety checks';
    } elseif ($reason === CUERCODE_LINK_TRUST_EXTRA_LIVE_USED) {
        // 🤝 Decision 0067: a trusted member past their own checks AND past
        //    today's extra destinations that may go live before their check.
        $because = 'your account has used today\'s link-safety checks and today\'s extra destinations that a trusted account may put live before their check';
    }

    if ($what === 'create') {
        return 'Your dynamic code is saved, but it is waiting for its link-safety check, because ' . $because . '. It starts working once the check has passed (usually within a day, but it can take longer when many links are waiting), and we will email you. Until then it has no picture and cannot be scanned. It counts towards your limit while it waits.';
    }
    if ($what === 'switch_on') {
        return 'Your code is waiting for a link-safety check before it is switched back on, because ' . $because . '. Until then it stays switched off. We will email you once it is on (usually within a day; it can take longer when many links are waiting).';
    }

    return 'Your new destination is waiting for its link-safety check, because ' . $because . '. Until then your code keeps sending people to its current destination. We will email you once the change is made (usually within a day; it can take longer when many links are waiting).';
}

// ==============================================================================
// 🔁 The every-minute job: check what is waiting
// ==============================================================================

/**
 * 🔒 Take (true) or let go of (false) the queue job's one-run-at-a-time lock,
 *    named per database like the daily job's. Taking it throws on a database
 *    problem.
 *
 * @param bool $take
 * @return bool Taking: true when this run holds it; letting go: always true
 */
function linkCheckQueueLock(bool $take): bool
{
    // 🏷️ #210 P5: one lock per copy (live's name as before).
    $lockPrefix = siteCopyScopedName(CUERCODE_LINK_CHECK_QUEUE_LOCK_PREFIX, siteCopyValuesCopy());

    if (!$take) {
        try {
            $release = dbQuery('SELECT RELEASE_LOCK(' . CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL . ') AS `releaseResult`', 's', [$lockPrefix]);
            $release->close();
        } catch (\Throwable $e) {
            // The lock belongs to this connection and ends with it anyway.
        }
        return true;
    }

    $lockStmt = dbQuery('SELECT GET_LOCK(' . CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL . ', 0) AS `lockResult`', 's', [$lockPrefix]);
    $lockRow  = $lockStmt->get_result()->fetch_assoc();
    $lockStmt->close();

    return is_array($lockRow) && (int) $lockRow['lockResult'] === 1;
}

/**
 * 🏁 Close one queue row (only while it is still waiting).
 *
 * @param int    $queueId
 * @param string $status A word from CUERCODE_LINK_CHECK_QUEUE_STATUSES (not waiting)
 * @param string $reason A reason word
 * @return bool True when this call closed it
 */
function linkCheckCloseEntry(int $queueId, string $status, string $reason): bool
{
    try {
        $stmt = dbQuery(
            "UPDATE `tblLinkCheckQueue` SET `status` = ?, `lastReason` = ?, `decidedAt` = UTC_TIMESTAMP() WHERE `queueID` = ? AND `status` = 'waiting'",
            'ssi',
            [$status, substr($reason, 0, 32), $queueId]
        );
        $closed = ($stmt->affected_rows === 1);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A waiting link check could not be closed', 'queueID: ' . $queueId . ' | ' . get_class($e));
        }
        return false;
    }

    return $closed;
}

/**
 * 🕒 Note a try that could not check, or a check that said safe but whose
 *    change could not be made yet ($safe). Best effort.
 *
 * @param int    $queueId
 * @param string $reason
 * @param bool   $safe
 * @return void
 */
function linkCheckNoteTry(int $queueId, string $reason, bool $safe = false): void
{
    $safeSql = '';
    if ($safe) {
        $safeSql = ', `safeAt` = UTC_TIMESTAMP()';
    }

    try {
        $stmt = dbQuery(
            'UPDATE `tblLinkCheckQueue` SET `tries` = `tries` + 1, `triedAt` = UTC_TIMESTAMP(), `lastReason` = ?' . $safeSql . " WHERE `queueID` = ? AND `status` = 'waiting'",
            'si',
            [substr($reason, 0, 32), $queueId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A link-check try could not be noted', 'queueID: ' . $queueId . ' | ' . get_class($e));
        }
    }
}

/**
 * 📮 Tell a code's owner what happened to their waiting link, in plain words.
 *
 * @param array<string, mixed> $row     The code
 * @param string               $subject
 * @param array<int, string|array<string, mixed>> $lines An address goes in with dynamicQrAddressLine(), never as text (#225)
 * @return void
 */
function linkCheckTellOwner(array $row, string $subject, array $lines): void
{
    dynamicQrQueueNotice(dynamicQrAccountEmail(dynamicQrOwnerOf($row)), $subject, $lines, [], dynamicQrSitePage('/account/dynamic-codes/'), 'Open My dynamic codes');
}

/**
 * 🔁 The every-minute cron job's step: check the destinations waiting in the
 *    queue, the ones already live first, then the oldest, at most 25 a run,
 *    within today's share of the cap. One run at a time (a lock per
 *    database), so running it twice at once is safe. It only calls Google or
 *    Go2My.Link when this copy of the site knows which copy it is
 *    (siteCopyCurrent(), #210 P1). For each:
 *
 *   - today's destination rules first (a destination no longer allowed is
 *     refused, never checked);
 *   - the check (the one hook, occasion "queued"): the share used up or no
 *     answer -> the run stops and it waits for the next run;
 *   - safe: one that went live is done; one that waited is APPLIED now,
 *     under the owner's lock (a new code is made on Go2My.Link; a change or
 *     a switch-on is made exactly as the member asked), and the member is
 *     emailed; if it cannot be applied (the code was suspended or changed
 *     meanwhile) it is closed and the member told;
 *   - harmful: one that went live SUSPENDS the code (a code that sent people
 *     to a harmful page is stopped until a person looks); one that waited is
 *     refused (a waiting new code is marked "not made" and stops counting
 *     towards the limit) and the member is told;
 *   - an address the service refuses as not valid: one that waited is
 *     refused the same way; one that went live is left (as the daily
 *     re-check does) and counted.
 *
 * @param array<string, mixed> $options 'linkSafety', 'go2mylink', 'siteCopy', 'batch' (tests)
 * @return array{ok: bool, skipped: string, looked: int, applied: int, safe: int, unsafe: int, refused: int, cancelled: int, waiting: int, left: int, reason: string}
 */
function linkCheckProcessQueue(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'looked' => 0, 'applied' => 0, 'safe' => 0, 'unsafe' => 0, 'refused' => 0, 'cancelled' => 0, 'waiting' => 0, 'left' => 0, 'reason' => ''];

    if (!function_exists('dbQuery')) {
        return $summary;
    }
    if (!linkCheckUpgrade0013Ready()) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }
    $summary['left'] = linkCheckQueueCount();
    if ($summary['left'] === 0) {
        $summary['ok'] = true;
        return $summary;
    }

    $copyProblem = dynamicQrCronCopyProblem($options);
    if ($copyProblem !== '') {
        $summary['ok']      = true;
        $summary['skipped'] = $copyProblem;
        return $summary;
    }
    $go2Options = dynamicQrGo2Options($options);
    $go2Problem = (string) go2mylinkSettingsFromOptions($go2Options)['problem'];
    if ($go2Problem !== '') {
        $summary['ok']      = true;
        $summary['skipped'] = $go2Problem;
        return $summary;
    }

    try {
        $locked = linkCheckQueueLock(true);
    } catch (\Throwable $e) {
        return $summary;
    }
    if (!$locked) {
        $summary['ok']      = true;
        $summary['skipped'] = 'busy';
        return $summary;
    }

    try {
        $summary = linkCheckProcessQueueLocked($options, $go2Options, $summary);
    } finally {
        linkCheckQueueLock(false);
    }

    $summary['left'] = linkCheckQueueCount();

    return $summary;
}

/**
 * 🔢 How many destinations are waiting (0 when it cannot be read).
 *
 * @return int
 */
function linkCheckQueueCount(): int
{
    try {
        $stmt = dbQuery("SELECT COUNT(*) AS `waiting` FROM `tblLinkCheckQueue` WHERE `status` = 'waiting'", '', []);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }

    if (!is_array($row)) {
        return 0;
    }

    return (int) $row['waiting'];
}

/**
 * 🔁 linkCheckProcessQueue()'s work, called ONLY while its lock is held.
 *
 * @param array<string, mixed> $options
 * @param array<string, mixed> $go2Options
 * @param array<string, mixed> $summary
 * @return array<string, mixed>
 */
function linkCheckProcessQueueLocked(#[\SensitiveParameter] array $options, #[\SensitiveParameter] array $go2Options, array $summary): array
{
    $batch = CUERCODE_LINK_CHECK_QUEUE_BATCH;
    if (isset($options['batch']) && is_int($options['batch']) && $options['batch'] > 0) {
        $batch = $options['batch'];
    }

    // 🚦 While dynamic codes are switched off nothing waiting is applied;
    //    the ones already live are still checked.
    $liveOnlySql = '';
    if (!dynamicQrMasterSwitchOn()) {
        $liveOnlySql = ' AND `wentLive` = 1';
    }

    // 🏷️ #210 P5: only the waiting checks of this copy's codes (each copy
    //    applies its own, with its own Go2My.Link details).
    $ownCopy = siteCopyRowOwnRedirectSql('`redirectID`');

    try {
        $stmt = dbQuery(
            "SELECT `queueID`, `redirectID`, `destinationURL`, `occasion`, `wantActive`, `wentLive`, `requestedByUserID`, "
            . "(`safeAt` IS NOT NULL AND `safeAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR)) AS `safeRecently` FROM `tblLinkCheckQueue` "
            . "WHERE `status` = 'waiting'" . $liveOnlySql . $ownCopy['sql'] . " ORDER BY `wentLive` DESC, COALESCE(`triedAt`, '1000-01-01 00:00:00'), `queuedAt`, `queueID` LIMIT ?",
            'i' . $ownCopy['types'] . 'i',
            array_merge([CUERCODE_TAKEDOWN_RECHECK_AFTER_HOURS], $ownCopy['params'], [$batch])
        );
        $entries = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The waiting link checks could not be read', get_class($e));
        }
        return $summary;
    }

    $summary['ok'] = true;
    $safetyBase = [];
    if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
        $safetyBase = $options['linkSafety'];
    }

    // 🤐 #193 L1: a check the service could not answer (an outage word)
    //    does not stop the run at once - one address it never answers for
    //    would otherwise hold up everything behind it. The run stops after
    //    CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER in a row (a real outage), and
    //    at once when the day's share is used up or there is no working check.
    $unansweredInARow = 0;
    foreach ($entries as $entry) {
        $summary['looked']++;
        // 🔑 An address that cannot be opened here waits (its key may come
        //    back); the problem is already in the error log.
        if (isset($entry['addressUnreadable'])) {
            linkCheckNoteTry((int) $entry['queueID'], 'address_unreadable');
            $summary['waiting']++;
            continue;
        }
        $step = linkCheckProcessEntry($entry, $safetyBase, $go2Options, $options);
        if (isset($summary[$step['count']])) {
            $summary[$step['count']]++;
        }
        if ($step['stop'] === true && urlReputationReasonIsOutage($step['reason'])) {
            $unansweredInARow++;
            if ($unansweredInARow < CUERCODE_LINK_CHECK_QUEUE_STOP_AFTER) {
                continue;
            }
        }
        if ($step['stop'] === true) {
            $summary['reason'] = $step['reason'];
            break;
        }
        $unansweredInARow = 0;
    }

    return $summary;
}

/**
 * 🔎 One waiting destination (see linkCheckProcessQueue()).
 *
 * @param array<string, mixed> $entry      A tblLinkCheckQueue row
 * @param array<string, mixed> $safetyBase Tests' stand-ins for the check
 * @param array<string, mixed> $go2Options
 * @param array<string, mixed> $options
 * @return array{count: string, stop: bool, reason: string} count: the summary field to add one to
 */
function linkCheckProcessEntry(array $entry, #[\SensitiveParameter] array $safetyBase, #[\SensitiveParameter] array $go2Options, #[\SensitiveParameter] array $options): array
{
    $queueId    = (int) $entry['queueID'];
    $redirectId = (int) $entry['redirectID'];
    $wentLive   = ((int) $entry['wentLive'] === 1);
    $occasion   = (string) $entry['occasion'];
    $destination = (string) $entry['destinationURL'];
    $answer = static function (string $count, bool $stop = false, string $reason = ''): array {
        return ['count' => $count, 'stop' => $stop, 'reason' => $reason];
    };

    $row = fetchRedirectRowById($redirectId);
    if ($row === null) {
        linkCheckCloseEntry($queueId, 'cancelled', 'code_gone');
        return $answer('cancelled');
    }
    // 🏷️ #210 P5: another copy's code is left for that copy's job (second
    //    line; the queue is already read for this copy's codes only).
    if (siteCopyRowForeignRefusal($row) !== '') {
        return $answer('waiting');
    }

    // 🚫 A waiting link of a suspended code, or of a deleted account, is
    //    never applied (suspension and deletion close them too; this is the
    //    second line).
    if (!$wentLive && dynamicQrRowIsSuspended($row)) {
        linkCheckCloseEntry($queueId, 'cancelled', 'not_changeable');
        return $answer('cancelled');
    }
    if (!$wentLive && !dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount((int) dynamicQrOwnerOf($row)))) {
        // 🗣️ Round-twelve review, Info 2 (#193): the member's account cannot
        //    change codes now (suspended, or its email no longer confirmed):
        //    the waiting change is dropped and the member TOLD (a deleted
        //    account has no address, so nobody is emailed); a waiting new
        //    code is marked "not made", so it stops counting.
        if (linkCheckCloseEntry($queueId, 'cancelled', 'not_changeable')) {
            linkCheckDropForAccount($row, $occasion, $queueId);
        }
        return $answer('cancelled');
    }

    // 🎯 Today's destination rules first (decision 0049 and the rest).
    $allowed = validateRedirectDestination($destination, ['allow_http' => dynamicQrAllowHttp(), 'extra_short_link_hosts' => dynamicQrRefusedDestinationHosts()]);
    if ($allowed['valid'] !== true && !$wentLive) {
        if (linkCheckCloseEntry($queueId, 'not_allowed', 'not_allowed')) {
            linkCheckRefuseWaiting($row, $occasion, 'Its destination is no longer allowed: ' . (string) $allowed['error']);
        }
        return $answer('refused');
    }

    // 🛡️ The check (unless it said safe in the last 20 hours and only the
    //    change itself could not be made yet).
    $requestedBy = null;
    if ($entry['requestedByUserID'] !== null) {
        $requestedBy = (int) $entry['requestedByUserID'];
    }
    // 🚩 Decision 0056 ("never leave a known-harmful address live"): the
    //    "safe a moment ago" answer is used only while the address is not on
    //    record as harmful since; otherwise it is checked again (the record
    //    answers at once, with no check spent).
    if (!function_exists('urlReputationCachedHit')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_url_reputation.php';
    }
    if ((int) $entry['safeRecently'] === 1 && !$wentLive && urlReputationCachedHit($destination) === null) {
        $safety = ['allowed' => true, 'deferred' => false, 'verdict' => 'safe', 'reason' => '', 'provider' => '', 'threatTypes' => [], 'httpCode' => 200, 'errorCode' => '', 'message' => ''];
    } else {
        $safetyOptions = $safetyBase;
        $safetyOptions['redirectID'] = $redirectId;
        // 🧑‍💼 Round-twelve review, Info 1 (#193): an admin's lift is never
        //    recorded as anybody's failed link - not the admin's who asked
        //    for it, nor the owner's (decision 0055 item 4): the record
        //    names only the code.
        if ($requestedBy !== null && $occasion !== 'restore') {
            $safetyOptions['userID'] = $requestedBy;
            // 👤 #193 M2: a member's link still waiting (not live) counts
            //    against their own daily allowance; one already live is
            //    checked whatever it is (people are being sent there).
            if (!$wentLive) {
                $safetyOptions['budgetMember'] = $requestedBy;
            }
        }
        $safety = dynamicQrCheckDestinationSafety($destination, 'queued', $safetyOptions);
    }

    if ($safety['deferred'] === true) {
        linkCheckNoteTry($queueId, (string) $safety['reason']);
        // 👤 #193 M2: only THIS member's allowance is used up: the run goes
        //    on with everybody else's.
        if ($safety['reason'] === CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED) {
            return $answer('waiting');
        }
        return $answer('waiting', true, (string) $safety['reason']);
    }

    if ($safety['verdict'] === 'unsafe') {
        if ($wentLive) {
            // 🚩 Decision 0056: suspended when the harmful address is still
            //    the code's own; when the member has already replaced it,
            //    the code keeps working and the member is flagged instead.
            return $answer(linkCheckLiveEntryFoundHarmful($entry, $safety, $options));
        }
        if (!linkCheckCloseEntry($queueId, 'unsafe', 'listed')) {
            return $answer('waiting');
        }
        linkCheckRefuseWaiting($row, $occasion, 'The link-safety check lists it as harmful (for example phishing or malware).');
        return $answer('unsafe');
    }

    if ($safety['allowed'] !== true) {
        if ($safety['reason'] === 'bad_request') {
            // 🧾 The service refused this address as not valid.
            if (!linkCheckCloseEntry($queueId, 'not_checkable', 'bad_request')) {
                return $answer('waiting');
            }
            if (!$wentLive) {
                linkCheckRefuseWaiting($row, $occasion, 'The link-safety service could not check this address (it may contain characters it does not accept).');
            }
            return $answer('refused');
        }
        // 🔑 No working check at all (no key, a refused key): nothing can be
        //    checked, so nothing waiting goes live; the run stops.
        linkCheckNoteTry($queueId, (string) $safety['reason']);
        return $answer('waiting', true, (string) $safety['reason']);
    }

    // ✅ Safe.
    if ($wentLive) {
        linkCheckCloseEntry($queueId, 'safe', 'checked');
        // 🛡️ #203 I3: the code's verdict only while this is still its address.
        dynamicQrNoteSafety($redirectId, 'safe', $destination);
        return $answer('safe');
    }

    return linkCheckApplyWaiting($entry, $row, $safety, $go2Options, $options);
}

/**
 * 🚩 Decision 0056: a destination that ALREADY WENT LIVE before its check
 *    (a trusted member's, or an admin's lift) has just been found harmful.
 *    Decided under the owner's per-person lock, so no change of theirs can
 *    cross it:
 *
 *   - the harmful address is still the code's own (live, or saved while
 *     the code is switched off, so switching it on would make it live):
 *     the code is SUSPENDED, as before;
 *   - the member has already REPLACED it (#196 M2: a different address in
 *     its canonical form): the code is NOT suspended - it keeps sending
 *     people to its newer address - unless the newer address is itself
 *     known to be harmful right now (then the code is suspended: a
 *     known-harmful address is never left live). #196 M3: a newer address
 *     that has not passed its own check is checked FIRST
 *     (linkCheckReplacementNow()); harmful means a suspension; when it
 *     cannot be checked now it stays live, first in line for its check,
 *     and the administrators are told so. The member is flagged for a manual review and warned (email,
 *     and My dynamic codes), and the administrators are told (the trusted
 *     members screen, and email to every Global Admin and the abuse
 *     mailbox), even before the three-failure count; that count still only
 *     decides the automatic pause (linkTrustNoteFailure(), from the hook).
 *     A change of this code still WAITING to go to the harmful address is
 *     refused now (never applied later). An admin's lift is not the
 *     member's failure: then only the administrators are told.
 *
 * @param array<string, mixed> $entry   The tblLinkCheckQueue row
 * @param array<string, mixed> $safety  The check's answer (unsafe)
 * @param array<string, mixed> $options
 * @return string The summary count: 'unsafe', or 'waiting' when it must be tried again
 */
function linkCheckLiveEntryFoundHarmful(array $entry, array $safety, #[\SensitiveParameter] array $options): string
{
    $queueId     = (int) $entry['queueID'];
    $redirectId  = (int) $entry['redirectID'];
    $destination = (string) $entry['destinationURL'];
    $occasion    = (string) $entry['occasion'];

    $providerName = (string) $safety['provider'];
    $providers    = urlReputationProviders();
    if (isset($providers[$safety['provider']])) {
        $providerName = $providers[$safety['provider']]['name'];
    }
    // 🚫 $listed: the harmful address the code uses now (decision 0137: blocked,
    //    also when a report names another one).
    $suspend = static function (string $listed) use ($redirectId, $providerName, $safety, $options, $destination): void {
        // 🛡️ #209 L3: the code's kept verdict says "unsafe" (it went live
        //    as "unchecked"), only while it still has this destination.
        dynamicQrNoteSafety($redirectId, 'unsafe', $destination);
        dynamicQrSuspend(
            $redirectId,
            ['type' => 'system', 'label' => 'link-safety check'],
            'Suspended automatically: a destination that went live before its link-safety check is listed by ' . $providerName . ' (' . implode(', ', $safety['threatTypes']) . ').',
            array_merge($options, ['source' => 'link_safety', 'listedAddress' => $listed, 'facts' => ['providerName' => $providerName, 'threatTypes' => $safety['threatTypes']]])
        );
    };

    $row = fetchRedirectRowById($redirectId);
    if ($row === null) {
        linkCheckCloseEntry($queueId, 'unsafe', 'listed');
        return 'unsafe';
    }
    $ownerId = dynamicQrOwnerOf($row);
    if ($ownerId === null) {
        if (linkCheckCloseEntry($queueId, 'unsafe', 'listed')) {
            $suspend($destination);
        }
        return 'unsafe';
    }
    if (!acquireDynamicCodeLimitLock($ownerId)) {
        // 🔁 Tried again next run (the harmful answer is kept, so it costs no check).
        linkCheckNoteTry($queueId, 'lock_busy');
        return 'waiting';
    }

    $outcome      = 'suspend';
    $current      = '';
    $currentState = '';
    $listed       = $destination;
    try {
        $fresh = fetchRedirectRowById($redirectId);
        if ($fresh !== null) {
            $current = (string) $fresh['destinationURL'];
            // 🧬 #196 M2: "replaced" means a DIFFERENT address in its
            //    canonical form - the same page spelt another way ("/page/",
            //    ":443", "#part", "%61", "/./") is still the harmful one.
            //    #203 L1: in the looser "same harmful page" form, so "//page"
            //    and the long spelling of an IPv6 address are too.
            $replaced = ($current !== '' && !dynamicQrSameHarmfulPage($current, $destination) && !dynamicQrRowIsSuspended($fresh));
            if ($replaced) {
                // 📌 Suspended after all only when the newer one is listed too.
                $listed = $current;
            }
            if ($replaced && urlReputationCachedHit($current) === null) {
                // 🛡️ #196 M3: the newer address is never just assumed safe.
                //    One that has not passed its own check is checked NOW.
                $newer = linkCheckReplacementNow($redirectId, $current, $ownerId, $options);
                $currentState = $newer['state'];
                if ($newer['verdict'] !== 'unsafe') {
                    $outcome = 'replaced';
                }
            }
        }
        $closeReason = 'listed';
        if ($outcome === 'replaced') {
            $closeReason = 'listed_replaced';
        }
        if (!linkCheckCloseEntry($queueId, 'unsafe', $closeReason)) {
            $outcome = 'closed_elsewhere';
        } elseif ($outcome === 'replaced') {
            linkCheckRefuseWaitingTo($row, $destination);
        }
    } finally {
        releaseDynamicCodeLimitLock($ownerId);
    }

    if ($outcome === 'closed_elsewhere') {
        return 'waiting';
    }
    if ($outcome === 'suspend') {
        $suspend($listed);
        return 'unsafe';
    }

    linkReviewFlagRaise($row, $destination, $queueId, $safety, $providerName, $occasion === 'restore', $currentState);

    return 'unsafe';
}

/**
 * 🛡️ #196 M3: a harmful earlier address has been REPLACED by $current. Has
 *    the newer address passed its own check? If not, it is checked now,
 *    before the code is left working (decision 0056 keeps a SAFE newer
 *    address, not an unknown one). Called while the owner's lock is held.
 *
 *   - It has passed when the code's last check said "safe" about THIS
 *     address, after its last change (#203 I3,
 *     linkCheckCodeCheckedSafeSinceChange()), and no check of it is still
 *     waiting (it was checked before it went live, or its waiting check has
 *     since passed): nothing is spent.
 *   - Otherwise it is checked as a waiting check (occasion "queued", so it
 *     may use the room kept for the queue; it is live, so it does not count
 *     against the member's own allowance):
 *       safe     - its waiting check is closed as passed;
 *       harmful  - the caller suspends the code (a harmful address is never
 *                  left live), and its waiting check is closed;
 *       no answer now (the day's checks used up, the service down, no
 *                  working check) - the safest course the owner's decisions
 *                  allow: the newer address stays live, as a trusted
 *                  member's link may go live before its check (decisions
 *                  0053, 0058, 0061), but its check is first in the queue
 *                  (live ones are checked first; one is queued if none is
 *                  waiting), a harmful answer then suspends the code, and
 *                  the administrators are told now that it is unchecked.
 *
 * @param int                  $redirectId
 * @param string               $current    The address the code uses now
 * @param int                  $ownerId
 * @param array<string, mixed> $options    The queue job's ('linkSafety' for tests)
 * @return array{verdict: string, state: string} verdict: safe | unsafe | unchecked; state: plain words for the administrators
 */
function linkCheckReplacementNow(int $redirectId, string $current, int $ownerId, #[\SensitiveParameter] array $options): array
{
    $waiting = [];
    try {
        $waiting = linkCheckWaitingEntriesTo($redirectId, $current, true);
    } catch (\Throwable $e) {
        // 📌 Unreadable: it is checked now, the safe direction.
        $waiting = [];
    }
    // 🛡️ #203 I3: "passed" means a safe answer about THIS address, noted
    //    after its last change - never an older address's answer.
    if ($waiting === [] && linkCheckCodeCheckedSafeSinceChange($redirectId, $current)) {
        return ['verdict' => 'safe', 'state' => 'has passed its own safety check'];
    }

    $safetyOptions = [];
    if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
        $safetyOptions = $options['linkSafety'];
    }
    $safetyOptions['redirectID'] = $redirectId;
    $safetyOptions['userID']     = $ownerId;
    $safety = dynamicQrCheckDestinationSafety($current, 'queued', $safetyOptions);

    if ($safety['verdict'] === 'unsafe') {
        foreach ($waiting as $entry) {
            linkCheckCloseEntry((int) $entry['queueID'], 'unsafe', 'listed');
        }
        return ['verdict' => 'unsafe', 'state' => 'is listed as harmful too'];
    }
    if ($safety['allowed'] === true) {
        foreach ($waiting as $entry) {
            linkCheckCloseEntry((int) $entry['queueID'], 'safe', 'checked');
        }
        dynamicQrNoteSafety($redirectId, 'safe', $current);
        return ['verdict' => 'safe', 'state' => 'has passed its own safety check (it was checked just now)'];
    }

    // ⏳ No answer now: first in line for its check.
    if ($waiting === []) {
        linkCheckEnqueueQuietly($redirectId, $current, 'change', null, true, $ownerId);
    }
    if (function_exists('logError')) {
        logError('warning', 'A replaced harmful link\'s newer address could not be checked at once; it stays live and is checked first', 'redirectID: ' . $redirectId . ' | ' . (string) $safety['reason']);
    }

    return ['verdict' => 'unchecked', 'state' => 'could NOT be checked just now (' . urlReputationReasonText((string) $safety['reason']) . '), so it stays live and is first in line for its own safety check; if it is found harmful too, the code is suspended'];
}

/**
 * 🛡️ #203 I3: did the code's CURRENT destination pass its own check? Yes
 *    only when the code still has $current as its destination, its last
 *    link-safety verdict (tblQRRedirects.safetyVerdict, upgrade 0008) is
 *    "safe", and that verdict was noted no earlier than the destination's
 *    last change (destinationUpdatedAt; never changed = since it was made).
 *    A "safe" noted before the change was about an EARLIER address and does
 *    not count (dynamicQrNoteSafety() also never notes an answer about
 *    another address). Anything unreadable means "no" (it is checked).
 *
 * @param int    $redirectId
 * @param string $current The code's destination now
 * @return bool
 */
function linkCheckCodeCheckedSafeSinceChange(int $redirectId, string $current): bool
{
    if (!dynamicQrUpgrade0008Ready()) {
        return false;
    }

    try {
        $stored = dynamicQrStoredAddressIs($redirectId, $current);
        if ($stored === null) {
            return false;
        }
        $stmt = dbQuery(
            "SELECT COUNT(*) AS `fresh` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? AND `destinationURL` = ? AND `safetyVerdict` = 'safe' "
            . 'AND `safetyCheckedAt` IS NOT NULL AND (`destinationUpdatedAt` IS NULL OR `safetyCheckedAt` >= `destinationUpdatedAt`)',
            'is',
            [$redirectId, $stored]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    return (is_array($row) && (int) $row['fresh'] === 1);
}

// ==============================================================================
// 🚩 Decision 0056: flagging a member for a manual review
// ==============================================================================

/**
 * 🔎 Does upgrade 0018's table exist? Remembered once it does. Before it,
 *    the member and the administrators are still emailed; only the flag on
 *    the screens waits for the upgrade.
 *
 * @param bool $forget
 * @return bool
 */
function linkCheckUpgrade0018Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery('SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?', 's', ['tblLinkReviewFlags']);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 1);

    return $ready;
}

/**
 * 🚩 Decision 0056: an earlier, already replaced address of a member's code
 *    was found harmful. Raise a flag on their account (with its row in the
 *    admin change log, done by the system), warn the member in plain words,
 *    and tell every Global Admin and the abuse mailbox, suggesting a manual
 *    review - whatever the three-failure count says. For an admin's lift
 *    ($byLift) the member is not flagged or warned (it was not their link);
 *    the administrators are still told. Never throws.
 *
 * @param array<string, mixed> $row          The code
 * @param string               $harmful      The earlier address found harmful
 * @param int                  $queueId      The finished check that keeps that address (for the emails)
 * @param array<string, mixed> $safety       The check's answer
 * @param string               $providerName
 * @param bool                 $byLift
 * @param string               $currentState Plain words on the newer address's own check (linkCheckReplacementNow())
 * @return bool True when a flag was saved
 */
function linkReviewFlagRaise(array $row, string $harmful, int $queueId, array $safety, string $providerName, bool $byLift, string $currentState = ''): bool
{
    $ownerId    = dynamicQrOwnerOf($row);
    $redirectId = (int) $row['redirectID'];
    $threats    = implode(', ', $safety['threatTypes']);
    $flagged    = false;

    if (!$byLift && $ownerId !== null && linkCheckUpgrade0018Ready()) {
        try {
            getDB()->begin_transaction();
            $insert = dbQuery(
                'INSERT INTO `tblLinkReviewFlags` (`userID`, `redirectID`, `destinationURL`, `threatTypes`, `raisedAt`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())',
                'iiss',
                [$ownerId, $redirectId, linkAddressStoreQuietly(substr($harmful, 0, 2048), 'flag', $redirectId, $ownerId), substr($threats, 0, 255)]
            );
            $insert->close();
            $audited = adminAuditWrite([
                'actorType'   => 'system',
                'actorUserID' => null,
                'actorLabel'  => 'CueRCode (link-safety check)',
                'action'      => 'link_trust.flag',
                'entityType'  => 'user',
                'entityKey'   => (string) $ownerId,
                'outcome'     => 'success',
                'changes'     => ['flaggedForReview' => ['old' => false, 'new' => true]],
                'reason'      => 'Flagged for a manual review (decision 0056): an earlier address of code ' . (string) $row['shortCode'] . ', already replaced, is listed by ' . $providerName . ' (' . $threats . ').',
            ]);
            if (!$audited) {
                adminRollbackQuietly(getDB());
            } else {
                getDB()->commit();
                $flagged = true;
            }
        } catch (\Throwable $e) {
            adminRollbackQuietly(getDB());
            if (function_exists('logError')) {
                logError('error', 'A member could not be flagged for a review after a replaced link failed', 'userID: ' . (int) $ownerId . ' | ' . get_class($e));
            }
        }
    }

    // 🔎 Has the address used now passed its own check? (#196 M3: the
    //    caller has just made sure, linkCheckReplacementNow().)
    if ($currentState === '') {
        $currentState = 'is checked as usual';
    }

    // ✉️ The administrators: every Global Admin and the abuse mailbox.
    if (!function_exists('dynamicQrMonitorRecipients')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
    }
    $who = 'account ' . (int) $ownerId;
    $lines = [
        dynamicQrAddressLine('An earlier web address of dynamic code ' . dynamicQrPrintedAddress($row) . ' (' . $who . '), ', ['check', $queueId], ', is listed as harmful by ' . $providerName . ' (' . $threats . ').'),
        dynamicQrDestinationLine($row, 'It had gone live before its check and was already replaced, so the code was NOT suspended (decision 0056): it now sends people to ', ', which ' . $currentState . '.'),
    ];
    if ($byLift) {
        $lines[] = 'That earlier address was put live again by an administrator\'s lift, so it does not count against the member and they were not flagged.';
    } else {
        $failures = null;
        $settings = linkCheckSettings();
        $trust    = linkTrustRow('user', (int) $ownerId);
        if ($trust !== null) {
            $failures = linkTrustFailureCount((int) $ownerId, (int) $settings['failureWindowDays'], $trust['failuresCountAfter']);
        }
        $count = 'not known';
        if ($failures !== null) {
            $count = $failures . ' of ' . (int) $settings['failureLimit'];
        }
        $lines[] = 'A manual review of this member is suggested, even though the automatic pause of their trust needs ' . (int) $settings['failureLimit'] . ' failed links within ' . (int) $settings['failureWindowDays'] . ' days (they have ' . $count . ').';
    }
    foreach (dynamicQrMonitorRecipients() as $recipient) {
        dynamicQrQueueNotice($recipient, 'CueRCode: a trusted member\'s replaced link was found harmful - review suggested', $lines, [], dynamicQrSitePage('/admin/trust/?person=' . (int) $ownerId), 'Review the member on the trusted members screen');
    }

    // ✉️ The member, in plain words.
    if (!$byLift) {
        linkCheckTellOwner($row, 'Your CueRCode dynamic QR code: an earlier address was found harmful', [
            dynamicQrAddressLine('An earlier web address of your dynamic code ' . dynamicQrPrintedAddress($row) . ', ', ['check', $queueId], ', is listed as harmful (for example phishing or malware) by our link-safety check.'),
            'You had already changed the code, so it keeps working and sends people to its newer address. Because of this, our team will look at your account. Please make sure every address you use is safe.',
            'If you think this is a mistake, reply to this email or contact us.',
        ]);
    }

    return $flagged;
}

/**
 * 🚩 The open flags of one member, newest first (for My dynamic codes and
 *    the trusted members screen). Empty when there are none or they cannot
 *    be read.
 *
 * @param int $userId
 * @return array<int, array<string, mixed>>
 */
function linkReviewFlagsOpenFor(int $userId): array
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0018Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery('SELECT `flagID`, `redirectID`, `destinationURL`, `threatTypes`, `raisedAt` FROM `tblLinkReviewFlags` WHERE `userID` = ? AND `reviewedAt` IS NULL ORDER BY `raisedAt` DESC, `flagID` DESC LIMIT 50', 'i', [$userId]);
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return [];
    }

    return $rows;
}

/**
 * 📦 "Download my data" (decision 0056): every review flag on the member's
 *    account - when it was raised, the earlier address found harmful (while
 *    it is still kept), what it was listed as, and when it was reviewed -
 *    never the administrator's note or who reviewed it. Empty when there
 *    are none or they cannot be read.
 *
 * @param int $userId
 * @return array<int, array{raised_at: string, destination_url: string|null, listed_as: string|null, reviewed_at: string|null}>
 */
function linkReviewFlagsForExport(int $userId): array
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0018Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery('SELECT `raisedAt`, `destinationURL`, `threatTypes`, `reviewedAt` FROM `tblLinkReviewFlags` WHERE `userID` = ? ORDER BY `raisedAt`, `flagID`', 'i', [$userId]);
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL']);
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return [];
    }

    $flags = [];
    foreach ($rows as $row) {
        $flags[] = ['raised_at' => (string) $row['raisedAt'], 'destination_url' => $row['destinationURL'], 'listed_as' => $row['threatTypes'], 'reviewed_at' => $row['reviewedAt']];
    }

    return $flags;
}

/**
 * 📋 Every open flag, oldest first (at most 200), with the member's email,
 *    for the trusted members screen.
 *
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function adminLinkReviewFlagsOpen(): ?array
{
    if (!linkCheckUpgrade0018Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery(
            'SELECT `f`.`flagID`, `f`.`userID`, `f`.`destinationURL`, `f`.`threatTypes`, `f`.`raisedAt`, `u`.`email`, `r`.`shortCode` FROM `tblLinkReviewFlags` AS `f` '
            . 'LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `f`.`userID` LEFT JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `f`.`redirectID` '
            . 'WHERE `f`.`reviewedAt` IS NULL ORDER BY `f`.`raisedAt`, `f`.`flagID` LIMIT 200',
            '',
            []
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}

/**
 * ✅ A Global Admin marks one flag as reviewed, with a written note, in ONE
 *    transaction with its row in the admin change log
 *    ("link_trust.flag_review"). The page checks the fresh password; this
 *    checks the Global Admin again. Their trust is changed separately (grant
 *    or remove), if the review calls for it.
 *
 * @param array<string, mixed> $admin
 * @param int                  $flagId
 * @param string               $note One line, up to 500 characters
 * @return array{ok: bool, message: string, userID: int}
 */
function adminLinkReviewFlagClose(array $admin, int $flagId, string $note): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyMemberActionRefusal(null, siteCopyOwnerOfFlag($flagId));
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }

    $note = trim($note);
    if ($note === '' || mb_strlen($note, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $note) !== 0) {
        return ['ok' => false, 'message' => 'Write what you found on one line (up to 500 characters). It is kept in the admin change log.', 'userID' => 0];
    }
    if (!linkCheckUpgrade0018Ready() || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be saved yet.', 'userID' => 0];
    }
    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can review a flag, so nothing was saved.', 'userID' => 0];
    }

    try {
        getDB()->begin_transaction();
        $flagStmt = dbQuery('SELECT `userID` FROM `tblLinkReviewFlags` WHERE `flagID` = ? AND `reviewedAt` IS NULL FOR UPDATE', 'i', [$flagId]);
        $flag = $flagStmt->get_result()->fetch_assoc();
        $flagStmt->close();
        if (!is_array($flag)) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'That flag was already reviewed, so nothing was changed.', 'userID' => 0];
        }
        $close = dbQuery('UPDATE `tblLinkReviewFlags` SET `reviewedAt` = UTC_TIMESTAMP(), `reviewedByUserID` = ?, `reviewNote` = ? WHERE `flagID` = ?', 'isi', [$adminUserId, $note, $flagId]);
        $close->close();
        $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'link_trust.flag_review', 'user', (string) (int) $flag['userID'], 'success', ['flagReviewed' => ['old' => false, 'new' => true]], $note));
        if (!$audited) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was saved.', 'userID' => 0];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'A review flag could not be closed', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.', 'userID' => 0];
    }

    return ['ok' => true, 'message' => 'Saved: the flag is marked as reviewed. Change the member\'s trust below if your review calls for it.', 'userID' => (int) $flag['userID']];
}

/**
 * 🧹 The daily job: a REVIEWED flag loses its harmful address once the
 *    record of harmful answers would have (link_safety_hits_retention_days).
 *    Open flags keep it until they are reviewed.
 *
 * @param int $keepDays
 * @return int|null Flags cleared, or null on a database problem
 */
function linkReviewFlagsForgetOld(int $keepDays): ?int
{
    if (!function_exists('dbQuery') || !linkCheckUpgrade0018Ready()) {
        return 0;
    }

    try {
        $stmt = dbQuery('UPDATE `tblLinkReviewFlags` SET `destinationURL` = NULL WHERE `reviewedAt` IS NOT NULL AND `destinationURL` IS NOT NULL AND `raisedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) LIMIT 5000', 'i', [$keepDays]);
        $cleared = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $cleared;
}

/**
 * 🔎 #196 M2: this code's entries still waiting for their check whose
 *    address is the SAME page as $destination - #203 L1: in the looser
 *    "same harmful page" form (dynamicQrSameHarmfulPage()), as its callers
 *    ask about a harmful address or the address replacing it - live ones
 *    ($wentLive true) or not. A code has only a few waiting entries, so
 *    they are read and compared here. Throws on a database problem.
 *
 * @param int    $redirectId
 * @param string $destination
 * @param bool   $wentLive
 * @return array<int, array{queueID: int|string, occasion: string, destinationURL: string}>
 */
function linkCheckWaitingEntriesTo(int $redirectId, string $destination, bool $wentLive): array
{
    $wentLiveValue = 0;
    if ($wentLive) {
        $wentLiveValue = 1;
    }

    $stmt = dbQuery(
        "SELECT `queueID`, `occasion`, `destinationURL` FROM `tblLinkCheckQueue` WHERE `redirectID` = ? AND `status` = 'waiting' AND `wentLive` = ? ORDER BY `queueID`",
        'ii',
        [$redirectId, $wentLiveValue]
    );
    $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL']);
    $stmt->close();

    $same = [];
    foreach ($rows as $entry) {
        if (dynamicQrSameHarmfulPage((string) $entry['destinationURL'], $destination)) {
            $same[] = $entry;
        }
    }

    return $same;
}

/**
 * 🚫 Decision 0056: refuse every change of this code still WAITING (not
 *    live) to go to an address just found harmful (#196 M2: any spelling of it), so it is never applied
 *    later (not even on a "safe a moment ago" answer). The member is told.
 *    Called while the owner's lock is held. Never throws.
 *
 * @param array<string, mixed> $row
 * @param string               $destination The harmful address
 * @return void
 */
function linkCheckRefuseWaitingTo(array $row, string $destination): void
{
    try {
        $waiting = linkCheckWaitingEntriesTo((int) $row['redirectID'], $destination, false);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Waiting changes to a harmful address could not be read', 'redirectID: ' . (int) $row['redirectID'] . ' | ' . get_class($e));
        }
        return;
    }

    foreach ($waiting as $entry) {
        if (linkCheckCloseEntry((int) $entry['queueID'], 'unsafe', 'listed')) {
            linkCheckRefuseWaiting($row, (string) $entry['occasion'], 'The link-safety check lists it as harmful (for example phishing or malware).');
        }
    }
}

/**
 * ✅ Apply one waiting destination that has just passed its check, under the
 *    owner's per-person lock (so a change of theirs cannot cross it).
 *
 * @param array<string, mixed> $entry
 * @param array<string, mixed> $row
 * @param array<string, mixed> $safety     The check's answer
 * @param array<string, mixed> $go2Options
 * @param array<string, mixed> $options
 * @return array{count: string, stop: bool, reason: string}
 */
function linkCheckApplyWaiting(array $entry, array $row, array $safety, #[\SensitiveParameter] array $go2Options, #[\SensitiveParameter] array $options): array
{
    $queueId    = (int) $entry['queueID'];
    $redirectId = (int) $row['redirectID'];
    $ownerId    = dynamicQrOwnerOf($row);
    $occasion   = (string) $entry['occasion'];
    if ($ownerId === null || !acquireDynamicCodeLimitLock($ownerId)) {
        linkCheckNoteTry($queueId, 'lock_busy', true);
        return ['count' => 'waiting', 'stop' => false, 'reason' => ''];
    }

    try {
        // 🔁 Still the one to apply? (A newer change replaces it.)
        $stillStmt = dbQuery("SELECT `status` FROM `tblLinkCheckQueue` WHERE `queueID` = ? LIMIT 1", 'i', [$queueId]);
        $still     = $stillStmt->get_result()->fetch_assoc();
        $stillStmt->close();
        if (!is_array($still) || $still['status'] !== 'waiting') {
            return ['count' => 'cancelled', 'stop' => false, 'reason' => ''];
        }

        if ($occasion === 'create') {
            $made = linkCheckApplyWaitingCreate($row, (string) $entry['destinationURL'], $safety, $go2Options);
            if ($made['ok'] === true) {
                linkCheckCloseEntry($queueId, 'safe', 'applied');
                $fresh = fetchRedirectRowById($redirectId);
                $line  = 'It is being set up on the link service; you can make its picture on My dynamic codes as soon as it shows as working.';
                if ($fresh !== null && dynamicQrRowIsPrintable($fresh)) {
                    $line = 'It is working now: make and download its picture on My dynamic codes.';
                }
                linkCheckTellOwner($row, 'Your CueRCode dynamic QR code has passed its safety check', [
                    dynamicQrAddressLine('Your new dynamic code for ', ['check', $queueId], ' has passed its link-safety check.'),
                    $line,
                ]);
                return ['count' => 'applied', 'stop' => false, 'reason' => ''];
            }
            if ($made['retry'] === true) {
                linkCheckNoteTry($queueId, (string) $made['reason'], true);
                // ⏳ #209: this minute's calls to Go2My.Link are used up (or it
                //    asked CueRCode to wait): the rest of the run waits too.
                $stopNow = in_array($made['reason'], ['paced', 'rate_limited'], true);
                return ['count' => 'waiting', 'stop' => $stopNow, 'reason' => (string) $made['reason']];
            }
            linkCheckCloseEntry($queueId, 'cancelled', (string) $made['reason']);
            if ($made['reason'] === 'destination_not_allowed') {
                linkCheckDropForAccount($row, $occasion, $queueId, 'this web address cannot be used for a dynamic code.', 'destination_not_allowed');
            }
            return ['count' => 'cancelled', 'stop' => false, 'reason' => ''];
        }

        // ✏️ A change or a switch-on: exactly the checked destination, and
        //    the on/off the member asked for (never the row's current one).
        $body = ['destination_url' => (string) $entry['destinationURL']];
        if ($entry['wantActive'] !== null) {
            $body['active'] = ((int) $entry['wantActive'] === 1);
        }
        $changed = dynamicQrApplyChange($ownerId, $redirectId, $body, $go2Options, array_merge($options, ['checkedSafety' => $safety, 'queuedApply' => true]));
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A waiting destination that passed its check could not be applied', 'queueID: ' . $queueId . ' | ' . get_class($e));
        }
        linkCheckNoteTry($queueId, 'crashed', true);
        return ['count' => 'waiting', 'stop' => false, 'reason' => ''];
    } finally {
        releaseDynamicCodeLimitLock($ownerId);
    }

    if ($changed['ok'] === true) {
        linkCheckCloseEntry($queueId, 'safe', 'applied');
        $what = dynamicQrAddressLine('Your new destination ', ['check', $queueId], ' has passed its link-safety check, and your code now sends people there.');
        if ($occasion === 'switch_on') {
            $what = 'Your code has passed its link-safety check and is switched on again.';
        } elseif ($entry['wantActive'] !== null && (int) $entry['wantActive'] === 0) {
            $what = dynamicQrAddressLine('Your new destination ', ['check', $queueId], ' has passed its link-safety check and is saved. Your code stays switched off.');
        }
        linkCheckTellOwner($row, 'Your CueRCode dynamic QR code change is done', [$what]);
        return ['count' => 'applied', 'stop' => false, 'reason' => ''];
    }

    // 🔁 The link service could not take it just now: tried again later.
    if (in_array($changed['errorCode'], ['LINK_SERVICE_UNAVAILABLE', 'LINK_SERVICE_BUSY', 'LINK_NOT_CONFIRMED', 'DYNAMIC_LOCK_BUSY', 'DYNAMIC_QR_UNAVAILABLE', 'SERVICE_UNAVAILABLE'], true)) {
        linkCheckNoteTry($queueId, strtolower((string) $changed['errorCode']), true);
        // ⏳ #209: "busy" (CueRCode's pacing, or Go2My.Link's 429): the rest of the run waits too.
        if ($changed['errorCode'] === 'LINK_SERVICE_BUSY') {
            return ['count' => 'waiting', 'stop' => true, 'reason' => 'paced'];
        }
        return ['count' => 'waiting', 'stop' => false, 'reason' => ''];
    }

    linkCheckCloseEntry($queueId, 'cancelled', strtolower(substr((string) $changed['errorCode'], 0, 32)));
    linkCheckTellOwner($row, 'Your CueRCode dynamic QR code change could not be made', [
        dynamicQrAddressLine('Your waiting change to ', ['check', $queueId], ' passed its link-safety check, but it could not be made: ' . (string) $changed['message']),
        'Your code is as it was. You can try the change again on My dynamic codes.',
    ]);

    return ['count' => 'cancelled', 'stop' => false, 'reason' => ''];
}

/**
 * ➕ Make a waiting new code on Go2My.Link now that its destination has
 *    passed its check: the row moves from "unlinked" to "pending" (claimed
 *    by one statement, so it is made once) and then the create flow's own
 *    Go2My.Link step runs (dynamicQrCreateOnGo2MyLink()). Called ONLY while
 *    the owner's lock is held.
 *
 * @param array<string, mixed> $row
 * @param string               $destination
 * @param array<string, mixed> $safety
 * @param array<string, mixed> $go2Options
 * @return array{ok: bool, retry: bool, reason: string}
 */
function linkCheckApplyWaitingCreate(array $row, string $destination, array $safety, #[\SensitiveParameter] array $go2Options): array
{
    if (!dynamicQrMasterSwitchOn()) {
        return ['ok' => false, 'retry' => true, 'reason' => 'switched_off'];
    }

    // 👤 Round-eleven review, Medium 1 (#190): the owner, read AGAIN under
    //    their lock. A waiting new code whose owner has since deleted their
    //    account (or been suspended, or lost their confirmed email) is never
    //    made; the claim below also refuses a code that records a deletion.
    $ownerId = dynamicQrOwnerOf($row);
    if ($ownerId === null || !dynamicQrOwnerMayActNow($ownerId)) {
        return ['ok' => false, 'retry' => false, 'reason' => 'not_changeable'];
    }
    // 🚫 #225 M1: a code with this very address may have been suspended while
    //    this one waited for its check.
    $suspendedAddress = dynamicQrSuspendedAddressRefusal($destination);
    if ($suspendedAddress !== null) {
        return ['ok' => false, 'retry' => ($suspendedAddress['httpCode'] === 503), 'reason' => strtolower($suspendedAddress['errorCode'])];
    }
    $notErasedSql = '';
    if (dynamicQrUpgrade0011Ready()) {
        $notErasedSql = ' AND `ownerErasedAt` IS NULL';
    }

    $stored = dynamicQrStoredAddressIs((int) $row['redirectID'], $destination);
    if ($stored === null) {
        return ['ok' => false, 'retry' => false, 'reason' => 'not_waiting'];
    }
    $claim = dbQuery(
        "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'pending', `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unlinked' AND `suspendedAt` IS NULL AND `destinationURL` = ?" . $notErasedSql,
        'is',
        [(int) $row['redirectID'], $stored]
    );
    $claimed = ($claim->affected_rows === 1);
    $claim->close();
    if (!$claimed) {
        return ['ok' => false, 'retry' => false, 'reason' => 'not_waiting'];
    }

    $pending = fetchRedirectRowById((int) $row['redirectID']);
    if ($pending === null) {
        return ['ok' => false, 'retry' => false, 'reason' => 'code_gone'];
    }

    $made = dynamicQrCreateOnGo2MyLink($pending, $destination, $safety, $go2Options, true);

    // ⏳ #209: nothing was made and it may work later (CueRCode's pacing,
    //    Go2My.Link busy or unreachable): it is waiting again, tried later.
    if ($made['state'] === 'unlinked') {
        return ['ok' => false, 'retry' => true, 'reason' => (string) $made['result']['reason']];
    }

    // ✅ Made, held, or not known yet (the tidy step settles a lost answer):
    //    either way the check is done and the code no longer waits for it.
    return ['ok' => true, 'retry' => false, 'reason' => ''];
}

/**
 * 🗣️ #193 Info 2: a waiting change or new code is dropped because its
 *    owner's account cannot change dynamic codes now. A waiting NEW code is
 *    marked "not made" (it never worked and stops counting towards the
 *    limit); the owner is told in plain words (nobody, for a deleted
 *    account: dynamicQrAccountEmail() gives no address then).
 *
 * @param array<string, mixed> $row
 * @param string               $occasion
 * @param int                  $queueId The entry that keeps the address (for the email)
 * @param string               $why     Another reason, in the words of the email (#225 M1)
 * @param string               $error   Kept in lastSyncError
 * @return void
 */
function linkCheckDropForAccount(array $row, string $occasion, int $queueId, string $why = '', string $error = 'account_not_able'): void
{
    if ($why === '') {
        $why = 'your account cannot change dynamic codes just now (it is suspended, or its email address is not confirmed).';
    }
    if ($occasion === 'create') {
        try {
            $failed = dbQuery(
                "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'failed', `lastSyncError` = ?, `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unlinked'",
                'si',
                [$error, (int) $row['redirectID']]
            );
            $failed->close();
            // 🧹 #195 M2: a code never made keeps no style.
            dynamicQrForgetStyleOfFailedCode((int) $row['redirectID']);
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'A dropped waiting code could not be marked "not made"', 'redirectID: ' . (int) $row['redirectID'] . ' | ' . get_class($e));
            }
        }
        linkCheckTellOwner($row, 'Your CueRCode dynamic QR code was not made', [
            dynamicQrAddressLine('Your new dynamic code for ', ['check', $queueId], ' was waiting for its safety check, and it was not made, because ' . $why),
            'It does not count towards your limit. If you think this is a mistake, contact us.',
        ]);
        return;
    }

    linkCheckTellOwner($row, 'Your CueRCode dynamic QR code change was not made', [
        dynamicQrAddressLine('Your waiting change of a dynamic code to ', ['check', $queueId], ' was not made, because ' . $why),
        'Your code is as it was: it still sends people to its earlier destination (or stays switched off). If you think this is a mistake, contact us.',
    ]);
}

/**
 * 🚫 A waiting destination was refused (harmful, not checkable, or no longer
 *    allowed): a waiting NEW code is marked "not made" (it never worked and
 *    stops counting towards the limit), and the owner is told in plain words.
 *
 * @param array<string, mixed> $row
 * @param string               $occasion
 * @param string               $why
 * @return void
 */
function linkCheckRefuseWaiting(array $row, string $occasion, string $why): void
{
    if ($occasion === 'create') {
        try {
            $failed = dbQuery(
                "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'failed', `lastSyncError` = 'link_check_refused', `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unlinked'",
                'i',
                [(int) $row['redirectID']]
            );
            $failed->close();
            // 🧹 #195 M2: a code never made keeps no style.
            dynamicQrForgetStyleOfFailedCode((int) $row['redirectID']);
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'A refused waiting code could not be marked "not made"', 'redirectID: ' . (int) $row['redirectID'] . ' | ' . get_class($e));
            }
        }
        linkCheckTellOwner($row, 'Your CueRCode dynamic QR code was not made', [
            dynamicQrDestinationLine($row, 'Your new dynamic code for ', ' did not pass its link-safety check, so it was not made. ' . $why),
            'It does not count towards your limit. If you think this is a mistake, check the address and make the code again, or contact us.',
        ]);
        return;
    }

    $what = 'Your waiting change of a dynamic code did not pass its link-safety check, so it was not made. ' . $why;
    if ($occasion === 'switch_on') {
        $what = 'Your code was not switched back on: its destination did not pass the link-safety check. ' . $why;
    }
    linkCheckTellOwner($row, 'Your CueRCode dynamic QR code change was refused', [
        $what,
        'Your code is as it was: it still sends people to its earlier destination (or stays switched off). Choose another destination on My dynamic codes.',
    ]);
}

/**
 * 🗒️ The queue step's summary as plain lines for the cron output (counts
 *    and reason words only). PURE.
 *
 * @param array<string, mixed> $summary From linkCheckProcessQueue()
 * @return array<int, string>
 */
function linkCheckProcessQueueLines(array $summary): array
{
    if ($summary['ok'] !== true) {
        return ['CueRCode link checks: the waiting checks could not be read (database problem, see the error log).'];
    }
    if ($summary['skipped'] === 'copy_unknown') {
        return ['CueRCode link checks: ' . (int) $summary['left'] . ' destination(s) are waiting for their link-safety check and were NOT checked, because ' . siteCopyUnknownAdvice()];
    }
    if ($summary['skipped'] !== '' && $summary['skipped'] !== 'upgrade_waiting' && $summary['skipped'] !== 'busy') {
        return ['CueRCode link checks: ' . (int) $summary['left'] . ' destination(s) waiting were not checked (Go2My.Link: ' . $summary['skipped'] . ').'];
    }
    if ($summary['looked'] === 0) {
        return [];
    }

    $lines = ['CueRCode link checks: looked at ' . (int) $summary['looked'] . ' waiting destination(s): ' . (int) $summary['applied'] . ' passed and applied, '
        . (int) $summary['safe'] . ' already live and safe, ' . (int) $summary['unsafe'] . ' harmful, ' . (int) $summary['refused'] . ' refused, '
        . (int) $summary['cancelled'] . ' no longer needed, ' . (int) $summary['waiting'] . ' still waiting. ' . (int) $summary['left'] . ' waiting in all.'];
    if ($summary['reason'] === 'cap_reached') {
        $lines[] = 'CueRCode link checks: today\'s share of link-safety checks for new and changed destinations is used up; the rest are checked after midnight (UTC).';
    } elseif ($summary['reason'] !== '') {
        $lines[] = 'CueRCode link checks: stopped - ' . urlReputationReasonText((string) $summary['reason']) . '.';
    }

    return $lines;
}

/**
 * 🗒️ Today's use of the cap and the queue, in plain lines for the daily
 *    email and the admin screens.
 *
 * @return array<int, string>
 */
function linkCheckStatusLines(): array
{
    $usage = linkCheckUsageToday();
    if ($usage === null) {
        return [];
    }

    $oldest = '';
    $waiting = 0;
    $live = 0;
    try {
        $stmt = dbQuery("SELECT COUNT(*) AS `waiting`, COALESCE(SUM(`wentLive`), 0) AS `live`, MIN(`queuedAt`) AS `oldest` FROM `tblLinkCheckQueue` WHERE `status` = 'waiting'", '', []);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $waiting = (int) $row['waiting'];
            $live    = (int) $row['live'];
            if ($row['oldest'] !== null) {
                $oldest = (string) $row['oldest'];
            }
        }
    } catch (\Throwable $e) {
        return [];
    }

    $lines = ['Link checks today (' . $usage['day'] . ', UTC): ' . $usage['newChecks'] . ' of ' . $usage['newLimit'] . ' for new and changed destinations (the last '
        . $usage['queueReserve'] . ' kept for those waiting), ' . $usage['recheckChecks'] . ' of ' . $usage['recheckLimit'] . ' for the daily re-check (daily cap ' . $usage['dailyCap'] . ').'];
    if ($waiting > 0) {
        $lines[] = 'Waiting for their check: ' . $waiting . ' destination(s), ' . $live . ' of them already live (trusted members, or lifts); the oldest has waited since ' . $oldest . ' UTC.';
    } else {
        $lines[] = 'Nothing is waiting for its check.';
    }

    return $lines;
}
