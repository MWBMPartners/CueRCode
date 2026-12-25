<?php
/**
 * ==============================================================================
 * ↩️ CueRCode - Limits on changing a dynamic code back and forth, and its cooling-off (decision 0059, #193)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_changes.php
 *
 * WHAT THIS IS (plain English):
 *   Decision 0059 (the owner): changing a dynamic code back and forth
 *   between web addresses is limited, with a hard limit and a "cooling-off".
 *   Every number below is only a DEFAULT: a Global Admin setting decides.
 *
 *     - An UNDO is going back to an address the code used in the last 24
 *       hours, or switching it on again within 24 hours of switching it off.
 *     - One undo per code per day (UTC); a second that day is refused.
 *     - At most 10 changes per code per day (a new address or a switch-on;
 *       counted in fn_link_checks.php, before the new address is checked).
 *     - The THIRD undo within 30 days is made, and then starts a 7-day
 *       cooling-off for that code: it keeps working exactly as it is, but
 *       its address cannot be changed and it cannot be switched on. The
 *       lead's choice (reported to the owner): switching it OFF still works
 *       in a cooling-off - the safe direction, so a member can always stop a
 *       code that leads somewhere they no longer want.
 *     - A Global Admin can end a cooling-off early (/admin/trust/, with a
 *       reason and a fresh password, in the admin change log); undos before
 *       that no longer count.
 *     - Account deletion, an admin's or the safety check's suspension and a
 *       lift act as usual during a cooling-off (none of them is a member's
 *       change, so none comes through here).
 *
 *   These limits apply to the MEMBER's own changes only (the API and My
 *   dynamic codes, both through dynamicQrApplyChange(), under the member's
 *   per-person lock, so requests at the same moment are counted one at a
 *   time). A change that waited for its link-safety check was counted when
 *   it was asked for, and is applied later without being counted again.
 *
 *   Old addresses are never kept here: the address a code LEFT is kept only
 *   as a one-way fingerprint (SHA-256), enough to recognise an undo. #196 M2:
 *   the fingerprint is of the address's canonical form
 *   (dynamicQrCanonicalAddress(), fn_redirects.php), so the same page spelt
 *   another way is recognised too.
 *
 * House rules: full multi-line PHP; MySQLi prepared statements through
 * dbQuery(); every SQL name back-quoted. Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decision 0059, #193)
 * @see         _includes/sql/migrations/0017_dynamic_code_undo_and_cooling_off.php - the tables
 * @see         _functions/fn_api_redirects.php - dynamicQrApplyChange(), the one place they are applied
 * @see         docs/decisions/0059
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $dynamicChangesScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $dynamicChangesScriptFilename = '';
}
if (basename($dynamicChangesScriptFilename) === basename(__FILE__)) {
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
unset($dynamicChangesScriptFilename);

// ⚙️ abuseReportNumberSetting(): one way to read a whole-number setting.
if (!function_exists('abuseReportNumberSetting')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
}
// 🧾 The admin change log and the access check (ending a cooling-off early).
if (!function_exists('adminAuditWrite')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
}
// 🧬 dynamicQrSameAddress() and dynamicQrAddressFingerprint() (#196 M2).
if (!function_exists('dynamicQrCanonicalAddress')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
}

// ==============================================================================
// 🔧 Constants (every number here is only a DEFAULT: the settings decide)
// ==============================================================================

/** @var array<string, array{key: string, default: int, min: int, max: int}> Decision 0059's settings (no seeded rows). */
if (!defined('CUERCODE_DYNAMIC_CHANGE_LIMIT_SETTINGS')) {
    define('CUERCODE_DYNAMIC_CHANGE_LIMIT_SETTINGS', [
        'undosPerDay'         => ['key' => 'dynamic_code_undos_per_day', 'default' => 1, 'min' => 1, 'max' => 100],
        'undoWindowHours'     => ['key' => 'dynamic_code_undo_window_hours', 'default' => 24, 'min' => 1, 'max' => 720],
        'undosForCoolingOff'  => ['key' => 'dynamic_code_undos_before_cooling_off', 'default' => 3, 'min' => 1, 'max' => 100],
        'undoCountDays'       => ['key' => 'dynamic_code_undo_count_days', 'default' => 30, 'min' => 1, 'max' => 365],
        'coolingOffDays'      => ['key' => 'dynamic_code_cooling_off_days', 'default' => 7, 'min' => 1, 'max' => 365],
    ]);
}

// ==============================================================================
// ⚙️ The settings, and are the tables there yet (upgrade 0017)?
// ==============================================================================

/**
 * ⚙️ Decision 0059's numbers, each within its bounds or its default. PURE
 *    given the reader.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests)
 * @return array{undosPerDay: int, undoWindowHours: int, undosForCoolingOff: int, undoCountDays: int, coolingOffDays: int}
 */
function dynamicQrChangeLimitSettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    $settings = [];
    foreach (CUERCODE_DYNAMIC_CHANGE_LIMIT_SETTINGS as $name => $facts) {
        $settings[$name] = abuseReportNumberSetting($configGetter, $facts['key'], $facts['default'], $facts['min'], $facts['max']);
    }

    return $settings;
}

/**
 * 🔎 Do upgrade 0017's tables exist? Remembered once they do. Before it,
 *    no undo is recognised and no cooling-off starts (the daily limit of
 *    changes, upgrade 0016, still applies).
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function dynamicQrUpgrade0017Ready(bool $forget = false): bool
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
            ['tblDynamicCodeChangeHistory', 'tblDynamicCodeCoolingOff']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 2);

    return $ready;
}

// ==============================================================================
// 🧊 The cooling-off
// ==============================================================================

/**
 * 🧊 Until when each of these codes is in a cooling-off (UTC, 'Y-m-d
 *    H:i:s'), by code; codes with none are left out. Empty when it cannot
 *    be read (before upgrade 0017, or a database problem).
 *
 * @param array<int, int> $redirectIds
 * @return array<int, string>
 */
function dynamicQrCoolingOffUntil(array $redirectIds): array
{
    $ids = [];
    foreach ($redirectIds as $redirectId) {
        if (is_int($redirectId) && $redirectId > 0) {
            $ids[] = $redirectId;
        }
    }
    if ($ids === [] || !dynamicQrUpgrade0017Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery(
            'SELECT `redirectID`, `lockedUntil` FROM `tblDynamicCodeCoolingOff` WHERE `lockedUntil` > UTC_TIMESTAMP() '
            . 'AND `redirectID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            str_repeat('i', count($ids)),
            $ids
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return [];
    }

    $until = [];
    foreach ($rows as $row) {
        $until[(int) $row['redirectID']] = (string) $row['lockedUntil'];
    }

    return $until;
}

/**
 * 🗓️ A UTC database time in plain words for a member ("7 Dec 2026, 14:05
 *    (UTC)"). PURE.
 *
 * @param string $utc 'Y-m-d H:i:s' in UTC
 * @return string
 */
function dynamicQrCoolingOffText(string $utc): string
{
    $time = strtotime($utc . ' UTC');
    if ($time === false) {
        return $utc . ' (UTC)';
    }

    return gmdate('j M Y, H:i', $time) . ' (UTC)';
}

// ==============================================================================
// ↩️ Before a member's change: is it allowed?
// ==============================================================================

/**
 * ↩️ Decide whether a member's change (already planned, dynamicQrPlanChange())
 *    may go ahead under decision 0059. Called ONLY while the member's lock
 *    is held, before the change is checked or sent anywhere.
 *
 *   - In a cooling-off: refused (409 CODE_COOLING_OFF), unless it only
 *     switches the code off.
 *   - An undo past today's number: refused (429 UNDO_LIMIT_REACHED).
 *   - Otherwise allowed; 'undo' says whether it is one (for the record).
 *
 * @param array<string, mixed> $row  The code, read under the lock
 * @param array<string, mixed> $plan dynamicQrPlanChange()
 * @param array|null           $settings dynamicQrChangeLimitSettings() (tests)
 * @return array{ok: bool, undo: bool, httpCode: int, errorCode: string, message: string, retryAfter: int}
 */
function dynamicQrChangeLimitCheck(array $row, array $plan, ?array $settings = null): array
{
    $answer = ['ok' => true, 'undo' => false, 'httpCode' => 200, 'errorCode' => '', 'message' => '', 'retryAfter' => 0];
    if (!dynamicQrUpgrade0017Ready()) {
        return $answer;
    }
    if ($settings === null) {
        $settings = dynamicQrChangeLimitSettings();
    }
    $redirectId = (int) $row['redirectID'];
    $switchOn   = ($plan['activeChanged'] === true && $plan['newActive'] === true);
    $onlyOff    = ($plan['destinationChanged'] !== true && $plan['activeChanged'] === true && $plan['newActive'] === false);

    // 🧊 1. A cooling-off refuses everything but switching the code off.
    //    📌 Each refusal is written as 'errorCode' => 'X', so
    //    tests/test_error_catalogue.php finds every code this can give.
    $locked = dynamicQrCoolingOffUntil([$redirectId]);
    if (isset($locked[$redirectId]) && !$onlyOff) {
        $retryAfter = 0;
        $endsAt = strtotime($locked[$redirectId] . ' UTC');
        if ($endsAt !== false) {
            $retryAfter = max(1, $endsAt - time());
        }
        return [
            'ok'         => false,
            'undo'       => false,
            'httpCode'   => 409,
            'errorCode'  => 'CODE_COOLING_OFF',
            'message'    => 'This code is in a cooling-off until ' . dynamicQrCoolingOffText($locked[$redirectId]) . ', because it was changed back (to an earlier address, or switched off and on again) '
                . $settings['undosForCoolingOff'] . ' times within ' . $settings['undoCountDays'] . ' days. It keeps working exactly as it is, but until then its destination cannot be changed and it cannot be switched on. You can still switch it off. Nothing was changed.',
            'retryAfter' => $retryAfter,
        ];
    }
    if (!$plan['destinationChanged'] && !$switchOn) {
        return $answer;
    }

    // ↩️ 2. Is it an undo? Back to an address the code LEFT within the
    //    window, or switched on within the window after being switched off.
    //    #196 M2: "the same address" means the same canonical form
    //    (dynamicQrCanonicalAddress()), so another spelling of an earlier
    //    address ("/page/", ":443", "#part", "%61", "/./") is an undo too. A
    //    new spelling of the address the code uses NOW is not going back to
    //    anything, so it is never an undo (an honest member adding "#menu" is
    //    not limited). Rows written before #196 hold the fingerprint of the
    //    exact text, so that is looked for as well (they go within 31 days).
    $undo = false;
    try {
        $currentDestination = '';
        if (isset($row['destinationURL'])) {
            $currentDestination = (string) $row['destinationURL'];
        }
        if ($plan['destinationChanged'] === true && !dynamicQrSameAddress((string) $plan['newDestination'], $currentDestination)) {
            $stmt = dbQuery(
                "SELECT COUNT(*) AS `found` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? AND `changeKind` = 'address' AND `leftAddressHash` IN (?, ?) "
                . 'AND `changedAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR)',
                'issi',
                [$redirectId, dynamicQrAddressFingerprint((string) $plan['newDestination']), hash('sha256', (string) $plan['newDestination']), (int) $settings['undoWindowHours']]
            );
            $undo = ((int) $stmt->get_result()->fetch_assoc()['found'] > 0);
            $stmt->close();
        }
        if (!$undo && $switchOn) {
            $stmt = dbQuery(
                "SELECT COUNT(*) AS `found` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? AND `changeKind` = 'switch_off' AND `changedAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR)",
                'ii',
                [$redirectId, (int) $settings['undoWindowHours']]
            );
            $undo = ((int) $stmt->get_result()->fetch_assoc()['found'] > 0);
            $stmt->close();
        }
        if (!$undo) {
            return $answer;
        }

        // 🔢 3. Undos today (UTC) of this code.
        $today = dbQuery('SELECT COUNT(*) AS `undos` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? AND `isUndo` = 1 AND `changedAt` >= UTC_DATE()', 'i', [$redirectId]);
        $undosToday = (int) $today->get_result()->fetch_assoc()['undos'];
        $today->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A code\'s earlier changes could not be read, so the change was not made', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return ['ok' => false, 'undo' => false, 'httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The change could not be checked against the limits just now, so it was not made. Please try again later.', 'retryAfter' => 0];
    }

    if ($undosToday >= (int) $settings['undosPerDay']) {
        return [
            'ok'         => false,
            'undo'       => false,
            'httpCode'   => 429,
            'errorCode'  => 'UNDO_LIMIT_REACHED',
            'message'    => 'This code has already been changed back today (to an address it used in the last ' . $settings['undoWindowHours'] . ' hours, or switched off and on again), and that can be done '
                . $settings['undosPerDay'] . ' time(s) a day. You can do it again after midnight (UTC). Nothing was changed.',
            'retryAfter' => 86400 - (time() % 86400),
        ];
    }

    $answer['undo'] = true;

    return $answer;
}

// ==============================================================================
// 📝 After a member's change: the record, and perhaps a cooling-off
// ==============================================================================

/**
 * 📝 A member's change has been MADE (or accepted to wait for its check):
 *    write it to the code's history, and when it was an undo that reaches
 *    the number for a cooling-off (3 within 30 days), start one. Called
 *    while the member's lock is held. Never throws: a problem is logged.
 *
 * @param array<string, mixed> $row  The code as it was BEFORE the change
 * @param array<string, mixed> $plan dynamicQrPlanChange()
 * @param bool                 $undo From dynamicQrChangeLimitCheck()
 * @param array|null           $settings dynamicQrChangeLimitSettings() (tests)
 * @return string A sentence for the member ('' when nothing to say): the cooling-off that has just started
 */
function dynamicQrRecordMemberChange(array $row, array $plan, bool $undo, ?array $settings = null): string
{
    if (!dynamicQrUpgrade0017Ready()) {
        return '';
    }
    if ($settings === null) {
        $settings = dynamicQrChangeLimitSettings();
    }
    $redirectId = (int) $row['redirectID'];
    $undoValue  = 0;
    if ($undo) {
        $undoValue = 1;
    }

    try {
        if ($plan['destinationChanged'] === true) {
            $address = dbQuery(
                "INSERT INTO `tblDynamicCodeChangeHistory` (`redirectID`, `changeKind`, `leftAddressHash`, `isUndo`, `changedAt`) VALUES (?, 'address', ?, ?, UTC_TIMESTAMP())",
                'isi',
                // 🧬 #196 M2: the fingerprint of the canonical form.
                [$redirectId, dynamicQrAddressFingerprint((string) $row['destinationURL']), $undoValue]
            );
            $address->close();
            $undoValue = 0;
        }
        if ($plan['activeChanged'] === true) {
            $kind = 'switch_off';
            if ($plan['newActive'] === true) {
                $kind = 'switch_on';
            }
            $switch = dbQuery(
                'INSERT INTO `tblDynamicCodeChangeHistory` (`redirectID`, `changeKind`, `leftAddressHash`, `isUndo`, `changedAt`) VALUES (?, ?, NULL, ?, UTC_TIMESTAMP())',
                'isi',
                [$redirectId, $kind, $undoValue]
            );
            $switch->close();
        }
        if (!$undo) {
            return '';
        }

        // 🧮 Undos within the counting period, after any early end.
        $count = dbQuery(
            'SELECT COUNT(*) AS `undos` FROM `tblDynamicCodeChangeHistory` AS `h` LEFT JOIN `tblDynamicCodeCoolingOff` AS `c` ON `c`.`redirectID` = `h`.`redirectID` '
            . 'WHERE `h`.`redirectID` = ? AND `h`.`isUndo` = 1 AND `h`.`changedAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) '
            . 'AND (`c`.`undosCountAfter` IS NULL OR `h`.`changedAt` > `c`.`undosCountAfter`)',
            'ii',
            [$redirectId, (int) $settings['undoCountDays']]
        );
        $undos = (int) $count->get_result()->fetch_assoc()['undos'];
        $count->close();
        if ($undos < (int) $settings['undosForCoolingOff']) {
            return '';
        }

        // 🧊 The cooling-off starts now; the undos so far are used up by it.
        $created = recordCreatedAtSql('tblDynamicCodeCoolingOff');
        $lock    = dbQuery(
            'INSERT INTO `tblDynamicCodeCoolingOff` (`redirectID`, `lockedUntil`, `startedAt`, `undosCountAfter`' . $created['column'] . ') VALUES (?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP()' . $created['value'] . ') '
            . 'ON DUPLICATE KEY UPDATE `lockedUntil` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), `startedAt` = UTC_TIMESTAMP(), `undosCountAfter` = UTC_TIMESTAMP()',
            'iii',
            [$redirectId, (int) $settings['coolingOffDays'], (int) $settings['coolingOffDays']]
        );
        $lock->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A member\'s change of a dynamic code could not be recorded for the undo limits', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return '';
    }

    $until = dynamicQrCoolingOffUntil([$redirectId]);
    $when  = '';
    if (isset($until[$redirectId])) {
        $when = ' until ' . dynamicQrCoolingOffText($until[$redirectId]);
    }
    $sentence = 'This code has now been changed back ' . $undos . ' times within ' . $settings['undoCountDays'] . ' days, so it has a '
        . $settings['coolingOffDays'] . '-day cooling-off' . $when . ': it keeps working exactly as it is now, but its destination cannot be changed and it cannot be switched on until then. You can still switch it off.';

    // ✉️ The member is told by email too (the change may have come through the API).
    if (function_exists('dynamicQrQueueNotice') && function_exists('dynamicQrAccountEmail') && function_exists('dynamicQrSitePage') && function_exists('dynamicQrOwnerOf')) {
        $shortCode = '';
        if (isset($row['shortCode']) && is_string($row['shortCode'])) {
            $shortCode = $row['shortCode'];
        }
        dynamicQrQueueNotice(dynamicQrAccountEmail(dynamicQrOwnerOf($row)), 'Your CueRCode dynamic QR code is in a cooling-off', [
            'Your dynamic code ' . $shortCode . ' has been changed back to an earlier address (or switched off and on again) ' . $undos . ' times within ' . $settings['undoCountDays'] . ' days.',
            $sentence,
            'If you need it changed sooner, contact us and explain why.',
        ], [], dynamicQrSitePage('/account/dynamic-codes/'), 'Open My dynamic codes');
    }

    return $sentence;
}

// ==============================================================================
// 🧑‍💼 A Global Admin ends a cooling-off early
// ==============================================================================

/**
 * 🧑‍💼 End a code's cooling-off early (decision 0059), with a written reason,
 *    in ONE transaction with its row in the admin change log
 *    ("dynamic_code.cooling_off_end"). The page checks the fresh password;
 *    this checks the Global Admin again, fresh from the database. Undos
 *    before now no longer count towards the next cooling-off.
 *
 * @param array<string, mixed> $admin      From requireGlobalAdminPage()
 * @param int                  $redirectId
 * @param string               $reason     One line, up to 500 characters
 * @return array{ok: bool, message: string}
 */
function adminDynamicCodeEndCoolingOff(array $admin, int $redirectId, string $reason): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyCodeActionRefusal($redirectId);
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }

    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return ['ok' => false, 'message' => 'Write a reason on one line (up to 500 characters). It is kept in the admin change log.'];
    }
    if (!dynamicQrUpgrade0017Ready() || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be saved yet.'];
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can end a cooling-off, so nothing was saved.'];
    }

    try {
        getDB()->begin_transaction();
        $lockStmt = dbQuery(
            'SELECT `c`.`lockedUntil`, `r`.`redirectUUID` FROM `tblDynamicCodeCoolingOff` AS `c` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `c`.`redirectID` '
            . 'WHERE `c`.`redirectID` = ? AND `c`.`lockedUntil` > UTC_TIMESTAMP() FOR UPDATE',
            'i',
            [$redirectId]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        if (!is_array($lockRow)) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'That code is not in a cooling-off, so nothing was changed.'];
        }

        $end = dbQuery(
            'UPDATE `tblDynamicCodeCoolingOff` SET `lockedUntil` = NULL, `undosCountAfter` = UTC_TIMESTAMP(), `endedEarlyAt` = UTC_TIMESTAMP(), `endedByUserID` = ? WHERE `redirectID` = ?',
            'ii',
            [$adminUserId, $redirectId]
        );
        $end->close();

        $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'dynamic_code.cooling_off_end', 'dynamic_code', (string) $lockRow['redirectUUID'], 'success', ['coolingOffUntil' => ['old' => (string) $lockRow['lockedUntil'], 'new' => null]], $reason));
        if (!$audited) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was saved.'];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'A cooling-off could not be ended', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    return ['ok' => true, 'message' => 'Saved: the cooling-off has ended. The member can change the code again; earlier undos no longer count.'];
}

/**
 * 📋 Every code in a cooling-off now, the one ending soonest first (at most
 *    200), for the trust screen: the code, its owner and until when.
 *
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function adminDynamicCodeCoolingOffList(): ?array
{
    if (!dynamicQrUpgrade0017Ready()) {
        return [];
    }

    try {
        $stmt = dbQuery(
            'SELECT `c`.`redirectID`, `c`.`lockedUntil`, `c`.`startedAt`, `r`.`shortCode`, `r`.`ownerUserID`, `u`.`email` FROM `tblDynamicCodeCoolingOff` AS `c` '
            . 'INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `c`.`redirectID` LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `r`.`ownerUserID` '
            . 'WHERE `c`.`lockedUntil` > UTC_TIMESTAMP() ORDER BY `c`.`lockedUntil`, `c`.`redirectID` LIMIT 200',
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
// 🧹 The daily job
// ==============================================================================

/**
 * 🗓️ Days a code's change history keeps its address fingerprints: the longest period any limit
 *    looks back over (the undo window and the counting period), plus one.
 *    The daily job empties older ones; the privacy notice states it.
 *
 * @param array|null $settings dynamicQrChangeLimitSettings() (tests)
 * @return int
 */
function dynamicQrChangeHistoryKeepDays(?array $settings = null): int
{
    if ($settings === null) {
        $settings = dynamicQrChangeLimitSettings();
    }

    return max((int) $settings['undoCountDays'], (int) ceil((int) $settings['undoWindowHours'] / 24)) + 1;
}

/**
 * 🧽 Take the address fingerprint out of history rows older than the longest
 *    period a limit looks back over (the undo window and the counting period,
 *    whichever is longer). The rows stay: that a code was changed, and when
 *    (decision 0120, #237). At most $limit rows a run.
 *
 * @param int $limit
 * @return int|null Rows emptied, or null on a database problem
 */
function dynamicQrEmptyOldChangeHistory(int $limit = 5000): ?int
{
    if (!function_exists('dbQuery') || !dynamicQrUpgrade0017Ready()) {
        return 0;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
    $keepDays = dynamicQrChangeHistoryKeepDays();

    try {
        $stmt = dbQuery('UPDATE `tblDynamicCodeChangeHistory` SET ' . recordDetailsRemovedSql('tblDynamicCodeChangeHistory') . '`leftAddressHash` = NULL WHERE `leftAddressHash` IS NOT NULL AND `changedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) LIMIT ?', 'ii', [$keepDays, $limit]);
        $emptied = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Old dynamic-code change history could not be emptied', get_class($e));
        }
        return null;
    }

    return $emptied;
}
