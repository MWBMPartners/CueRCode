<?php
/**
 * ==============================================================================
 * 🗃️ CueRCode - Records are kept; the personal details in them are not
 * ==============================================================================
 *
 * Path: _functions/fn_record_keeping.php
 *
 * Owner's rule (decision 0120, #237): database records are not removed; they
 * are flagged, with their dates. Where data protection law wants something
 * gone, the PERSONAL DETAILS in the record are emptied and the record stays.
 *
 * This file holds what several places share:
 *   - recordColumnReady(): has a later upgrade added this column yet?
 *   - recordSwitchDateSql() and its neighbours: the pieces of an UPDATE that
 *     write the dates of upgrade 0062;
 *   - recordEndAccountLinks(): what happens to an account's emailed links when
 *     its details are removed;
 *   - recordKeepingRun(): the once-a-day clean-up of internet addresses and
 *     browser names in sessions, password-reset links and emailed sign-in
 *     requests that ended long ago,
 *     of accounts whose email address was never confirmed (decision 0122), and
 *     of labels for repeating an API call whose time is up (#236).
 *
 * ⚠️ THE SAFETY RULE FOR ANYTHING THAT LETS SOMEBODY IN. A record that is kept
 *    after it ended must be refused by the check that reads it (revokedAt,
 *    usedAt, expiresAt, isActive; endedAt for linked sign-ins). Emptying
 *    details never changes those.
 *
 * @package     CueRCode
 * @subpackage  Database
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#237)
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

/** @var string The note saying when the daily clean-up last ran (small state table). */
const CUERCODE_JOB_RECORD_KEEPING_KEY = 'job:record_keeping_ran';

/** @var string That note while there is more to do: the next minute carries on. */
const CUERCODE_RECORD_KEEPING_NOTE_MORE = 'more';

/** @var int Records changed by one statement. */
const CUERCODE_RECORD_KEEPING_BATCH = 500;

/** @var int Most seconds one run works. */
const CUERCODE_RECORD_KEEPING_SECONDS = 20;

/** @var string The Global Admin setting: days an account may stay unconfirmed (decision 0122). */
const CUERCODE_SETTING_UNCONFIRMED_ACCOUNT_KEEP_DAYS = 'unconfirmed_account_keep_days';

/** @var int ...unless a Global Admin has chosen another number. */
const CUERCODE_UNCONFIRMED_ACCOUNT_KEEP_DAYS_DEFAULT = 90;

/** @var array<int, string> Why a one-time link ended (upgrade 0062, endedReason). */
const CUERCODE_LINK_END_REASONS = ['used', 'replaced', 'cancelled', 'stopped', 'account_erased', 'account_expired'];

/** @var array<int, string> Why somebody (not the calendar) switched an API key off (upgrade 0060, endedReason). */
const CUERCODE_KEY_OFF_REASONS = ['revoked', 'replaced', 'access_reset', 'account_erased', 'ended_by_admin'];

/**
 * 🧱 Is this column in the database (has the upgrade that adds it been
 *    applied)? Remembered for the rest of the request; one question fetches
 *    the answer for every table that has a column of this name.
 *
 * @param string $table
 * @param string $column
 * @param bool   $forget True to forget everything remembered (tests, after an upgrade)
 * @return bool|null Null when the question could not be answered. Each caller
 *         decides which way is the safe one.
 */
function recordColumnReady(string $table, string $column, bool $forget = false): ?bool
{
    static $known = [];

    if ($forget) {
        $known = [];
        return null;
    }
    if (!isset($known[$column])) {
        if (!function_exists('dbQuery')) {
            return null;
        }
        try {
            $stmt = dbQuery(
                'SELECT `TABLE_NAME` AS `tableName` FROM `information_schema`.`COLUMNS` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = ?',
                's',
                [$column]
            );
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } catch (\Throwable $e) {
            return null;
        }
        $known[$column] = [];
        foreach ($rows as $row) {
            $known[$column][strtolower((string) $row['tableName'])] = true;
        }
    }

    return isset($known[$column][strtolower($table)]);
}

// ==============================================================================
// 🗓️ Writing the dates that upgrade 0062 makes room for
// ==============================================================================
// ⚠️ Each piece below goes in FRONT of the column it depends on (isActive,
//    usedAt): MySQL and MariaDB work through SET from left to right, so there
//    it still sees the old value. Each is '' while the upgrade has not been
//    applied, or when that cannot be told: losing a date is better than
//    failing a password reset.
// ==============================================================================

/**
 * 🚫 The piece that dates a switch-off (deactivatedAt). Switching off dates it
 *    only when it was on, so something already off never gets a false date.
 *    Switching on empties it.
 *
 * @param string $table Has an isActive column
 * @param bool   $on    Is it being switched on?
 * @return string '' or a piece ending in ", "
 */
function recordSwitchDateSql(string $table, bool $on): string
{
    if (recordColumnReady($table, 'deactivatedAt') !== true) {
        return '';
    }
    if ($on) {
        return '`deactivatedAt` = NULL, ';
    }

    return '`deactivatedAt` = CASE WHEN `isActive` = 1 THEN NOW() ELSE `deactivatedAt` END, ';
}

/**
 * ❓ The piece that says why a one-time link ended (endedReason). One that had
 *    already ended (used, or run out) keeps its own reason or none.
 *
 * @param string $table  tblPasswordResets or tblEmailVerifications
 * @param string $reason One of CUERCODE_LINK_END_REASONS
 * @return string '' or a piece ending in ", "
 */
function recordLinkEndSql(string $table, string $reason): string
{
    if (!in_array($reason, CUERCODE_LINK_END_REASONS, true) || recordColumnReady($table, 'endedReason') !== true) {
        return '';
    }

    // 🕰️ A link that had already run out ended by itself: it gets no reason.
    return "`endedReason` = CASE WHEN `usedAt` IS NULL AND `expiresAt` > NOW() THEN '" . $reason . "' ELSE `endedReason` END, ";
}

/**
 * 🔑 The pieces that date an API key's switch-off and say why (upgrade 0060).
 *    A key that was already off keeps its own date and reason.
 *
 * @param string $reason One of CUERCODE_KEY_OFF_REASONS
 * @return string '' or a piece ending in ", "
 */
function recordKeyOffSql(string $reason): string
{
    $why = '';
    if (in_array($reason, CUERCODE_KEY_OFF_REASONS, true) && recordColumnReady('tblAPIKeys', 'endedReason') === true) {
        $why = "`endedReason` = CASE WHEN `isActive` = 1 THEN '" . $reason . "' ELSE `endedReason` END, ";
    }

    return recordSwitchDateSql('tblAPIKeys', false) . $why;
}

/**
 * 🧽 The piece that dates the emptying of personal details (detailsRemovedAt).
 *    The first date is kept.
 *
 * @param string $table
 * @return string '' or a piece ending in ", "
 */
function recordDetailsRemovedSql(string $table): string
{
    if (recordColumnReady($table, 'detailsRemovedAt') !== true) {
        return '';
    }

    return '`detailsRemovedAt` = COALESCE(`detailsRemovedAt`, NOW()), ';
}

/**
 * 🗑️ Was this plan or price removed (upgrade 0070)? Read it with every column
 *    (SELECT *), or with recordRemovedColumnSql(). A removed one is treated
 *    everywhere as if it did not exist, except that its key stays taken. PURE.
 *
 * @param array<string, mixed> $row
 * @return bool
 */
function recordIsRemoved(array $row): bool
{
    return isset($row['removedAt']);
}

/**
 * 🗑️ The piece that adds removedAt to a list of columns.
 *
 * @param string $table
 * @return string '' (upgrade 0070 not applied) or ", `removedAt`"
 */
function recordRemovedColumnSql(string $table): string
{
    if (recordColumnReady($table, 'removedAt') !== true) {
        return '';
    }

    return ', `removedAt`';
}

// ==============================================================================
// 🚫 Linked sign-ins and passkeys that have ended (decision 0121)
// ==============================================================================

/** @var string What the identity of an ended sign-in starts with. No provider makes one like it. */
const CUERCODE_ENDED_SIGN_IN_PREFIX = 'ended:';

/** @var array<int, string> Why a linked sign-in or passkey ended (upgrade 0063, endedReason). */
const CUERCODE_SIGN_IN_END_REASONS = ['unlinked', 'access_reset', 'account_erased', 'account_expired', 'turned_off', 'admin_help'];

/**
 * 🚫 The statement that ends linked sign-ins or passkeys of one account. The
 *    record stays. Takes one value, the account number; the caller may add
 *    conditions (" AND ...") with values of their own.
 *
 * ⚠️ WHY IT CAN NEVER LET ANYBODY IN AGAIN. The identity the provider sends
 *    (or the passkey's number) is replaced by "ended:<number>:<fingerprint>".
 *    A sign-in is looked up by that identity, so nothing finds the record any
 *    more: not this version of the site, not an older one that has never
 *    heard of "ended", and not before upgrade 0063 is applied. The stored
 *    access tokens and the passkey's key are emptied too. The dates and the
 *    reason only add information: when their columns are missing, or that
 *    cannot be told, the sign-in is ended all the same.
 *
 * The identity itself is free again, as it was when the record was deleted, so
 * it can be linked to another account.
 *
 * @param string   $table    tblUserOAuth or tblWebAuthnCredentials
 * @param string   $reason   One of CUERCODE_SIGN_IN_END_REASONS
 * @param int|null $byUserID The account that ended it (null = not known, or the system)
 * @return string
 */
function recordEndSignInsSql(string $table, string $reason, ?int $byUserID = null): string
{
    if (!in_array($reason, CUERCODE_SIGN_IN_END_REASONS, true)) {
        throw new \InvalidArgumentException('Unknown reason for ending a sign-in: ' . $reason);
    }

    $dates = '';
    if (recordColumnReady($table, 'endedAt') === true) {
        $dates = "`endedAt` = COALESCE(`endedAt`, NOW()), `endedReason` = COALESCE(`endedReason`, '" . $reason . "'), ";
        if ($byUserID !== null) {
            $dates = $dates . '`endedByUserID` = COALESCE(`endedByUserID`, ' . $byUserID . '), ';
        }
    }

    if ($table === 'tblUserOAuth') {
        return 'UPDATE `tblUserOAuth` SET ' . $dates . '`tokensEncrypted` = NULL, '
            . "`providerSubjectID` = CONCAT('" . CUERCODE_ENDED_SIGN_IN_PREFIX . "', `oauthID`, ':', SHA2(CONCAT(`provider`, '|', `providerSubjectID`), 256)) "
            . "WHERE `userID` = ? AND `providerSubjectID` NOT LIKE '" . CUERCODE_ENDED_SIGN_IN_PREFIX . "%'";
    }

    return 'UPDATE `tblWebAuthnCredentials` SET ' . $dates . "`publicKey` = '', "
        . "`credentialID` = CONCAT('" . CUERCODE_ENDED_SIGN_IN_PREFIX . "', `webauthnID`, ':', SHA2(`credentialID`, 256)) "
        . "WHERE `userID` = ? AND `credentialID` NOT LIKE '" . CUERCODE_ENDED_SIGN_IN_PREFIX . "%'";
}

/**
 * 👋 End every linked sign-in and passkey of an account whose details are being
 *    removed, and empty what is left in them, also in ones that ended earlier:
 *    the fingerprint of the identity, and the name of a passkey. The records
 *    stay: which provider, when it was linked, last used and ended, and why.
 *
 * Call inside the caller's transaction. A database error throws.
 *
 * @param int    $userID
 * @param string $reason 'account_erased' or 'account_expired'
 * @return void
 */
function recordForgetSignIns(int $userID, string $reason): void
{
    $statements = [
        recordEndSignInsSql('tblUserOAuth', $reason),
        recordEndSignInsSql('tblWebAuthnCredentials', $reason),
        'UPDATE `tblUserOAuth` SET ' . recordDetailsRemovedSql('tblUserOAuth')
            . "`providerSubjectID` = CONCAT('" . CUERCODE_ENDED_SIGN_IN_PREFIX . "', `oauthID`, ':') WHERE `userID` = ?",
        'UPDATE `tblWebAuthnCredentials` SET ' . recordDetailsRemovedSql('tblWebAuthnCredentials')
            . "`credentialID` = CONCAT('" . CUERCODE_ENDED_SIGN_IN_PREFIX . "', `webauthnID`, ':'), `transports` = NULL, `nickname` = NULL WHERE `userID` = ?",
    ];
    // 🔐 #238: the second sign-in step goes with them: off, its secrets emptied,
    //    and the names somebody gave their apps too. Asked only when upgrade 0072
    //    is applied, or when that cannot be told: then nothing is erased.
    if (recordColumnReady('tblUsers', 'secondStepOnAt') !== false) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_second_step.php';
        secondStepEndEverything($userID, $reason);
        $statements[] = 'UPDATE `tblSecondStepApps` SET `detailsRemovedAt` = COALESCE(`detailsRemovedAt`, NOW()), `nickname` = NULL WHERE `userID` = ?';
    }

    foreach ($statements as $sql) {
        $stmt = dbQuery($sql, 'i', [$userID]);
        $stmt->close();
    }
}

/**
 * 📅 The column and value that date a new record (createdAt), for the tables
 *    that got the column late. It has no value of its own in the database,
 *    because that would have put a false date on every older record.
 *
 * @param string $table
 * @return array{column: string, value: string} Both '' while there is no such column
 */
function recordCreatedAtSql(string $table): array
{
    if (recordColumnReady($table, 'createdAt') !== true) {
        return ['column' => '', 'value' => ''];
    }

    return ['column' => ', `createdAt`', 'value' => ', NOW()'];
}

// ==============================================================================
// 🎫 An account's emailed links, when its details are removed
// ==============================================================================

/**
 * 🎫 End every emailed link of an account and empty the visitor details kept
 *    with them. The records stay, with their dates:
 *      - password-reset links: used up (usedAt), internet address emptied;
 *      - email-check links: used up (they hold no address);
 *      - emailed sign-in requests: cancelled, address and browser emptied.
 *
 * Every page that opens such a link refuses one that is used up, run out or
 * cancelled, so none of these can ever work again. Only a link that could
 * still work is marked as used now; one that had already ended is not.
 *
 * Call inside the caller's transaction. A database error throws, so the caller
 * undoes everything.
 *
 * @param int  $userID       The account
 * @param bool $signInsReady Whether upgrade 0005 made the sign-in request table
 *                           (asked BEFORE the transaction: recordColumnReady())
 * @param string $reason     'account_erased' or 'account_expired'
 * @return void
 */
function recordEndAccountLinks(int $userID, bool $signInsReady, string $reason = 'account_erased'): void
{
    $statements = [
        'UPDATE `tblPasswordResets` SET ' . recordLinkEndSql('tblPasswordResets', $reason) . recordDetailsRemovedSql('tblPasswordResets')
            . '`usedAt` = CASE WHEN `usedAt` IS NULL AND `expiresAt` > NOW() THEN NOW() ELSE `usedAt` END, `requestIP` = NULL WHERE `userID` = ?',
        'UPDATE `tblEmailVerifications` SET ' . recordLinkEndSql('tblEmailVerifications', $reason)
            . '`usedAt` = CASE WHEN `usedAt` IS NULL AND `expiresAt` > NOW() THEN NOW() ELSE `usedAt` END WHERE `userID` = ?',
    ];
    if ($signInsReady) {
        // 📌 Both columns are NOT NULL, so "none" is an empty text here.
        $statements[] = 'UPDATE `tblEmailSignInRequests` SET ' . recordDetailsRemovedSql('tblEmailSignInRequests') . "`requestIP` = '', `userAgent` = '', "
            . "`status` = IF(`status` IN ('waiting', 'approved'), 'cancelled', `status`) WHERE `userID` = ?";
    }

    foreach ($statements as $sql) {
        $stmt = dbQuery($sql, 'i', [$userID]);
        $stmt->close();
    }

    // 🔁 #236: the labels its apps gave their requests.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
    apiRetryForgetAccount($userID, $reason);
}

// ==============================================================================
// 🧹 The once-a-day clean-up
// ==============================================================================

/**
 * 📋 What the daily clean-up empties. PURE. Each entry finds records by number
 *    and empties only the personal details in them. "days" says whether the
 *    find statement takes the number of days.
 *
 * A session has ended when it was ended (revokedAt) or ran out (expiresAt),
 * whichever came first; a reset link when it was used or ran out.
 *
 * @return array<string, array{find: string, days: bool, table: string, empty: string, idType: string}>
 */
function recordKeepingTasks(): array
{
    return [
        // 👤 Accounts erased before their sessions and key names were emptied.
        'erased_sessions' => [
            'find'   => 'SELECT `s`.`sessionID` AS `id` FROM `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `s`.`userID` '
                . "WHERE `u`.`status` = 'deleted' AND (`s`.`ipAddress` IS NOT NULL OR `s`.`userAgent` IS NOT NULL) LIMIT ?",
            'days'   => false,
            'table'  => 'tblUserSessions',
            'empty'  => '`ipAddress` = NULL, `userAgent` = NULL WHERE `sessionID` IN ',
            'idType' => 's',
        ],
        'erased_key_names' => [
            'find'   => 'SELECT `k`.`apiKeyID` AS `id` FROM `tblAPIKeys` AS `k` INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `k`.`userID` '
                . "WHERE `u`.`status` = 'deleted' AND `k`.`apiKeyName` IS NOT NULL LIMIT ?",
            'days'   => false,
            'table'  => 'tblAPIKeys',
            'empty'  => '`apiKeyName` = NULL WHERE `apiKeyID` IN ',
            'idType' => 'i',
        ],
        // 🎫 Sessions and reset links that ended long enough ago.
        'ended_sessions' => [
            'find'   => 'SELECT `sessionID` AS `id` FROM `tblUserSessions` WHERE (`ipAddress` IS NOT NULL OR `userAgent` IS NOT NULL) '
                . 'AND LEAST(`expiresAt`, COALESCE(`revokedAt`, `expiresAt`)) < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?',
            'days'   => true,
            'table'  => 'tblUserSessions',
            'empty'  => '`ipAddress` = NULL, `userAgent` = NULL WHERE `sessionID` IN ',
            'idType' => 's',
        ],
        'ended_reset_links' => [
            'find'   => 'SELECT `resetID` AS `id` FROM `tblPasswordResets` WHERE `requestIP` IS NOT NULL '
                . 'AND LEAST(`expiresAt`, COALESCE(`usedAt`, `expiresAt`)) < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?',
            'days'   => true,
            'table'  => 'tblPasswordResets',
            'empty'  => '`requestIP` = NULL WHERE `resetID` IN ',
            'idType' => 'i',
        ],
        // 📧 Emailed sign-in requests, a day after they ran out. The number of
        //    days is fixed: nothing ever looks at one after its 15 minutes.
        'ended_sign_in_requests' => [
            'find'   => "SELECT `requestID` AS `id` FROM `tblEmailSignInRequests` WHERE (`requestIP` <> '' OR `userAgent` <> '') "
                . 'AND `expiresAt` < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT ?',
            'days'   => false,
            'table'  => 'tblEmailSignInRequests',
            'empty'  => "`requestIP` = '', `userAgent` = '' WHERE `requestID` IN ",
            'idType' => 'i',
        ],
        // 🔢 Marks that only count (decision 0123: every one is kept). No limit
        //    looks back further than these times, so an emptied mark counts
        //    for nothing. The search is by "still has an address", which uses
        //    the index on the address, however many marks are kept.
        'api_rate_marks' => [
            'find'   => "SELECT `rateID` AS `id` FROM `tblAPIRateLog` WHERE `requestIP` > '' AND `requestedAt` < DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT ?",
            'days'   => false,
            'table'  => 'tblAPIRateLog',
            'empty'  => "`requestIP` = '' WHERE `rateID` IN ",
            'idType' => 'i',
        ],
        'no_script_marks' => [
            'find'   => "SELECT `requestID` AS `id` FROM `tblNoScriptRequests` WHERE `requestIP` > '' AND `createdAt` < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT ?",
            'days'   => false,
            'table'  => 'tblNoScriptRequests',
            'empty'  => "`requestIP` = '', `emailHash` = '' WHERE `requestID` IN ",
            'idType' => 'i',
        ],
    ];
}

/** @var float How long a page may spend on it: at least one round of 500 marks. */
const CUERCODE_MARKS_TIDY_SECONDS = 0.2;

/**
 * 🎲 Now and then (about once in 100 calls), empty marks of one kind whose time
 *    is up. The busy pages that make the marks call this, so the
 *    addresses go soon and also where no scheduled job runs; the daily
 *    clean-up does the rest. A problem is logged and never stops the page.
 *
 * @param string $task 'api_rate_marks' or 'no_script_marks'
 * @return void
 */
function recordMarksTidyNowAndThen(string $task): void
{
    try {
        if (random_int(1, 100) === 1) {
            recordMarksTidy($task);
        }
    } catch (\Throwable $e) {
        // 🎲 No random number: the daily clean-up does it.
        return;
    }
}

/**
 * 🧹 Empty marks of one kind whose time is up, for a fraction of a second.
 *
 * @param string $task A key of recordKeepingTasks()
 * @return int How many were emptied
 */
function recordMarksTidy(string $task): int
{
    if (!function_exists('dbQuery')) {
        return 0;
    }
    try {
        return recordKeepingTaskRun(recordKeepingTasks()[$task], 0, microtime(true) + CUERCODE_MARKS_TIDY_SECONDS, 500)['done'];
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Old counting marks could not be emptied', $task . ': ' . get_class($e));
        }
        return 0;
    }
}

/**
 * 🧹 Empty one kind of record's personal details, a batch at a time, until none
 *    is left or time is up. A database problem throws.
 *
 * @param array{find: string, days: bool, table: string, empty: string, idType: string} $task
 * @param int   $days   How long after a record ended (used only when the task says so)
 * @param float $stopAt microtime(true) at which to stop
 * @param int   $batch
 * @return array{done: int, more: bool} more: time ran out first
 */
function recordKeepingTaskRun(array $task, int $days, float $stopAt, int $batch): array
{
    $done = 0;
    while (true) {
        if (microtime(true) >= $stopAt) {
            return ['done' => $done, 'more' => true];
        }
        $types  = 'i';
        $values = [$batch];
        if ($task['days']) {
            $types  = 'ii';
            $values = [$days, $batch];
        }
        // 📌 Found first without a lock, then changed by number, so sign-ins
        //    going on at the same moment never wait for a long search.
        $stmt = dbQuery($task['find'], $types, $values);
        $ids  = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
        $stmt->close();
        if ($ids === []) {
            return ['done' => $done, 'more' => false];
        }

        $stmt     = dbQuery('UPDATE `' . $task['table'] . '` SET ' . recordDetailsRemovedSql($task['table']) . $task['empty'] . '(' . implode(', ', array_fill(0, count($ids), '?')) . ')', str_repeat($task['idType'], count($ids)), $ids);
        $changed  = (int) $stmt->affected_rows;
        $stmt->close();
        $done    += max(0, $changed);
        // 🛑 Found but nothing changed: never go round for ever.
        if ($changed < 1 || count($ids) < $batch) {
            return ['done' => $done, 'more' => false];
        }
    }
}

// ==============================================================================
// ⌛ Accounts whose email address was never confirmed (decision 0122)
// ==============================================================================

/**
 * 📖 How many days after signing up an account that never confirmed its email
 *    address is emptied. Read straight from the database, never through
 *    getConfig(), which answers a failed read with its default: "cannot tell"
 *    must not become "90 days".
 *
 * @return int|null Null when it cannot be told, or the stored value makes no
 *         sense (then nothing is emptied)
 */
function recordUnconfirmedKeepDays(): ?int
{
    if (!function_exists('dbQuery')) {
        return null;
    }
    try {
        $stmt = dbQuery('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? LIMIT 1', 's', [CUERCODE_SETTING_UNCONFIRMED_ACCOUNT_KEEP_DAYS]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return CUERCODE_UNCONFIRMED_ACCOUNT_KEEP_DAYS_DEFAULT;
    }
    if ($row['settingValue'] === null) {
        return null;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';

    return codeKeepParseDays((string) $row['settingValue']);
}

/**
 * 🗣️ What the privacy page may say about unconfirmed accounts: the days, or
 *    null while they are not emptied at all (the upgrade waits, or the number
 *    cannot be told).
 *
 * @return int|null
 */
function recordUnconfirmedPrivacyDays(): ?int
{
    if (recordColumnReady('tblUsers', 'expiredAt') !== true) {
        return null;
    }

    return recordUnconfirmedKeepDays();
}

/** @var int Most extra days an account is left while a link we sent it still works. */
const CUERCODE_UNCONFIRMED_LINK_GRACE_DAYS = 7;

/**
 * ⌛ Which accounts are too old and still unconfirmed. Takes TWO values, both
 *    the number of days. Somebody who ever confirmed an address or signed in,
 *    and a Global Admin, is never one of them. One with an unused, unexpired
 *    email-check or password-reset link waits for it, but never more than
 *    CUERCODE_UNCONFIRMED_LINK_GRACE_DAYS days longer.
 *
 * @return string An SQL condition on tblUsers
 */
function recordUnconfirmedDueSql(): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';

    return "`status` = 'pending' AND `emailVerifiedAt` IS NULL AND `lastLoginAt` IS NULL AND `erasedAt` IS NULL "
        . 'AND `createdAt` < DATE_SUB(NOW(), INTERVAL ? DAY) '
        . 'AND (`createdAt` < DATE_SUB(DATE_SUB(NOW(), INTERVAL ? DAY), INTERVAL ' . CUERCODE_UNCONFIRMED_LINK_GRACE_DAYS . ' DAY) OR ('
        . 'NOT EXISTS (SELECT 1 FROM `tblEmailVerifications` AS `v` WHERE `v`.`userID` = `tblUsers`.`userID` AND `v`.`usedAt` IS NULL AND `v`.`expiresAt` > NOW()) '
        . 'AND NOT EXISTS (SELECT 1 FROM `tblPasswordResets` AS `p` WHERE `p`.`userID` = `tblUsers`.`userID` AND `p`.`usedAt` IS NULL AND `p`.`expiresAt` > NOW()))) '
        . 'AND ' . adminSqlNotGlobalAdminCondition();
}

/**
 * ⌛ Empty one unconfirmed account: its address, names and password go, its
 *    links end, and the record stays, marked as expired with the date. Checked
 *    again with the record LOCKED, so somebody confirming at this very moment
 *    either does so first (and is left alone) or finds the link ended.
 *
 * A database error throws, after everything has been undone.
 *
 * @param int $userID
 * @param int $days
 * @return bool Whether it was emptied (false: no longer due)
 */
function recordUnconfirmedExpire(int $userID, int $days): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';

    // 📌 Asked before the transaction, as when an account is erased. "Cannot
    //    tell" counts as yes, so nothing is ever left behind unnoticed.
    $signInsReady = (recordColumnReady('tblEmailSignInRequests', 'requestIP') !== false);
    $clearDays    = '';
    if (qrSiteCopyColumnReady()) {
        $clearDays = '`codeKeepDays` = NULL, ';
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_activity_log.php';
    $activityRemovedAt = recordDetailsRemovedSql('tblActivityLog');
    $errorRemovedAt    = recordDetailsRemovedSql('tblErrorLog');
    recordColumnReady('tblAPIRetryLabels', 'activeLabel');
    recordColumnReady('tblUserOAuth', 'endedAt');
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    linkAddressReady();

    $db = getDB();
    $db->begin_transaction();
    try {
        $stmt = dbQuery('SELECT `email` FROM `tblUsers` WHERE `userID` = ? AND ' . recordUnconfirmedDueSql() . ' FOR UPDATE', 'iii', [$userID, $days, $days]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            $db->rollback();
            return false;
        }

        $placeholder = buildErasedAccountEmail($userID);
        $stmt        = dbQuery(
            "UPDATE `tblUsers` SET `email` = ?, `displayName` = 'Deleted user', `firstName` = NULL, `lastName` = NULL, `avatarPath` = NULL, " . $clearDays
            . "`passwordHash` = NULL, `status` = 'deleted', `erasedAt` = NOW(), `expiredAt` = NOW(), `failedLoginCount` = 0, `lockedUntil` = NULL "
            . 'WHERE `userID` = ?',
            'si',
            [$placeholder, $userID]
        );
        $stmt->close();
        recordEndAccountLinks($userID, $signInsReady, 'account_expired');
        // 🚫 Nobody unconfirmed can have linked a sign-in; should there be one
        //    after all, it goes like everything else.
        recordForgetSignIns($userID, 'account_expired');
        accountEraseEmailRecords((string) $row['email'], $placeholder, 'Account expired before this email was sent');
        activityLogForgetVisitor($userID, $activityRemovedAt);
        errorLogForgetVisitor($userID, $errorRemovedAt);
        // 🔗 Somebody who never signed in cannot have made a short link; should
        //    there be one after all, it goes like everything else.
        webLinkEndErased($userID, null, true);
        $db->commit();
    } catch (\Throwable $e) {
        try {
            $db->rollback();
        } catch (\Throwable $rollbackError) {
            // 🛡️ Nothing more can be done; the first fault is the one to report.
        }
        throw $e;
    }

    // 🙈 The account NUMBER only, never the address.
    if (function_exists('logActivity')) {
        logActivity('account_expired', 'An account whose email address was never confirmed was emptied', 'user', $userID, [], false);
    }

    return true;
}

/**
 * ⌛ Empty every unconfirmed account whose time is up, until none is left or
 *    time is up. One that fails is logged by its number and passed over until
 *    the next run, so it cannot hold up the others.
 *
 * Does nothing until upgrade 0062 is applied, or when the number of days
 * cannot be told.
 *
 * @param float $stopAt microtime(true) at which to stop
 * @param int   $batch  Accounts looked up at a time
 * @return array{done: int, more: bool, failed: int}
 */
function recordUnconfirmedRun(float $stopAt, int $batch): array
{
    $result = ['done' => 0, 'more' => false, 'failed' => 0];
    $days   = recordUnconfirmedKeepDays();
    if ($days === null || recordColumnReady('tblUsers', 'expiredAt') !== true) {
        return $result;
    }

    $after = 0;
    while (true) {
        $stmt = dbQuery('SELECT `userID` FROM `tblUsers` WHERE ' . recordUnconfirmedDueSql() . ' AND `userID` > ? ORDER BY `userID` LIMIT ?', 'iiii', [$days, $days, $after, $batch]);
        $ids  = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'userID');
        $stmt->close();
        foreach ($ids as $id) {
            if (microtime(true) >= $stopAt) {
                $result['more'] = true;
                return $result;
            }
            $after = (int) $id;
            try {
                if (recordUnconfirmedExpire($after, $days)) {
                    $result['done']++;
                }
            } catch (\Throwable $e) {
                $result['failed']++;
                if (function_exists('logError')) {
                    logError('error', 'An unconfirmed account could not be emptied', 'userID: ' . $after . ' | ' . get_class($e));
                }
            }
        }
        if (count($ids) < $batch) {
            return $result;
        }
    }
}

/**
 * 📅 Is the daily clean-up due? It is noted BEFORE it runs, so a fault cannot
 *    repeat it every minute. When the note cannot be read or written, no. The
 *    live copy only: sessions and links are shared by every copy.
 *
 * @param string|null $copy null = this copy
 * @return bool True: run it now (and it has been noted)
 */
function recordKeepingIsDue(?string $copy = null): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyRunsSharedJobs($copy)) {
        return false;
    }

    try {
        $note = codeRetentionReadNote(CUERCODE_JOB_RECORD_KEEPING_KEY, $copy);
    } catch (\Throwable $e) {
        return false;
    }
    // 🕰️ A note from the future was made while a clock was wrong.
    if ($note !== null && $note['value'] !== CUERCODE_RECORD_KEEPING_NOTE_MORE
        && $note['ago'] < 86400 && $note['ago'] >= -CUERCODE_CODE_CLOCK_LIMIT
    ) {
        return false;
    }

    return codeRetentionNote(CUERCODE_JOB_RECORD_KEEPING_KEY, 'ran', $copy);
}

/**
 * 🧹 One run of the clean-up. A second run straight away changes nothing.
 *
 * @param string|null $copy  null = this copy
 * @param int         $batch Records changed by one statement
 * @return array{ok: bool, skipped: string, done: array<string, int>, more: bool, clockGap: int}
 *         skipped: '', 'not_live' or 'clock' (nothing was done)
 */
function recordKeepingRun(?string $copy = null, int $batch = CUERCODE_RECORD_KEEPING_BATCH): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email.php';
    $result = ['ok' => true, 'skipped' => '', 'done' => [], 'more' => false, 'clockGap' => 0];
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyRunsSharedJobs($copy)) {
        $result['skipped'] = 'not_live';
        return $result;
    }

    $stopAt = microtime(true) + CUERCODE_RECORD_KEEPING_SECONDS;
    $batch  = max(1, $batch);
    try {
        // 🕰️ Everything here goes by date.
        $result['clockGap'] = codeRetentionClockGap();
        if (codeRetentionClockIsWrong($result['clockGap'])) {
            $result['skipped'] = 'clock';
            return $result;
        }

        // 🗓️ The same period as visitor details in the activity log (0043).
        $days = emailQueueHousekeepingOptions('getConfig')['visitorDetailsRetentionDays'];
        foreach (recordKeepingTasks() as $name => $task) {
            // 📧 Upgrade 0005 made this table; without it there is nothing to do.
            if ($task['table'] === 'tblEmailSignInRequests' && recordColumnReady($task['table'], 'requestIP') !== true) {
                continue;
            }
            $ran                     = recordKeepingTaskRun($task, $days, $stopAt, $batch);
            $result['done'][$name]   = $ran['done'];
            $result['more']          = $result['more'] || $ran['more'];
        }

        // ⌛ Accounts never confirmed (decision 0122).
        $ran                                    = recordUnconfirmedRun($stopAt, $batch);
        $result['done']['unconfirmed_accounts'] = $ran['done'];
        $result['more']                         = $result['more'] || $ran['more'];
        $result['ok']                           = ($ran['failed'] === 0);

        // 🔁 Labels for repeating an API call whose time is up (#236).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
        $ran                            = apiRetryEndDue($stopAt, $batch);
        $result['done']['retry_labels'] = $ran['done'];
        $result['more']                 = $result['more'] || $ran['more'];

        // 🔖 An app's reference left on a deleted code by an older program.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
        $ran                              = appReferenceClearDeleted($stopAt, $batch);
        $result['done']['app_references'] = $ran['done'];
        $result['more']                   = $result['more'] || $ran['more'];
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Emptying details in records that ended long ago stopped part-way', get_class($e));
        }
    }

    // 📒 Time ran out: the next minute carries on instead of the next day.
    if ($result['more']) {
        codeRetentionNote(CUERCODE_JOB_RECORD_KEEPING_KEY, CUERCODE_RECORD_KEEPING_NOTE_MORE, $copy);
    }

    return $result;
}

/**
 * 🗣️ A run in plain words. PURE.
 *
 * @param array<string, mixed> $result From recordKeepingRun()
 * @return array{lines: array<int, string>, problems: array<int, string>}
 */
function recordKeepingLines(array $result): array
{
    $words  = ['lines' => [], 'problems' => []];
    $prefix = 'CueRCode kept records: ';
    if ($result['ok'] !== true) {
        $words['problems'][] = $prefix . 'stopped by a database problem - see the error log. What was not done is tried again tomorrow.';
    }
    if ($result['skipped'] === 'clock') {
        $words['problems'][] = $prefix . 'nothing was done, because the database\'s clock and the web server\'s are more than an hour apart.';
    }
    $names = [
        'erased_sessions'   => 'session(s) of erased accounts: address and browser name removed.',
        'erased_key_names'  => 'API key(s) of erased accounts: name removed.',
        'ended_sessions'    => 'session(s) that ended long ago: address and browser name removed.',
        'ended_reset_links' => 'password-reset link(s) that ended long ago: address removed.',
        'ended_sign_in_requests' => 'emailed sign-in request(s) that ran out over a day ago: address and browser name removed.',
        'api_rate_marks'       => 'mark(s) of API calls over a day old: internet address removed.',
        'no_script_marks'      => 'mark(s) of forms used without JavaScript over two days old: internet address and email fingerprint removed.',
        'unconfirmed_accounts' => 'account(s) never confirmed: emptied and marked as expired.',
        'retry_labels'         => 'API repeat label(s) whose time was up: marked as ended, request fingerprint removed.',
        'app_references'       => 'deleted code(s) that still had an app\'s reference: reference removed.',
    ];
    foreach ($names as $name => $text) {
        if (isset($result['done'][$name]) && $result['done'][$name] > 0) {
            $words['lines'][] = $prefix . $result['done'][$name] . ' ' . $text;
        }
    }

    return $words;
}
