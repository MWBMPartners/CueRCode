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
 *   - recordEndAccountLinks(): what happens to an account's emailed links when
 *     its details are removed;
 *   - recordKeepingRun(): the once-a-day clean-up of internet addresses and
 *     browser names in sessions and password-reset links that ended long ago.
 *
 * ⚠️ THE SAFETY RULE FOR ANYTHING THAT LETS SOMEBODY IN. A record that is kept
 *    after it ended must be refused by the check that reads it (revokedAt,
 *    usedAt, expiresAt, isActive). Emptying details never changes those.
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

/**
 * 🧱 Is this column in the database (has the upgrade that adds it been
 *    applied)? Remembered for the rest of the request.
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
    $key = $table . '.' . $column;
    if (isset($known[$key])) {
        return $known[$key];
    }
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            [$table, $column]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row) || !isset($row['found'])) {
        return null;
    }
    $known[$key] = ((int) $row['found'] === 1);

    return $known[$key];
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
 * Every page that opens such a link refuses one that is used up or cancelled,
 * so none of these can ever work again. A link that had already ended keeps
 * the date it ended.
 *
 * Call inside the caller's transaction. A database error throws, so the caller
 * undoes everything.
 *
 * @param int  $userID       The account
 * @param bool $signInsReady Whether upgrade 0005 made the sign-in request table
 *                           (asked BEFORE the transaction: recordColumnReady())
 * @return void
 */
function recordEndAccountLinks(int $userID, bool $signInsReady): void
{
    $statements = [
        'UPDATE `tblPasswordResets` SET `usedAt` = COALESCE(`usedAt`, NOW()), `requestIP` = NULL WHERE `userID` = ?',
        'UPDATE `tblEmailVerifications` SET `usedAt` = COALESCE(`usedAt`, NOW()) WHERE `userID` = ?',
    ];
    if ($signInsReady) {
        // 📌 Both columns are NOT NULL, so "none" is an empty text here.
        $statements[] = "UPDATE `tblEmailSignInRequests` SET `requestIP` = '', `userAgent` = '', "
            . "`status` = IF(`status` IN ('waiting', 'approved'), 'cancelled', `status`) WHERE `userID` = ?";
    }

    foreach ($statements as $sql) {
        $stmt = dbQuery($sql, 'i', [$userID]);
        $stmt->close();
    }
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
 * @return array<string, array{find: string, days: bool, empty: string, idType: string}>
 */
function recordKeepingTasks(): array
{
    return [
        // 👤 Accounts erased before their sessions and key names were emptied.
        'erased_sessions' => [
            'find'   => 'SELECT `s`.`sessionID` AS `id` FROM `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `s`.`userID` '
                . "WHERE `u`.`status` = 'deleted' AND (`s`.`ipAddress` IS NOT NULL OR `s`.`userAgent` IS NOT NULL) LIMIT ?",
            'days'   => false,
            'empty'  => 'UPDATE `tblUserSessions` SET `ipAddress` = NULL, `userAgent` = NULL WHERE `sessionID` IN ',
            'idType' => 's',
        ],
        'erased_key_names' => [
            'find'   => 'SELECT `k`.`apiKeyID` AS `id` FROM `tblAPIKeys` AS `k` INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `k`.`userID` '
                . "WHERE `u`.`status` = 'deleted' AND `k`.`apiKeyName` IS NOT NULL LIMIT ?",
            'days'   => false,
            'empty'  => 'UPDATE `tblAPIKeys` SET `apiKeyName` = NULL WHERE `apiKeyID` IN ',
            'idType' => 'i',
        ],
        // 🎫 Sessions and reset links that ended long enough ago.
        'ended_sessions' => [
            'find'   => 'SELECT `sessionID` AS `id` FROM `tblUserSessions` WHERE (`ipAddress` IS NOT NULL OR `userAgent` IS NOT NULL) '
                . 'AND LEAST(`expiresAt`, COALESCE(`revokedAt`, `expiresAt`)) < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?',
            'days'   => true,
            'empty'  => 'UPDATE `tblUserSessions` SET `ipAddress` = NULL, `userAgent` = NULL WHERE `sessionID` IN ',
            'idType' => 's',
        ],
        'ended_reset_links' => [
            'find'   => 'SELECT `resetID` AS `id` FROM `tblPasswordResets` WHERE `requestIP` IS NOT NULL '
                . 'AND LEAST(`expiresAt`, COALESCE(`usedAt`, `expiresAt`)) < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?',
            'days'   => true,
            'empty'  => 'UPDATE `tblPasswordResets` SET `requestIP` = NULL WHERE `resetID` IN ',
            'idType' => 'i',
        ],
    ];
}

/**
 * 🧹 Empty one kind of record's personal details, a batch at a time, until none
 *    is left or time is up. A database problem throws.
 *
 * @param array{find: string, days: bool, empty: string, idType: string} $task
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

        $stmt     = dbQuery($task['empty'] . '(' . implode(', ', array_fill(0, count($ids), '?')) . ')', str_repeat($task['idType'], count($ids)), $ids);
        $changed  = (int) $stmt->affected_rows;
        $stmt->close();
        $done    += max(0, $changed);
        // 🛑 Found but nothing changed: never go round for ever.
        if ($changed < 1 || count($ids) < $batch) {
            return ['done' => $done, 'more' => false];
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
            $ran                     = recordKeepingTaskRun($task, $days, $stopAt, $batch);
            $result['done'][$name]   = $ran['done'];
            $result['more']          = $result['more'] || $ran['more'];
        }
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Emptying old visitor details in sessions and links stopped part-way', get_class($e));
        }
    }

    // 📒 Time ran out: the next minute carries on instead of the next day.
    if ($result['ok'] && $result['more']) {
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
    ];
    foreach ($names as $name => $text) {
        if (isset($result['done'][$name]) && $result['done'][$name] > 0) {
            $words['lines'][] = $prefix . $result['done'][$name] . ' ' . $text;
        }
    }

    return $words;
}
