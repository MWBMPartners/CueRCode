<?php
/**
 * ==============================================================================
 * 🔑 CueRCode - Every API key, for Global Admins (#236)
 * ==============================================================================
 *
 * Path: _functions/fn_admin_api_keys.php
 *
 * What /admin/api-keys/ and the admin home page need:
 *   - adminApiKeysCounts() - how many keys work, and how many end soon;
 *   - adminApiKeysPage()   - one page of the list, with when and why each key
 *     ends or ended. It uses the same rule as the API itself
 *     (fn_api_key_expiry.php), so the two cannot disagree;
 *   - adminApiKeyEnd()     - end one key, with a reason and a change-log row.
 *
 * A whole key is never shown: the site does not have it (only a fingerprint),
 * and the fingerprint is never read here.
 *
 * Everything needs database upgrade 0060. Until then the screen says so.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236, stage 4 of the app accounts and keys plan)
 * @see         public_html/admin/api-keys/index.php
 * @see         docs/decisions/0078, 0107, 0119, 0120
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilename = '';
}
if (basename($scriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_keys.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_auth.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';

/** @var int "Ends soon" on the admin screens: within this many days. */
const CUERCODE_ADMIN_API_KEYS_SOON_DAYS = 30;

/** @var int Keys on one page of the list. */
const CUERCODE_ADMIN_API_KEYS_PER_PAGE = 25;

/** @var string Why a key stopped, when a Global Admin ended it (endedReason). */
const CUERCODE_ADMIN_API_KEY_END_REASON = 'ended_by_admin';

// ==============================================================================
// 🧠 PURE: the views and the words
// ==============================================================================

/**
 * 🔎 The views of the list: name in the address => words. PURE.
 *
 * @return array<string, string>
 */
function adminApiKeysViews(): array
{
    return [
        'all'     => 'All',
        'working' => 'Working',
        'ending'  => 'Ends within ' . CUERCODE_ADMIN_API_KEYS_SOON_DAYS . ' days',
        'ended'   => 'Ended by itself',
        'off'     => 'Switched off',
        'tried'   => 'Tried after it stopped',
    ];
}

/**
 * ❓ Why a key ended, or will, in words. PURE.
 *
 * @param string|null $reason  tblAPIKeys.endedReason or apiKeyEndCauseSql()
 * @param bool        $already Has it ended?
 * @return string
 */
function adminApiKeyReasonWords(?string $reason, bool $already): string
{
    $words = [
        'unused'         => 'not used for a long time',
        'end_date'       => 'its fixed end date passed',
        'overlap_ended'  => 'it was replaced, and the old secret\'s last days are over',
        'replaced'       => 'it was replaced and stopped at once',
        'revoked'        => 'the account holder revoked it',
        'access_reset'   => 'the account\'s password was reset',
        'account_erased' => 'the account was deleted',
        CUERCODE_ADMIN_API_KEY_END_REASON => 'a Global Admin ended it',
    ];
    if (!$already) {
        $words = [
            'unused'        => 'unless it is used before then',
            'end_date'      => 'its fixed end date',
            'overlap_ended' => 'the old secret of a replaced key',
        ];
    }
    if ($reason !== null && isset($words[$reason])) {
        return $words[$reason];
    }

    return 'the reason was not recorded';
}

/**
 * ✍️ Check the reason an admin typed. PURE.
 *
 * @param string $reason
 * @return array{ok: bool, reason: string, error: string}
 */
function adminApiKeyReasonCheck(string $reason): array
{
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return ['ok' => false, 'reason' => '', 'error' => 'Write a short reason on one line (up to 500 characters). It is kept in the admin change log.'];
    }

    return ['ok' => true, 'reason' => $reason, 'error' => ''];
}

/**
 * 🧠 The condition for one view of the list. PURE: it holds no text from
 *    outside. The names k (the key), r (the key that replaced it) and u (its
 *    account) are the ones adminApiKeysPage() uses.
 *
 * @param string $view   A key of adminApiKeysViews()
 * @param int    $months apiKeyUnusedMonths()
 * @return string An SQL condition
 */
function adminApiKeysViewSql(string $view, int $months): string
{
    $hasEnded = apiKeyHasEndedSql('k', $months);
    // ✅ The same rule as apiKeyRowState().
    $works    = '(`k`.`isActive` = 1 AND NOT ' . $hasEnded . ' AND (`k`.`replacedByKeyID` IS NULL OR COALESCE(`r`.`isActive`, 0) = 1) '
        . "AND (`k`.`userID` IS NULL OR COALESCE(`u`.`status`, '') = 'active'))";
    $switched = '(`k`.`expiredAt` IS NULL AND (`k`.`isActive` <> 1 OR (`k`.`replacedByKeyID` IS NOT NULL AND COALESCE(`r`.`isActive`, 0) <> 1)))';

    if ($view === 'working') {
        return $works;
    }
    if ($view === 'ending') {
        // 🔄 Not the old secret of a replaced key: that one is meant to end.
        return $works . ' AND `k`.`replacedByKeyID` IS NULL AND ' . apiKeyEndSql('k', $months)
            . ' <= DATE_ADD(NOW(), INTERVAL ' . CUERCODE_ADMIN_API_KEYS_SOON_DAYS . ' DAY)';
    }
    if ($view === 'ended') {
        return '(NOT ' . $switched . ' AND ' . $hasEnded . ')';
    }
    if ($view === 'off') {
        return $switched;
    }
    if ($view === 'tried') {
        return '(`k`.`lastRefusedAt` IS NOT NULL AND NOT ' . $works . ')';
    }

    return '1 = 1';
}

// ==============================================================================
// 👀 REQUEST: reading
// ==============================================================================

/** @var string The tables behind every question here. */
const CUERCODE_ADMIN_API_KEYS_FROM = ' FROM `tblAPIKeys` AS `k` '
    . 'LEFT JOIN `tblAPIKeys` AS `r` ON `r`.`apiKeyID` = `k`.`replacedByKeyID` '
    . 'LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `k`.`userID` ';

/**
 * 🔢 How many keys work now, and how many of them end soon.
 *
 * @return array{working: int, ending: int}|null Null when it could not be counted
 */
function adminApiKeysCounts(): ?array
{
    $counts = [];
    try {
        foreach (['working', 'ending'] as $view) {
            $stmt = dbQuery('SELECT COUNT(*) AS `total`' . CUERCODE_ADMIN_API_KEYS_FROM . 'WHERE ' . adminApiKeysViewSql($view, apiKeyUnusedMonths()), '', []);
            $row  = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $counts[$view] = (int) $row['total'];
        }
    } catch (\Throwable $e) {
        return null;
    }

    return ['working' => $counts['working'], 'ending' => $counts['ending']];
}

/**
 * 📋 One page of the list.
 *
 * Each key: number, prefix, name, account (userID, email, accountStatus),
 * permissions, limits, state (apiKeyRowState(): ok, off, expired or account),
 * endsAt with endReason, hasEnded, canEnd (may it still be ended?) and calls. endsAt is the end to come for a key that
 * works, else the day it stopped (null when not known).
 *
 * @param string   $view   A key of adminApiKeysViews()
 * @param int|null $userID Only this account's keys
 * @param int      $page   From 1
 * @param int|null $keyID  Only this key
 * @return array{keys: array<int, array<string, mixed>>, total: int, page: int, pages: int}|null
 *         Null when it could not be read
 */
function adminApiKeysPage(string $view, ?int $userID = null, int $page = 1, ?int $keyID = null): ?array
{
    $months = apiKeyUnusedMonths();
    $where  = 'WHERE ' . adminApiKeysViewSql($view, $months);
    $types  = '';
    $values = [];
    if ($userID !== null) {
        $where   .= ' AND `k`.`userID` = ?';
        $types   .= 'i';
        $values[] = $userID;
    }
    if ($keyID !== null) {
        $where   .= ' AND `k`.`apiKeyID` = ?';
        $types   .= 'i';
        $values[] = $keyID;
    }

    $order = '`k`.`apiKeyID` DESC';
    if ($view === 'ending') {
        $order = '`endsAt`, `k`.`apiKeyID`';
    } elseif ($view === 'ended') {
        $order = '`endsAt` DESC, `k`.`apiKeyID` DESC';
    } elseif ($view === 'off') {
        $order = '`k`.`deactivatedAt` DESC, `k`.`apiKeyID` DESC';
    } elseif ($view === 'tried') {
        $order = '`k`.`lastRefusedAt` DESC, `k`.`apiKeyID` DESC';
    }

    try {
        $stmt  = dbQuery('SELECT COUNT(*) AS `total`' . CUERCODE_ADMIN_API_KEYS_FROM . $where, $types, $values);
        $total = (int) $stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();

        $pages = max(1, (int) ceil($total / CUERCODE_ADMIN_API_KEYS_PER_PAGE));
        $page  = min(max(1, $page), $pages);

        $stmt = dbQuery(
            'SELECT `k`.`apiKeyID`, `k`.`apiKeyPrefix`, `k`.`apiKeyName`, `k`.`userID`, `k`.`permissions`, `k`.`rateLimitPerMin`, `k`.`rateLimitPerDay`, '
            . '`k`.`isActive`, `k`.`lastUsedAt`, `k`.`requestCount`, `k`.`createdAt`, `k`.`expiredAt`, `k`.`deactivatedAt`, `k`.`endedReason`, '
            . '`k`.`replacedByKeyID`, `k`.`lastRefusedAt`, `k`.`expiryReminderAt`, `r`.`isActive` AS `survivorActive`, '
            . '`u`.`email`, `u`.`status` AS `accountStatus`, '
            . apiKeyHasEndedSql('k', $months) . ' AS `isExpired`, ' . apiKeyEndCauseSql('k', $months) . ' AS `endCause`, ' . apiKeyEndSql('k', $months) . ' AS `endsAt`'
            . CUERCODE_ADMIN_API_KEYS_FROM . $where . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?',
            $types . 'ii',
            array_merge($values, [CUERCODE_ADMIN_API_KEYS_PER_PAGE, ($page - 1) * CUERCODE_ADMIN_API_KEYS_PER_PAGE])
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $calls = apiKeyCallsLastDay(array_map('intval', array_column($rows, 'apiKeyID')));
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The list of API keys could not be read', get_class($e));
        }
        return null;
    }

    $keys = [];
    foreach ($rows as $row) {
        // 🚦 The very rule the API uses.
        $state     = apiKeyRowState($row);
        $endsAt    = $row['endsAt'];
        $endReason = $row['endCause'];
        if ($state === 'off') {
            $endsAt    = $row['deactivatedAt'];
            $endReason = $row['endedReason'];
        }

        // ⏱️ The limits as they apply to the account now, as on the account page.
        $perMinute = (int) $row['rateLimitPerMin'];
        $perDay    = (int) $row['rateLimitPerDay'];
        $owner     = null;
        if ($row['userID'] !== null) {
            $owner = (int) $row['userID'];
            [$perMinute, $perDay] = apiKeyRateLimitsNow($owner, $perMinute, $perDay);
        }

        $scopes = [];
        $stored = json_decode((string) $row['permissions'], true);
        if (is_array($stored)) {
            foreach ($stored as $scope) {
                if (is_string($scope)) {
                    $scopes[] = $scope;
                }
            }
        }

        // 📊 An old secret's calls count with the key that took over.
        $replacedBy = null;
        $lastDay    = $calls[(int) $row['apiKeyID']];
        if ($row['replacedByKeyID'] !== null) {
            $replacedBy = (int) $row['replacedByKeyID'];
            $lastDay    = null;
        }

        $keys[] = [
            'id'            => (int) $row['apiKeyID'],
            'prefix'        => (string) $row['apiKeyPrefix'],
            'name'          => (string) $row['apiKeyName'],
            'userID'        => $owner,
            'email'         => $row['email'],
            'accountStatus' => $row['accountStatus'],
            'scopes'        => $scopes,
            'perMinute'     => $perMinute,
            'perDay'        => $perDay,
            'state'         => $state,
            'hasEnded'      => ((int) $row['isExpired'] !== 0),
            'canEnd'        => ((int) $row['isActive'] === 1 && (int) $row['isExpired'] === 0),
            'endsAt'        => $endsAt,
            'endReason'     => $endReason,
            'replacedBy'    => $replacedBy,
            'createdAt'     => (string) $row['createdAt'],
            'lastUsedAt'    => $row['lastUsedAt'],
            'lastRefusedAt' => $row['lastRefusedAt'],
            'remindedAt'    => $row['expiryReminderAt'],
            'calls'         => (int) $row['requestCount'],
            'callsLastDay'  => $lastDay,
        ];
    }

    return ['keys' => $keys, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

// ==============================================================================
// 🛑 REQUEST: ending a key
// ==============================================================================

/**
 * 🚦 May this copy of the site end a key of this account? '' = yes, otherwise
 *    the plain reason. Keys are shared, so on a test site only a test account's
 *    keys can be ended (decision 0078).
 *
 * @param int|null $ownerID
 * @return string
 */
function adminApiKeyEndRefusal(?int $ownerID): string
{
    $copy = siteCopyValuesCopy();
    if (!siteCopyIsKnown($copy)) {
        return siteCopySaveRefusal($copy);
    }

    return siteCopyMemberActionRefusal($copy, $ownerID);
}

/**
 * 🛑 End one key for good: it stops working at once, and so does an old secret
 *    of it. The row is kept, with the date and "ended_by_admin" (0120). The
 *    reason goes in the admin change log, in the same transaction.
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param int                  $keyID
 * @param string               $reason As typed
 * @return array{ok: bool, message: string}
 */
function adminApiKeyEnd(array $admin, int $keyID, string $reason): array
{
    $checked = adminApiKeyReasonCheck($reason);
    if (!$checked['ok']) {
        return ['ok' => false, 'message' => $checked['error']];
    }

    // 🛡️ Checked HERE too, not only by the page: a working Global Admin, read
    //    fresh from the database.
    $adminUserID = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserID = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserID], adminLoadAccessRow($adminUserID)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can end an API key, so nothing was changed.'];
    }
    if (apiKeyExpiryReady() !== true || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be done yet.'];
    }

    $failed = ['ok' => false, 'message' => 'The key was not ended. Nothing was changed. Please try again.'];
    try {
        // 👤 Whose key is it? A key never changes account.
        $stmt = dbQuery('SELECT `userID` FROM `tblAPIKeys` WHERE `apiKeyID` = ? LIMIT 1', 'i', [$keyID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return $failed;
    }
    if (!is_array($row)) {
        return ['ok' => false, 'message' => 'That API key was not found, so nothing was changed.'];
    }
    $ownerID = null;
    if ($row['userID'] !== null) {
        $ownerID = (int) $row['userID'];
    }
    $copyRefusal = adminApiKeyEndRefusal($ownerID);
    if ($copyRefusal !== '') {
        return ['ok' => false, 'message' => $copyRefusal];
    }

    // 📌 Asked before the transaction. The date and reason are the record.
    $offPieces = recordKeyOffSql(CUERCODE_ADMIN_API_KEY_END_REASON);
    $months    = apiKeyUnusedMonths();
    $db        = null;
    try {
        $db = getDB();
        $db->begin_transaction();

        // 🔒 The account first, then its keys, as when a key is replaced: an old
        //    secret made at this very moment cannot be missed.
        if ($ownerID !== null) {
            $stmt = dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$ownerID]);
            $stmt->get_result();
            $stmt->close();
        }
        $stmt = dbQuery(
            'SELECT `isActive`, ' . apiKeyHasEndedSql('', $months) . ' AS `hasEnded` FROM `tblAPIKeys` WHERE `apiKeyID` = ? FOR UPDATE',
            'i',
            [$keyID]
        );
        $key = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($key) || (int) $key['isActive'] !== 1 || (int) $key['hasEnded'] !== 0) {
            $db->rollback();
            return ['ok' => false, 'message' => 'That key had already stopped working, so nothing was changed.'];
        }

        $stmt = dbQuery(
            'UPDATE `tblAPIKeys` SET ' . $offPieces . '`isActive` = 0 WHERE `isActive` = 1 AND (`apiKeyID` = ? OR `replacedByKeyID` = ?)',
            'ii',
            [$keyID, $keyID]
        );
        $stopped = (int) $stmt->affected_rows;
        $stmt->close();
        if ($stopped < 1) {
            throw new \RuntimeException('The key was not changed.');
        }

        $audited = adminAuditWrite(adminAuditEntryForAdmin(
            $admin,
            'apikeys.end',
            'api_key',
            (string) $keyID,
            'success',
            ['isActive' => ['old' => 1, 'new' => 0], 'keysStopped' => ['old' => 0, 'new' => $stopped]],
            $checked['reason']
        ));
        if (!$audited) {
            adminRollbackQuietly($db);
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was changed.'];
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db instanceof \mysqli) {
            adminRollbackQuietly($db);
        }
        if (function_exists('logError')) {
            logError('error', 'An API key could not be ended by an admin', 'Key ID: ' . $keyID . ' | ' . get_class($e));
        }
        return $failed;
    }

    $message = 'API key number ' . $keyID . ' has been ended. It no longer works.';
    if ($stopped > 1) {
        $message .= ' An old secret of it that still worked has stopped too.';
    }

    return ['ok' => true, 'message' => $message];
}
