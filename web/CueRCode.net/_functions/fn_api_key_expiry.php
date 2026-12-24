<?php
/**
 * ==============================================================================
 * ⏳ CueRCode - When an API key ends (decisions 0107 and 0119, #236)
 * ==============================================================================
 *
 * Path: _functions/fn_api_key_expiry.php
 *
 * THE RULE, in one place (plain English). A key ends at the earlier of:
 *   1. its fixed end (expiresAt), if it has one; and
 *   2. the end of the time it may go unused (unusedExpiresAt): 12 months after
 *      it was last used, made or replaced, whichever is latest. A Global Admin
 *      can change the number of months. Every use moves the date forward.
 * The OLD secret of a replaced key ends only at its fixed end (7 days after
 * the replacement, also a setting); using it moves nothing.
 *
 * The date is STORED with the key (0119). When it has passed, the key is
 * refused at once, and marked: isActive 0, expiredAt, deactivatedAt and the
 * reason. A marked key is never unmarked, whatever a setting says later. The
 * row is never deleted (0120).
 *
 * Every place that asks "does this key work?" uses apiKeyLookup() and
 * apiKeyRowState(): the API (fn_api_auth.php) and the test sites' gate
 * (fn_site_copy_accounts.php). Lists and counts use apiKeyEndSql(). So they
 * cannot disagree.
 *
 * BEFORE UPGRADE 0060 everything works as it did: only a fixed end counts.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236, stage 3 of the app accounts and keys plan)
 * @see         _includes/sql/migrations/0060_api_key_expiry.php
 * @see         fn_api_keys.php - making, replacing and switching off keys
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

// ==============================================================================
// ⚙️ The two settings (Global Admin, live site only: keys are shared)
// ==============================================================================

/** @var string Months a key may go unused before it ends. */
const CUERCODE_SETTING_API_KEY_UNUSED_MONTHS = 'api_key_unused_months';

/** @var int ...unless a Global Admin has chosen another number (decision 0107). */
const CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT = 12;

/** @var int The fewest and most that may be chosen. */
const CUERCODE_API_KEY_UNUSED_MONTHS_MIN = 1;
const CUERCODE_API_KEY_UNUSED_MONTHS_MAX = 120;

/** @var string Days the old secret of a replaced key goes on working (0 = none). */
const CUERCODE_SETTING_API_KEY_OVERLAP_DAYS = 'api_key_overlap_days';

/** @var int ...unless a Global Admin has chosen another number (decision 0107). */
const CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT = 7;

/** @var int The most that may be chosen. */
const CUERCODE_API_KEY_OVERLAP_DAYS_MAX = 30;

/**
 * 🔢 One stored number, or null when it makes no sense. PURE.
 *
 * @param mixed $stored
 * @param int   $min
 * @param int   $max
 * @return int|null
 */
function apiKeySettingNumber(mixed $stored, int $min, int $max): ?int
{
    $number = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if (is_int($number)) {
        return $number;
    }

    return null;
}

/**
 * ⏳ Months a key may go unused, as it applies now. The default when nothing
 *    sensible is stored or it cannot be read.
 *
 * @return int
 */
function apiKeyUnusedMonths(): int
{
    $months = null;
    if (function_exists('getConfig')) {
        $months = apiKeySettingNumber(
            getConfig(CUERCODE_SETTING_API_KEY_UNUSED_MONTHS, CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT),
            CUERCODE_API_KEY_UNUSED_MONTHS_MIN,
            CUERCODE_API_KEY_UNUSED_MONTHS_MAX
        );
    }
    if ($months === null) {
        return CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT;
    }

    return $months;
}

/**
 * 🔄 Days the old secret of a replaced key goes on working. 0 = it stops at
 *    once.
 *
 * @return int
 */
function apiKeyOverlapDays(): int
{
    $days = null;
    if (function_exists('getConfig')) {
        $days = apiKeySettingNumber(
            getConfig(CUERCODE_SETTING_API_KEY_OVERLAP_DAYS, CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT),
            0,
            CUERCODE_API_KEY_OVERLAP_DAYS_MAX
        );
    }
    if ($days === null) {
        return CUERCODE_API_KEY_OVERLAP_DAYS_DEFAULT;
    }

    return $days;
}

/**
 * 📖 The months, read straight from the database for the steps that MARK keys
 *    as ended for good. getConfig() answers a failed read with its default;
 *    here "cannot tell" must not become "12 months".
 *
 * @return int|null Null when it cannot be told or makes no sense (mark nothing)
 */
function apiKeyUnusedMonthsStrict(): ?int
{
    if (!function_exists('dbQuery')) {
        return null;
    }
    try {
        $stmt = dbQuery('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? LIMIT 1', 's', [CUERCODE_SETTING_API_KEY_UNUSED_MONTHS]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return CUERCODE_API_KEY_UNUSED_MONTHS_DEFAULT;
    }

    return apiKeySettingNumber($row['settingValue'], CUERCODE_API_KEY_UNUSED_MONTHS_MIN, CUERCODE_API_KEY_UNUSED_MONTHS_MAX);
}

/**
 * 🧱 Is upgrade 0060 in place? Its last column says so.
 *
 * @return bool|null Null when that could not be asked
 */
function apiKeyExpiryReady(): ?bool
{
    return recordColumnReady('tblAPIKeys', 'lastRefusedAt');
}

// ==============================================================================
// 🧠 The rule, as pieces of SQL (upgrade 0060 only)
// ==============================================================================
// The only thing put into the text is a whole number this file has checked.
// ==============================================================================

/**
 * ⏳ When a key ends if it is not used again: the stored date, or worked out
 *    where none has been stored yet. PURE.
 *
 * @param string $alias  The table's short name in the statement ('' = none)
 * @param int    $months apiKeyUnusedMonths()
 * @return string
 */
function apiKeyUnusedEndSql(string $alias, int $months): string
{
    $at = '';
    if ($alias !== '') {
        $at = '`' . $alias . '`.';
    }

    return 'COALESCE(' . $at . '`unusedExpiresAt`, DATE_ADD(GREATEST(' . $at . '`unusedCountFrom`, COALESCE(' . $at . '`lastUsedAt`, ' . $at . '`unusedCountFrom`)), INTERVAL ' . $months . ' MONTH))';
}

/**
 * ⌛ When a key ends, or ended by itself. See the file header. PURE.
 *
 * @param string $alias
 * @param int    $months
 * @return string
 */
function apiKeyEndSql(string $alias, int $months): string
{
    $at = '';
    if ($alias !== '') {
        $at = '`' . $alias . '`.';
    }
    $unused = apiKeyUnusedEndSql($alias, $months);

    return '(CASE WHEN ' . $at . '`expiredAt` IS NOT NULL THEN ' . $at . '`expiredAt`'
        . ' WHEN ' . $at . '`replacedByKeyID` IS NOT NULL THEN ' . $at . '`expiresAt`'
        . ' ELSE LEAST(' . $unused . ', COALESCE(' . $at . '`expiresAt`, ' . $unused . ')) END)';
}

/**
 * 🚦 Has a key ended by itself (1) or not (0)? A date that cannot be worked out
 *    counts as ended. PURE.
 *
 * @param string $alias
 * @param int    $months
 * @return string
 */
function apiKeyHasEndedSql(string $alias, int $months): string
{
    $at = '';
    if ($alias !== '') {
        $at = '`' . $alias . '`.';
    }

    return '(' . $at . '`expiredAt` IS NOT NULL OR COALESCE(' . apiKeyEndSql($alias, $months) . ' <= NOW(), 1))';
}

/**
 * ❓ Why a key ended by itself, or will: 'unused', 'end_date' or
 *    'overlap_ended'. PURE.
 *
 * @param string $alias
 * @param int    $months
 * @return string
 */
function apiKeyEndCauseSql(string $alias, int $months): string
{
    $at = '';
    if ($alias !== '') {
        $at = '`' . $alias . '`.';
    }

    return '(CASE WHEN ' . $at . '`expiredAt` IS NOT NULL AND ' . $at . '`endedReason` IS NOT NULL THEN ' . $at . '`endedReason`'
        . ' WHEN ' . $at . '`replacedByKeyID` IS NOT NULL THEN \'overlap_ended\''
        . ' WHEN ' . $at . '`expiresAt` <= ' . apiKeyUnusedEndSql($alias, $months) . ' THEN \'end_date\''
        . ' ELSE \'unused\' END)';
}

// ==============================================================================
// 🔎 Looking a key up, and what its row means
// ==============================================================================

/**
 * 🔎 The row of the key with this fingerprint, with everything needed to say
 *    whether it works: apiKeyRowState(). Null when there is none. A database
 *    problem throws.
 *
 * It asks as if upgrade 0060 is in place, and only when the database says a
 * column is unknown asks the way it did before. So a call costs one question,
 * and a fault is never mistaken for "not upgraded", which would let an ended
 * key in.
 *
 * @param string $keyHash hashAPIKey()
 * @return array<string, mixed>|null
 */
function apiKeyLookup(#[\SensitiveParameter] string $keyHash): ?array
{
    $months = apiKeyUnusedMonths();
    // 👤 #229: the owning account's status. LEFT JOIN, so a key with no
    //    account is still found.
    $start  = 'SELECT `k`.`apiKeyID`, `k`.`apiKeyHash`, `k`.`userID`, `k`.`rateLimitPerMin`, `k`.`rateLimitPerDay`, `k`.`isActive`, '
        . '`k`.`permissions`, `k`.`expiresAt`, `u`.`status` AS `accountStatus`, ';
    $from   = ' FROM `tblAPIKeys` AS `k` LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `k`.`userID` ';
    $where  = 'WHERE `k`.`apiKeyHash` = ? LIMIT 1';

    $upgraded = true;
    try {
        // 🕰️ #158: the database (UTC) says whether the key has ended.
        $stmt = dbQuery(
            $start . '`k`.`expiredAt`, `k`.`replacedByKeyID`, `k`.`lastRefusedAt`, `r`.`isActive` AS `survivorActive`, '
            . apiKeyHasEndedSql('k', $months) . ' AS `isExpired`, ' . apiKeyEndCauseSql('k', $months) . ' AS `endCause`'
            . $from . 'LEFT JOIN `tblAPIKeys` AS `r` ON `r`.`apiKeyID` = `k`.`replacedByKeyID` ' . $where,
            's',
            [$keyHash]
        );
    } catch (\mysqli_sql_exception $e) {
        // 🧱 1054 = "Unknown column": upgrade 0060 is not (fully) applied.
        if ($e->getCode() !== 1054) {
            throw $e;
        }
        $upgraded = false;
        $stmt     = dbQuery(
            $start . "(`k`.`expiresAt` IS NOT NULL AND `k`.`expiresAt` <= NOW()) AS `isExpired`, 'end_date' AS `endCause`" . $from . $where,
            's',
            [$keyHash]
        );
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!is_array($row)) {
        return null;
    }
    $row['upgraded'] = $upgraded;

    return $row;
}

/**
 * 🚦 What a row from apiKeyLookup() means. PURE.
 *
 *   'off'     - switched off by somebody, or the key that replaced it is off;
 *   'account' - its account is not active (#229);
 *   'expired' - it ended by itself;
 *   'ok'      - it works.
 *
 * The account comes before 'expired', so a suspended account is told nothing
 * new about its keys. A missing answer never counts as "works".
 *
 * @param array<string, mixed> $row
 * @return string
 */
function apiKeyRowState(array $row): string
{
    // 📌 A field the row does not have never counts as "works".
    $row += ['isActive' => 0, 'survivorActive' => 0, 'accountStatus' => '', 'isExpired' => 1];
    $markedExpired = isset($row['expiredAt']);

    if (!$markedExpired) {
        if ((int) $row['isActive'] !== 1) {
            return 'off';
        }
        // 🔄 An old secret never outlives the key that replaced it.
        if (isset($row['replacedByKeyID']) && (int) $row['survivorActive'] !== 1) {
            return 'off';
        }
    }
    if (isset($row['userID']) && (string) $row['accountStatus'] !== 'active') {
        return 'account';
    }
    if ($markedExpired || !is_numeric($row['isExpired']) || (int) $row['isExpired'] !== 0) {
        return 'expired';
    }

    return 'ok';
}

/**
 * 🗣️ What somebody holding an ended key is told. PURE. Only a person with the
 *    whole key can see it.
 *
 * @param string $cause apiKeyEndCauseSql()
 * @return string
 */
function apiKeyExpiredMessage(string $cause): string
{
    if ($cause === 'overlap_ended') {
        return 'This API key was replaced, and the time its old secret kept working is over. Use the new key.';
    }
    $words = 'This API key has expired, because it was not used for a long time.';
    if ($cause === 'end_date') {
        $words = 'This API key has expired: its end date has passed.';
    }

    return $words . ' It will not work again. The account holder can replace it, or make a new one, on the account page.';
}

// ==============================================================================
// ✍️ Noting use, and marking ended keys
// ==============================================================================

/**
 * ✅ Note that a key was used: the time, one more call, and the date it now ends
 *    if it is not used again. An old secret in its last days is counted, but its
 *    end does not move. A database problem throws.
 *
 * A use never brings the end forward to before the promised last day of an old
 * secret: a month can be shorter than the 30 days an old secret may have, and
 * the old secret stops with the key (apiKeyReplacedKeepEnd()). Nothing later
 * than those 30 days is kept, so a date from a wrong clock does not last.
 *
 * The same statement checks that the key has not been switched off, marked as
 * ended or given another secret since it was looked up. `updatedAt` keeps its
 * value: it says when the key was last CHANGED, and lastUsedAt says when it was
 * used.
 *
 * 🕰️ While the database's clock and PHP's are too far apart, only the call is
 *    counted. A clock that is behind would bring the end of a working key
 *    forward, and the key would end the moment the clock was put right. The
 *    comparison is part of the statement, so a call costs no extra question.
 *
 * @param array<string, mixed> $row From apiKeyLookup()
 * @return void
 */
function apiKeyNoteUse(array $row): void
{
    if (!isset($row['upgraded']) || $row['upgraded'] !== true) {
        $stmt = dbQuery('UPDATE `tblAPIKeys` SET `lastUsedAt` = NOW() WHERE `apiKeyID` = ?', 'i', [(int) $row['apiKeyID']]);
        $stmt->close();
        return;
    }

    // 📌 A comparison that gives no answer (NULL) counts as "they disagree".
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    $phpNow = gmdate('Y-m-d H:i:s');
    $agree  = 'COALESCE(ABS(TIMESTAMPDIFF(SECOND, NOW(), CAST(? AS DATETIME))) <= ' . CUERCODE_CODE_CLOCK_LIMIT . ', 0)';

    $stmt = dbQuery(
        'UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `requestCount` = `requestCount` + 1, '
        . '`lastUsedAt` = CASE WHEN ' . $agree . ' THEN NOW() ELSE `lastUsedAt` END, '
        . '`unusedExpiresAt` = CASE WHEN `replacedByKeyID` IS NULL AND ' . $agree . ' THEN '
        . 'GREATEST(DATE_ADD(NOW(), INTERVAL ? MONTH), LEAST(COALESCE(`unusedExpiresAt`, NOW()), DATE_ADD(NOW(), INTERVAL ' . CUERCODE_API_KEY_OVERLAP_DAYS_MAX . ' DAY))) ELSE `unusedExpiresAt` END '
        . 'WHERE `apiKeyID` = ? AND `apiKeyHash` = ? AND `isActive` = 1 AND `expiredAt` IS NULL',
        'ssiis',
        [$phpNow, $phpNow, apiKeyUnusedMonths(), (int) $row['apiKeyID'], (string) $row['apiKeyHash']]
    );
    $stmt->close();
}

/**
 * 🤝 A key has just been replaced (in the caller's transaction): it must not end
 *    before the last day promised to an old secret of it, because an old secret
 *    never outlives it. That can happen when keys end after 1 month (28 days in
 *    February) and old secrets go on for 30 days. A database problem throws.
 *
 * @param int $keyId The key, which now has the new secret
 * @return void
 */
function apiKeyReplacedKeepEnd(int $keyId): void
{
    $stmt = dbQuery('SELECT MAX(`expiresAt`) AS `lastDay` FROM `tblAPIKeys` WHERE `replacedByKeyID` = ? AND `isActive` = 1 AND `expiredAt` IS NULL', 'i', [$keyId]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || $row['lastDay'] === null) {
        return;
    }

    $stmt = dbQuery(
        'UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `unusedExpiresAt` = ? WHERE `apiKeyID` = ? AND `unusedExpiresAt` < ?',
        'sis',
        [$row['lastDay'], $keyId, $row['lastDay']]
    );
    $stmt->close();
}

/**
 * 🚪 Note that somebody tried a key that no longer works (to the minute, so a
 *    program retrying it does not write on every call). On the live copy, one
 *    that has ended by itself is marked at the same moment. Never throws.
 *
 * @param array<string, mixed> $row   From apiKeyLookup()
 * @param string               $state apiKeyRowState()
 * @return void
 */
function apiKeyNoteRefusedUse(array $row, string $state): void
{
    if (!isset($row['upgraded']) || $row['upgraded'] !== true) {
        return;
    }

    try {
        if ($state === 'expired' && !isset($row['expiredAt']) && apiKeyCopyMarksEnded()) {
            apiKeyMarkEnded((int) $row['apiKeyID']);
        }
        $stmt = dbQuery(
            'UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `lastRefusedAt` = NOW() '
            . 'WHERE `apiKeyID` = ? AND (`lastRefusedAt` IS NULL OR `lastRefusedAt` < DATE_SUB(NOW(), INTERVAL 1 MINUTE))',
            'i',
            [(int) $row['apiKeyID']]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        // 🛡️ The key is refused whatever happens here.
        if (function_exists('logError')) {
            logError('warning', 'A refused API key could not be noted', 'Key ID: ' . (int) $row['apiKeyID'] . ' | ' . get_class($e));
        }
    }
}

/**
 * 🤝 Does this copy of the site mark ended keys? Keys are shared, so only live
 *    does. A test copy refuses them by date all the same.
 *
 * @return bool
 */
function apiKeyCopyMarksEnded(): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';

    return siteCopyRunsSharedJobs(siteCopyValuesCopy());
}

/**
 * 🕰️ Is the database's clock clearly wrong? Marking a key as ended is for good,
 *    so nothing is marked, and no end date worked out again, while it is. A
 *    failed read throws: "cannot tell" is never "they agree".
 *
 * @return bool
 */
function apiKeyClockIsWrong(): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';

    return codeRetentionClockIsWrong(codeRetentionClockGap());
}

/**
 * 🚫 The refusal for making or replacing a key while the clocks disagree, or
 *    cannot be compared; null when it may go ahead. The new end dates would be
 *    worked out from a wrong clock: a key could stop at once, or an old secret
 *    long before the day its owner was told.
 *
 * @return array{success: bool, httpCode: int, errorCode: string, message: string, data: array<string, mixed>}|null
 */
function apiKeyClockRefusal(): ?array
{
    try {
        $wrong = apiKeyClockIsWrong();
    } catch (\Throwable $e) {
        $wrong = true;
    }
    if (!$wrong) {
        return null;
    }

    return [
        'success'   => false,
        'httpCode'  => 503,
        'errorCode' => 'SERVICE_UNAVAILABLE',
        'message'   => 'API keys cannot be made or replaced right now, because the clocks of our servers disagree. Nothing was changed. Please try again later.',
        'data'      => [],
    ];
}

/**
 * ⌛ Mark keys whose end has passed: when, why, and switched off for good. The
 *    date is the day they ended, not today. A database problem throws.
 *
 * @param int|null $onlyKeyId One key (null = every key)
 * @return int|null How many were marked; null when the setting could not be
 *         read or the clocks disagree (nothing is marked then; the keys are
 *         still refused by date, and work again if only the clock was wrong)
 */
function apiKeyMarkEnded(?int $onlyKeyId = null): ?int
{
    // 🕰️ Checked HERE, so that no way in can forget it: a call with a refused
    //    key, the every-minute job and the settings screen all end up here.
    if (apiKeyClockIsWrong()) {
        return null;
    }
    $months = apiKeyUnusedMonthsStrict();
    if ($months === null) {
        return null;
    }
    $end = apiKeyEndSql('', $months);

    if ($onlyKeyId !== null) {
        $ids = [$onlyKeyId];
    } else {
        // 📌 Found first without a lock, so calls going on at the same moment
        //    never wait for a search of the whole table.
        $stmt = dbQuery('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE `isActive` = 1 AND `expiredAt` IS NULL AND ' . $end . ' <= NOW()', '', []);
        $ids  = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'apiKeyID'));
        $stmt->close();
    }

    $marked = 0;
    foreach ($ids as $id) {
        // ⚠️ SET runs from left to right. endedReason, deactivatedAt and the
        //    frozen unusedExpiresAt are written while expiredAt is still empty;
        //    writing them changes nothing the later pieces read.
        $stmt = dbQuery(
            'UPDATE `tblAPIKeys` SET `endedReason` = ' . apiKeyEndCauseSql('', $months) . ', `deactivatedAt` = ' . $end . ', '
            . '`unusedExpiresAt` = CASE WHEN `replacedByKeyID` IS NULL THEN ' . apiKeyUnusedEndSql('', $months) . ' ELSE `unusedExpiresAt` END, '
            . '`expiredAt` = ' . $end . ', `isActive` = 0 '
            . 'WHERE `apiKeyID` = ? AND `isActive` = 1 AND `expiredAt` IS NULL AND ' . $end . ' <= NOW()',
            'i',
            [$id]
        );
        $marked += max(0, (int) $stmt->affected_rows);
        $stmt->close();
    }

    return $marked;
}

/**
 * 🗓️ Store the end date of keys that have none yet: those from before upgrade
 *    0060, and any made by an older copy of the program. A database problem
 *    throws.
 *
 * @return int|null How many; null when the setting could not be read
 */
function apiKeyStoreMissingEnds(): ?int
{
    $months = apiKeyUnusedMonthsStrict();
    if ($months === null) {
        return null;
    }
    $missing = '`isActive` = 1 AND `expiredAt` IS NULL AND `replacedByKeyID` IS NULL AND `unusedExpiresAt` IS NULL';

    $stmt = dbQuery('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE ' . $missing, '', []);
    $ids  = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'apiKeyID'));
    $stmt->close();

    $stored = 0;
    foreach ($ids as $id) {
        $stmt = dbQuery(
            'UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `unusedExpiresAt` = ' . apiKeyUnusedEndSql('', $months) . ' WHERE `apiKeyID` = ? AND ' . $missing,
            'i',
            [$id]
        );
        $stored += max(0, (int) $stmt->affected_rows);
        $stmt->close();
    }

    return $stored;
}

/**
 * ⏱️ The every-minute step (live copy only): store missing end dates, then mark
 *    what has ended. Deletes nothing.
 *
 * @return array{ok: bool, skipped: string, stored: int, marked: int} skipped:
 *         '', 'not_live', 'upgrade' (0060 waits), 'clock' or 'setting'
 */
function apiKeyExpiryRun(): array
{
    $result = ['ok' => true, 'skipped' => '', 'stored' => 0, 'marked' => 0];
    if (!apiKeyCopyMarksEnded()) {
        $result['skipped'] = 'not_live';
        return $result;
    }
    $ready = apiKeyExpiryReady();
    if ($ready !== true) {
        $result['ok']      = ($ready === false);
        $result['skipped'] = 'upgrade';
        return $result;
    }

    try {
        // 🕰️ apiKeyMarkEnded() checks this too; asked here to say why, and so
        //    that no missing end date is stored from a wrong clock.
        if (apiKeyClockIsWrong()) {
            $result['skipped'] = 'clock';
            return $result;
        }
        $stored = apiKeyStoreMissingEnds();
        $marked = apiKeyMarkEnded();
        if ($stored === null || $marked === null) {
            $result['skipped'] = 'setting';
            return $result;
        }
        $result['stored'] = $stored;
        $result['marked'] = $marked;
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Marking ended API keys stopped part-way', get_class($e));
        }
    }

    return $result;
}

// ==============================================================================
// ⚙️ When a Global Admin changes the number of months
// ==============================================================================

/**
 * 🚫 Why the number of months cannot be changed now, in words ('' = it can).
 *    Saving it works out every key's end date again and marks what has ended,
 *    so it waits until the clocks agree.
 *
 * @return string
 */
function apiKeyMonthsChangeRefusal(): string
{
    if (apiKeyExpiryReady() !== true) {
        // 🧱 Nothing is stored or marked before upgrade 0060.
        return '';
    }
    try {
        $wrong = apiKeyClockIsWrong();
    } catch (\Throwable $e) {
        $wrong = true;
    }
    if ($wrong) {
        return 'This cannot be changed now: the database\'s clock and the web server\'s clock disagree by more than an hour, or could not be compared. Saving could end working keys for good. Ask the hosting company to correct the clock, then try again.';
    }

    return '';
}

/**
 * 🔢 How many working keys would end at once with this number of months.
 *
 * @param int $months
 * @return int|null Null when it could not be counted
 */
function apiKeyCountEndingAt(int $months): ?int
{
    if ($months < CUERCODE_API_KEY_UNUSED_MONTHS_MIN || $months > CUERCODE_API_KEY_UNUSED_MONTHS_MAX || apiKeyExpiryReady() !== true) {
        return null;
    }
    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `ending` FROM `tblAPIKeys` WHERE `isActive` = 1 AND `replacedByKeyID` IS NULL '
            . 'AND NOT ' . apiKeyHasEndedSql('', apiKeyUnusedMonths()) . ' '
            . 'AND DATE_ADD(GREATEST(`unusedCountFrom`, COALESCE(`lastUsedAt`, `unusedCountFrom`)), INTERVAL ? MONTH) <= NOW() '
            // 🤝 One with an old secret still in its promised days goes on
            //    until the last of them (apiKeyRestateEnds()).
            . 'AND `apiKeyID` NOT IN (SELECT `replacedByKeyID` FROM `tblAPIKeys` WHERE `replacedByKeyID` IS NOT NULL AND `isActive` = 1 AND `expiredAt` IS NULL AND `expiresAt` > NOW())',
            'i',
            [$months]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return (int) $row['ending'];
}

/**
 * 🗓️ The number of months has just been saved (in the caller's transaction):
 *    store every working key's new end date. One that has been unused for
 *    longer than a shorter time ends now, and is dated now: it worked until
 *    this moment. A key that had already ended stays ended, marked or not (one
 *    is not marked while a clock is wrong or the stored number makes no sense):
 *    a date that has passed is never moved. A key that was replaced goes on at
 *    least until the last day promised to its old secret, which stops with it
 *    (the rule of apiKeyReplacedKeepEnd()). A database problem throws.
 *
 * @return bool False when it could not be done (the save is then refused)
 */
function apiKeyRestateEnds(): bool
{
    $ready = apiKeyExpiryReady();
    if ($ready !== true) {
        return ($ready === false);
    }
    $months = apiKeyUnusedMonthsStrict();
    if ($months === null || apiKeyClockIsWrong()) {
        return false;
    }

    $stmt = dbQuery(
        'UPDATE `tblAPIKeys` AS `k` LEFT JOIN ('
        . 'SELECT `replacedByKeyID` AS `keyID`, MAX(`expiresAt`) AS `lastDay` FROM `tblAPIKeys` '
        . 'WHERE `replacedByKeyID` IS NOT NULL AND `isActive` = 1 AND `expiredAt` IS NULL GROUP BY `replacedByKeyID`'
        . ') AS `o` ON `o`.`keyID` = `k`.`apiKeyID` '
        . 'SET `k`.`updatedAt` = `k`.`updatedAt`, `k`.`unusedExpiresAt` = GREATEST(NOW(), COALESCE(`o`.`lastDay`, NOW()), '
        . 'DATE_ADD(GREATEST(`k`.`unusedCountFrom`, COALESCE(`k`.`lastUsedAt`, `k`.`unusedCountFrom`)), INTERVAL ? MONTH)) '
        . 'WHERE `k`.`isActive` = 1 AND `k`.`expiredAt` IS NULL AND `k`.`replacedByKeyID` IS NULL AND (`k`.`unusedExpiresAt` IS NULL OR `k`.`unusedExpiresAt` > NOW())',
        'i',
        [$months]
    );
    $stmt->close();

    return (apiKeyMarkEnded() !== null);
}

/**
 * ⌛ Mark what has ended under the number of months that applies until now,
 *    BEFORE a new number is saved, so a longer time never wakes an ended key.
 *
 * @return bool False when it could not be done
 */
function apiKeyMarkEndedBeforeChange(): bool
{
    $ready = apiKeyExpiryReady();
    if ($ready !== true) {
        return ($ready === false);
    }
    if (apiKeyMonthsChangeRefusal() !== '') {
        return false;
    }
    try {
        if (apiKeyMarkEnded() === null) {
            // 📌 A stored number that makes no sense is being put right. Until
            //    now keys were refused by the default number, so store that date
            //    for the ones that have none: a date that has passed is never
            //    moved (apiKeyRestateEnds()), so such a key does not wake.
            $stmt = dbQuery(
                'UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `unusedExpiresAt` = ' . apiKeyUnusedEndSql('', apiKeyUnusedMonths())
                . ' WHERE `isActive` = 1 AND `expiredAt` IS NULL AND `replacedByKeyID` IS NULL AND `unusedExpiresAt` IS NULL',
                '',
                []
            );
            $stmt->close();
        }
    } catch (\Throwable $e) {
        return false;
    }

    return true;
}
