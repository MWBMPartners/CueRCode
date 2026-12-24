<?php
/**
 * ==============================================================================
 * 🧑‍🔧 CueRCode - Dynamic codes held for an admin: look again, confirm, or mark not made (#209)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_held.php
 *
 * WHAT THIS IS (plain English):
 *   A dynamic code is "held for an admin" (tblQRRedirects.syncState =
 *   'unconfirmed') when Go2My.Link holds a link under its short code that
 *   CueRCode cannot use: the link cannot be proved to be CueRCode's (Go2My.Link's
 *   look-up does not give the QR id yet, its issue #276), or its short domain
 *   cannot be confirmed, or it is switched off there, or it was made under
 *   another code. Such a code is never printed and never tried again by
 *   itself - and before #209 nothing could ever settle it, so it counted
 *   against its member for ever and the daily email listed it every day.
 *
 *   This file is the engine of the Global Admin screen /admin/held-codes/:
 *     - dynamicQrHeldList()         - every held code, with what is known;
 *     - dynamicQrHeldCheckAgain()   - "Check again now": ONE look-up on
 *                                     Go2My.Link (read only) and a note of
 *                                     what it found; nothing else changes;
 *     - dynamicQrHeldConfirm()      - "Confirm it exists": only when a FRESH
 *                                     look-up proves the link is CueRCode's
 *                                     (its QR id), switched on, on the short
 *                                     address this site prints. The admin's
 *                                     word alone never confirms anything, so
 *                                     nobody else's link can be taken over;
 *     - dynamicQrHeldMarkNotMade()  - "Mark as not made": the code stops
 *                                     counting against its member's limit
 *                                     ("failed") and is never printed. A link
 *                                     PROVED CueRCode's is first pointed at
 *                                     the neutral /unavailable/ page; to a
 *                                     link not proved CueRCode's NOTHING is
 *                                     sent (it may be somebody else's), and
 *                                     the admin is told what to check on the
 *                                     Go2My.Link dashboard by hand.
 *   Each action needs a Global Admin (checked fresh from the database), runs
 *   under the code owner's per-person lock (so no change of theirs, takedown
 *   or deletion step can run at the same moment), and is written to the
 *   admin change log. The member is emailed in plain words when their code
 *   is confirmed or marked as not made.
 *
 * WHEN GO2MY.LINK'S LOOK-UP GIVES short_url AND qr_code_external_uuid (its
 * issue #276), nothing here needs changing: go2mylinkFoundLinkProblem()
 * already reads both, the look-up then proves a link, "Check again now"
 * says "proved", and the tidy step settles waiting codes by itself.
 *
 * House rules: full multi-line PHP (no ??, ternaries or arrow functions),
 * MySQLi prepared statements through dbQuery(), every SQL name in back-quotes.
 * Loading defines constants and functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 * @see         public_html/admin/held-codes/index.php - the screen
 * @see         _functions/fn_go2mylink.php - go2mylinkFoundLinkProblem(), go2mylinkSettleFoundLink()
 * @see         _includes/sql/migrations/0023_held_dynamic_codes_checks.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $heldScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $heldScriptFilename = '';
}
if (basename($heldScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($heldScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================
// 🚫 The notices, the neutral page and the takedown marks (it loads
//    fn_api_redirects.php, fn_go2mylink.php and fn_admin.php too).
if (!function_exists('dynamicQrMarkSuspensionApplied')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
}

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var int Most held codes the screen and the daily email list at once (the rest are counted). */
if (!defined('CUERCODE_HELD_CODES_LIST_MAX')) {
    define('CUERCODE_HELD_CODES_LIST_MAX', 200);
}

/** @var string lastSyncError of a held code a Global Admin marked as not made (#209). */
if (!defined('CUERCODE_HELD_MARKED_NOT_MADE')) {
    define('CUERCODE_HELD_MARKED_NOT_MADE', 'admin_not_made');
}

/** @var string heldCheckResult when the look-up proved the link CueRCode's and usable (#209). */
if (!defined('CUERCODE_HELD_RESULT_PROVED')) {
    define('CUERCODE_HELD_RESULT_PROVED', 'proved');
}

// ==============================================================================
// 🧱 The database upgrade this file needs
// ==============================================================================

/**
 * 🔎 Has upgrade 0023 (what the last look-up of a held code found) been applied?
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0023Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0023', ['heldCheckedAt', 'heldCheckResult'], $forget);
}

// ==============================================================================
// 🧠 PURE: words
// ==============================================================================

/**
 * 🗣️ Why a code is held, for an admin, in plain words. PURE.
 *
 * @param string $reason tblQRRedirects.lastSyncError
 * @return string
 */
function dynamicQrHeldWhyWords(string $reason): string
{
    if ($reason === '') {
        return 'No reason was recorded (it was held before reasons were kept). Look it up again.';
    }
    if (array_key_exists($reason, dynamicQrHeldKnownReasons())) {
        return go2mylinkReasonFacts($reason)['adminMessage'];
    }

    return 'Held for a reason this version does not describe ("' . $reason . '"). Look it up again.';
}

/**
 * 🧾 The reason words a held code can carry that go2mylinkReasonFacts()
 *    describes. PURE.
 *
 * @return array<string, true>
 */
function dynamicQrHeldKnownReasons(): array
{
    return [
        'wrong_short_domain' => true,
        'domain_unconfirmed' => true,
        'link_not_proven'    => true,
        'code_mismatch'      => true,
        'code_not_kept'      => true,
        'link_switched_off'  => true,
        'already_linked'     => true,
    ];
}

/**
 * 🗣️ What a "Check again now" look-up found, for an admin, in plain words. PURE.
 *
 * @param string $result heldCheckResult: 'proved', 'not_found', a held reason, or why the look-up failed
 * @return string
 */
function dynamicQrHeldResultWords(string $result): string
{
    if ($result === CUERCODE_HELD_RESULT_PROVED) {
        return 'Proved: Go2My.Link holds a link under exactly this code, made for this QR code, switched on, on the short-link address this site prints. You may confirm it.';
    }
    if ($result === 'not_found') {
        return 'Go2My.Link has no link under this code now, so nobody reaches anything through it. You can mark it as not made. (A link made under another code - shown above when that is why it was held - is not affected by this look-up.)';
    }

    return go2mylinkReasonFacts($result)['adminMessage'];
}

/**
 * ✍️ Is this a usable reason typed by an admin (one line, up to 500 characters)? PURE.
 *
 * @param string $reason
 * @return bool
 */
function dynamicQrHeldReasonIsUsable(string $reason): bool
{
    $reason = trim($reason);

    return $reason !== '' && mb_strlen($reason, 'UTF-8') <= 500 && preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) === 0;
}

// ==============================================================================
// 🗄️ Reading
// ==============================================================================

/**
 * 📋 Every held code (oldest first), with its owner's address and what the
 *    last look-up found. Null when they cannot be read.
 *
 * @param int $limit
 * @return array<int, array<string, mixed>>|null
 */
function dynamicQrHeldList(int $limit = CUERCODE_HELD_CODES_LIST_MAX): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    $extra = 'NULL AS `heldCheckedAt`, NULL AS `heldCheckResult`';
    if (dynamicQrUpgrade0023Ready()) {
        $extra = '`r`.`heldCheckedAt`, `r`.`heldCheckResult`';
    }
    if (dynamicQrUpgrade0011Ready()) {
        $extra .= ', `r`.`erasureSwitchOffDueAt`';
    } else {
        $extra .= ', NULL AS `erasureSwitchOffDueAt`';
    }

    try {
        $stmt = dbQuery(
            // 🏷️ #210 P4: with which copy made each code (dynamicQrRowColumns()).
            'SELECT ' . dynamicQrRowColumns('r') . ', ' . $extra . ', `u`.`email` AS `ownerEmail`, `u`.`status` AS `ownerStatus` '
            . 'FROM `tblQRRedirects` AS `r` LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `r`.`ownerUserID` '
            . "WHERE `r`.`syncState` = 'unconfirmed' AND " . linkKindSql('editable', 'r') . " ORDER BY `r`.`createdAt`, `r`.`redirectID` LIMIT ?",
            'i',
            [$limit]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL', 'previousDestinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The held dynamic codes could not be read', get_class($e));
        }
        return null;
    }

    return $rows;
}

/**
 * 🔢 How many codes are held for an admin (null when it cannot be read).
 *
 * @return int|null
 */
function dynamicQrHeldCount(): ?int
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery("SELECT COUNT(*) AS `held` FROM `tblQRRedirects` WHERE `syncState` = 'unconfirmed' AND " . linkKindSql('editable'), '', []);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['held'];
}

// ==============================================================================
// 🔎 One look-up
// ==============================================================================

/**
 * 🔎 Look one held code up on Go2My.Link (a GET: nothing is changed there)
 *    and judge what was found. Never throws.
 *
 *   result: 'proved' (go2mylinkFoundLinkProblem() has nothing against it),
 *           a held reason (code_mismatch, link_not_proven, link_switched_off,
 *           domain_unconfirmed, wrong_short_domain), 'not_found', or why the
 *           look-up could not answer (unreachable, timeout, not_configured, ...);
 *   oursByQrId: the link found has exactly our code AND is proved ours by
 *           its QR id - now, or by an earlier answer (the row's held reason
 *           is one of CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS). Only such a
 *           link may ever be sent a change.
 *
 * @param array<string, mixed> $row        The held row (fetchRedirectRowById())
 * @param array<string, mixed> $go2Options
 * @return array{result: string, oursByQrId: bool, lookup: array}
 */
function dynamicQrHeldLookUp(array $row, #[\SensitiveParameter] array $go2Options): array
{
    $answer = ['result' => '', 'oursByQrId' => false, 'lookup' => []];

    $settings = go2mylinkSettingsFromOptions($go2Options);
    if ($settings['problem'] !== '') {
        $answer['result'] = (string) $settings['problem'];
        return $answer;
    }

    $shortCode = (string) $row['shortCode'];
    $lookup    = go2mylinkLookupLink($shortCode, $go2Options);
    $answer['lookup'] = $lookup;
    if ($lookup['ok'] !== true) {
        $answer['result'] = (string) $lookup['reason'];
        return $answer;
    }

    $provedBefore = dynamicQrRemoteLinkIsOurs($row);
    $problem = go2mylinkFoundLinkProblem($lookup['data'], $shortCode, (string) $row['redirectUUID'], (string) $settings['shortLinkBase'], $provedBefore);
    $answer['oursByQrId'] = !in_array($problem, ['code_mismatch', 'link_not_proven'], true);
    $answer['result'] = CUERCODE_HELD_RESULT_PROVED;
    if ($problem !== '') {
        $answer['result'] = $problem;
    }

    return $answer;
}

/**
 * 📝 Note what the last look-up found (upgrade 0023; best effort before it).
 *
 * @param int    $redirectId
 * @param string $result
 * @return void
 */
function dynamicQrHeldNoteResult(int $redirectId, string $result): void
{
    if (!dynamicQrUpgrade0023Ready()) {
        return;
    }

    try {
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `heldCheckedAt` = UTC_TIMESTAMP(), `heldCheckResult` = ? WHERE `redirectID` = ?',
            'si',
            [substr($result, 0, 40), $redirectId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'What the look-up of a held code found could not be noted', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

// ==============================================================================
// 🧑‍🔧 The three actions
// ==============================================================================

/**
 * 🛂 Steps every action shares: the admin (fresh from the database), the
 *    reason (when one is needed), the row (still held), then the work under
 *    the owner's per-person lock. Never throws.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin       From requireGlobalAdminPage()
 * @param string|null          $reason      Typed by the admin; null = none needed
 * @param callable             $work        function (array $row): array - the action, under the lock
 * @return array{ok: bool, outcome: string, message: string}
 */
function dynamicQrHeldRun(int $redirectId, array $admin, ?string $reason, callable $work): array
{
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    if (!function_exists('siteCopyMemberActionRefusal')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    }
    $memberRefusal = siteCopyCodeActionRefusal($redirectId);
    if ($memberRefusal !== '') {
        return ['ok' => false, 'outcome' => 'refused', 'message' => $memberRefusal];
    }

    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready() || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'outcome' => 'failed', 'message' => 'Database upgrades are waiting, so nothing was done. Apply them on /admin/upgrades/.'];
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'outcome' => 'refused', 'message' => 'Only a Global Admin can deal with held codes, so nothing was done.'];
    }
    if ($reason !== null && !dynamicQrHeldReasonIsUsable($reason)) {
        return ['ok' => false, 'outcome' => 'refused', 'message' => 'Write why, on one line (up to 500 characters). It is kept in the admin change log. Nothing was done.'];
    }

    $row = fetchRedirectRowById($redirectId);
    if ($row === null || (string) $row['syncState'] !== 'unconfirmed') {
        return ['ok' => false, 'outcome' => 'not_held', 'message' => 'That code is not held (any more), so nothing was done. Reload the page.'];
    }
    // 🏷️ #210 P4: a code another copy of the site made is looked up and
    //    settled there (with that copy's Go2My.Link details), never here.
    $foreign = siteCopyRowForeignRefusal($row);
    if ($foreign !== '') {
        return ['ok' => false, 'outcome' => 'refused', 'message' => $foreign];
    }

    $ownerId = dynamicQrOwnerOf($row);
    if ($ownerId !== null && !acquireDynamicCodeLimitLock($ownerId)) {
        return ['ok' => false, 'outcome' => 'busy', 'message' => 'Something else is being done to this member\'s codes just now. Please try again in a moment; nothing was done.'];
    }

    try {
        // 🔁 Read again under the lock: it may have changed while we waited.
        $locked = fetchRedirectRowById($redirectId);
        if ($locked === null || (string) $locked['syncState'] !== 'unconfirmed') {
            return ['ok' => false, 'outcome' => 'not_held', 'message' => 'That code is not held any more, so nothing was done. Reload the page.'];
        }
        $outcome = $work($locked);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'An action on a held dynamic code failed', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        $outcome = ['ok' => false, 'outcome' => 'failed', 'message' => 'Something went wrong, so nothing was changed here. Please try again.'];
    } finally {
        if ($ownerId !== null) {
            releaseDynamicCodeLimitLock($ownerId);
        }
    }

    return $outcome;
}

/**
 * 🔎 "Check again now": one look-up (read only), noted on the code and in
 *    the admin change log. Nothing changes on Go2My.Link, and the code's
 *    state never changes here (a proved link is confirmed by the admin's
 *    next step, after another look-up).
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin   From requireGlobalAdminPage()
 * @param array<string, mixed> $options 'go2mylink' (tests)
 * @return array{ok: bool, outcome: string, message: string, result: string}
 */
function dynamicQrHeldCheckAgain(int $redirectId, array $admin, #[\SensitiveParameter] array $options = []): array
{
    $result = '';
    $outcome = dynamicQrHeldRun($redirectId, $admin, null, static function (array $row) use ($admin, $options, &$result): array {
        $found  = dynamicQrHeldLookUp($row, dynamicQrGo2Options($options));
        $result = $found['result'];
        dynamicQrHeldNoteResult((int) $row['redirectID'], $result);
        adminAuditOrFallback(adminAuditEntryForAdmin($admin, 'dynamic_code.held_check', 'dynamic_code', (string) $row['redirectUUID'], 'success', [
            'heldCheckResult' => ['old' => null, 'new' => $result],
        ]));

        return ['ok' => true, 'outcome' => 'checked', 'message' => 'Looked up again: ' . dynamicQrHeldResultWords($result)];
    });
    $outcome['result'] = $result;

    return $outcome;
}

/**
 * ✅ "Confirm it exists": the code becomes working ("active") ONLY when a
 *    fresh look-up proves the link is CueRCode's (go2mylinkSettleFoundLink():
 *    exactly our code, our QR id - now, or proved by an earlier answer -
 *    switched on, on the printed short domain). Its destination is then sent
 *    again if Go2My.Link points elsewhere (allowed: it is proved ours). A
 *    suspended code, or one whose owner may not have it working any more
 *    (decision 0050, a suspended account), is confirmed pointing at the
 *    neutral page instead (dynamicQrSettleTargetFor(), as the tidy step does).
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin   From requireGlobalAdminPage()
 * @param string               $reason  Why (kept in the admin change log)
 * @param array<string, mixed> $options 'go2mylink' and 'linkSafety' (tests)
 * @return array{ok: bool, outcome: string, message: string}
 *         outcome: confirmed | unsafe (#212: its destination is listed as harmful) | not_proved | refused | not_held | busy | failed
 */
function dynamicQrHeldConfirm(int $redirectId, array $admin, string $reason, #[\SensitiveParameter] array $options = []): array
{
    $offAfter  = false;
    $suspended = false;
    $outcome = dynamicQrHeldRun($redirectId, $admin, $reason, static function (array $row) use ($admin, $reason, $options, &$offAfter, &$suspended): array {
        $redirectId = (int) $row['redirectID'];
        $go2Options = dynamicQrGo2Options($options);

        $target = dynamicQrSettleTargetFor($row);
        if ($target['wait'] !== '') {
            return ['ok' => false, 'outcome' => 'refused', 'message' => 'It cannot be confirmed just now (' . $target['wait'] . '). Nothing was changed.'];
        }
        $offAfter  = $target['offAfter'];
        $suspended = dynamicQrRowIsSuspended($row);


        // 🔎 A FRESH look-up decides; the admin's word alone never does.
        $found = dynamicQrHeldLookUp($row, $go2Options);
        dynamicQrHeldNoteResult($redirectId, $found['result']);
        if ($found['result'] !== CUERCODE_HELD_RESULT_PROVED) {
            return ['ok' => false, 'outcome' => 'not_proved', 'message' => 'Not confirmed: the look-up just now did not prove this link is CueRCode\'s and usable. ' . dynamicQrHeldResultWords($found['result']) . ' Nothing was changed.'];
        }

        // 🛡️ #212 Info: a code confirmed here starts sending people to its
        //    destination, which may have been held for days since its own
        //    check: it is checked again once the link is proved ours (no
        //    check is spent on a link that is not), as a lift is. Listed as
        //    harmful = refused; no answer just now = refused (try later). A
        //    code that will point at the neutral page needs no check.
        if (!$suspended && !$offAfter) {
            $adminUserId = 0;
            if (isset($admin['userID']) && is_int($admin['userID'])) {
                $adminUserId = $admin['userID'];
            }
            $safetyOptions = [];
            if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
                $safetyOptions = $options['linkSafety'];
            }
            $safetyOptions['redirectID'] = $redirectId;
            $safetyOptions['userID']     = $adminUserId;
            $safety = dynamicQrCheckDestinationSafety($target['target'], 'restore', $safetyOptions);
            if ($safety['deferred'] === true) {
                return ['ok' => false, 'outcome' => 'refused', 'message' => 'Not confirmed: its destination could not be checked for safety just now, and it would start sending people there. Please try again later. Nothing was changed.'];
            }
            if ($safety['allowed'] !== true) {
                dynamicQrNoteSafety($redirectId, $safety['verdict'], $target['target']);
                return ['ok' => false, 'outcome' => 'unsafe', 'message' => 'Not confirmed: ' . $safety['message'] . ' Nothing was changed; suspend the code from /admin/abuse/ if it should be taken down.'];
            }
            dynamicQrNoteSafety($redirectId, $safety['verdict'], $target['target']);
        }

        $go2Settle = $go2Options;
        $go2Settle['provedBefore'] = dynamicQrRemoteLinkIsOurs($row);
        $settled = go2mylinkSettleFoundLink($found['lookup'], [
            'redirectUUID'   => (string) $row['redirectUUID'],
            'destinationUrl' => $target['target'],
            'shortCode'      => (string) $row['shortCode'],
        ], $go2Settle);
        if ($settled['ok'] !== true) {
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not confirmed: Go2My.Link did not confirm that the link now points where it should (' . (string) $settled['reason'] . '). The code stays held; please try again later.'];
        }

        // 💾 Here, with its audit row, in one transaction.
        getDB()->begin_transaction();
        try {
            $update = dbQuery(
                "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'active', `lastSyncError` = NULL, `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unconfirmed'",
                'i',
                [$redirectId]
            );
            $changed = ($update->affected_rows === 1);
            $update->close();
            $audited = false;
            if ($changed) {
                $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'dynamic_code.held_confirm', 'dynamic_code', (string) $row['redirectUUID'], 'success', [
                    'syncState'     => ['old' => 'unconfirmed', 'new' => 'active'],
                    'lastSyncError' => ['old' => $row['lastSyncError'], 'new' => null],
                ], trim($reason)));
            }
            if (!$changed || !$audited) {
                adminRollbackQuietly(getDB());
                return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not confirmed: it could not be recorded in the admin change log. The code stays held.'];
            }
            getDB()->commit();
        } catch (\Throwable $e) {
            adminRollbackQuietly(getDB());
            throw $e;
        }

        // 🔌 Switched off for its owner's deletion or account, as the tidy step does.
        if ($offAfter) {
            dynamicQrTidyMarkOff($redirectId);
        }
        // 🚫 A suspended code now points at the neutral page: its takedown is done.
        if ($suspended) {
            dynamicQrMarkSuspensionApplied($redirectId);
        }

        return ['ok' => true, 'outcome' => 'confirmed', 'message' => 'Confirmed: the code is CueRCode\'s on Go2My.Link and is now working here.'];
    });

    if ($outcome['ok'] === true) {
        $fresh = fetchRedirectRowById($redirectId);
        if (function_exists('logActivity')) {
            logActivity('dynamic_code_held_confirmed', 'A held dynamic code was confirmed by a Global Admin (#209)', 'redirect', $redirectId, ['by' => (string) $admin['email']]);
        }
        if ($fresh !== null && dynamicQrRowIsPrintable($fresh)) {
            dynamicQrQueueNotice(dynamicQrAccountEmail(dynamicQrOwnerOf($fresh)), 'Your CueRCode dynamic QR code is working now', [
                'Our team has checked your dynamic QR code for ' . dynamicQrDefangUrl((string) $fresh['destinationURL']) . ', and it is working now.',
                'You can make and download its picture on My dynamic codes.',
            ], [], dynamicQrSitePage('/account/dynamic-codes/'), 'Open My dynamic codes');
        } elseif ($suspended || $offAfter) {
            $outcome['message'] .= ' It is switched off or suspended, so it points at the neutral page and its owner was not emailed.';
        }
    }

    return $outcome;
}

/**
 * 🚫 #212 L6: is a suspended held code's takedown really done, from what
 *    "mark as not made" just found? PURE.
 *      - neutral_page:  CueRCode pointed its link at the neutral page just now;
 *      - no_link:       Go2My.Link has no link under its short code - unless
 *                       the code was held because Go2My.Link made its link
 *                       under ANOTHER short code (code_not_kept), when "none
 *                       here" proves nothing;
 *      - switched_off:  the link under its short code is switched off there;
 *      - not_done:      anything else (it may still send people on).
 *
 * @param array<string, mixed> $row         The held row
 * @param array<string, mixed> $found       dynamicQrHeldLookUp()'s answer
 * @param bool                 $switchedOff Pointed at the neutral page just now
 * @return string
 */
function dynamicQrHeldTakedownState(array $row, array $found, bool $switchedOff): string
{
    if ($switchedOff) {
        return 'neutral_page';
    }
    if ($found['result'] === 'not_found' && (string) $row['lastSyncError'] !== 'code_not_kept') {
        return 'no_link';
    }
    if ($found['lookup'] !== [] && $found['lookup']['ok'] === true && isset($found['lookup']['data']['isActive']) && $found['lookup']['data']['isActive'] === false) {
        return 'switched_off';
    }

    return 'not_done';
}

/**
 * 🗑️ "Mark as not made": the code becomes "failed" - it never worked, it
 *    stops counting against its member's limit, it is never printed and no
 *    step tries it again. Safe if the link exists after all:
 *      - a fresh look-up that proves the link CueRCode's (its exact code and
 *        QR id, now or by an earlier answer): it is first pointed at the
 *        neutral /unavailable/ page, and only a confirmed change lets the
 *        code be marked (otherwise nothing changes here);
 *      - a link NOT proved CueRCode's (or none found): NOTHING is sent to
 *        Go2My.Link - it may be somebody else's - and the admin is told what
 *        to check on the Go2My.Link dashboard by hand;
 *      - no answer from Go2My.Link: allowed only when the link was never
 *        proved CueRCode's (there is nothing CueRCode may change anyway);
 *        a proved one waits until it can be pointed at the neutral page.
 *    The short code stays reserved here, so no later code can reuse it.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin   From requireGlobalAdminPage()
 * @param string               $reason  Why (kept in the admin change log)
 * @param array<string, mixed> $options 'takenDownByHand' (#212 L6: the admin ticked that they switched a
 *                                      suspended code's link off on Go2My.Link themselves) and 'go2mylink' (tests)
 * @return array{ok: bool, outcome: string, message: string}
 *         outcome: not_made | takedown_not_done (#212 L6) | refused | not_held | busy | failed
 */
function dynamicQrHeldMarkNotMade(int $redirectId, array $admin, string $reason, #[\SensitiveParameter] array $options = []): array
{
    $handNote  = '';
    $suspended = false;
    $outcome = dynamicQrHeldRun($redirectId, $admin, $reason, static function (array $row) use ($admin, $reason, $options, &$handNote, &$suspended): array {
        $redirectId = (int) $row['redirectID'];
        $shortCode  = (string) $row['shortCode'];
        $go2Options = dynamicQrGo2Options($options);
        $suspended  = dynamicQrRowIsSuspended($row);

        $found = dynamicQrHeldLookUp($row, $go2Options);
        dynamicQrHeldNoteResult($redirectId, $found['result']);

        $switchedOff = false;
        if ($found['lookup'] !== [] && $found['lookup']['ok'] === true && $found['oursByQrId']) {
            // 🔒 Proved CueRCode's: point it at the neutral page FIRST.
            $target = dynamicQrUnavailablePageUrl((string) humanCheckText(humanCheckSiteConfig('site_url', '')), $shortCode);
            if ($target === '') {
                return ['ok' => false, 'outcome' => 'failed', 'message' => 'The website address (site_url) is not an https address, so the link on Go2My.Link cannot be pointed at the neutral page. Nothing was changed.'];
            }
            $change    = go2mylinkUpdateDestination($shortCode, $target, $go2Options);
            $confirmed = ($change['ok'] === true && $change['data']['destinationUrl'] === go2mylinkEncodeDestination($target));
            if (!$confirmed && ($change['ok'] === true || $change['outcomeUnknown'] === true)) {
                $again     = go2mylinkLookupLink($shortCode, $go2Options);
                $confirmed = ($again['ok'] === true && $again['data']['destinationUrl'] === go2mylinkEncodeDestination($target));
            }
            if (!$confirmed) {
                return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not marked: this link IS CueRCode\'s, and Go2My.Link did not confirm pointing it at the neutral page (' . (string) $change['reason'] . '), so it may still send people to the destination. Nothing was changed here; please try again later.'];
            }
            $switchedOff = true;
        } elseif (($found['lookup'] === [] || $found['lookup']['ok'] !== true) && $found['result'] !== 'not_found' && dynamicQrRemoteLinkIsOurs($row)) {
            // 🔒 Proved ours earlier, and Go2My.Link cannot answer now.
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not marked: this link was proved CueRCode\'s earlier, and Go2My.Link could not be asked just now (' . $found['result'] . '), so it cannot be pointed at the neutral page first. Nothing was changed; please try again later.'];
        } else {
            // 🤐 Not proved ours (or nothing found): nothing is sent.
            $handNote = dynamicQrHeldLinkNote($row);
        }

        // 🚫 #212 L6: a SUSPENDED code's takedown must be really done before
        //    the code is marked (marking it "not made" also records its
        //    takedown as done): pointed at the neutral page just now, no
        //    link under its short code at all (unless Go2My.Link made it
        //    under another code), its link switched off there - or the admin
        //    ticks that they switched it off or deleted it by hand.
        $takedown = null;
        if ($suspended) {
            $takedown = dynamicQrHeldTakedownState($row, $found, $switchedOff);
            if ($takedown === 'not_done') {
                $byHand = (isset($options['takenDownByHand']) && $options['takenDownByHand'] === true);
                if (!$byHand) {
                    return ['ok' => false, 'outcome' => 'takedown_not_done', 'message' => 'Not marked: this code is suspended, and the link under its short code on Go2My.Link is not proved CueRCode\'s, so CueRCode cannot take it down there, and it may still send people to the harmful destination. Switch that link off (or delete it) on the Go2My.Link dashboard (QR id ' . (string) $row['redirectUUID'] . '), then mark the code as not made again and tick that you have done so. Nothing was changed.'];
                }
                $takedown = 'by_hand';
            }
        }

        // 💾 Here, with its audit row, in one transaction.
        getDB()->begin_transaction();
        try {
            $update = dbQuery(
                "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'failed', `lastSyncError` = ?, `updatedAt` = NOW() WHERE `redirectID` = ? AND `syncState` = 'unconfirmed'",
                'si',
                [CUERCODE_HELD_MARKED_NOT_MADE, $redirectId]
            );
            $changed = ($update->affected_rows === 1);
            $update->close();
            $audited = false;
            if ($changed) {
                $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'dynamic_code.held_not_made', 'dynamic_code', (string) $row['redirectUUID'], 'success', [
                    'syncState'           => ['old' => 'unconfirmed', 'new' => 'failed'],
                    'lastSyncError'       => ['old' => $row['lastSyncError'], 'new' => CUERCODE_HELD_MARKED_NOT_MADE],
                    'pointedAtNeutralPage' => ['old' => null, 'new' => $switchedOff],
                    'lookUp'              => ['old' => null, 'new' => $found['result']],
                    // 🚫 #212 L6: how a suspended code's takedown was done (null when not suspended).
                    'takedown'            => ['old' => null, 'new' => $takedown],
                ], trim($reason)));
            }
            if (!$changed || !$audited) {
                adminRollbackQuietly(getDB());
                return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not marked: it could not be recorded in the admin change log. The code stays held.'];
            }
            getDB()->commit();
        } catch (\Throwable $e) {
            adminRollbackQuietly(getDB());
            throw $e;
        }

        // 🧹 A code never made keeps no style (#195 M2) and waits for no check.
        dynamicQrForgetStyleOfFailedCode($redirectId);
        if (!function_exists('linkCheckCancelWaiting')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        linkCheckCancelWaiting('code', $redirectId, 'not_made');

        $message = 'Marked as not made: it no longer counts against its member\'s limit and is never printed.';
        if ($takedown === 'by_hand') {
            $message .= ' Its takedown is recorded as done by you on the Go2My.Link dashboard.';
        }
        if ($switchedOff) {
            $message .= ' Its link on Go2My.Link was CueRCode\'s, and now points at the neutral page.';
        } elseif ($handNote !== '') {
            $message .= ' ' . $handNote;
        }

        return ['ok' => true, 'outcome' => 'not_made', 'message' => $message];
    });

    if ($outcome['ok'] === true) {
        $fresh = fetchRedirectRowById($redirectId);
        if (function_exists('logActivity')) {
            logActivity('dynamic_code_held_not_made', 'A held dynamic code was marked as not made by a Global Admin (#209)', 'redirect', $redirectId, ['by' => (string) $admin['email']]);
        }
        // ✉️ The member, in plain words (a suspended code's owner was told
        //    about the suspension already; a deleted account gets nothing).
        if ($fresh !== null && !$suspended) {
            dynamicQrQueueNotice(dynamicQrAccountEmail(dynamicQrOwnerOf($fresh)), 'Your CueRCode dynamic QR code could not be finished', [
                'We could not finish making your dynamic QR code for ' . dynamicQrDefangUrl((string) $fresh['destinationURL']) . '. It was never given an address you could print, so nothing you have printed is affected.',
                'It no longer counts towards your limit, and you can make a new one on My dynamic codes.',
            ], [], dynamicQrSitePage('/account/dynamic-codes/'), 'Open My dynamic codes');
        }
    }

    return $outcome;
}
