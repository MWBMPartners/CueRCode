<?php
/**
 * ==============================================================================
 * 📧 CueRCode - Reminder emails before an API key ends (decision 0117, #236)
 * ==============================================================================
 *
 * Path: _functions/fn_api_key_reminders.php
 *
 * WHAT IT DOES (plain English). A step of the every-minute job, on the live
 * copy only (keys are shared by every copy, so a test site would send
 * everything twice):
 *   - the ACCOUNT OWNER is emailed 30, 7 and 1 days before a key ends, and
 *     once when it has ended;
 *   - the owner of a REPLACED key is emailed a day before the old secret stops,
 *     but only when a program has used that old secret since the replacement
 *     and in the last two days;
 *   - the GLOBAL ADMINS get the same news in one email about every key, at most
 *     once a day.
 * Who is emailed, how many days before, and how often the admins are, are all
 * settings (live site only). Nothing here is fixed in code.
 *
 * EACH REMINDER GOES ONCE. `expiryReminderAt` (upgrade 0060) holds the moment
 * the last one was queued. A reminder is due when its moment ("7 days before
 * the end") has come and lies after that date: apiKeyReminderStage(). So:
 *   - a job that runs every minute sends each one once;
 *   - after days without the job, only the latest one goes, not all of them;
 *   - using the key moves its end a year on, so the rest are not due any more,
 *     and next time a new round starts by itself.
 * The email is queued and the date is written in ONE transaction: if queuing
 * fails, nothing is written and the next run tries again.
 *
 * WHAT IS NEVER IN AN EMAIL: the secret. The owner sees the key's name and
 * first characters. The admins see the account NUMBER and the first
 * characters only; names and addresses stay on /admin/api-keys/.
 *
 * Nothing is sent, or noted as sent, while the site's email is switched off,
 * so nobody gets a pile of old reminders when it is switched on.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236, stage 4 of the app accounts and keys plan)
 * @see         fn_api_key_expiry.php - when a key ends
 * @see         _includes/cron/process_email_queue.php - Step 20 runs this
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_key_expiry.php';

// ==============================================================================
// ⚙️ The settings (Global Admin, live site only) and what applies without them
// ==============================================================================

/** @var string Days before the end to send a reminder; 0 = when it has ended; "none" = never. */
const CUERCODE_SETTING_API_KEY_REMINDER_DAYS = 'api_key_reminder_days';

/** @var string ...unless a Global Admin has chosen others. */
const CUERCODE_API_KEY_REMINDER_DAYS_DEFAULT = '30, 7, 1, 0';

/** @var string What is stored for "send none". */
const CUERCODE_API_KEY_REMINDER_NONE = 'none';

/** @var int The most days before the end, and the most reminders for one key. */
const CUERCODE_API_KEY_REMINDER_DAYS_MAX = 365;
const CUERCODE_API_KEY_REMINDER_COUNT_MAX = 10;

/** @var string Days before a replaced key's old secret stops (0 = no such reminder). */
const CUERCODE_SETTING_API_KEY_OVERLAP_REMINDER_DAYS = 'api_key_overlap_reminder_days';
const CUERCODE_API_KEY_OVERLAP_REMINDER_DAYS_DEFAULT = 1;

/** @var string Is the account owner emailed? */
const CUERCODE_SETTING_API_KEY_REMIND_OWNER = 'api_key_reminder_to_owner';

/** @var string Are the Global Admins emailed? */
const CUERCODE_SETTING_API_KEY_REMIND_ADMINS = 'api_key_reminder_to_admins';

/** @var string Hours between two emails to the Global Admins. */
const CUERCODE_SETTING_API_KEY_REMINDER_ADMIN_HOURS = 'api_key_reminder_admin_hours';
const CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_DEFAULT = 24;
const CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_MAX = 168;

// ==============================================================================
// 🔢 How the job behaves (nothing commercial: these only keep it sensible)
// ==============================================================================

/** @var int "It has ended" is not sent later than this many days after the end. */
const CUERCODE_API_KEY_ENDED_NOTICE_DAYS = 14;

/** @var int An old secret counts as still in use when it was used this recently. */
const CUERCODE_API_KEY_OVERLAP_USED_DAYS = 2;

/** @var int Seconds one run may take. */
const CUERCODE_API_KEY_REMINDER_SECONDS = 20;

/** @var int The most accounts one run emails. Many keys can end close together
 *  (every key from before upgrade 0060 has the same date), and all their emails
 *  at once would fill the queue that password resets use too. The rest follow
 *  in the next minutes, the soonest end first. */
const CUERCODE_API_KEY_REMINDER_ACCOUNTS = 5;

/** @var int Most keys listed in one email to the admins. */
const CUERCODE_API_KEY_REMINDER_ADMIN_LINES = 50;

/** @var string The note that says when the admins were last emailed, and up to which moment. */
const CUERCODE_JOB_API_KEY_ADMIN_EMAIL_KEY = 'job:api_key_admin_email';

/** @var string The lock that keeps two runs apart (each database has its own). */
const CUERCODE_API_KEY_REMINDER_LOCK = 'cuercode_key_reminders:';

// ==============================================================================
// 🧮 PURE: the days, and which reminder is due
// ==============================================================================

/**
 * 🧮 Read a list of days such as "30, 7, 1, 0". PURE. The answer is each once,
 *    the longest first. "none" gives an empty list.
 *
 * @param string $text
 * @return array{ok: bool, days: array<int, int>, error: string}
 */
function apiKeyReminderParseDays(string $text): array
{
    $refuse = static function (string $message): array {
        return ['ok' => false, 'days' => [], 'error' => $message];
    };
    $help = 'Type whole numbers of days from 0 to ' . CUERCODE_API_KEY_REMINDER_DAYS_MAX . ', separated by commas, or the word "' . CUERCODE_API_KEY_REMINDER_NONE . '".';

    $text = trim($text);
    if (strtolower($text) === CUERCODE_API_KEY_REMINDER_NONE) {
        return ['ok' => true, 'days' => [], 'error' => ''];
    }
    $parts = preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || $parts === []) {
        return $refuse($help);
    }
    $days = [];
    foreach ($parts as $part) {
        if (preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $part) !== 1 || (int) $part > CUERCODE_API_KEY_REMINDER_DAYS_MAX) {
            return $refuse($help);
        }
        $days[(int) $part] = (int) $part;
    }
    if (count($days) > CUERCODE_API_KEY_REMINDER_COUNT_MAX) {
        return $refuse('That is too many: at most ' . CUERCODE_API_KEY_REMINDER_COUNT_MAX . ' reminders for one key.');
    }
    rsort($days);

    return ['ok' => true, 'days' => $days, 'error' => ''];
}

/**
 * 🧮 A list of days the way it is stored. PURE.
 *
 * @param array<int, int> $days From apiKeyReminderParseDays()
 * @return string
 */
function apiKeyReminderDaysText(array $days): string
{
    if ($days === []) {
        return CUERCODE_API_KEY_REMINDER_NONE;
    }

    return implode(', ', $days);
}

/**
 * ⏰ Which reminder is due for a key now? PURE.
 *
 * A reminder's moment is so many days before the end. The one that counts is
 * the latest whose moment has come. It is due when nothing has been queued
 * since that moment.
 *
 * A key that ends because it is not used gets no reminder longer than about
 * half the time it may go unused. Otherwise, with a time of 1 month and a
 * reminder 30 days before, every single use would set off another email.
 *
 * @param int             $secondsLeft    Until the end (0 or less = it has ended)
 * @param int|null        $remindedBefore Seconds from the last reminder to the end; null = none was sent
 * @param array<int, int> $days           From apiKeyReminderParseDays()
 * @param int|null        $unusedMonths   Months it may go unused; null when it ends for another reason
 * @return int|null The number of days (0 = "it has ended"); null = nothing is due
 */
function apiKeyReminderStage(int $secondsLeft, ?int $remindedBefore, array $days, ?int $unusedMonths): ?int
{
    $stage = null;
    foreach ($days as $day) {
        if ($secondsLeft <= 0) {
            // ⌛ It has ended: "7 days left" would be untrue.
            if ($day === 0) {
                $stage = 0;
            }
            continue;
        }
        if ($day === 0 || $secondsLeft > $day * 86400) {
            continue;
        }
        if ($unusedMonths !== null && $day > $unusedMonths * 14) {
            continue;
        }
        if ($stage === null || $day < $stage) {
            $stage = $day;
        }
    }
    if ($stage === null) {
        return null;
    }
    if ($remindedBefore !== null && $remindedBefore <= $stage * 86400) {
        return null;
    }

    return $stage;
}

/**
 * ⏰ The same for one row from apiKeyReminderRows(), including the old secret
 *    of a replaced key. PURE.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $settings From apiKeyReminderSettings()
 * @return bool
 */
function apiKeyReminderIsDue(array $row, array $settings): bool
{
    $left   = (int) $row['secondsLeft'];
    $before = null;
    if ($row['remindedBefore'] !== null) {
        $before = (int) $row['remindedBefore'];
    }

    // 🔄 An old secret: once, and only when a program still uses it.
    if ($row['replacedByKeyID'] !== null) {
        return $settings['overlapDays'] > 0 && $left > 0 && $left <= $settings['overlapDays'] * 86400
            && $before === null && (int) $row['oldStillUsed'] === 1;
    }

    $months = null;
    if ((string) $row['endCause'] === 'unused') {
        $months = (int) $settings['unusedMonths'];
    }

    return apiKeyReminderStage($left, $before, $settings['days'], $months) !== null;
}

// ==============================================================================
// ⚙️ REQUEST: the settings as stored
// ==============================================================================

/**
 * ⚙️ The settings, read straight from the database. getConfig() answers a
 *    failed read with a default, and "cannot tell" must not become "yes, email
 *    everybody".
 *
 * @return array{days: array<int, int>, overlapDays: int, owner: bool, admins: bool, adminHours: int, unusedMonths: int}|null
 *         Null when they could not be read or one makes no sense
 */
function apiKeyReminderSettings(): ?array
{
    // 📌 What applies while a setting has no row.
    $values = [
        CUERCODE_SETTING_API_KEY_REMINDER_DAYS         => CUERCODE_API_KEY_REMINDER_DAYS_DEFAULT,
        CUERCODE_SETTING_API_KEY_OVERLAP_REMINDER_DAYS => (string) CUERCODE_API_KEY_OVERLAP_REMINDER_DAYS_DEFAULT,
        CUERCODE_SETTING_API_KEY_REMIND_OWNER          => '1',
        CUERCODE_SETTING_API_KEY_REMIND_ADMINS         => '1',
        CUERCODE_SETTING_API_KEY_REMINDER_ADMIN_HOURS  => (string) CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_DEFAULT,
    ];
    try {
        $stmt = dbQuery(
            'SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `settingKey` IN (?, ?, ?, ?, ?)',
            'sssss',
            array_keys($values)
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    foreach ($rows as $row) {
        $values[(string) $row['settingKey']] = (string) $row['settingValue'];
    }

    $days    = apiKeyReminderParseDays($values[CUERCODE_SETTING_API_KEY_REMINDER_DAYS]);
    $overlap = apiKeySettingNumber($values[CUERCODE_SETTING_API_KEY_OVERLAP_REMINDER_DAYS], 0, CUERCODE_API_KEY_OVERLAP_DAYS_MAX);
    $hours   = apiKeySettingNumber($values[CUERCODE_SETTING_API_KEY_REMINDER_ADMIN_HOURS], 1, CUERCODE_API_KEY_REMINDER_ADMIN_HOURS_MAX);
    $months  = apiKeyUnusedMonthsStrict();
    if (!$days['ok'] || $overlap === null || $hours === null || $months === null) {
        return null;
    }

    return [
        'days'         => $days['days'],
        'overlapDays'  => $overlap,
        'owner'        => filter_var($values[CUERCODE_SETTING_API_KEY_REMIND_OWNER], FILTER_VALIDATE_BOOLEAN),
        'admins'       => filter_var($values[CUERCODE_SETTING_API_KEY_REMIND_ADMINS], FILTER_VALIDATE_BOOLEAN),
        'adminHours'   => $hours,
        'unusedMonths' => $months,
    ];
}

// ==============================================================================
// 🗄️ Reading the keys
// ==============================================================================

/**
 * 📋 Keys that end soon enough to be told about, or ended lately. Keys somebody
 *    switched off, and keys of an account that is not active, are never here.
 *    The database's own clock decides. A database problem throws.
 *
 * @param array<string, mixed> $settings From apiKeyReminderSettings()
 * @param string               $extra    More conditions: a fixed text of this file, starting with " AND"
 * @param string               $types    For $extra
 * @param array<int, mixed>    $values   For $extra
 * @param bool                 $lock     Lock the rows (inside a transaction)
 * @return array<int, array<string, mixed>>
 */
function apiKeyReminderRows(array $settings, string $extra = '', string $types = '', array $values = [], bool $lock = false): array
{
    $end      = apiKeyEndSql('k', (int) $settings['unusedMonths']);
    $furthest = max(array_merge([0, (int) $settings['overlapDays']], $settings['days']));
    $sql      = 'SELECT `k`.`apiKeyID`, `k`.`apiKeyPrefix`, `k`.`apiKeyName`, `k`.`userID`, `k`.`lastUsedAt`, `k`.`replacedByKeyID`, '
        . $end . ' AS `endsAt`, ' . apiKeyEndCauseSql('k', (int) $settings['unusedMonths']) . ' AS `endCause`, '
        . 'TIMESTAMPDIFF(SECOND, NOW(), ' . $end . ') AS `secondsLeft`, '
        . 'TIMESTAMPDIFF(SECOND, `k`.`expiryReminderAt`, ' . $end . ') AS `remindedBefore`, '
        // 🔄 updatedAt of an old secret's row is when the key was replaced:
        //    using a key does not move it.
        . 'COALESCE(`k`.`lastUsedAt` >= `k`.`updatedAt` AND `k`.`lastUsedAt` >= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_API_KEY_OVERLAP_USED_DAYS . ' DAY), 0) AS `oldStillUsed` '
        . 'FROM `tblAPIKeys` AS `k` '
        . 'LEFT JOIN `tblAPIKeys` AS `r` ON `r`.`apiKeyID` = `k`.`replacedByKeyID` '
        . 'LEFT JOIN `tblUsers` AS `u` ON `u`.`userID` = `k`.`userID` '
        . "WHERE (`k`.`userID` IS NULL OR `u`.`status` = 'active') "
        . 'AND ((`k`.`isActive` = 1 AND `k`.`expiredAt` IS NULL AND (`k`.`replacedByKeyID` IS NULL OR `r`.`isActive` = 1)) '
        . 'OR (`k`.`expiredAt` IS NOT NULL AND `k`.`replacedByKeyID` IS NULL)) '
        . 'AND ' . $end . ' <= DATE_ADD(NOW(), INTERVAL ' . $furthest . ' DAY) '
        . 'AND ' . $end . ' >= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_API_KEY_ENDED_NOTICE_DAYS . ' DAY)' . $extra
        . ' ORDER BY `endsAt`, `k`.`apiKeyID`';
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = dbQuery($sql, $types, $values);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

// ==============================================================================
// ✍️ PURE: the words
// ==============================================================================

/**
 * 🗓️ A stored time as an email says it, with the time zone it is in.
 *
 * @param string|null $utc
 * @return string
 */
function apiKeyReminderTime(?string $utc): string
{
    if ($utc === null) {
        return 'never';
    }

    return siteFormatDatabaseTime($utc, 'j M Y H:i T');
}

/**
 * 🗣️ One key in the owner's email.
 *
 * @param array<string, mixed> $row From apiKeyReminderRows()
 * @return array{title: string, lines: array<int, string>}
 */
function apiKeyReminderOwnerSection(array $row): array
{
    $name = trim((string) $row['apiKeyName']);
    if ($name === '') {
        $name = 'API key without a name';
    }
    $section = ['title' => $name . ' (starts with ' . (string) $row['apiKeyPrefix'] . ')', 'lines' => []];
    $end     = apiKeyReminderTime((string) $row['endsAt']);

    if ($row['replacedByKeyID'] !== null) {
        $section['lines'][] = 'You replaced this key. Its old secret stops working on ' . $end . '.';
        $section['lines'][] = 'A program still used the old secret on ' . apiKeyReminderTime((string) $row['lastUsedAt']) . '. Give that program the new secret before then.';

        return $section;
    }

    $lastUsed = null;
    if ($row['lastUsedAt'] !== null) {
        $lastUsed = (string) $row['lastUsedAt'];
    }
    if ((int) $row['secondsLeft'] <= 0) {
        $section['lines'][] = 'Ended on ' . $end . '. It no longer works.';
        $section['lines'][] = 'Last used: ' . apiKeyReminderTime($lastUsed) . '.';
        $section['lines'][] = 'If you still need it, replace it on your account page. You get a new secret with the same name, scopes and limits.';

        return $section;
    }

    $section['lines'][] = 'Ends on ' . $end . '.';
    $section['lines'][] = 'Last used: ' . apiKeyReminderTime($lastUsed) . '.';
    if ((string) $row['endCause'] === 'unused') {
        $section['lines'][] = 'To keep it, use it at least once before then. That starts its time again.';
    } else {
        $section['lines'][] = 'It has a fixed end date, so using it does not change this. To carry on, make a new key before then.';
    }

    return $section;
}

/**
 * ✉️ The owner's email: subject, first lines and one part for each key.
 *
 * The subject never names a key: the email log keeps subjects.
 *
 * @param array<int, array<string, mixed>> $rows The keys whose reminder is due (at least one)
 * @return array{subject: string, lines: array<int, string>, sections: array<int, array{title: string, lines: array<int, string>}>}
 */
function apiKeyReminderOwnerEmail(array $rows): array
{
    $ended    = 0;
    $sections = [];
    foreach ($rows as $row) {
        if ((int) $row['secondsLeft'] <= 0) {
            $ended++;
        }
        $sections[] = apiKeyReminderOwnerSection($row);
    }

    $subject = 'Your CueRCode API keys: some end soon or have ended';
    if ($ended === 0) {
        $subject = 'CueRCode API keys that end soon';
        if (count($rows) === 1) {
            $subject = 'A CueRCode API key of yours ends soon';
        }
    } elseif ($ended === count($rows)) {
        $subject = 'CueRCode API keys of yours have ended';
        if (count($rows) === 1) {
            $subject = 'A CueRCode API key of yours has ended';
        }
    }

    return [
        'subject'  => $subject,
        'lines'    => ['An API key lets a program of yours use CueRCode. If you do not need a key listed here any more, you do not have to do anything.'],
        'sections' => $sections,
    ];
}

/**
 * ✉️ The Global Admins' email. Account numbers and first characters only.
 *
 * @param array<int, array<string, mixed>> $rows From apiKeyReminderRows()
 * @return array{subject: string, lines: array<int, string>, sections: array<int, array{title: string, lines: array<int, string>}>}
 */
function apiKeyReminderAdminEmail(array $rows): array
{
    $soon  = [];
    $ended = [];
    foreach ($rows as $row) {
        $who = 'no account';
        if ($row['userID'] !== null) {
            $who = 'account ' . (int) $row['userID'];
        }
        $lastUsed = null;
        if ($row['lastUsedAt'] !== null) {
            $lastUsed = (string) $row['lastUsedAt'];
        }
        $words = 'Key number ' . (int) $row['apiKeyID'] . ' (starts with ' . (string) $row['apiKeyPrefix'] . ', ' . $who . '), last used: ' . apiKeyReminderTime($lastUsed) . '.';
        if ((int) $row['secondsLeft'] <= 0) {
            $ended[] = apiKeyReminderTime((string) $row['endsAt']) . ': ' . $words;
        } elseif ($row['replacedByKeyID'] !== null) {
            $soon[] = apiKeyReminderTime((string) $row['endsAt']) . ': ' . $words . ' The old secret of a replaced key, still in use.';
        } else {
            $soon[] = apiKeyReminderTime((string) $row['endsAt']) . ': ' . $words;
        }
    }

    $sections = [];
    foreach ([['Ending soon', $soon], ['Ended', $ended]] as [$title, $lines]) {
        if ($lines === []) {
            continue;
        }
        $shown = array_slice($lines, 0, CUERCODE_API_KEY_REMINDER_ADMIN_LINES);
        if (count($lines) > count($shown)) {
            $shown[] = '...and ' . (count($lines) - count($shown)) . ' more on the API keys screen.';
        }
        $sections[] = ['title' => $title . ' (' . count($lines) . ')', 'lines' => $shown];
    }

    return [
        'subject'  => 'CueRCode: API keys that end soon or have ended',
        'lines'    => ['API keys that have reached a reminder since the last email like this. Who is emailed, and when, is set under Settings, API keys.'],
        'sections' => $sections,
    ];
}

// ==============================================================================
// 📬 Sending
// ==============================================================================

/**
 * 📬 Queue one email. Throws when it could not be queued, so the caller's
 *    transaction is undone and the next run tries again.
 *
 * @param string               $to
 * @param array<string, mixed> $email With subject, lines and sections
 * @param string               $path  The page the email's one link opens
 * @param string               $label The words on that link
 * @return void
 */
function apiKeyReminderQueue(string $to, array $email, string $path, string $label): void
{
    // ✉️ The plain notice every other CueRCode notice uses.
    if (!dynamicQrQueueNotice($to, $email['subject'], $email['lines'], $email['sections'], dynamicQrSitePage($path), $label)) {
        throw new \RuntimeException('A reminder could not be queued.');
    }
}

/**
 * 👤 One account: queue one email about every key of it whose reminder is due,
 *    and note it on those keys, together or not at all.
 *
 * The account is locked first and then its keys, as when a key is replaced.
 * Everything is looked at again behind the lock: a key used, replaced or
 * revoked a moment ago is left alone. A database problem throws.
 *
 * @param int|null             $userID   Null = keys that belong to no account (noted for the admins only)
 * @param array<string, mixed> $settings
 * @return int How many keys were noted
 */
function apiKeyReminderForAccount(?int $userID, array $settings): int
{
    $db = getDB();
    $db->begin_transaction();
    try {
        $email = '';
        $which = ' AND `k`.`userID` IS NULL';
        $types = '';
        $value = [];
        if ($userID !== null) {
            $stmt = dbQuery("SELECT `email` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' FOR UPDATE", 'i', [$userID]);
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_array($user)) {
                $db->rollback();
                return 0;
            }
            $email = (string) $user['email'];
            $which = ' AND `k`.`userID` = ?';
            $types = 'i';
            $value = [$userID];
        }

        $due = [];
        foreach (apiKeyReminderRows($settings, $which, $types, $value, true) as $row) {
            if (apiKeyReminderIsDue($row, $settings)) {
                $due[] = $row;
            }
        }
        if ($due === []) {
            $db->rollback();
            return 0;
        }

        if ($settings['owner'] && $email !== '') {
            apiKeyReminderQueue($email, apiKeyReminderOwnerEmail($due), '/account/#api-keys-section', 'Open your API keys');
        }
        foreach ($due as $row) {
            // 📌 updatedAt keeps its value: the key itself has not changed.
            $stmt = dbQuery('UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `expiryReminderAt` = NOW() WHERE `apiKeyID` = ?', 'i', [(int) $row['apiKeyID']]);
            $stmt->close();
        }
        $db->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly($db);
        throw $e;
    }

    return count($due);
}

/**
 * 🛡️ One email to every Global Admin about the keys noted since the last one,
 *    at most once in the number of hours set. A database problem throws.
 *
 * The note keeps the moment up to which keys were told about. This runs BEFORE
 * the accounts' emails, so everything noted by earlier runs is finished with
 * and nothing can fall between two emails.
 *
 * @param array<string, mixed> $settings
 * @return int How many admins were emailed
 */
function apiKeyReminderForAdmins(array $settings): int
{
    $copy = siteCopyValuesCopy();
    $note = codeRetentionReadNote(CUERCODE_JOB_API_KEY_ADMIN_EMAIL_KEY, $copy);
    // 🕰️ A note from the future was made while a clock was wrong.
    if ($note !== null && $note['ago'] < $settings['adminHours'] * 3600 && $note['ago'] >= -CUERCODE_CODE_CLOCK_LIMIT) {
        return 0;
    }

    $stmt  = dbQuery('SELECT NOW() AS `upTo`, DATE_SUB(NOW(), INTERVAL ? HOUR) AS `fromFirst`', 'i', [$settings['adminHours']]);
    $times = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $from = (string) $times['fromFirst'];
    if ($note !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $note['value']) === 1 && $note['value'] <= (string) $times['upTo']) {
        $from = $note['value'];
    }

    $rows = [];
    foreach (apiKeyReminderRows($settings, ' AND `k`.`expiryReminderAt` >= ? AND `k`.`expiryReminderAt` < ?', 'ss', [$from, (string) $times['upTo']]) as $row) {
        // ✅ Not one that has been used since: nothing is due for it any more.
        $months = null;
        if ((string) $row['endCause'] === 'unused') {
            $months = (int) $settings['unusedMonths'];
        }
        if ($row['replacedByKeyID'] !== null || apiKeyReminderStage((int) $row['secondsLeft'], null, $settings['days'], $months) !== null) {
            $rows[] = $row;
        }
    }
    if ($rows === []) {
        return 0;
    }
    $admins = dynamicQrGlobalAdminEmails();
    if ($admins === []) {
        return 0;
    }

    $email = apiKeyReminderAdminEmail($rows);
    $db    = getDB();
    $db->begin_transaction();
    try {
        foreach ($admins as $admin) {
            apiKeyReminderQueue($admin, $email, '/admin/api-keys/', 'Open the API keys screen');
        }
        if (!codeRetentionNote(CUERCODE_JOB_API_KEY_ADMIN_EMAIL_KEY, (string) $times['upTo'], $copy)) {
            throw new \RuntimeException('The email to the admins could not be noted.');
        }
        $db->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly($db);
        throw $e;
    }

    return count($admins);
}

/**
 * 🔒 Take or give back the lock that keeps two runs of this step apart.
 *
 * @param bool $take
 * @return bool
 */
function apiKeyReminderLock(bool $take): bool
{
    $what = 'RELEASE_LOCK(LEFT(CONCAT(?, DATABASE()), 64))';
    if ($take) {
        $what = 'GET_LOCK(LEFT(CONCAT(?, DATABASE()), 64), 0)';
    }
    $stmt = dbQuery('SELECT ' . $what . ' AS `lockResult`', 's', [CUERCODE_API_KEY_REMINDER_LOCK]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row) && (int) $row['lockResult'] === 1;
}

/**
 * ⏱️ The every-minute step (live copy only).
 *
 * @return array{ok: bool, skipped: string, keys: int, admins: int} keys: how
 *         many keys a reminder was noted for; admins: how many were emailed;
 *         skipped: '', 'not_live', 'upgrade' (0060 waits), 'email_off',
 *         'setting', 'off' (nobody is to be emailed), 'clock' or 'busy'
 */
function apiKeyReminderRun(): array
{
    $result = ['ok' => true, 'skipped' => '', 'keys' => 0, 'admins' => 0];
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
    if ((int) getConfig('email_enabled', 0) !== 1) {
        $result['skipped'] = 'email_off';
        return $result;
    }
    $settings = apiKeyReminderSettings();
    if ($settings === null) {
        $result['skipped'] = 'setting';
        return $result;
    }
    if ((!$settings['owner'] && !$settings['admins']) || ($settings['days'] === [] && $settings['overlapDays'] === 0)) {
        $result['skipped'] = 'off';
        return $result;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';

    $failed = [];
    $locked = false;
    try {
        if (codeRetentionClockIsWrong(codeRetentionClockGap())) {
            $result['skipped'] = 'clock';
            return $result;
        }
        $locked = apiKeyReminderLock(true);
        if (!$locked) {
            $result['skipped'] = 'busy';
            return $result;
        }

        if ($settings['admins']) {
            try {
                $result['admins'] = apiKeyReminderForAdmins($settings);
            } catch (\Throwable $e) {
                // 📌 The accounts' own emails still go.
                $failed[] = 'Global Admins (' . get_class($e) . ')';
            }
        }

        // 👥 The accounts with something due, the soonest end first.
        $accounts = [];
        foreach (apiKeyReminderRows($settings) as $row) {
            if (apiKeyReminderIsDue($row, $settings)) {
                $accounts['a' . (string) $row['userID']] = $row['userID'];
            }
        }
        $stopAt = microtime(true) + CUERCODE_API_KEY_REMINDER_SECONDS;
        $emailed = 0;
        foreach ($accounts as $userID) {
            if (microtime(true) >= $stopAt || $emailed >= CUERCODE_API_KEY_REMINDER_ACCOUNTS) {
                break;
            }
            if ($userID !== null) {
                $userID = (int) $userID;
            }
            try {
                $noted           = apiKeyReminderForAccount($userID, $settings);
                $result['keys'] += $noted;
                // 📌 Only emails count: an account that fails, or a key that is
                //    only noted for the Global Admins, takes nobody's turn.
                if ($noted > 0 && $userID !== null && $settings['owner']) {
                    $emailed++;
                }
            } catch (\Throwable $e) {
                // 🛡️ One account that fails never holds up the others. By
                //    number only, never the address.
                $failed[] = 'account ' . (string) $userID . ' (' . get_class($e) . ')';
            }
        }
    } catch (\Throwable $e) {
        $failed[] = 'the step (' . get_class($e) . ')';
    } finally {
        if ($locked) {
            try {
                apiKeyReminderLock(false);
            } catch (\Throwable $e) {
                // 🔓 The lock ends with the connection anyway.
                $locked = false;
            }
        }
    }

    if ($failed !== []) {
        $result['ok'] = false;
        // 🧾 It is tried again every minute, so it is logged once an hour.
        if (function_exists('logError') && humanCheckStateLogDue('log:api_key_reminders_failed', 3600)) {
            logError('error', 'API key reminders could not be queued; they are tried again every minute', implode(', ', array_slice($failed, 0, 10)));
        }
    }

    return $result;
}

/**
 * 🗣️ What the account page and the developer guide say about reminders: a
 *    sentence, or '' when the owner is not emailed.
 *
 * @return string
 */
function apiKeyReminderPromise(): string
{
    if (apiKeyExpiryReady() !== true || (int) getConfig('email_enabled', 0) !== 1) {
        return '';
    }
    $settings = apiKeyReminderSettings();
    if ($settings === null || !$settings['owner']) {
        return '';
    }
    foreach ($settings['days'] as $day) {
        if ($day > 0 && $day <= $settings['unusedMonths'] * 14) {
            return 'We email you before a key ends.';
        }
    }

    return '';
}
