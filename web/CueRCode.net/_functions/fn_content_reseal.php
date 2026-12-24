<?php
/**
 * ==============================================================================
 * 🔁 CueRCode - Encrypting older codes, and moving codes to a new key (#232)
 * ==============================================================================
 *
 * Path: _functions/fn_content_reseal.php
 *
 * WHAT IT DOES (plain English):
 *   New codes are stored encrypted while the "every copy is ready" switch is
 *   on (fn_content_store.php). The every-minute job runs contentResealRun()
 *   to bring everything older into line, a few records at a time:
 *     - a readable (plain) code, its style and its picture are encrypted;
 *     - so is the style kept with a dynamic code (decision 0113);
 *     - anything encrypted with an older key is encrypted again with the
 *       current one, so that the older key can be retired;
 *     - codes that were deleted, or that belong to an erased account, are not
 *       encrypted but cleared, as deleting and erasing do today;
 *     - old codes that never had a last day, and whose maker is not known, are
 *       given one (codeRetentionDateOldCodes()).
 *   It also notes which content keys this copy holds, so that a Global Admin
 *   can see on /admin/code-encryption/ whether every copy has the same ones.
 *
 * ⚠️ THIS FILE REWRITES PEOPLE'S CODES. Its rules, all on the side of keeping:
 *   1. Nothing at all is changed while the switch is off or cannot be read,
 *      while this copy lacks (or cannot prove) any key in use, while the
 *      copies are not all shown to use the same current key, or while the
 *      clocks differ. Only live records the phrase keys are compared with.
 *   2. The new picture is a NEW file, read back from the disk and opened, and
 *      the new bundle is opened, before anything is switched.
 *   3. The switch is made with the record LOCKED, and only if every column
 *      that matters, and the old picture's bytes, are still as they were read.
 *   4. The old picture goes only after the switch is safely stored.
 *   5. Anything that cannot be opened, or does not make sense, is left exactly
 *      as it is and counted. A picture that cannot be used is left too, but
 *      does not keep the contents of its code readable.
 *   6. A test site touches only what was made on it, and a copy that cannot
 *      tell which copy it is touches nothing.
 *   Stopping at any moment is safe: a record is either as it was or switched,
 *   and a spare file left behind is a leftover the daily tidy-up removes.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#232)
 * @see         .claude/plans/retention-and-encryption-plan.md - stage 5
 * @see         _includes/cron/process_email_queue.php - Step 17 runs this
 * @see         public_html/admin/code-encryption/index.php - what a Global Admin sees
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';

// ==============================================================================
// 🧰 Limits and names
// ==============================================================================

/** 🧮 Most records of each kind handled, and longest time spent (seconds), in one run. */
const CUERCODE_CONTENT_RESEAL_BATCH   = 200;
const CUERCODE_CONTENT_RESEAL_SECONDS = 20;

/** 📦 Records looked at together before each is handled on its own. */
const CUERCODE_CONTENT_RESEAL_GROUP = 50;

/** 🐣 A code younger than this (minutes) may still be being written: it is left until later. */
const CUERCODE_CONTENT_RESEAL_MIN_AGE = 10;

/** 🖼️ The largest picture handled (bytes): encrypting needs about six times this in memory. */
const CUERCODE_CONTENT_RESEAL_MAX_FILE = 16777216;

/** 🔒 The same for an encrypted file, which is about a third larger than its picture: 1.4 times. */
const CUERCODE_CONTENT_RESEAL_MAX_SEALED = 23488102;

/** 🔎 Finished records opened again in one run, and seconds between two rounds through all of them. */
const CUERCODE_CONTENT_RESEAL_OPEN_BATCH = 25;
const CUERCODE_CONTENT_RESEAL_OPEN_EVERY = 3600;

/** ⏳ Seconds between two looks through the whole picture folder. */
const CUERCODE_CONTENT_RESEAL_FILES_EVERY = 3600;

/** ⏱️ Longest time (seconds) the admin page spends counting files. */
const CUERCODE_CONTENT_RESEAL_COUNT_SECONDS = 4;

/** ⏱️ Longest time (seconds) the admin page spends looking for codes with no picture file. */
const CUERCODE_CONTENT_RESEAL_MISSING_SECONDS = 3;

/** 👂 A copy that reported within this time (seconds) must agree on the current key. */
const CUERCODE_CONTENT_COPY_HEARD = 86400;

/** 🕰️ A copy whose last deletion run is newer than its last word about its keys by more than this (seconds) runs an older program. */
const CUERCODE_CONTENT_COPY_OLDER = 3600;

/** 🔒 One run at a time for each copy (dynamicQrJobLock()). */
const CUERCODE_CONTENT_RESEAL_LOCK_PREFIX = 'cuercode_code_seal:';

/** 📒 Notes in the small state table, one set per copy (codeRetentionNote()). */
const CUERCODE_JOB_CONTENT_RESEAL_KEY = 'job:content_reseal';
const CUERCODE_JOB_CONTENT_FILES_KEY  = 'job:content_files';
/** 🧽 How many codes the last full search for leftover contents still found. */
const CUERCODE_JOB_CONTENT_CLEAR_KEY  = 'job:content_clear';
const CUERCODE_JOB_CONTENT_OPEN_KEY   = 'job:content_opened';
const CUERCODE_JOB_CONTENT_NOW_KEY    = 'job:content_key_now';
/** 🧾 Older log lines about links, looked through once an hour. */
const CUERCODE_JOB_CONTENT_LINES_KEY  = 'job:content_log_lines';
/** 🏷️ Followed by a key's name (at most 32 characters; the column holds 64). */
const CUERCODE_JOB_CONTENT_HELD_KEY   = 'job:content_key:';

/** 🏷️ Noted as the current key when there is none (never a possible key name). */
const CUERCODE_CONTENT_KEY_NONE = '(none)';

// ==============================================================================
// 🔑 Which keys does each copy hold?
// ==============================================================================

/**
 * 📣 Note which content keys this copy holds and which one it writes with.
 *    Only names and "the same or not" are noted, never a key.
 *
 * The live copy also records the check phrase of each key it holds, before
 * encryption is even switched on, so that a mistyped key on another copy shows
 * BEFORE anyone writes with it. Only live does, so a mistyped key on a test
 * site can never become the one the others are compared with.
 *
 * @param string $copy The copy
 * @return void
 */
function contentResealReportKeys(string $copy): void
{
    $current = contentStoreCurrentKey();
    $name    = CUERCODE_CONTENT_KEY_NONE;
    if ($current !== null) {
        $name = $current['name'];
    }

    $held = contentStoreKeys();
    foreach ($held as $heldName => $key) {
        if (siteCopyRunsSharedJobs($copy)) {
            contentStoreKeyReady($heldName, $key, true, $copy);
        }
        codeRetentionNote(CUERCODE_JOB_CONTENT_HELD_KEY . $heldName, contentStoreKeyState($heldName, $key), $copy);
    }

    // 🧹 A key this copy no longer holds is noted as gone.
    foreach (contentResealCopies() as $reported) {
        if ($reported['copy'] !== $copy) {
            continue;
        }
        foreach ($reported['held'] as $oldName => $state) {
            if (!isset($held[$oldName]) && $state !== 'gone') {
                codeRetentionNote(CUERCODE_JOB_CONTENT_HELD_KEY . $oldName, 'gone', $copy);
            }
        }
    }

    codeRetentionNote(CUERCODE_JOB_CONTENT_NOW_KEY, $name, $copy);
}

/**
 * 👂 What every copy last said about its keys. A database problem throws.
 *
 * @return array<int, array{copy: string, current: string, at: string, ago: int, held: array<string, string>}>
 *         current '' when the copy has not said; held: key name => 'same',
 *         'other', 'unchecked' or 'gone'
 */
function contentResealCopies(): array
{
    $stmt = dbQuery(
        'SELECT `stateKey`, `stateValue`, `checkedAt`, TIMESTAMPDIFF(SECOND, `checkedAt`, NOW()) AS `ago` FROM `tblHumanCheckState` WHERE `stateKey` LIKE ? ORDER BY `stateKey`',
        's',
        ['%job:content\\_key%']
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $copies = [];
    foreach (siteCopyNames() as $copy) {
        $found = ['copy' => $copy, 'current' => '', 'at' => '', 'ago' => 0, 'held' => []];
        $now   = siteCopyScopedName(CUERCODE_JOB_CONTENT_NOW_KEY, $copy);
        $held  = siteCopyScopedName(CUERCODE_JOB_CONTENT_HELD_KEY, $copy);
        foreach ($rows as $row) {
            $stateKey = (string) $row['stateKey'];
            if ($stateKey === $now) {
                $found['current'] = (string) $row['stateValue'];
                $found['at']      = (string) $row['checkedAt'];
                $found['ago']     = (int) $row['ago'];
            } elseif (str_starts_with($stateKey, $held)) {
                $found['held'][substr($stateKey, strlen($held))] = (string) $row['stateValue'];
            }
        }
        if ($found['current'] !== '') {
            $copies[] = $found;
        }
    }

    return $copies;
}

/**
 * ⚖️ Do all the copies heard from lately write with this key? PURE. While they
 *    differ, live would move a code to one key and a test site move it back,
 *    and a copy without the new key could not read what was moved.
 *
 * @param array<int, array{copy: string, current: string, at: string, ago: int, held: array<string, string>}> $copies From contentResealCopies()
 * @param string $name The key this copy writes with
 * @return string '' when they agree; otherwise plain words
 */
function contentResealCopiesProblem(array $copies, string $name): string
{
    foreach ($copies as $copy) {
        if ($copy['ago'] > CUERCODE_CONTENT_COPY_HEARD) {
            continue;
        }
        if ($copy['current'] !== $name) {
            return 'the ' . siteCopyLabel($copy['copy']) . ' copy writes with the content key "' . $copy['current'] . '" and this copy with "' . $name . '". Every copy needs the same key as the first one in its list, with the old one kept after it. ' . CUERCODE_CONTENT_KEEP_KEYS;
        }
        $state = '';
        if (isset($copy['held'][$name])) {
            $state = $copy['held'][$name];
        }
        if ($state === 'unchecked') {
            return 'the ' . siteCopyLabel($copy['copy']) . ' copy has not compared its content key "' . $name . '" with the live copy\'s yet. It does so by itself when its every-minute job next runs.';
        }
        // 📌 Anything but "the same" is not agreement.
        if ($state !== 'same') {
            return 'the ' . siteCopyLabel($copy['copy']) . ' copy does not hold the same content key under the name "' . $name . '". Correct the copy that is wrong. ' . CUERCODE_CONTENT_KEEP_KEYS;
        }
    }

    return '';
}

/**
 * 🕰️ Which copies' deletion job ran within the last day without that copy also
 *    saying which content keys it holds? Those run an older program, whose
 *    deletions know nothing of the 7 days promised to old codes
 *    (codeRetentionBringForward()). A database problem throws.
 *
 * @return array<int, string> Copy names
 */
function contentResealOlderCopies(): array
{
    $older = [];
    foreach (siteCopyNames() as $copy) {
        $ran = codeRetentionReadNote(CUERCODE_JOB_CODE_RETENTION_RAN_KEY, $copy);
        if ($ran === null || $ran['ago'] > CUERCODE_CONTENT_COPY_HEARD) {
            continue;
        }
        // 📌 One run does both, the deletions first: a copy put back to an
        //    older program keeps deleting while its last word grows old.
        $said = codeRetentionReadNote(CUERCODE_JOB_CONTENT_NOW_KEY, $copy);
        if ($said === null || $said['ago'] - $ran['ago'] > CUERCODE_CONTENT_COPY_OLDER) {
            $older[] = $copy;
        }
    }

    return $older;
}

// ==============================================================================
// 🔎 What is left to do
// ==============================================================================

/**
 * 🧽 The condition "something readable is still in one of the columns that an
 *    encrypted record keeps empty". PURE.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function contentResealReadableSql(): string
{
    return "(`tblQRCodes`.`qrPayload` <> '' OR CAST(`tblQRCodes`.`qrOptions` AS CHAR) <> '{}' OR `tblQRCodes`.`qrInputData` IS NOT NULL "
        . 'OR `tblQRCodes`.`qrFrameLabel` IS NOT NULL OR `tblQRCodes`.`qrLogoPath` IS NOT NULL)';
}

/**
 * 🧽 The condition "this code was deleted, or belongs to an erased account, and
 *    still holds something of what was in it". The accounts' codes are the ones
 *    accountEraseCodeContent() clears: saved by it; made by it and not saved;
 *    made with its key before makers were kept; and pictures of its dynamic
 *    codes that are nobody else's.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function contentResealToClearSql(): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $erased = static function (string $account): string {
        return 'EXISTS (SELECT 1 FROM `tblUsers` AS `gone` WHERE `gone`.`userID` = ' . $account . " AND `gone`.`status` = 'deleted' AND `gone`.`erasedAt` IS NOT NULL)";
    };

    $unmade  = '';
    $made    = '';
    $picture = '';
    if (qrMadeByColumnReady()) {
        $unmade  = ' AND `tblQRCodes`.`madeByUserID` IS NULL';
        $made    = ' OR (`tblQRCodes`.`userID` IS NULL AND ' . $erased('`tblQRCodes`.`madeByUserID`') . ')';
        $picture = ' AND (`tblQRCodes`.`madeByUserID` IS NULL OR `tblQRCodes`.`madeByUserID` = `linked`.`ownerUserID`)';
    }

    // 🔖 The app's own reference (upgrade 0064).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $reference = '';
    if (appReferenceReady() !== false) {
        $reference = '`tblQRCodes`.`externalRef` IS NOT NULL OR ';
    }

    return '(`tblQRCodes`.`contentSealed` IS NOT NULL OR `tblQRCodes`.`contentKeyID` IS NOT NULL OR `tblQRCodes`.`qrLabel` IS NOT NULL OR ' . $reference . contentResealReadableSql() . ') '
        . 'AND (`tblQRCodes`.`deletedAt` IS NOT NULL OR ' . $erased('`tblQRCodes`.`userID`') . $made
        . ' OR (`tblQRCodes`.`userID` IS NULL' . $unmade . ' AND EXISTS (SELECT 1 FROM `tblAPIKeys` AS `used` WHERE `used`.`apiKeyID` = `tblQRCodes`.`apiKeyID` AND ' . $erased('`used`.`userID`') . '))'
        . ' OR EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID` AND ' . $erased('`linked`.`ownerUserID`')
        . ' AND (`tblQRCodes`.`userID` IS NULL OR `tblQRCodes`.`userID` = `linked`.`ownerUserID`)' . $picture . '))';
}

/**
 * 🔎 The condition "a live code that is readable, or encrypted with another key
 *    than this one". PURE. A half-encrypted (damaged) record never matches.
 *
 * @return string SQL for tblQRCodes with ONE value to bind: the current key's name
 */
function contentResealWaitingSql(): string
{
    return '`tblQRCodes`.`deletedAt` IS NULL AND ((`tblQRCodes`.`contentKeyID` IS NULL AND `tblQRCodes`.`contentSealed` IS NULL) '
        . 'OR (`tblQRCodes`.`contentKeyID` <> ? AND `tblQRCodes`.`contentSealed` IS NOT NULL))';
}

/**
 * 🎨 The condition "a dynamic code's style that is readable, or encrypted with
 *    another key than this one". PURE.
 *
 * @return string SQL for tblQRRedirects with ONE value to bind, from contentResealStylePrefix()
 */
function contentResealStyleSql(): string
{
    return "`tblQRRedirects`.`styleJSON` IS NOT NULL AND `tblQRRedirects`.`styleJSON` <> '' AND `tblQRRedirects`.`styleJSON` NOT LIKE ?";
}

/**
 * 🎨 How a style encrypted with this key begins, as a LIKE pattern. PURE.
 *
 * @param string $name The key's name
 * @return string
 */
function contentResealStylePrefix(string $name): string
{
    // 📌 "_" is a wildcard in LIKE and is allowed in a key name.
    return CUERCODE_SEALED_STYLE_PREFIX . str_replace('_', '\\_', $name) . ':%';
}

/**
 * 🩹 The condition "a live code that is damaged": only half of what an encrypted
 *    record needs is there, or readable text stands beside the encrypted
 *    bundle (an older program wrote over it). Never changed, only counted. PURE.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function contentResealDamagedSql(): string
{
    return '`tblQRCodes`.`deletedAt` IS NULL AND ((`tblQRCodes`.`contentKeyID` IS NULL) <> (`tblQRCodes`.`contentSealed` IS NULL) '
        . 'OR (`tblQRCodes`.`contentKeyID` IS NOT NULL AND ' . contentResealReadableSql() . '))';
}

/**
 * 🖼️ The condition "a live code whose contents are encrypted, but whose record
 *    names a picture file that is not an encrypted one": left because it could
 *    not be used, not plainly the code's own, or missing. Somebody may still be
 *    able to read it, so "everything is encrypted" is never said meanwhile. PURE.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function contentResealReadablePictureSql(): string
{
    return "`tblQRCodes`.`deletedAt` IS NULL AND `tblQRCodes`.`contentSealed` IS NOT NULL AND `tblQRCodes`.`qrFilePath` <> '' "
        . "AND RIGHT(`tblQRCodes`.`qrFilePath`, 7) COLLATE utf8mb4_bin <> '.sealed'";
}

/**
 * 🧭 Whose dynamic codes this copy may act on: live every copy's, a test copy
 *    only its own (none until upgrade 0042 can tell them apart).
 *
 * @param string $copy The copy
 * @return array{sql: string, types: string, params: array<int, string>}
 */
function contentResealOwnStylesSql(string $copy): array
{
    if ($copy === 'live') {
        return ['sql' => '', 'types' => '', 'params' => []];
    }
    if (!siteCopyIsKnown($copy)) {
        return ['sql' => ' AND 1 = 0', 'types' => '', 'params' => []];
    }

    return siteCopyRowOwnSqlFor($copy, siteCopyRowsReady(), 'tblQRRedirects');
}

/**
 * 🔢 One count. A database problem throws.
 *
 * @param string            $sql    A SELECT COUNT(*) AS `total` query
 * @param string            $types  Its type letters
 * @param array<int, mixed> $values Its values
 * @return int
 */
function contentResealCount(string $sql, string $types = '', array $values = []): int
{
    $stmt = dbQuery($sql, $types, $values);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) $row['total'];
}

/**
 * 🔢 The numbers of up to so many records, in random order, so ones that stay
 *    stuck cannot keep the others waiting.
 *
 * @param string            $table  'tblQRCodes' or 'tblQRRedirects'
 * @param string            $column Its number column
 * @param string            $where  The condition
 * @param string            $types  Its type letters
 * @param array<int, mixed> $values Its values
 * @param int               $limit  How many at most
 * @return array<int, int>
 */
function contentResealPick(string $table, string $column, string $where, string $types, array $values, int $limit): array
{
    $stmt = dbQuery('SELECT `' . $table . '`.`' . $column . '` AS `number` FROM `' . $table . '` WHERE ' . $where . ' ORDER BY RAND() LIMIT ' . max(1, $limit), $types, $values);
    $ids  = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'number'));
    $stmt->close();

    return $ids;
}

// ==============================================================================
// 🔐 One code
// ==============================================================================

/**
 * 📖 Everything of one code that decides whether, and how, it is switched.
 *
 * @param int    $qrID The code
 * @param string $copy The copy acting
 * @param bool   $lock True to lock the record (inside a transaction)
 * @return array<string, mixed>|null Null when it is not there, or not this copy's
 */
function contentResealReadRow(int $qrID, string $copy, bool $lock): ?array
{
    $own  = codeRetentionOwnSql($copy);
    $tail = '';
    if ($lock) {
        $tail = ' FOR UPDATE';
    }
    $stmt = dbQuery(
        'SELECT `qrID`, `qrUUID`, `qrPayload`, `qrOptions`, `qrInputData`, `qrFrameLabel`, `qrLogoPath`, `contentSealed`, `contentKeyID`, `qrFilePath`, `qrOutputFormat`, `deletedAt` '
        . 'FROM `tblQRCodes` WHERE `tblQRCodes`.`qrID` = ?' . $own['sql'] . $tail,
        'i' . $own['types'],
        array_merge([$qrID], $own['params'])
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * 🖼️ The picture file a record uses, found as a download finds it.
 *
 * @param array<string, mixed> $row    From contentResealReadRow()
 * @param string               $folder The real qrcodes folder
 * @return array{state: 'file'|'none'|'large'|'problem', path: string, ext: string}
 *         none: there is no such file. large: too large to handle here.
 *         problem: it is not plainly this code's own good picture. With the
 *         last two the file must be left as it is
 */
function contentResealFindPicture(array $row, string $folder): array
{
    $answer = ['state' => 'problem', 'path' => '', 'ext' => ''];
    $stored   = contentResealStoredPath($row);
    $relative = uploadsRelativeFromStored($stored, 'qrcodes');
    if ($relative === null || substr_count($relative, '/') !== 1) {
        return $answer;
    }
    $name = substr($relative, strlen('qrcodes/'));
    $path = $folder . DIRECTORY_SEPARATOR . $name;

    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) {
        $answer['state'] = 'none';
        return $answer;
    }

    // 🔐 Only the code's own finished picture, not empty and not too large.
    if (uploadsPictureFileUuid($name) !== strtolower((string) $row['qrUUID'])
        || preg_match('/\\.(png|jpg|jpeg|gif|webp|svg|pdf)(?:\\.sealed)?$/D', $name, $match) !== 1
    ) {
        return $answer;
    }
    $real = uploadsResolve($stored, 'qrcodes');
    $size = @filesize($path);
    if ($real === null || $size === false || $size < 1) {
        return $answer;
    }
    $most = CUERCODE_CONTENT_RESEAL_MAX_FILE;
    if (contentStorePictureIsSealed($name)) {
        $most = CUERCODE_CONTENT_RESEAL_MAX_SEALED;
    }
    if ($size > $most) {
        $answer['state'] = 'large';
        return $answer;
    }

    return ['state' => 'file', 'path' => $real, 'ext' => $match[1]];
}

/**
 * 🔗 The stored path of a code's picture; for a record that has none, the usual
 *    one, as a download uses. PURE.
 *
 * @param array<string, mixed> $row With qrUUID, qrFilePath and qrOutputFormat
 * @return string
 */
function contentResealStoredPath(array $row): string
{
    $stored = (string) $row['qrFilePath'];
    if ($stored === '') {
        $stored = 'qrcodes/' . (string) $row['qrUUID'] . '.' . strtolower(trim((string) $row['qrOutputFormat']));
    }

    return $stored;
}

/**
 * 🔗 Which of these codes' files does another record use too (named in it, or
 *    its usual name when it names none)? Such a file is never removed.
 *
 * @param array<int, int> $ids Codes
 * @return array<int, bool> qrID => true for the ones whose picture stays
 */
function contentResealSharedFiles(array $ids): array
{
    if ($ids === []) {
        return [];
    }
    // 🔤 Compared by file name alone, in small letters, so an older full path
    //    counts too.
    $nameOf = static function (array $row): string {
        $parts = explode('/', contentResealStoredPath($row));
        return strtolower((string) end($parts));
    };
    $select = 'SELECT `qrID`, `qrUUID`, `qrFilePath`, `qrOutputFormat` FROM `tblQRCodes` WHERE ';

    $stmt  = dbQuery($select . '`qrID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', str_repeat('i', count($ids)), $ids);
    $names = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $names[$nameOf($row)][] = (int) $row['qrID'];
    }
    $stmt->close();
    if ($names === []) {
        return [];
    }

    // 🔎 Records that name one of them, and records that name none but whose
    //    usual file it is.
    $wanted = array_map('strval', array_keys($names));
    $uuids  = array_values(array_unique(array_filter(array_map('uploadsPictureFileUuid', $wanted))));
    $where  = "SUBSTRING_INDEX(`qrFilePath`, '/', -1) IN (" . implode(', ', array_fill(0, count($wanted), '?')) . ')';
    if ($uuids !== []) {
        $where .= " OR ((`qrFilePath` IS NULL OR `qrFilePath` = '') AND `qrUUID` IN (" . implode(', ', array_fill(0, count($uuids), '?')) . '))';
    }
    $values = array_merge($wanted, $uuids);
    $stmt   = dbQuery($select . $where, str_repeat('s', count($values)), $values);
    $shared = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $name = $nameOf($row);
        if (!isset($names[$name])) {
            continue;
        }
        foreach ($names[$name] as $qrID) {
            if ($qrID !== (int) $row['qrID']) {
                $shared[$qrID] = true;
            }
        }
    }
    $stmt->close();

    return $shared;
}

/**
 * 🔐 contentResealCodeOnce(), except that a code which seemed unreadable only
 *    because it was being redrawn or deleted at that moment (its old picture
 *    was already gone) counts as changed, not as stuck.
 *
 * @param int                               $qrID   The code
 * @param string                            $copy   The copy acting
 * @param array{name: string, key: string}  $write  The current key, already proven
 * @param string                            $folder The real qrcodes folder
 * @param bool                              $shared True when another record names its picture file too
 * @return string As contentResealCodeOnce()
 */
function contentResealCode(int $qrID, string $copy, #[\SensitiveParameter] array $write, string $folder, bool $shared = false): string
{
    $before  = contentResealReadRow($qrID, $copy, false);
    $outcome = contentResealCodeOnce($qrID, $copy, $write, $folder, $shared);
    if ($outcome === 'stuck' && contentResealReadRow($qrID, $copy, false) !== $before) {
        return 'changed';
    }

    return $outcome;
}

/**
 * 🔐 Encrypt one code (contents, style and picture) with the current key, or
 *    leave it exactly as it is. A picture that cannot be used (empty, too
 *    large, shared, not the code's own, or not to be opened) does not keep the
 *    contents readable: the record is encrypted, and the picture and its path
 *    stay as they are.
 *
 * A database problem throws, after the spare file has been tidied away.
 *
 * @param int                               $qrID   The code
 * @param string                            $copy   The copy acting
 * @param array{name: string, key: string}  $write  The current key, already proven
 * @param string                            $folder The real qrcodes folder
 * @param bool                              $shared True when another record names its picture file too
 * @return string 'done';
 *                'no_picture'   - done, but the record's picture file is not there;
 *                'picture_left' - the record is done, its picture left as it was;
 *                'nothing'      - it needed nothing;
 *                'changed'      - it was deleted or changed meanwhile: left alone;
 *                'stuck'        - it cannot be read or does not make sense, or
 *                                 only its unusable picture is left: left alone
 */
function contentResealCodeOnce(int $qrID, string $copy, #[\SensitiveParameter] array $write, string $folder, bool $shared): string
{
    // 1️⃣ Read it. Nothing is locked while the slow work is done.
    $row = contentResealReadRow($qrID, $copy, false);
    if ($row === null || $row['deletedAt'] !== null) {
        return 'changed';
    }
    $sealedBefore = contentStoreRowIsSealed($row);
    // 📌 Readable text beside an encrypted bundle (an older program wrote over
    //    it): which one is right cannot be told, so neither is touched.
    if ($sealedBefore && ((string) $row['qrPayload'] !== '' || trim((string) $row['qrOptions']) !== '{}'
        || $row['qrInputData'] !== null || $row['qrFrameLabel'] !== null || $row['qrLogoPath'] !== null)
    ) {
        return 'stuck';
    }

    $recordIsCurrent = ($sealedBefore && (string) $row['contentKeyID'] === $write['name']);
    $picture         = contentResealFindPicture($row, $folder);
    $leavePicture    = ($picture['state'] === 'problem' || $picture['state'] === 'large' || ($shared && $picture['state'] === 'file'));
    if ($recordIsCurrent) {
        if ($leavePicture) {
            return 'stuck';
        }
        if ($picture['state'] === 'none' || contentStorePictureFileKey($picture['path']) === $write['name']) {
            return 'nothing';
        }
    }

    // 2️⃣ Prepare the new bundle and the new file, and prove that both open.
    try {
        $open   = contentStoreOpenRow($row);
        $sealed = contentStoreSealRow($qrID, (string) $open['qrPayload'], (string) $open['qrOptions'], $write['key']);
        $proof  = contentStoreOpenRow(['qrID' => $qrID, 'contentSealed' => $sealed, 'contentKeyID' => $write['name']], [$write['name'] => $write['key']]);
    } catch (ContentStoreException $e) {
        return 'stuck';
    }
    if ($proof['qrPayload'] !== (string) $open['qrPayload'] || $proof['qrOptions'] !== (string) $open['qrOptions']) {
        return 'stuck';
    }

    $newPath = null;
    $oldHash = '';
    if ($picture['state'] === 'file' && !$leavePicture) {
        $bytes   = '';
        $oldHash = (string) @hash_file('sha256', $picture['path']);
        try {
            $bytes = contentStoreReadPicture($picture['path'], (string) $row['qrUUID']);
        } catch (ContentStoreException $e) {
            // 📌 Damaged, or it cannot be read: it stays where it is.
            $bytes = '';
        }
        if ($oldHash === '' || $bytes === '') {
            if ($recordIsCurrent) {
                return 'stuck';
            }
            $leavePicture = true;
        } else {
            $newPath = contentStoreWritePicture($bytes, (string) $row['qrUUID'], $picture['ext'], $write['name'], $write['key']);
            if ($newPath === null) {
                return 'stuck';
            }
            try {
                $opens = (contentStoreReadPicture($newPath, (string) $row['qrUUID'], [$write['name'] => $write['key']]) === $bytes);
            } catch (ContentStoreException $e) {
                $opens = false;
            }
            if (!$opens) {
                @unlink($newPath);
                return 'stuck';
            }
        }
    }

    // 3️⃣ Switch it, with the record locked, only if nothing has changed.
    $db         = null;
    $committing = false;
    try {
        $db = getDB();
        $db->begin_transaction();
        $same = (contentResealReadRow($qrID, $copy, true) === $row);
        if ($same && $newPath !== null) {
            // 🖼️ An older program redraws over the same file name.
            clearstatcache();
            $same = ((string) @hash_file('sha256', $picture['path']) === $oldHash && is_file($newPath));
        }
        if (!$same) {
            $db->rollback();
            if ($newPath !== null) {
                @unlink($newPath);
            }
            return 'changed';
        }

        $set    = "`contentSealed` = ?, `contentKeyID` = ?, `qrPayload` = '', `qrOptions` = '{}', `qrInputData` = NULL, `qrFrameLabel` = NULL, `qrLogoPath` = NULL, ";
        $types  = 'ss';
        $values = [$sealed, $write['name']];
        if ($newPath !== null) {
            $set     .= '`qrFilePath` = ?, ';
            $types   .= 's';
            $values[] = uploadsRelativeFromAbsolute($newPath);
        }
        // 📌 updatedAt stays: the member changed nothing.
        $stmt = dbQuery('UPDATE `tblQRCodes` SET ' . $set . '`updatedAt` = `updatedAt` WHERE `qrID` = ?', $types . 'i', array_merge($values, [$qrID]));
        $stmt->close();

        // 🔎 What the database now holds is what was proven to open.
        $stored = contentResealReadRow($qrID, $copy, true);
        if ($stored === null || $stored['contentSealed'] !== $sealed || $stored['contentKeyID'] !== $write['name']
            || ($newPath !== null && uploadsResolve((string) $stored['qrFilePath'], 'qrcodes') !== realpath($newPath))
        ) {
            $db->rollback();
            if ($newPath !== null) {
                @unlink($newPath);
            }
            return 'stuck';
        }
        $committing = true;
        if ($db->commit() !== true) {
            throw new \RuntimeException('The change could not be stored.');
        }
    } catch (\Throwable $e) {
        try {
            if ($db !== null) {
                $db->rollback();
            }
        } catch (\Throwable $rollbackError) {
            // 📌 The connection is gone: the server undoes it anyway.
            unset($rollbackError);
        }
        if ($newPath !== null) {
            if ($committing) {
                // ❓ It may have been stored after all: the record is read on a
                //    new connection, and only a file it does not use goes.
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_qrcodes.php';
                $newReal = realpath($newPath);
                if ($newReal !== false && $row['qrFilePath'] !== null) {
                    qrPatchTidyAfterError($qrID, $newReal, $picture['path']);
                }
            } else {
                @unlink($newPath);
            }
        }
        throw $e;
    }

    // 4️⃣ The record uses the new file: the old one goes. If it cannot, the
    //    daily tidy-up tries again (it is a file the code no longer uses).
    if ($newPath !== null && !@unlink($picture['path']) && is_file($picture['path']) && function_exists('logError')) {
        logError('warning', 'A replaced picture could not be removed; the daily tidy-up tries again', 'qrID: ' . $qrID);
    }
    if ($leavePicture) {
        return 'picture_left';
    }
    if ($picture['state'] === 'none') {
        return 'no_picture';
    }

    return 'done';
}

// ==============================================================================
// 🧽 One deleted code, or one of an erased account
// ==============================================================================

/**
 * 🧽 Clear one record, with it locked and everything checked again. Its files
 *    go afterwards (dynamicQrRemovePictureFiles()).
 *
 * @param int    $qrID The code
 * @param string $copy The copy acting
 * @return bool False when it may not be cleared after all: nothing was changed
 */
function contentResealClear(int $qrID, string $copy): bool
{
    $own = codeRetentionOwnSql($copy);
    $db  = getDB();
    $db->begin_transaction();
    try {
        $stmt = dbQuery('SELECT `qrID` FROM `tblQRCodes` WHERE `qrID` = ? FOR UPDATE', 'i', [$qrID]);
        $stmt->get_result()->free();
        $stmt->close();
        // 📌 No date: the bare record stays, as after deleting and erasing.
        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `deletedAt` = COALESCE(`deletedAt`, NOW()), `keepUntil` = NULL, ' . codeRetentionBlankSql() . ', `updatedAt` = `updatedAt` '
            . 'WHERE `tblQRCodes`.`qrID` = ? AND ' . contentResealToClearSql() . $own['sql'],
            'i' . $own['types'],
            array_merge([$qrID], $own['params'])
        );
        $cleared = $stmt->affected_rows;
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

    return $cleared === 1;
}

// ==============================================================================
// 🎨 One dynamic code's style
// ==============================================================================

/**
 * 🎨 Encrypt one dynamic code's saved style with the current key, or leave it
 *    exactly as it is. The style of an erased owner is removed, as the erasure
 *    does. It is one short change to one value, so it is all done with the
 *    record locked.
 *
 * @param int                              $redirectId   The dynamic code
 * @param string                           $copy         The copy acting
 * @param array{name: string, key: string} $write        The current key, already proven
 * @param bool                             $erasureKnown Upgrade 0011 is applied (ownerErasedAt)
 * @return string 'done', 'cleared', 'nothing' or 'stuck'
 */
function contentResealStyle(int $redirectId, string $copy, #[\SensitiveParameter] array $write, bool $erasureKnown): string
{
    $own    = contentResealOwnStylesSql($copy);
    $erased = 'NULL';
    if ($erasureKnown) {
        $erased = '`ownerErasedAt`';
    }

    $db = getDB();
    $db->begin_transaction();
    try {
        $read = static function () use ($redirectId, $own, $erased): ?array {
            $stmt = dbQuery(
                'SELECT `redirectUUID`, `styleJSON`, ' . $erased . ' AS `erased` FROM `tblQRRedirects` /* any kind of link */ WHERE `tblQRRedirects`.`redirectID` = ?' . $own['sql'] . ' FOR UPDATE',
                'i' . $own['types'],
                array_merge([$redirectId], $own['params'])
            );
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($row)) {
                return null;
            }
            return $row;
        };

        $row = $read();
        if ($row === null || (string) $row['styleJSON'] === '' || str_starts_with((string) $row['styleJSON'], CUERCODE_SEALED_STYLE_PREFIX . $write['name'] . ':')) {
            $db->rollback();
            return 'nothing';
        }

        $outcome = 'done';
        $new     = null;
        if ($row['erased'] !== null) {
            $outcome = 'cleared';
        } else {
            $uuid  = (string) $row['redirectUUID'];
            $plain = contentStoreOpenStyle((string) $row['styleJSON'], $uuid);
            $new   = contentStoreSealStyle($plain, $uuid, $write['name'], $write['key']);
            if (contentStoreOpenStyle($new, $uuid, [$write['name'] => $write['key']]) !== $plain) {
                $db->rollback();
                return 'stuck';
            }
        }

        $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `styleJSON` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'si', [$new, $redirectId]);
        $stmt->close();
        // 🔎 Stored whole, exactly as it was proven to open.
        $stored = $read();
        if ($stored === null || $stored['styleJSON'] !== $new) {
            $db->rollback();
            return 'stuck';
        }
        if ($db->commit() !== true) {
            throw new \RuntimeException('The change could not be stored.');
        }

        return $outcome;
    } catch (\Throwable $e) {
        try {
            $db->rollback();
        } catch (\Throwable $rollbackError) {
            // 📌 The connection is gone: the server undoes it anyway.
            unset($rollbackError);
        }
        if ($e instanceof ContentStoreException) {
            return 'stuck';
        }
        throw $e;
    }
}

// ==============================================================================
// 📂 The picture folder
// ==============================================================================

/**
 * 📂 The real qrcodes folder, or null when it cannot be reached or listed
 *    (which is never the same as "there are no pictures").
 *
 * @return string|null
 */
function contentResealFolder(): ?string
{
    $root   = realpath(uploadsRoot());
    $folder = realpath(uploadsFolder('qrcodes'));
    if ($root === false || $folder === false || !str_starts_with($folder, $root . DIRECTORY_SEPARATOR)
        || !is_dir($folder) || !is_readable($folder) || !is_writable($folder)
    ) {
        return null;
    }

    return $folder;
}

/**
 * 🔢 How many stored picture files are readable, and how many use each key.
 *
 * @param int $seconds Longest time to spend
 * @return array{finished: bool, total: int, plain: int, unknown: int, keys: array<string, int>, files: array<string, array{uuid: string, key: string}>}|null
 *         finished false: not every file was looked at. unknown: encrypted, but
 *         the key's name cannot be read. files: file name => its code and key
 *         ('' for a readable one). Null when the folder cannot be listed
 */
function contentResealCountFiles(int $seconds): ?array
{
    $folder = contentResealFolder();
    if ($folder === null) {
        return null;
    }
    $names = @scandir($folder);
    if ($names === false) {
        return null;
    }

    $count  = ['finished' => true, 'total' => 0, 'plain' => 0, 'unknown' => 0, 'keys' => [], 'files' => []];
    $stopAt = microtime(true) + $seconds;
    foreach ($names as $name) {
        $uuid = uploadsPictureFileUuid($name);
        if ($uuid === null) {
            continue;
        }
        if (microtime(true) >= $stopAt) {
            $count['finished'] = false;
            break;
        }
        $key = contentStorePictureFileKey($folder . DIRECTORY_SEPARATOR . $name);
        if ($key === null) {
            // 📌 Removed a moment ago is not damage.
            clearstatcache();
            if (is_file($folder . DIRECTORY_SEPARATOR . $name)) {
                $count['total']++;
                $count['unknown']++;
            }
            continue;
        }
        $count['total']++;
        $count['files'][$name] = ['uuid' => $uuid, 'key' => $key];
        if ($key === '') {
            $count['plain']++;
        } else {
            if (!isset($count['keys'][$key])) {
                $count['keys'][$key] = 0;
            }
            $count['keys'][$key]++;
        }
    }

    return $count;
}

/**
 * 🔢 How many codes have no picture file: their contents are safe, but there is
 *    nothing to download until they are redrawn. A code made in the last few
 *    minutes may still be waiting for its picture and is not counted. A
 *    database problem throws.
 *
 * @param array<string, mixed> $files   File name => anything, for files known to be there
 * @param int                  $seconds Longest time to spend
 * @return array{finished: bool, total: int}|null Null when the folder cannot be reached
 */
function contentResealCountMissing(array $files, int $seconds): ?array
{
    $folder = contentResealFolder();
    if ($folder === null) {
        return null;
    }

    $count  = ['finished' => true, 'total' => 0];
    $stopAt = microtime(true) + $seconds;
    $last   = 0;
    do {
        $stmt = dbQuery(
            'SELECT `qrID`, `qrUUID`, `qrFilePath`, `qrOutputFormat` FROM `tblQRCodes` WHERE `deletedAt` IS NULL AND `qrID` > ? '
            . 'AND `createdAt` <= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_CONTENT_RESEAL_MIN_AGE . ' MINUTE) ORDER BY `qrID` LIMIT 1000',
            'i',
            [$last]
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if (microtime(true) >= $stopAt) {
                $count['finished'] = false;
                return $count;
            }
            $last = (int) $row['qrID'];
            // 📌 Not in the list is not proof: it may have been redrawn since.
            if (!isset($files[basename((string) $row['qrFilePath'])]) && contentResealFindPicture($row, $folder)['state'] === 'none') {
                $count['total']++;
            }
        }
    } while ($rows !== []);

    return $count;
}

/**
 * 📂 The live codes whose own file is readable or uses another key although the
 *    record itself is done (a picture put back from a backup, or one still
 *    being written when its record was switched).
 *
 * @param array<string, string> $uuids  File name => code, for the files that are not in order
 * @param string                $copy   The copy acting
 * @return array<int, int> Codes to look at (contentResealCode() checks each)
 */
function contentResealCodesOfFiles(array $uuids, string $copy): array
{
    $own = codeRetentionOwnSql($copy);
    $ids = [];
    foreach (array_chunk(array_values(array_unique($uuids)), 500) as $chunk) {
        $stmt = dbQuery(
            'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE `tblQRCodes`.`deletedAt` IS NULL AND `tblQRCodes`.`createdAt` <= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_CONTENT_RESEAL_MIN_AGE . ' MINUTE) '
            . 'AND `tblQRCodes`.`qrUUID` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')' . $own['sql'],
            str_repeat('s', count($chunk)) . $own['types'],
            array_merge($chunk, $own['params'])
        );
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $ids[] = (int) $row['qrID'];
        }
        $stmt->close();
    }
    // 🔀 Mixed, so a run that stops for time starts somewhere else next time.
    shuffle($ids);

    return $ids;
}

// ==============================================================================
// ⏱️ The job
// ==============================================================================

/**
 * 🚦 May anything be changed now? On live it stores a missing check phrase for
 *    the current key, so call it outside any transaction. A database problem throws.
 *
 * @param string    $copy   The copy
 * @param bool|null $switch The encryption switch
 * @return array{skipped: string, why: string, write: array{name: string, key: string}|null}
 *         skipped: '' (go ahead), 'off', 'switch' (it could not be read),
 *         'key' or 'copies'; why: plain words
 */
function contentResealGate(string $copy, ?bool $switch): array
{
    $answer = ['skipped' => '', 'why' => '', 'write' => null];
    if ($switch === false) {
        $answer['skipped'] = 'off';
        return $answer;
    }
    if ($switch === null) {
        $answer['skipped'] = 'switch';
        $answer['why']     = 'the encryption switch could not be read.';
        return $answer;
    }

    // 🔑 The current key, and EVERY key something stored needs, must be held
    //    here and be the right one.
    $problem = contentStoreSwitchOnProblem($copy);
    $current = contentStoreCurrentKey();
    if ($problem === '' && ($current === null || !contentStoreKeyReady($current['name'], $current['key'], true, $copy))) {
        $problem = 'The current content key could not be checked.';
    }
    if ($problem !== '' || $current === null) {
        $answer['skipped'] = 'key';
        $answer['why']     = $problem;
        return $answer;
    }

    $problem = contentResealCopiesProblem(contentResealCopies(), $current['name']);
    if ($problem !== '') {
        $answer['skipped'] = 'copies';
        $answer['why']     = $problem;
        return $answer;
    }
    $answer['write'] = $current;

    return $answer;
}

/**
 * ⏱️ One run. Running it again when nothing is left changes nothing.
 *
 * @param string|null $copy    null = this copy
 * @param int         $limit   Most records of each kind
 * @param bool        $logStuck True to log which records could not be handled
 * @param int         $seconds Longest time to spend
 * @return array{ok: bool, skipped: string, why: string, codes: int, noPicture: int, pictureLeft: int, styles: int, cleared: int, dated: int, stuck: int, left: int, unopened: int, clockGap: int}
 *         pictureLeft: of codes, those whose unusable picture was left.
 *         unopened: finished codes known not to open (contentResealOpenSome()).
 *         skipped: '', 'copy_unknown', 'upgrade', 'clock', 'off', 'switch',
 *         'key', 'copies', 'folder' (the pictures cannot be reached) or 'busy'
 */
function contentResealRun(
    ?string $copy = null,
    int $limit = CUERCODE_CONTENT_RESEAL_BATCH,
    bool $logStuck = false,
    int $seconds = CUERCODE_CONTENT_RESEAL_SECONDS
): array {
    $result = ['ok' => true, 'skipped' => '', 'why' => '', 'codes' => 0, 'noPicture' => 0, 'pictureLeft' => 0, 'styles' => 0, 'addresses' => 0, 'cleared' => 0, 'dated' => 0, 'stuck' => 0, 'left' => 0, 'unopened' => 0, 'clockGap' => 0];
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }
    if (!siteCopyIsKnown($copy)) {
        $result['skipped'] = 'copy_unknown';
        return $result;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    $locked     = false;
    $stuckCodes = [];
    $stopAt     = microtime(true) + $seconds;
    try {
        if (!codeRetentionColumnsReady() || !contentStoreReady()) {
            $result['skipped'] = 'upgrade';
            return $result;
        }
        $result['clockGap'] = codeRetentionClockGap();
        if (codeRetentionClockIsWrong($result['clockGap'])) {
            $result['skipped'] = 'clock';
            codeRetentionNote(CUERCODE_JOB_CONTENT_RESEAL_KEY, 'clock', $copy);
            return $result;
        }

        $locked = dynamicQrJobLock(CUERCODE_CONTENT_RESEAL_LOCK_PREFIX, true);
        if (!$locked) {
            $result['skipped'] = 'busy';
            return $result;
        }

        $switch = contentStoreEncryptNew();
        contentResealReportKeys($copy);
        $gate              = contentResealGate($copy, $switch);
        $result['skipped'] = $gate['skipped'];
        $result['why']     = $gate['why'];
        $folder            = contentResealFolder();
        if ($result['skipped'] === '' && $folder === null) {
            // 📌 With the folder out of reach every picture looks missing.
            $result['skipped'] = 'folder';
        }
        if ($result['skipped'] !== '') {
            codeRetentionNote(CUERCODE_JOB_CONTENT_RESEAL_KEY, $result['skipped'], $copy);
            return $result;
        }
        $write = $gate['write'];
        $limit = max(1, $limit);
        $own   = codeRetentionOwnSql($copy);

        // ⏯️ Asked before every record: time left, and the switch still on.
        $goOn = static function () use ($stopAt): bool {
            return microtime(true) < $stopAt && contentStoreEncryptNew() === true;
        };

        // 🧽 a. Deleted codes, and codes of erased accounts. The search over
        //    every record reads the whole table, so it runs once an hour
        //    (every run while the last one still found some). In between only
        //    codes deleted in the last 2 days are looked at.
        $clearNote = codeRetentionReadNote(CUERCODE_JOB_CONTENT_CLEAR_KEY, $copy);
        $clearFull = ($clearNote === null || $clearNote['value'] !== '0'
            || $clearNote['ago'] < 0 || $clearNote['ago'] >= CUERCODE_CONTENT_RESEAL_FILES_EVERY);
        $clearSql  = contentResealToClearSql();
        if (!$clearFull) {
            $clearSql .= ' AND `tblQRCodes`.`deletedAt` >= DATE_SUB(NOW(), INTERVAL 2 DAY)';
        }
        $aside = [];
        foreach (contentResealPick('tblQRCodes', 'qrID', $clearSql . $own['sql'], $own['types'], $own['params'], $limit) as $qrID) {
            if (!$goOn()) {
                break;
            }
            if (contentResealClear($qrID, $copy)) {
                $aside[] = $qrID;
            }
        }
        $result['cleared'] = count($aside);
        dynamicQrRemovePictureFiles($aside, false);

        // 🕊️ b. A last day for old codes that never had one. Not while a copy
        //    still runs a program that would cut their 7 days short.
        if ($goOn() && contentResealOlderCopies() === []) {
            $result['dated'] = codeRetentionDateOldCodes($copy);
        }

        // 🔐 c. Readable codes, and codes under an older key.
        $handle = static function (array $ids) use (&$result, &$stuckCodes, $copy, $write, $folder, $goOn): bool {
            foreach (array_chunk($ids, CUERCODE_CONTENT_RESEAL_GROUP) as $group) {
                $shared = contentResealSharedFiles($group);
                foreach ($group as $qrID) {
                    if (!$goOn()) {
                        return false;
                    }
                    $outcome = contentResealCode($qrID, $copy, $write, $folder, isset($shared[$qrID]));
                    if (in_array($outcome, ['done', 'no_picture', 'picture_left'], true)) {
                        $result['codes']++;
                    }
                    if ($outcome === 'picture_left') {
                        $result['pictureLeft']++;
                        if (function_exists('logError')) {
                            logError('warning', 'A stored code was encrypted, but its picture cannot be used and was left as it is', 'qrID: ' . $qrID);
                        }
                    }
                    if ($outcome === 'no_picture') {
                        $result['noPicture']++;
                    }
                    if ($outcome === 'stuck') {
                        $stuckCodes[$qrID] = $qrID;
                    }
                }
            }
            return true;
        };
        $waiting = contentResealWaitingSql() . $own['sql'];
        $types   = 's' . $own['types'];
        $values  = array_merge([$write['name']], $own['params']);
        $young   = ' AND `tblQRCodes`.`createdAt` <= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_CONTENT_RESEAL_MIN_AGE . ' MINUTE)';
        $handle(contentResealPick('tblQRCodes', 'qrID', $waiting . $young, $types, $values, $limit));

        // 🎨 d. Styles kept with dynamic codes.
        $styleTypes  = '';
        $styleValues = [];
        $styleWhere  = '';
        $stuckStyles = 0;
        if (contentStoreStyleColumnReady()) {
            $ownStyles    = contentResealOwnStylesSql($copy);
            $styleWhere   = contentResealStyleSql() . $ownStyles['sql'];
            $styleTypes   = 's' . $ownStyles['types'];
            $styleValues  = array_merge([contentResealStylePrefix($write['name'])], $ownStyles['params']);
            $erasureKnown = dynamicQrUpgrade0011Ready();
            foreach (contentResealPick('tblQRRedirects', 'redirectID', $styleWhere, $styleTypes, $styleValues, $limit) as $redirectId) {
                if (!$goOn()) {
                    break;
                }
                $outcome = contentResealStyle($redirectId, $copy, $write, $erasureKnown);
                if ($outcome === 'done' || $outcome === 'cleared') {
                    $result['styles']++;
                } elseif ($outcome === 'stuck') {
                    $stuckStyles++;
                    if ($logStuck && function_exists('logError')) {
                        logError('error', 'The saved style of a dynamic code cannot be opened, so it was left as it is', 'redirectID: ' . $redirectId);
                    }
                }
            }
        }

        // 🔗 The addresses links lead to (decision 0132), and once an hour the
        //    ones in older log lines.
        $addressStep         = linkAddressReseal($copy, $write, $limit, $goOn);
        $result['addresses'] = $addressStep['done'];
        if ($logStuck && $addressStep['stuck'] > 0 && function_exists('logError')) {
            logError('error', 'Stored link addresses cannot be opened, so they were left as they are', 'count: ' . $addressStep['stuck']);
        }
        $linesNote  = codeRetentionReadNote(CUERCODE_JOB_CONTENT_LINES_KEY, $copy);
        $linesFresh = ($linesNote !== null && $linesNote['value'] === 'done' && $linesNote['ago'] >= 0 && $linesNote['ago'] < CUERCODE_CONTENT_RESEAL_FILES_EVERY);
        if (!$linesFresh && $addressStep['left'] === $addressStep['stuck'] && $goOn()) {
            $lineStep             = linkAddressResealLogLines($copy, $write, $goOn);
            $result['addresses'] += $lineStep['done'];
            $linesWord            = 'working';
            if ($lineStep['finished']) {
                $linesWord = 'done';
            }
            codeRetentionNote(CUERCODE_JOB_CONTENT_LINES_KEY, $linesWord, $copy);
        }

        // 🔢 e. What is left.
        $toClear = contentResealCount('SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . $clearSql . $own['sql'], $own['types'], $own['params']);
        if ($clearFull) {
            codeRetentionNote(CUERCODE_JOB_CONTENT_CLEAR_KEY, (string) $toClear, $copy);
        }
        $result['left'] = contentResealCount('SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . $waiting, $types, $values) + $toClear;
        if ($styleWhere !== '') {
            $result['left'] += contentResealCount('SELECT COUNT(*) AS `total` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . $styleWhere, $styleTypes, $styleValues);
        }
        $result['left'] += $addressStep['left'];

        // 📂 f. Once the records are done: files that are not, once an hour.
        //    A note about an earlier key says nothing about this one.
        $filesClean = false;
        $filesNote  = codeRetentionReadNote(CUERCODE_JOB_CONTENT_FILES_KEY, $copy);
        $filesFresh = ($filesNote !== null && $filesNote['ago'] >= 0 && $filesNote['ago'] < CUERCODE_CONTENT_RESEAL_FILES_EVERY
            && ($filesNote['value'] === $write['name'] || str_starts_with($filesNote['value'], '(')));
        if ($filesFresh) {
            $filesClean = ($filesNote['value'] === $write['name']);
        } elseif ($result['left'] === count($stuckCodes) + $stuckStyles + $addressStep['stuck'] && $goOn()) {
            $filesClean = contentResealFilesStep($copy, $write['name'], (int) max(1, $stopAt - microtime(true)), $handle);
        }
        $result['stuck'] = count($stuckCodes) + $stuckStyles + $addressStep['stuck'];

        // 🔎 g. Do finished codes still open?
        $result['unopened'] = contentResealOpenSome($copy, $write['name'], $folder, $goOn);

        $note = 'working';
        if ($result['left'] === 0 && $result['stuck'] === 0 && $filesClean) {
            // 🖼️ Asked of the records themselves: the look through the folder
            //    knows only files named the usual way.
            $note = 'done';
            if (contentResealCount('SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . contentResealReadablePictureSql() . $own['sql'], $own['types'], $own['params']) > 0) {
                $note = 'pictures';
            }
        } elseif ($result['stuck'] > 0 && $result['codes'] + $result['styles'] + $result['addresses'] + $result['cleared'] === 0) {
            $note = 'stuck';
        }
        codeRetentionNote(CUERCODE_JOB_CONTENT_RESEAL_KEY, $note, $copy);
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Encrypting stored codes stopped part-way', logErrorKind($e));
        }
    } finally {
        if ($locked) {
            dynamicQrJobLock(CUERCODE_CONTENT_RESEAL_LOCK_PREFIX, false);
        }
    }

    if ($logStuck && $stuckCodes !== [] && function_exists('logError')) {
        logError('error', 'Stored codes could not be encrypted with the current key, so they were left as they are', 'count: ' . count($stuckCodes) . ' | qrID: ' . implode(', ', array_slice($stuckCodes, 0, 20)));
    }
    if ($result['cleared'] > 0 && function_exists('logActivity')) {
        logActivity('qr_codes_cleared', 'Cleared what was left in ' . $result['cleared'] . ' deleted QR code(s)', 'qr_code', null, ['cleared' => $result['cleared']]);
    }

    return $result;
}

/**
 * 📂 Look through the picture folder and deal with live codes whose file is
 *    readable or uses another key. Noted when every file was looked at: the
 *    current key's name when all of them are in order, else how many are not
 *    (damaged records are counted with them).
 *
 * @param string   $copy    The copy acting
 * @param string   $keyName The current key's name
 * @param int      $seconds Longest time to spend looking
 * @param callable $handle  Deals with a list of codes; false when it had to stop
 * @return bool True when every file is encrypted with the current key
 */
function contentResealFilesStep(string $copy, string $keyName, int $seconds, callable $handle): bool
{
    $files = contentResealCountFiles($seconds);
    if ($files === null || !$files['finished']) {
        return false;
    }
    $folder = (string) contentResealFolder();
    $behind = [];
    foreach ($files['files'] as $name => $file) {
        if ($file['key'] !== $keyName) {
            $behind[$name] = $file['uuid'];
        }
    }
    if ($behind !== [] && !$handle(contentResealCodesOfFiles($behind, $copy))) {
        return false;
    }

    // 🔢 What is still not in order (files of deleted codes, and ones a code no
    //    longer uses, are the daily tidy-up's).
    $left = $files['unknown'] + contentResealCount('SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . contentResealDamagedSql());
    foreach (array_keys($behind) as $name) {
        clearstatcache();
        if (is_file($folder . DIRECTORY_SEPARATOR . $name)) {
            $left++;
        }
    }
    $note = $keyName;
    if ($left > 0) {
        $note = '(left: ' . $left . ')';
    }
    codeRetentionNote(CUERCODE_JOB_CONTENT_FILES_KEY, $note, $copy);

    return $left === 0;
}

/**
 * 🔎 Open a few finished codes, contents and picture, going through all of them
 *    in rounds of at least an hour apart, and note how many do not open. It
 *    changes no code. Each one found is logged once a round.
 *
 * The note is "<last code looked at>|<not opened so far>|<not opened in the
 * round before>". A database problem throws.
 *
 * @param string   $copy    The copy acting
 * @param string   $keyName The current key's name
 * @param string   $folder  The real qrcodes folder
 * @param callable $goOn    False when it is time to stop
 * @return int How many are known not to open
 */
function contentResealOpenSome(string $copy, string $keyName, string $folder, callable $goOn): int
{
    $at     = 0;
    $bad    = 0;
    $before = 0;
    $note   = codeRetentionReadNote(CUERCODE_JOB_CONTENT_OPEN_KEY, $copy);
    if ($note !== null && preg_match('/^(\d+)\|(\d+)\|(\d+)$/D', $note['value'], $match) === 1) {
        $at     = (int) $match[1];
        $bad    = (int) $match[2];
        $before = (int) $match[3];
        if ($at === 0 && $note['ago'] >= 0 && $note['ago'] < CUERCODE_CONTENT_RESEAL_OPEN_EVERY) {
            return $before;
        }
    }

    $own  = codeRetentionOwnSql($copy);
    $stmt = dbQuery(
        'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE `tblQRCodes`.`deletedAt` IS NULL AND `tblQRCodes`.`contentKeyID` = ? AND `tblQRCodes`.`contentSealed` IS NOT NULL '
        . 'AND `tblQRCodes`.`qrID` > ?' . $own['sql'] . ' ORDER BY `tblQRCodes`.`qrID` LIMIT ' . CUERCODE_CONTENT_RESEAL_OPEN_BATCH,
        'si' . $own['types'],
        array_merge([$keyName, $at], $own['params'])
    );
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
    $stmt->close();

    $ended  = (count($ids) < CUERCODE_CONTENT_RESEAL_OPEN_BATCH);
    $looked = 0;
    foreach ($ids as $qrID) {
        if (!$goOn()) {
            $ended = false;
            break;
        }
        $looked++;
        if (!contentResealOpens($qrID, $copy, $folder)) {
            $bad++;
            if (function_exists('logError')) {
                logError('error', 'An encrypted code, or its picture, cannot be opened', 'qrID: ' . $qrID);
            }
        }
        $at = $qrID;
    }
    // ⏱️ No time to open even one: writing the note would say that a round
    //    started now, and put the next look off for another hour.
    if ($looked === 0 && !$ended) {
        return max($bad, $before);
    }
    if ($ended) {
        $at     = 0;
        $before = $bad;
        $bad    = 0;
    }
    codeRetentionNote(CUERCODE_JOB_CONTENT_OPEN_KEY, $at . '|' . $bad . '|' . $before, $copy);

    return max($bad, $before);
}

/**
 * 🔎 Does this finished code open, with its picture? One with no picture file is
 *    counted elsewhere (contentResealCountMissing()), one too large to open
 *    here is not judged, and one changed meanwhile is fine.
 *
 * @param int    $qrID   The code
 * @param string $copy   The copy acting
 * @param string $folder The real qrcodes folder
 * @return bool
 */
function contentResealOpens(int $qrID, string $copy, string $folder): bool
{
    $row = contentResealReadRow($qrID, $copy, false);
    if ($row === null || $row['deletedAt'] !== null) {
        return true;
    }

    $opens = true;
    try {
        contentStoreOpenRow($row);
        $picture = contentResealFindPicture($row, $folder);
        if ($picture['state'] === 'problem') {
            $opens = false;
        } elseif ($picture['state'] === 'file') {
            $opens = (contentStoreReadPicture($picture['path'], (string) $row['qrUUID']) !== '');
        }
    } catch (ContentStoreException $e) {
        $opens = false;
    }

    return $opens || contentResealReadRow($qrID, $copy, false) !== $row;
}

/**
 * 🗣️ A run in plain words. PURE.
 *
 * @param array<string, mixed> $result From contentResealRun()
 * @return array{lines: array<int, string>, problems: array<int, string>}
 */
function contentResealLines(array $result): array
{
    $words  = ['lines' => [], 'problems' => []];
    $prefix = 'CueRCode code encryption: ';

    if ($result['ok'] !== true) {
        $words['problems'][] = $prefix . 'stopped by a database problem - see the error log. What was not done is tried again.';
    }
    $said = [
        'copy_unknown' => 'nothing was done, because this copy of the site cannot tell which copy it is.',
        'clock'        => 'nothing was changed, because the database\'s clock and the web server\'s differ by ' . intdiv(abs((int) $result['clockGap']), 60) . ' minutes.',
        'switch'       => 'nothing was changed, because ' . $result['why'],
        'key'          => 'nothing was changed. ' . $result['why'],
        'copies'       => 'nothing was changed, because ' . $result['why'],
        'folder'       => 'nothing was changed, because the folder of stored pictures cannot be reached or written to.',
    ];
    if (isset($said[$result['skipped']])) {
        $words['problems'][] = $prefix . $said[$result['skipped']];
        return $words;
    }

    if ($result['codes'] > 0) {
        $missing = '';
        if ($result['noPicture'] > 0) {
            $missing = ' (' . (int) $result['noPicture'] . ' of them have no picture file)';
        }
        $words['lines'][] = $prefix . (int) $result['codes'] . ' stored code(s) encrypted with the current key' . $missing . '.';
    }
    if ($result['styles'] > 0) {
        $words['lines'][] = $prefix . (int) $result['styles'] . ' saved style(s) of dynamic codes dealt with.';
    }
    if ($result['cleared'] > 0) {
        $words['lines'][] = $prefix . (int) $result['cleared'] . ' deleted code(s) cleared.';
    }
    if ($result['dated'] > 0) {
        $words['lines'][] = $prefix . (int) $result['dated'] . ' old code(s) with no known maker were given a last day.';
    }
    if ($result['pictureLeft'] > 0) {
        $words['problems'][] = $prefix . (int) $result['pictureLeft'] . ' of the encrypted code(s) have a picture that cannot be used (empty, shared, damaged or too large), so the picture was left as it was. Their numbers are in the error log.';
    }
    if ($result['unopened'] > 0) {
        $words['problems'][] = $prefix . (int) $result['unopened'] . ' encrypted code(s), or their pictures, cannot be opened. Their numbers are in the error log.';
    }
    if ($result['stuck'] > 0) {
        $words['problems'][] = $prefix . (int) $result['stuck'] . ' code(s), style(s) or link address(es) cannot be opened or do not make sense, so they were left as they are. Their numbers are in the error log.';
    }

    return $words;
}

// ==============================================================================
// 👀 What a Global Admin sees, and what the privacy page may say
// ==============================================================================

/**
 * 👀 Everything the page /admin/code-encryption/ shows. It counts every copy's
 *    records, and changes nothing.
 *
 * @param string|null $copy null = this copy
 * @return array<string, mixed>|null Null when it could not be read. With
 *         'ready' false (upgrade 0047 is not applied) nothing else is there
 */
function contentResealStatus(?string $copy = null): ?array
{
    if ($copy === null) {
        $copy = siteCopyValuesCopy();
    }

    try {
        if (!codeRetentionColumnsReady() || !contentStoreReady()) {
            return ['ready' => false];
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
        $codes  = 'SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ';
        $status = [
            'ready'    => true,
            'switch'   => contentStoreEncryptNew(),
            'current'  => null,
            'lastRun'  => codeRetentionReadNote(CUERCODE_JOB_CONTENT_RESEAL_KEY, $copy),
            'copies'   => contentResealCopies(),
            'plain'    => contentResealCount($codes . '`deletedAt` IS NULL AND `contentKeyID` IS NULL AND `contentSealed` IS NULL'),
            'toClear'  => contentResealCount($codes . contentResealToClearSql()),
            'damaged'  => contentResealCount($codes . contentResealDamagedSql()),
            'undated'  => 0,
            'styles'   => 0,
            'addresses' => 0,
            'files'    => contentResealCountFiles(CUERCODE_CONTENT_RESEAL_COUNT_SECONDS),
            'keys'     => [],
            'missing'  => null,
            'unopened' => 0,
            'older'    => contentResealOlderCopies(),
        ];
        if ($status['files'] !== null) {
            $status['missing'] = contentResealCountMissing($status['files']['files'], CUERCODE_CONTENT_RESEAL_MISSING_SECONDS);
        }
        $opened = codeRetentionReadNote(CUERCODE_JOB_CONTENT_OPEN_KEY, $copy);
        if ($opened !== null && preg_match('/^\d+\|(\d+)\|(\d+)$/D', $opened['value'], $match) === 1) {
            $status['unopened'] = max((int) $match[1], (int) $match[2]);
        }
        $current = contentStoreCurrentKey();
        if ($current !== null) {
            $status['current'] = $current['name'];
        }
        if (qrMadeByColumnReady()) {
            $status['undated'] = contentResealCount($codes . codeRetentionUndatedSql());
        }

        // 🔑 For each key: how much still needs it.
        $count = static function (string $name, string $what, int $total) use (&$status): void {
            if (!isset($status['keys'][$name])) {
                $status['keys'][$name] = ['codes' => 0, 'styles' => 0, 'addresses' => 0, 'files' => 0];
            }
            $status['keys'][$name][$what] += $total;
        };
        foreach (array_keys(contentStoreKeys()) as $name) {
            $count((string) $name, 'codes', 0);
        }
        foreach ($status['copies'] as $reported) {
            foreach ($reported['held'] as $name => $state) {
                if ($state !== 'gone') {
                    $count((string) $name, 'codes', 0);
                }
            }
        }
        $stmt = dbQuery('SELECT `contentKeyID` AS `keyName`, COUNT(*) AS `total` FROM `tblQRCodes` WHERE `contentKeyID` IS NOT NULL GROUP BY `contentKeyID`');
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $count((string) $row['keyName'], 'codes', (int) $row['total']);
        }
        $stmt->close();
        if (contentStoreStyleColumnReady()) {
            $status['styles'] = contentResealCount(
                'SELECT COUNT(*) AS `total` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . contentResealStyleSql(),
                's',
                [CUERCODE_SEALED_STYLE_PREFIX . '%']
            );
            $stmt = dbQuery(
                "SELECT SUBSTRING_INDEX(SUBSTRING(`styleJSON`, 5), ':', 1) AS `keyName`, COUNT(*) AS `total` FROM `tblQRRedirects` /* any kind of link */ WHERE `styleJSON` LIKE ? GROUP BY `keyName`",
                's',
                [CUERCODE_SEALED_STYLE_PREFIX . '%']
            );
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $count((string) $row['keyName'], 'styles', (int) $row['total']);
            }
            $stmt->close();
        }
        // 🔗 Decision 0132: the addresses links lead to.
        if (linkAddressReady()) {
            foreach (linkAddressColumns() as $place) {
                $status['addresses'] += contentResealCount('SELECT COUNT(*) AS `total` FROM `' . $place['table'] . '` /* any kind of link */ WHERE ' . linkAddressPlainSql($place['column']));
            }
            $stmt = dbQuery('SELECT `contentKeyID` AS `keyName`, COUNT(*) AS `total` FROM `tblLinkAddresses` WHERE `contentKeyID` IS NOT NULL GROUP BY `contentKeyID`');
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $count((string) $row['keyName'], 'addresses', (int) $row['total']);
            }
            $stmt->close();
        }
        if ($status['files'] !== null) {
            foreach ($status['files']['keys'] as $name => $total) {
                $count((string) $name, 'files', $total);
            }
        }

        return $status;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * 🚦 How the last run ended, for the admin page. PURE. "Finished" is not said
 *    plainly while a code is known not to open or to have no picture file.
 *
 * @param array<string, mixed> $status From contentResealStatus(), with a lastRun
 * @return string The run's note, or 'gaps'
 */
function contentResealRunState(array $status): string
{
    $state = (string) $status['lastRun']['value'];
    if ($state === 'done' && ($status['unopened'] > 0 || $status['damaged'] > 0 || ($status['missing'] !== null && $status['missing']['total'] > 0))) {
        return 'gaps';
    }

    return $state;
}

/**
 * 🗝️ What to say about a key on the admin page. PURE. "Not needed" is said only
 *    when nothing at all uses it, every file was looked at, and every copy
 *    heard from writes with another key.
 *
 * @param array<string, mixed> $status From contentResealStatus()
 * @param string               $name   The key's name
 * @return array{state: 'current'|'needed'|'unused'|'unsure', words: string}
 */
function contentResealKeyWords(array $status, string $name): array
{
    $use  = $status['keys'][$name];
    $left = $use['codes'] + $use['styles'] + $use['files'];
    if (isset($use['addresses'])) {
        $left += $use['addresses'];
    }
    if ($status['current'] === $name) {
        return ['state' => 'current', 'words' => 'New codes are written with it on this copy.'];
    }
    if ($left > 0) {
        return ['state' => 'needed', 'words' => 'Still needed. Do not remove it.'];
    }
    foreach ($status['copies'] as $copy) {
        if ($copy['current'] === $name) {
            return ['state' => 'needed', 'words' => 'The ' . siteCopyLabel($copy['copy']) . ' copy still writes with it (last heard from ' . $copy['at'] . ' UTC). Do not remove it.'];
        }
    }
    if ($status['files'] === null || $status['files']['finished'] !== true || $status['files']['unknown'] > 0) {
        return ['state' => 'unsure', 'words' => 'No record uses it, but not every picture file could be checked. Do not remove it yet.'];
    }

    return ['state' => 'unused', 'words' => 'Nothing stored needs it. If it is an old key, it can be removed from every copy. If it is a new key, it is ready to be made the first one once every copy shows "Same key".'];
}

/**
 * 🔏 May the privacy page say that everything codes contain is stored
 *    encrypted? Only while the switch is on and the live copy's job, within the
 *    last day, found nothing readable left.
 *
 * @return array{allEncrypted: bool, oldCodesDated: bool} oldCodesDated: old
 *         codes with no known maker have been given a last day
 */
function contentResealPrivacyFacts(): array
{
    $facts = ['allEncrypted' => false, 'oldCodesDated' => false];
    try {
        if (!function_exists('dbQuery') || !codeRetentionColumnsReady()) {
            return $facts;
        }
        $facts['oldCodesDated'] = (codeRetentionOldCodesGrace() !== null);
        $note                   = codeRetentionReadNote(CUERCODE_JOB_CONTENT_RESEAL_KEY, 'live');
        $facts['allEncrypted']  = ($note !== null && $note['value'] === 'done' && $note['ago'] >= 0 && $note['ago'] < 86400 && contentStoreEncryptNew() === true);
    } catch (\Throwable $e) {
        return ['allEncrypted' => false, 'oldCodesDated' => false];
    }

    return $facts;
}
