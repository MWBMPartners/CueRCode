<?php
/**
 * ==============================================================================
 * 🗓️ CueRCode - How long codes are kept, and really deleting them (#232)
 * ==============================================================================
 *
 * Path: _functions/fn_code_retention.php
 *
 * WHAT IT DOES (plain English):
 *   - A code is given its last day when it is made (tblQRCodes.keepUntil,
 *     upgrade 0047): 30 days without an account (decision 0108) and 30 days
 *     for an account's code that is not saved (decision 0109), both Global
 *     Admin settings. A saved code has no date and is kept until deleted; so
 *     has the picture of a dynamic code.
 *   - The every-minute job removes each code whose date has passed, record and
 *     picture (codeRetentionRun()). A member deleting a saved code has its
 *     contents and picture removed at once (codeRetentionDeleteSaved()).
 *   - Once a day the live site removes picture files that no record knows
 *     (codeRetentionSweepStrayFiles()).
 *
 * ⚠️ THIS FILE DELETES PEOPLE'S CODES. Its rules, all on the side of keeping:
 *   1. Only a date written on the code itself can delete it. No setting is
 *      ever turned into a deletion directly, and a setting that cannot be read
 *      gives no date and changes no date.
 *   2. A saved code, a dynamic code's picture, a code with no date or with no
 *      known rule is never touched, whatever its date says.
 *   3. Everything is checked again, with the record locked, just before.
 *   4. A test site touches only codes made on it, and a copy that cannot tell
 *      which copy it is touches nothing (decisions 0085 and 0090).
 *
 * Codes made before this existed have no date (keepRule is empty) and are left
 * alone; stage 5 of the plan deals with them.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#232)
 * @see         .claude/plans/retention-and-encryption-plan.md - section 4, "Keeping times"
 * @see         _includes/cron/process_email_queue.php - Step 16 runs this
 * @see         _includes/cli/code_retention.php - run it by hand, or --dry-run
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';

// ==============================================================================
// 🎚️ The settings (all shared by every copy, changed on the live site only)
// ==============================================================================

/** 🙈 Days a code made without an account is kept (decision 0108). */
const CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS = 'code_keep_anonymous_days';

/** 👤 Days an account's unsaved code is kept when it has chosen nothing (decision 0109). -1 = until deleted. */
const CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS = 'code_keep_account_days';

/** 📏 The shortest and longest an account may choose. */
const CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS = 'code_keep_shortest_days';
const CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS  = 'code_keep_longest_days';

/** ♾️ May an account choose "until deleted"? */
const CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED = 'code_keep_until_deleted_allowed';

/** 🔢 What applies while a setting has no saved row. */
const CUERCODE_CODE_KEEP_ANONYMOUS_DAYS_DEFAULT = 30;
const CUERCODE_CODE_KEEP_ACCOUNT_DAYS_DEFAULT   = 30;
const CUERCODE_CODE_KEEP_SHORTEST_DAYS_DEFAULT  = 1;
const CUERCODE_CODE_KEEP_LONGEST_DAYS_DEFAULT   = 3650;
const CUERCODE_CODE_KEEP_UNTIL_DELETED_DEFAULT  = 1;

/** 📐 The numbers a setting may hold. */
const CUERCODE_CODE_KEEP_MIN_DAYS = 1;
const CUERCODE_CODE_KEEP_MAX_DAYS = 3650;

/** ♾️ "Until deleted", as -1 means "no limit" elsewhere (limitFor()). */
const CUERCODE_CODE_KEEP_UNTIL_DELETED = -1;

// ==============================================================================
// 🧰 The job's own limits and names
// ==============================================================================

/** 🧮 Most codes deleted, and longest time spent (seconds), in one run. */
const CUERCODE_CODE_RETENTION_BATCH   = 200;
const CUERCODE_CODE_RETENTION_SECONDS = 20;

/** 📦 Codes set aside before their pictures are removed together. */
const CUERCODE_CODE_RETENTION_GROUP = 50;

/** 🧮 Most waiting dates brought forward in one run. */
const CUERCODE_CODE_RETENTION_SHORTEN_BATCH = 1000;

/** 🧹 The daily sweep: how old a file must be (seconds), and files looked up at a time. */
const CUERCODE_CODE_SWEEP_FILE_AGE = 172800;
const CUERCODE_CODE_SWEEP_BATCH    = 500;

/** 🔒 One run at a time for each copy (dynamicQrJobLock()). */
const CUERCODE_CODE_RETENTION_LOCK_PREFIX = 'cuercode_code_keep:';

/** 📒 Notes in the small state table (tblHumanCheckState), one set per copy. */
const CUERCODE_JOB_CODE_RETENTION_RAN_KEY     = 'job:code_retention_ran';
const CUERCODE_JOB_CODE_RETENTION_DELETED_KEY = 'job:code_retention_deleted';
const CUERCODE_JOB_CODE_SWEEP_KEY             = 'job:code_sweep_ran';

// ==============================================================================
// 📖 Reading the settings
// ==============================================================================

/**
 * 🔢 A number of days as stored, or null when it is not one. PURE. Written only
 *    the plain way ("30"), so "030", "30.5", "1e3", "" and "0" are not days.
 *
 * @param string|null $raw         The stored text
 * @param bool        $untilDeleted May it be -1 (until deleted)?
 * @return int|null
 */
function codeKeepParseDays(?string $raw, bool $untilDeleted = false): ?int
{
    if ($raw === null) {
        return null;
    }
    $text = trim($raw);
    if ($untilDeleted && $text === (string) CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        return CUERCODE_CODE_KEEP_UNTIL_DELETED;
    }
    if (preg_match('/^[1-9][0-9]{0,3}$/D', $text) !== 1) {
        return null;
    }
    $days = (int) $text;
    if ($days < CUERCODE_CODE_KEEP_MIN_DAYS || $days > CUERCODE_CODE_KEEP_MAX_DAYS) {
        return null;
    }

    return $days;
}

/**
 * 🧮 The five settings from their stored rows. PURE. A setting with no row uses
 *    its default ('stored' is then false); a row that makes no sense gives the
 *    value null, NEVER the default: somebody set something there, and guessing
 *    could delete codes too soon.
 *
 * @param array<string, string|null> $rows settingKey => settingValue, for the rows that exist
 * @return array<string, array{value: int|null, stored: bool}>
 */
function codeKeepSettingsFromRows(array $rows): array
{
    $defaults = [
        CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS => CUERCODE_CODE_KEEP_ANONYMOUS_DAYS_DEFAULT,
        CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS   => CUERCODE_CODE_KEEP_ACCOUNT_DAYS_DEFAULT,
        CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS  => CUERCODE_CODE_KEEP_SHORTEST_DAYS_DEFAULT,
        CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS   => CUERCODE_CODE_KEEP_LONGEST_DAYS_DEFAULT,
        CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED  => CUERCODE_CODE_KEEP_UNTIL_DELETED_DEFAULT,
    ];

    $settings = [];
    foreach ($defaults as $key => $default) {
        if (!array_key_exists($key, $rows)) {
            $settings[$key] = ['value' => $default, 'stored' => false];
            continue;
        }
        $value = null;
        if ($key === CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED) {
            if ($rows[$key] === '0' || $rows[$key] === '1') {
                $value = (int) $rows[$key];
            }
        } else {
            $value = codeKeepParseDays($rows[$key], $key === CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS);
        }
        $settings[$key] = ['value' => $value, 'stored' => true];
    }

    return $settings;
}

/**
 * 📖 The five settings, read fresh from the database.
 *
 * Read directly, not through getConfig(), because getConfig() hands back its
 * default when the read fails, and "cannot tell" must never become "30 days".
 * They are shared by every copy, so tblSettings holds the ones that apply.
 *
 * @return array<string, array{value: int|null, stored: bool}>|null Null when
 *         they could not be read
 */
function codeKeepSettings(): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `settingKey` IN (?, ?, ?, ?, ?)',
            'sssss',
            [
                CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS,
                CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS,
                CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS,
                CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS,
                CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED,
            ]
        );
        $rows = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[(string) $row['settingKey']] = $row['settingValue'];
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return codeKeepSettingsFromRows($rows);
}

// ==============================================================================
// 🗓️ The date a new code gets
// ==============================================================================

/**
 * 🧠 Which rule applies to a new code, and how many days it gives. PURE.
 *
 *   'dynamic'   - a dynamic code's picture: never dated;
 *   'anonymous' - nobody is known to have made it;
 *   'account'   - an account or an API key made it: the account's own choice
 *                 (within the limits), else the site's default.
 *
 * @param string                                                   $typeName The code's type
 * @param bool                                                     $hasMaker An account or an API key made it
 * @param array<string, array{value: int|null, stored: bool}>|null $settings From codeKeepSettings()
 * @param int|null                                                 $choice   The account's own choice (null: none)
 * @return array{rule: string|null, days: int|null} rule null: it could not be
 *         worked out, so the code gets no date and is kept; days null: no date
 */
function codeKeepWorkOut(string $typeName, bool $hasMaker, ?array $settings, ?int $choice): array
{
    if (strtolower(trim($typeName)) === 'dynamic_url') {
        return ['rule' => 'dynamic', 'days' => null];
    }

    $unknown = ['rule' => null, 'days' => null];
    if ($settings === null) {
        return $unknown;
    }

    if (!$hasMaker) {
        $days = $settings[CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS]['value'];
        if ($days === null) {
            return $unknown;
        }
        return ['rule' => 'anonymous', 'days' => $days];
    }

    if ($choice === null) {
        $days = $settings[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS]['value'];
        if ($days === null) {
            return $unknown;
        }
    } else {
        // 📏 The account's choice, held to the limits as they are now.
        $shortest = $settings[CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS]['value'];
        $longest  = $settings[CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS]['value'];
        $forever  = $settings[CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED]['value'];
        if ($shortest === null || $longest === null || $forever === null) {
            return $unknown;
        }
        if ($choice === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
            $days = $longest;
            if ($forever === 1) {
                $days = CUERCODE_CODE_KEEP_UNTIL_DELETED;
            }
        } elseif ($choice < CUERCODE_CODE_KEEP_MIN_DAYS) {
            return $unknown;
        } else {
            $days = max($shortest, min($choice, $longest));
        }
    }

    if ($days === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        return ['rule' => 'account', 'days' => null];
    }

    return ['rule' => 'account', 'days' => $days];
}

/**
 * 🗓️ codeKeepWorkOut() for a code being made now. Asked before the code's own
 *    transaction. Never throws: whatever cannot be read means "no date".
 *
 * @param string                                $typeName The code's type
 * @param array{userID: int|null, apiKeyID: int|null} $actor From requestActor()
 * @return array{rule: string|null, days: int|null}
 */
function codeKeepForNew(string $typeName, array $actor): array
{
    $choice   = null;
    $settings = codeKeepSettings();

    if ($settings !== null && $actor['userID'] !== null) {
        try {
            $stmt = dbQuery('SELECT `codeKeepDays` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [(int) $actor['userID']]);
            $row  = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($row) && $row['codeKeepDays'] !== null) {
                $choice = (int) $row['codeKeepDays'];
            }
        } catch (\Throwable $e) {
            $settings = null;
        }
    }

    $worked = codeKeepWorkOut($typeName, ($actor['userID'] !== null || $actor['apiKeyID'] !== null), $settings, $choice);
    if ($worked['rule'] === null && function_exists('logError')) {
        logError('warning', 'How long a new code is kept could not be worked out, so it has no date and is kept', 'type: ' . $typeName);
    }

    return $worked;
}

// ==============================================================================
// 🔎 What the job may delete
// ==============================================================================

/**
 * 🧱 Has upgrade 0047 added the columns this needs? A failed question THROWS,
 *    so "cannot tell" is reported and never taken for an answer.
 *
 * @return bool
 */
function codeRetentionColumnsReady(): bool
{
    $stmt = dbQuery(
        'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` '
        . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN (?, ?, ?)',
        'ssss',
        ['tblQRCodes', 'keepUntil', 'keepRule', 'siteCopy']
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) && (int) $row['found'] === 3;
}

/**
 * 🧭 Whose codes this copy may act on. PURE. Live: every copy's (they share one
 *    database and one picture folder). A test site: only codes made on it. A
 *    copy that cannot tell which it is: none (decision 0085).
 *
 * @param string $copy The copy
 * @return array{sql: string, types: string, params: array<int, string>}
 */
function codeRetentionOwnSql(string $copy): array
{
    if ($copy === 'live') {
        return ['sql' => '', 'types' => '', 'params' => []];
    }
    if (!siteCopyIsKnown($copy)) {
        return ['sql' => ' AND 1 = 0', 'types' => '', 'params' => []];
    }

    return ['sql' => ' AND `tblQRCodes`.`siteCopy` = ?', 'types' => 's', 'params' => [$copy]];
}

/**
 * ⏳ The condition "this code's time has passed and it may be deleted". PURE.
 *    The date alone is not enough: the code must be unsaved, with a rule that
 *    dates codes, and nothing to do with a dynamic code. (A copy still running
 *    an older program saves a code without clearing its date, so the owner is
 *    looked at too.)
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function codeRetentionDueSql(): string
{
    return '`tblQRCodes`.`keepUntil` IS NOT NULL AND `tblQRCodes`.`keepUntil` <= NOW() '
        . 'AND `tblQRCodes`.`userID` IS NULL '
        . "AND `tblQRCodes`.`keepRule` IN ('anonymous', 'account', 'chosen') "
        . "AND `tblQRCodes`.`qrTypeID` NOT IN (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url') "
        . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)';
}

/**
 * 🧽 The columns that hold what a code contains, emptied (an UPDATE's SET
 *    list). What stays is the bare record: number, id, type, format, dates;
 *    and a picture path, as the mark that its files are still to be removed
 *    (dynamicQrRemovePictureFiles() forgets it once they are all gone).
 *
 * @return string
 */
function codeRetentionBlankSql(): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    $sealed = '';
    if (contentStoreReady()) {
        $sealed = '`contentSealed` = NULL, `contentKeyID` = NULL, ';
    }

    return "`qrPayload` = '', `qrOptions` = '{}', `qrInputData` = NULL, " . $sealed
        . '`qrLabel` = NULL, `qrFrameLabel` = NULL, `qrLogoPath` = NULL, `isPublic` = 0, '
        . '`requestIP` = NULL, `userAgent` = NULL, '
        . "`qrFilePath` = COALESCE(NULLIF(`qrFilePath`, ''), CONCAT('qrcodes/', LOWER(`qrUUID`), '.', LOWER(`qrOutputFormat`)))";
}

// ==============================================================================
// 🗑️ Deleting codes whose time has passed
// ==============================================================================
//
// In three steps, so that nobody can ever end up with half a code:
//   1. codeRetentionSetAside(): with the record LOCKED, everything is checked
//      again, and the code is set aside (deletedAt) and emptied. From here a
//      save, a download and a redraw all find nothing. A save that got there
//      first has cleared the date, so the check fails and the code is kept.
//   2. dynamicQrRemovePictureFiles(): every picture file of the code goes. If
//      one cannot be removed, or the folder cannot be listed, the record keeps
//      its path as a mark and the next run tries again.
//   3. codeRetentionDeleteRow(): a record with no mark left is deleted, by a
//      statement that itself leaves out anything linked to a dynamic code (the
//      database would otherwise just unlink it).

/**
 * 🧽 Step 1: check one code again with its record locked, then set it aside and
 *    empty it.
 *
 * @param int    $qrID The code
 * @param string $copy The copy acting
 * @return bool False when it may not be deleted after all: nothing was changed
 */
function codeRetentionSetAside(int $qrID, string $copy): bool
{
    $own = codeRetentionOwnSql($copy);
    $db  = getDB();

    $db->begin_transaction();
    try {
        $stmt = dbQuery(
            'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE `tblQRCodes`.`qrID` = ? AND ' . codeRetentionDueSql() . $own['sql'] . ' FOR UPDATE',
            'i' . $own['types'],
            array_merge([$qrID], $own['params'])
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // 🔗 Asked again on its own with a lock: the question inside the query
        //    above may be answered from a moment earlier. While the record is
        //    locked no dynamic code can be linked to it.
        $linked = null;
        if (is_array($row)) {
            $stmt   = dbQuery('SELECT `redirectID` FROM `tblQRRedirects` WHERE `qrID` = ? LIMIT 1 LOCK IN SHARE MODE', 'i', [$qrID]);
            $linked = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if (!is_array($row) || is_array($linked)) {
            $db->rollback();
            return false;
        }

        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `deletedAt` = COALESCE(`deletedAt`, NOW()), ' . codeRetentionBlankSql() . ' WHERE `qrID` = ?',
            'i',
            [$qrID]
        );
        $stmt->close();
        $db->commit();
    } catch (\Throwable $e) {
        try {
            $db->rollback();
        } catch (\Throwable $rollbackError) {
            // 📌 The connection is gone: the server undoes it anyway.
            unset($rollbackError);
        }
        throw $e;
    }

    return true;
}

/**
 * 🗑️ Step 3: delete one record that was set aside and has no picture left.
 *
 * @param int    $qrID The code
 * @param string $copy The copy acting
 * @return bool False when it stays (its mark is still there)
 */
function codeRetentionDeleteRow(int $qrID, string $copy): bool
{
    $own  = codeRetentionOwnSql($copy);
    $stmt = dbQuery(
        'DELETE FROM `tblQRCodes` WHERE `tblQRCodes`.`qrID` = ? AND `tblQRCodes`.`deletedAt` IS NOT NULL '
        . 'AND `tblQRCodes`.`qrFilePath` IS NULL AND ' . codeRetentionDueSql() . $own['sql'],
        'i' . $own['types'],
        array_merge([$qrID], $own['params'])
    );
    $deleted = $stmt->affected_rows;
    $stmt->close();

    return $deleted === 1;
}

/**
 * 🗑️ A member deletes one of their saved codes: its contents and picture go at
 *    once and a bare record stays, as when an account is erased. A picture file
 *    that cannot be removed now is tried again by the every-minute job
 *    (dynamicQrRetryErasedPictureFiles()).
 *
 * A database error throws: nothing was deleted.
 *
 * @param int $qrID   The code
 * @param int $userID The member who saved it
 * @return bool False when it was not theirs or had already been deleted
 */
function codeRetentionDeleteSaved(int $qrID, int $userID): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    $clearDate = '';
    if (qrSiteCopyColumnReady()) {
        // 📌 No date: the bare record stays, so the job must not see it.
        $clearDate = '`keepUntil` = NULL, ';
    }

    $stmt = dbQuery(
        'UPDATE `tblQRCodes` SET `deletedAt` = NOW(), ' . $clearDate . codeRetentionBlankSql()
        . ' WHERE `qrID` = ? AND `userID` = ? AND `deletedAt` IS NULL',
        'ii',
        [$qrID, $userID]
    );
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        return false;
    }

    // 🖼️ Every picture file of this code.
    dynamicQrRemovePictureFiles([$qrID]);

    return true;
}

// ==============================================================================
// ⏩ A shorter time for codes made without an account
// ==============================================================================

/**
 * ⏩ When a Global Admin has shortened the time for codes made without an
 *    account, bring the waiting dates forward to match. A longer time changes
 *    nothing here: those people were told the shorter one. Accounts' codes are
 *    never touched.
 *
 * Only a value that is really saved, and really read, is used. Otherwise
 * nothing is changed.
 *
 * @param string $copy  The copy acting
 * @param bool   $apply False to count only
 * @return int Dates brought forward (or that would be)
 */
function codeRetentionBringForward(string $copy, bool $apply = true): int
{
    $settings = codeKeepSettings();
    if ($settings === null) {
        return 0;
    }
    $setting = $settings[CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS];
    if ($setting['stored'] !== true || $setting['value'] === null) {
        return 0;
    }
    $days = $setting['value'];

    $own    = codeRetentionOwnSql($copy);
    $waits  = "`tblQRCodes`.`keepRule` = 'anonymous' AND `tblQRCodes`.`userID` IS NULL AND `tblQRCodes`.`deletedAt` IS NULL "
        . 'AND `tblQRCodes`.`keepUntil` > NOW() AND `tblQRCodes`.`keepUntil` > DATE_ADD(`tblQRCodes`.`createdAt`, INTERVAL ? DAY)' . $own['sql'];
    $types  = 'i' . $own['types'];
    $values = array_merge([$days], $own['params']);

    if (!$apply) {
        $stmt = dbQuery('SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . $waits, $types, $values);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int) $row['total'];
    }

    // 📌 Found first without a lock, then changed by number: one UPDATE over
    //    the whole range would lock every waiting code, every minute.
    $stmt = dbQuery('SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE ' . $waits . ' LIMIT ' . CUERCODE_CODE_RETENTION_SHORTEN_BATCH, $types, $values);
    $ids  = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
    $stmt->close();

    $changed = 0;
    foreach (array_chunk($ids, 100) as $chunk) {
        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `keepUntil` = DATE_ADD(`createdAt`, INTERVAL ? DAY), `updatedAt` = `updatedAt` '
            . 'WHERE `tblQRCodes`.`qrID` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') AND ' . $waits,
            'i' . str_repeat('i', count($chunk)) . $types,
            array_merge([$days], $chunk, $values)
        );
        $changed += $stmt->affected_rows;
        $stmt->close();
    }

    return $changed;
}

// ==============================================================================
// ⏱️ The job
// ==============================================================================

/**
 * ⏱️ One run: bring dates forward if asked to, then delete codes whose time has
 *    passed. Running it again straight away changes nothing.
 *
 * @param bool        $dryRun True to count only: nothing is changed
 * @param string|null $copy   null = this copy
 * @param int         $limit  Most codes to delete
 * @return array{ok: bool, skipped: string, due: int, forward: int, deleted: int, stuck: int, kept: int}
 *         skipped: '', 'copy_unknown', 'upgrade' (0047 is not applied) or 'busy'
 */
function codeRetentionRun(bool $dryRun = false, ?string $copy = null, int $limit = CUERCODE_CODE_RETENTION_BATCH): array
{
    $result = ['ok' => true, 'skipped' => '', 'due' => 0, 'forward' => 0, 'deleted' => 0, 'stuck' => 0, 'kept' => 0];
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyIsKnown($copy)) {
        $result['skipped'] = 'copy_unknown';
        return $result;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    $locked = false;
    try {
        if (!codeRetentionColumnsReady()) {
            $result['skipped'] = 'upgrade';
            return $result;
        }

        if (!$dryRun) {
            $locked = dynamicQrJobLock(CUERCODE_CODE_RETENTION_LOCK_PREFIX, true);
            if (!$locked) {
                $result['skipped'] = 'busy';
                return $result;
            }
        }

        $result['forward'] = codeRetentionBringForward($copy, !$dryRun);
        $result['due']     = codeRetentionCountDue($copy);
        if ($dryRun) {
            return $result;
        }

        // 🔀 In random order, so codes whose picture is stuck cannot keep the
        //    others waiting.
        $own  = codeRetentionOwnSql($copy);
        $stmt = dbQuery(
            'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE ' . codeRetentionDueSql() . $own['sql'] . ' ORDER BY RAND() LIMIT ' . max(1, $limit),
            $own['types'],
            $own['params']
        );
        $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
        $stmt->close();

        $stopAt = microtime(true) + CUERCODE_CODE_RETENTION_SECONDS;
        // 📦 In small groups, because removing pictures lists the folder.
        foreach (array_chunk($ids, CUERCODE_CODE_RETENTION_GROUP) as $group) {
            $aside = [];
            foreach ($group as $qrID) {
                if (microtime(true) >= $stopAt) {
                    break;
                }
                if (codeRetentionSetAside($qrID, $copy)) {
                    $aside[] = $qrID;
                } else {
                    $result['kept']++;
                }
            }
            dynamicQrRemovePictureFiles($aside, false);
            foreach ($aside as $qrID) {
                if (codeRetentionDeleteRow($qrID, $copy)) {
                    $result['deleted']++;
                } else {
                    $result['stuck']++;
                }
            }
            if (microtime(true) >= $stopAt) {
                break;
            }
        }
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Deleting codes whose time has passed stopped part-way', get_class($e));
        }
    } finally {
        if ($locked) {
            dynamicQrJobLock(CUERCODE_CODE_RETENTION_LOCK_PREFIX, false);
        }
    }

    // 📒 What a Global Admin sees on the admin home page.
    if ($result['ok']) {
        codeRetentionNote(CUERCODE_JOB_CODE_RETENTION_RAN_KEY, 'ran', $copy);
    }
    if ($result['deleted'] > 0) {
        codeRetentionNote(CUERCODE_JOB_CODE_RETENTION_DELETED_KEY, (string) $result['deleted'], $copy);
        if (function_exists('logActivity')) {
            logActivity('qr_codes_expired', 'Deleted ' . $result['deleted'] . ' QR code(s) whose keeping time had passed', 'qr_code', null, ['deleted' => $result['deleted']]);
        }
    }

    return $result;
}

/**
 * 🔢 How many codes may be deleted now.
 *
 * @param string $copy        The copy asking
 * @param int    $lateMinutes Only those whose date passed at least this long ago
 * @return int
 */
function codeRetentionCountDue(string $copy, int $lateMinutes = 0): int
{
    $own  = codeRetentionOwnSql($copy);
    $stmt = dbQuery(
        'SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . codeRetentionDueSql()
        . ' AND `tblQRCodes`.`keepUntil` <= DATE_SUB(NOW(), INTERVAL ? MINUTE)' . $own['sql'],
        'i' . $own['types'],
        array_merge([$lateMinutes], $own['params'])
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) $row['total'];
}

/**
 * 🗣️ A run in plain words. PURE.
 *
 * @param array<string, mixed> $result From codeRetentionRun()
 * @param bool                 $dryRun It only counted
 * @return array{lines: array<int, string>, problems: array<int, string>}
 */
function codeRetentionLines(array $result, bool $dryRun = false): array
{
    $words  = ['lines' => [], 'problems' => []];
    $prefix = 'CueRCode keeping times: ';

    if ($result['skipped'] === 'copy_unknown') {
        $words['problems'][] = $prefix . 'nothing was done, because this copy of the site cannot tell which copy it is.';
        return $words;
    }
    if ($result['ok'] !== true) {
        $words['problems'][] = $prefix . 'stopped by a database problem - see the error log. What was not done is tried again.';
    }
    if ($result['skipped'] === 'upgrade') {
        $words['lines'][] = $prefix . 'nothing to do until database upgrade 0047 is applied.';
        return $words;
    }
    if ($result['skipped'] === 'busy') {
        $words['lines'][] = $prefix . 'an earlier run is still working, so this one left it to it.';
        return $words;
    }

    if ($dryRun) {
        $words['lines'][] = $prefix . (int) $result['due'] . ' code(s) would be deleted now, and ' . (int) $result['forward']
            . ' waiting date(s) would be brought forward first (which can add to the codes to delete). Nothing was changed.';
        return $words;
    }

    if ($result['forward'] > 0) {
        $words['lines'][] = $prefix . (int) $result['forward'] . ' waiting date(s) brought forward to the shorter time.';
    }
    if ($result['deleted'] > 0) {
        $words['lines'][] = $prefix . (int) $result['deleted'] . ' code(s) whose time had passed were deleted.';
    }
    if ($result['stuck'] > 0) {
        $words['problems'][] = $prefix . (int) $result['stuck'] . ' code(s) could not be deleted because their picture could not be removed. They are tried again every minute.';
    }

    return $words;
}

// ==============================================================================
// 🧹 Pictures no record knows
// ==============================================================================

/**
 * 🧹 Remove picture files, more than 2 days old, that no record knows. The live
 *    copy only: the folder is shared by every copy.
 *
 * A code's record is always written before its picture, so an old file with no
 * record can never get one. If NONE of a batch of files has a record, the
 * database is probably the wrong one (or was just restored), so nothing more is
 * removed and it says so.
 *
 * @param string|null $copy null = this copy
 * @param int         $batch Files looked up at a time
 * @return array{ok: bool, skipped: string, checked: int, removed: int, warning: string}
 */
function codeRetentionSweepStrayFiles(?string $copy = null, int $batch = CUERCODE_CODE_SWEEP_BATCH): array
{
    $result = ['ok' => true, 'skipped' => '', 'checked' => 0, 'removed' => 0, 'warning' => ''];
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyRunsSharedJobs($copy)) {
        $result['skipped'] = 'not_live';
        return $result;
    }

    // 📁 The folder must really be inside the uploads folder.
    $rootReal = realpath(uploadsRoot());
    $folder   = realpath(uploadsFolder('qrcodes'));
    if ($rootReal === false || $folder === false || !str_starts_with($folder, $rootReal . DIRECTORY_SEPARATOR)) {
        $result['skipped'] = 'no_folder';
        return $result;
    }
    $names = @scandir($folder);
    if ($names === false) {
        $result['ok'] = false;
        return $result;
    }

    $old     = [];
    $tooNew  = time() - CUERCODE_CODE_SWEEP_FILE_AGE;
    foreach ($names as $name) {
        $uuid = uploadsPictureFileUuid($name);
        $path = $folder . DIRECTORY_SEPARATOR . $name;
        if ($uuid === null || is_link($path) || !is_file($path)) {
            continue;
        }
        $changed = @filemtime($path);
        if ($changed === false || $changed > $tooNew) {
            continue;
        }
        $old[] = ['name' => $name, 'uuid' => $uuid];
    }
    if ($old === []) {
        return $result;
    }

    // 🔀 Mixed, so a run that stops for time starts somewhere else next day. A
    //    few files left over join the batch before them: one stray on its own
    //    must not look like a wrong database.
    shuffle($old);
    $batches = array_chunk($old, max(1, $batch));
    $last    = count($batches) - 1;
    if ($last > 0 && count($batches[$last]) < $batch) {
        $batches[$last - 1] = array_merge($batches[$last - 1], $batches[$last]);
        unset($batches[$last]);
    }

    $stopAt = microtime(true) + CUERCODE_CODE_RETENTION_SECONDS;
    try {
        foreach ($batches as $files) {
            if (microtime(true) >= $stopAt) {
                break;
            }
            $marks    = implode(', ', array_fill(0, count($files), '?'));
            $relative = [];
            foreach ($files as $file) {
                $relative[] = 'qrcodes/' . $file['name'];
            }

            // 🔎 Known by its id, or by being some record's stored path.
            $known = [];
            $stmt  = dbQuery('SELECT `qrUUID` FROM `tblQRCodes` WHERE `qrUUID` IN (' . $marks . ')', str_repeat('s', count($files)), array_column($files, 'uuid'));
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $known[strtolower((string) $row['qrUUID'])] = true;
            }
            $stmt->close();
            $stmt = dbQuery('SELECT `qrFilePath` FROM `tblQRCodes` WHERE `qrFilePath` IN (' . $marks . ')', str_repeat('s', count($files)), $relative);
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $known[(string) $row['qrFilePath']] = true;
            }
            $stmt->close();

            $result['checked'] += count($files);
            if ($known === []) {
                $result['warning'] = 'none of ' . count($files) . ' stored picture files checked has a record in this database, so none was removed. '
                    . 'Check that the site is connected to the right database.';
                break;
            }

            foreach ($files as $file) {
                if (isset($known[$file['uuid']]) || isset($known['qrcodes/' . $file['name']])) {
                    continue;
                }
                if (@unlink($folder . DIRECTORY_SEPARATOR . $file['name'])) {
                    $result['removed']++;
                }
            }
        }
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Looking for picture files with no record stopped part-way', get_class($e));
        }
    }

    if ($result['warning'] !== '' && function_exists('logError')) {
        logError('warning', 'Picture files with no record were not removed', $result['warning']);
    }

    return $result;
}

/**
 * 📅 Is the daily sweep due? It is noted BEFORE it runs, so a fault cannot
 *    repeat it every minute. When the note cannot be read or written, no.
 *
 * @param string|null $copy null = this copy
 * @return bool True: run it now (and it has been noted)
 */
function codeRetentionSweepIsDue(?string $copy = null): bool
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyRunsSharedJobs($copy)) {
        return false;
    }

    try {
        $note = codeRetentionReadNote(CUERCODE_JOB_CODE_SWEEP_KEY, $copy);
    } catch (\Throwable $e) {
        return false;
    }
    if ($note !== null && $note['ago'] < 86400) {
        return false;
    }

    return codeRetentionNote(CUERCODE_JOB_CODE_SWEEP_KEY, 'ran', $copy);
}

// ==============================================================================
// 📒 Notes, and what a Global Admin sees
// ==============================================================================

/**
 * 📒 Keep a note, with the time, in the small state table (upgrade 0005).
 *
 * @param string $key   A CUERCODE_JOB_CODE_* key
 * @param string $value At most 32 characters
 * @param string $copy  The copy
 * @return bool False when it could not be kept
 */
function codeRetentionNote(string $key, string $value, string $copy): bool
{
    try {
        $stmt = dbQuery(
            'INSERT INTO `tblHumanCheckState` (`stateKey`, `stateValue`, `checkedAt`) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE `stateValue` = ?, `checkedAt` = NOW()',
            'sss',
            [siteCopyScopedName($key, $copy), $value, $value]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    return true;
}

/**
 * 📒 Read a note. A database problem throws.
 *
 * @param string $key  A CUERCODE_JOB_CODE_* key
 * @param string $copy The copy
 * @return array{value: string, at: string, ago: int}|null Null: there is none
 */
function codeRetentionReadNote(string $key, string $copy): ?array
{
    $stmt = dbQuery(
        'SELECT `stateValue`, `checkedAt`, TIMESTAMPDIFF(SECOND, `checkedAt`, NOW()) AS `ago` FROM `tblHumanCheckState` WHERE `stateKey` = ? LIMIT 1',
        's',
        [siteCopyScopedName($key, $copy)]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return null;
    }

    return ['value' => (string) $row['stateValue'], 'at' => (string) $row['checkedAt'], 'ago' => (int) $row['ago']];
}

/**
 * 👀 What the admin home page shows about this copy's deletions.
 *
 * @param string|null $copy null = this copy
 * @return array{ready: bool, lastRun: array<string, mixed>|null, lastDeleted: array<string, mixed>|null, overdue: int}|null
 *         Null when it could not be read. overdue: codes whose date passed more
 *         than an hour ago and that are still here
 */
function codeRetentionStatus(?string $copy = null): ?array
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    try {
        if (!codeRetentionColumnsReady()) {
            return ['ready' => false, 'lastRun' => null, 'lastDeleted' => null, 'overdue' => 0];
        }
        return [
            'ready'       => true,
            'lastRun'     => codeRetentionReadNote(CUERCODE_JOB_CODE_RETENTION_RAN_KEY, $copy),
            'lastDeleted' => codeRetentionReadNote(CUERCODE_JOB_CODE_RETENTION_DELETED_KEY, $copy),
            'overdue'     => codeRetentionCountDue($copy, 60),
        ];
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * 🔏 The numbers the privacy page states: the times in force now, or null for
 *    one that does not apply or could not be read (the page then gives none).
 *
 * @return array{active: bool, anonymousDays: int|null, accountDays: int|null, accountUntilDeleted: bool}
 */
function codeKeepPrivacyFacts(): array
{
    $facts = ['active' => false, 'anonymousDays' => null, 'accountDays' => null, 'accountUntilDeleted' => false];
    try {
        if (!function_exists('dbQuery') || !codeRetentionColumnsReady()) {
            return $facts;
        }
    } catch (\Throwable $e) {
        return $facts;
    }
    $facts['active'] = true;

    $settings = codeKeepSettings();
    if ($settings === null) {
        return $facts;
    }
    $facts['anonymousDays'] = $settings[CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS]['value'];
    $facts['accountDays']   = $settings[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS]['value'];
    if ($facts['accountDays'] === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        $facts['accountDays']         = null;
        $facts['accountUntilDeleted'] = true;
    }

    return $facts;
}
