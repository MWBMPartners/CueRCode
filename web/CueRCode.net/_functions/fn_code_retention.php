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
 *     Admin settings. An account may choose its own time for its codes
 *     (tblUsers.codeKeepDays), and a request may give one for one code
 *     ("keep_days"), both within the limits an admin or the plan sets
 *     (codeKeepLimits()). A saved code has no date and is kept until deleted,
 *     unless it was saved with "keep_days"; the picture of a dynamic code
 *     never has one.
 *   - The every-minute job empties each code whose date has passed and removes
 *     its picture (codeRetentionRun()). The bare record stays, with the date it
 *     expired (keepUntil) and the date it was deleted (deletedAt); nothing
 *     treats it as a code again (decision 0120, #237). A member deleting a saved code, or one
 *     they made and did not save, has its contents and picture removed at once
 *     (codeRetentionDeleteSaved(), codeRetentionDeleteUnsaved()).
 *   - Once a day the live site removes leftover picture files: ones that no
 *     record knows, or that a code no longer uses
 *     (codeRetentionSweepStrayFiles()).
 *
 * ⚠️ THIS FILE DELETES PEOPLE'S CODES. Its rules, all on the side of keeping:
 *   1. Only a date written on the code itself can delete it. No setting is
 *      ever turned into a deletion directly, and a setting that cannot be read
 *      gives no date and changes no date.
 *   2. A dynamic code's picture, a code with no date or with no known rule is
 *      never touched, whatever its date says. A saved code is touched only
 *      when its rule is "saved" AND it has a date: only saving with
 *      "keep_days" writes both. (A copy running an older program saves a code
 *      either with no date or without that rule, so its codes are kept.)
 *   3. Everything is checked again, with the record locked, just before.
 *   4. A test site touches only codes made on it, and a copy that cannot tell
 *      which copy it is touches nothing (decisions 0085 and 0090).
 *   5. If the database's clock and PHP's differ by more than an hour, nothing
 *      is deleted and no date is changed: one of them is wrong, and every
 *      decision here depends on the date (codeRetentionClockGap()).
 *
 * Codes made before this existed have no date (keepRule is empty). Those with
 * no known maker are given one by codeRetentionDateOldCodes(), which the
 * encryption job calls (fn_content_reseal.php): never less than 7 days ahead.
 * The others are left alone.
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

/** 💽 Days the host keeps database backups (decision 0114). Not set: the privacy page does not mention them. */
const CUERCODE_SETTING_BACKUP_KEEP_DAYS = 'backup_keep_days';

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

/**
 * 💳 The plan limit (tblSubscriptionPlans.limitsJSON) that overrides the site's
 *    longest time: a number of days, or -1 for the longest there is. A plan
 *    WITHOUT it follows the site's setting; it never means 0 days.
 */
const CUERCODE_PLAN_LIMIT_CODE_KEEP_DAYS = 'code_keep_longest_days';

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

/** 🕊️ Days an old code with no known maker still has, at the least, when it is first given a date. */
const CUERCODE_CODE_OLD_GRACE_DAYS = 7;

/** 🧹 The daily sweep: how old a file must be (seconds), and files looked up at a time. */
const CUERCODE_CODE_SWEEP_FILE_AGE = 172800;
const CUERCODE_CODE_SWEEP_BATCH    = 500;

/**
 * 🛑 When too many files have no record to be believed (codeRetentionSweepLooksWrong()):
 *    this many are always believed, above it no more than this share (percent)
 *    of all the files, and never more than this many in all.
 */
const CUERCODE_CODE_SWEEP_UNKNOWN_FEW     = 5;
const CUERCODE_CODE_SWEEP_UNKNOWN_PERCENT = 5;
const CUERCODE_CODE_SWEEP_UNKNOWN_MOST    = 50;

/** 🕰️ How far apart the database's clock and PHP's may be (seconds). */
const CUERCODE_CODE_CLOCK_LIMIT = 3600;

/** @var int A picture that could not be removed is tried again every minute for this many days after its code was deleted, then once an hour. */
const CUERCODE_CODE_STUCK_RECENT_DAYS = 2;

/** 📒 The note a run leaves when the clocks disagreed (else "ran"). */
const CUERCODE_CODE_RETENTION_NOTE_CLOCK = 'clock';

/** 🔒 One run at a time for each copy (dynamicQrJobLock()). */
const CUERCODE_CODE_RETENTION_LOCK_PREFIX = 'cuercode_code_keep:';

/** 📒 Notes in the small state table (tblHumanCheckState), one set per copy. */
const CUERCODE_JOB_CODE_RETENTION_RAN_KEY     = 'job:code_retention_ran';
const CUERCODE_JOB_CODE_RETENTION_DELETED_KEY = 'job:code_retention_deleted';
const CUERCODE_JOB_CODE_SWEEP_KEY             = 'job:code_sweep_ran';
const CUERCODE_JOB_CODE_DATED_KEY             = 'job:code_old_dated';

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
// 📏 What an account may choose
// ==============================================================================

/**
 * 💳 The plan's own longest time for an account's codes.
 *
 * It is the account's own plan, not the smaller one that applies while a
 * payment is overdue (effectivePlanForGating()): a late payment must not make
 * somebody's new codes disappear sooner. planForUser() is not used because
 * it answers a failed read with a smaller plan, and "cannot tell" must never
 * shorten a time.
 *
 * @param int|null $userID The account (null: an API key without one, no plan)
 * @return array{known: bool, days: int|null} days null: the plan sets none
 */
function codeKeepPlanLongest(?int $userID): array
{
    if ($userID === null) {
        return ['known' => true, 'days' => null];
    }

    $unknown = ['known' => false, 'days' => null];
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_features.php';
    try {
        // 📌 As resolveActiveSubscription(), but a failed read throws here.
        $stmt = dbQuery(
            'SELECT `tblSubscriptionPlans`.`planKey` FROM `tblSubscriptions` '
            . 'INNER JOIN `tblSubscriptionPlans` ON `tblSubscriptionPlans`.`planID` = `tblSubscriptions`.`planID` '
            . "WHERE `tblSubscriptions`.`userID` = ? AND `tblSubscriptions`.`status` IN ('active', 'trialing', 'past_due') "
            . 'ORDER BY `tblSubscriptions`.`createdAt` DESC LIMIT 1',
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $planKey = CUERCODE_PLAN_KEY_FREE;
        if (is_array($row)) {
            $planKey = (string) $row['planKey'];
        }

        $plan = planByKey($planKey);
        if ($plan === null) {
            // 🔎 No such plan (then it sets no limit), or not readable?
            $stmt = dbQuery('SELECT * FROM `tblSubscriptionPlans` WHERE `planKey` = ?', 's', [$planKey]);
            $row  = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            // 🗑️ A removed plan (#237) is no plan.
            if (is_array($row) && !isset($row['removedAt'])) {
                return $unknown;
            }
            return ['known' => true, 'days' => null];
        }
    } catch (\Throwable $e) {
        return $unknown;
    }

    if (!isset($plan['limits'][CUERCODE_PLAN_LIMIT_CODE_KEEP_DAYS])) {
        return ['known' => true, 'days' => null];
    }

    return ['known' => true, 'days' => codeKeepPlanDays($plan['limits'][CUERCODE_PLAN_LIMIT_CODE_KEEP_DAYS])];
}

/**
 * 💳 A plan's keeping limit as days, or null when the plan sets none. PURE.
 *    0, another negative number or text that is not a number makes no sense
 *    here and counts as "none": never as 0 days.
 *
 * @param mixed $raw The value in the plan's limits
 * @return int|null
 */
function codeKeepPlanDays(mixed $raw): ?int
{
    if (!is_int($raw) && !is_string($raw)) {
        return null;
    }
    $days = filter_var($raw, FILTER_VALIDATE_INT);
    if ($days === false) {
        return null;
    }
    if ($days === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        return $days;
    }
    if ($days < CUERCODE_CODE_KEEP_MIN_DAYS) {
        return null;
    }

    return min($days, CUERCODE_CODE_KEEP_MAX_DAYS);
}

/**
 * 📏 The shortest and longest time an account may choose. PURE.
 *
 *   - no plan limit: the site's settings;
 *   - a plan limit in days: that is the longest, and "until deleted" is not
 *     offered (it would be longer still);
 *   - a plan limit of -1: the longest there is; "until deleted" only if the
 *     site allows it at all.
 *
 * @param array<string, array{value: int|null, stored: bool}>|null $settings From codeKeepSettings()
 * @param array{known: bool, days: int|null}                       $plan     From codeKeepPlanLongest()
 * @return array{shortest: int, longest: int, untilDeleted: bool}|null Null when they cannot be told
 */
function codeKeepLimits(?array $settings, array $plan): ?array
{
    if ($settings === null || $plan['known'] !== true) {
        return null;
    }
    $shortest = $settings[CUERCODE_SETTING_CODE_KEEP_SHORTEST_DAYS]['value'];
    $longest  = $settings[CUERCODE_SETTING_CODE_KEEP_LONGEST_DAYS]['value'];
    $forever  = $settings[CUERCODE_SETTING_CODE_KEEP_UNTIL_DELETED]['value'];
    if ($shortest === null || $longest === null || $forever === null) {
        return null;
    }

    $untilDeleted = ($forever === 1);
    if ($plan['days'] === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        $longest = CUERCODE_CODE_KEEP_MAX_DAYS;
    } elseif ($plan['days'] !== null) {
        $longest      = $plan['days'];
        $untilDeleted = false;
    }

    return ['shortest' => $shortest, 'longest' => max($shortest, $longest), 'untilDeleted' => $untilDeleted];
}

/**
 * 📏 codeKeepLimits() for one account, read now.
 *
 * @param int|null $userID The account (null: an API key without one)
 * @return array{shortest: int, longest: int, untilDeleted: bool}|null Null when they cannot be read
 */
function codeKeepLimitsFor(?int $userID): ?array
{
    return codeKeepLimits(codeKeepSettings(), codeKeepPlanLongest($userID));
}

/**
 * 📏 May this time be chosen? PURE.
 *
 * @param int                                                    $days   Days, or -1 for until deleted
 * @param array{shortest: int, longest: int, untilDeleted: bool} $limits From codeKeepLimits()
 * @return bool
 */
function codeKeepIsAllowed(int $days, array $limits): bool
{
    if ($days === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        return $limits['untilDeleted'];
    }

    return $days >= $limits['shortest'] && $days <= $limits['longest'];
}

/**
 * 🗣️ A number of days in words: "1 day", "3,650 days". PURE.
 *
 * @param int $days
 * @return string
 */
function codeKeepDaysWords(int $days): string
{
    if ($days === 1) {
        return '1 day';
    }

    return number_format($days) . ' days';
}

/**
 * 🗣️ How long codes are kept, to follow "kept": "for 30 days" or "until you
 *    delete them". PURE.
 *
 * @param int $days Days, or -1 = until deleted
 * @return string
 */
function codeKeepForWords(int $days): string
{
    if ($days === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        return 'until you delete them';
    }

    return 'for ' . codeKeepDaysWords($days);
}

/**
 * 🗣️ The range an account may choose from, in words. PURE.
 *
 * @param array{shortest: int, longest: int, untilDeleted: bool} $limits
 * @return string For example "from 1 to 3,650 days, or until you delete them"
 */
function codeKeepLimitsWords(array $limits): string
{
    $words = 'from ' . number_format($limits['shortest']) . ' to ' . codeKeepDaysWords($limits['longest']);
    if ($limits['shortest'] === $limits['longest']) {
        $words = codeKeepDaysWords($limits['longest']) . ' only';
    }
    if ($limits['untilDeleted']) {
        $words .= ', or until you delete them';
    }

    return $words;
}

/**
 * 📥 A request's "keep_days". PURE. Only a whole JSON number is taken: a
 *    guess about what "30", null or 0 meant could delete a code too soon.
 *
 * @param array<string, mixed> $request The request body
 * @return array{given: bool, valid: bool, days: int|null}
 */
function codeKeepReadRequest(array $request): array
{
    if (!array_key_exists('keep_days', $request)) {
        return ['given' => false, 'valid' => true, 'days' => null];
    }
    $days = $request['keep_days'];
    if (!is_int($days) || ($days !== CUERCODE_CODE_KEEP_UNTIL_DELETED && $days < CUERCODE_CODE_KEEP_MIN_DAYS)) {
        return ['given' => true, 'valid' => false, 'days' => null];
    }

    return ['given' => true, 'valid' => true, 'days' => $days];
}

/**
 * 👤 What an account has chosen for the codes it makes. A failed read THROWS.
 *
 * @param int $userID
 * @return int|null Days, -1 = until deleted, null = nothing chosen
 */
function codeKeepAccountChoice(int $userID): ?int
{
    $stmt = dbQuery('SELECT `codeKeepDays` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userID]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (is_array($row) && $row['codeKeepDays'] !== null) {
        return (int) $row['codeKeepDays'];
    }

    return null;
}

/**
 * 👤 May this account choose this time for the codes it makes from now on?
 *
 * @param int      $userID
 * @param int|null $days   Days, -1 = until deleted, null = follow the site (always allowed)
 * @return array{ok: bool, errorCode: string, message: string, limits: array{shortest: int, longest: int, untilDeleted: bool}|null}
 *         message: plain words for the member; with KEEP_DAYS_OUT_OF_RANGE it
 *         gives the range
 */
function codeKeepCheckAccountChoice(int $userID, ?int $days): array
{
    $answer = ['ok' => false, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'Your choice could not be saved at the moment, so nothing was changed. Please try again later.', 'limits' => null];
    try {
        $ready = codeRetentionColumnsReady();
    } catch (\Throwable $e) {
        $ready = false;
    }
    if (!$ready) {
        return $answer;
    }
    if ($days !== null) {
        $answer['limits'] = codeKeepLimitsFor($userID);
        if ($answer['limits'] === null) {
            return $answer;
        }
        if (!codeKeepIsAllowed($days, $answer['limits'])) {
            $answer['errorCode'] = 'KEEP_DAYS_OUT_OF_RANGE';
            $answer['message']   = 'Nothing was changed. You can keep codes you have not saved ' . codeKeepLimitsWords($answer['limits']) . '.';
            return $answer;
        }
    }

    return ['ok' => true, 'errorCode' => '', 'message' => '', 'limits' => $answer['limits']];
}

/**
 * 📝 The choice sent by the form on the account page. PURE.
 *
 *   keep_choice        'site', 'days' or 'until_deleted'
 *   keep_days_number   the number of days, read only with 'days'
 *
 * @param array<string, mixed> $form What was posted
 * @return array{valid: bool, days: int|null} days null with valid true = follow the site
 */
function codeKeepReadChoiceForm(array $form): array
{
    $choice = '';
    if (isset($form['keep_choice']) && is_string($form['keep_choice'])) {
        $choice = $form['keep_choice'];
    }
    if ($choice === 'site') {
        return ['valid' => true, 'days' => null];
    }
    if ($choice === 'until_deleted') {
        return ['valid' => true, 'days' => CUERCODE_CODE_KEEP_UNTIL_DELETED];
    }
    if ($choice === 'days' && isset($form['keep_days_number']) && is_string($form['keep_days_number'])) {
        $typed = trim($form['keep_days_number']);
        if (preg_match('/^[1-9][0-9]{0,8}$/', $typed) === 1) {
            return ['valid' => true, 'days' => (int) $typed];
        }
    }

    return ['valid' => false, 'days' => null];
}

/**
 * 👤 Save what an account chooses. Only for codes made from now on: the dates
 *    of codes already made never change behind their maker's back. The caller
 *    has checked it with codeKeepIsAllowed(). A database error THROWS.
 *
 * @param int      $userID
 * @param int|null $days   Days, -1 = until deleted, null = follow the site
 * @return bool False when the account is not active
 */
function codeKeepSetAccountChoice(int $userID, ?int $days): bool
{
    $stmt = dbQuery("UPDATE `tblUsers` SET `codeKeepDays` = ? WHERE `userID` = ? AND `status` = 'active'", 'ii', [$days, $userID]);
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed > 0) {
        return true;
    }

    // 📌 No row changed also happens when it was already that.
    $stmt = dbQuery("SELECT `userID` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active'", 'i', [$userID]);
    $active = ($stmt->get_result()->fetch_assoc() !== null);
    $stmt->close();

    return $active;
}

/**
 * 👤 Everything the account page shows about an account's keeping time.
 *
 * @param int $userID
 * @return array{limits: array{shortest: int, longest: int, untilDeleted: bool}, choice: int|null, siteDays: int, appliesDays: int}|null
 *         siteDays: what applies with no choice; appliesDays: what a code made
 *         now gets (-1 = until deleted in both). Null when it cannot be told
 */
function codeKeepAccountFacts(int $userID): ?array
{
    try {
        if (!codeRetentionColumnsReady()) {
            return null;
        }
        $choice = codeKeepAccountChoice($userID);
    } catch (\Throwable $e) {
        return null;
    }
    $settings = codeKeepSettings();
    $limits   = codeKeepLimits($settings, codeKeepPlanLongest($userID));
    if ($limits === null) {
        return null;
    }

    $days = [];
    foreach (['site' => null, 'applies' => $choice] as $name => $asked) {
        $worked = codeKeepWorkOut('url', true, $settings, $asked, $limits);
        if ($worked['rule'] === null) {
            return null;
        }
        $days[$name] = CUERCODE_CODE_KEEP_UNTIL_DELETED;
        if ($worked['days'] !== null) {
            $days[$name] = $worked['days'];
        }
    }

    return ['limits' => $limits, 'choice' => $choice, 'siteDays' => $days['site'], 'appliesDays' => $days['applies']];
}

// ==============================================================================
// 🗓️ The date a new code gets
// ==============================================================================

/**
 * 🧠 Which rule applies to a new code, and how many days it gives. PURE.
 *
 *   'dynamic'   - a dynamic code's picture: never dated;
 *   'anonymous' - nobody is known to have made it;
 *   'chosen'    - the date is a promise that no later setting changes: asked
 *                 for with this very code (codeKeepForNew()), or given late to
 *                 an old code (codeRetentionDateOldCodes()). Not decided here;
 *   'account'   - an account or an API key made it: the account's own choice
 *                 (held to the limits as they are now), else the site's
 *                 default (no longer than its plan's own limit).
 *
 * @param string                                                      $typeName The code's type
 * @param bool                                                        $hasMaker An account or an API key made it
 * @param array<string, array{value: int|null, stored: bool}>|null    $settings From codeKeepSettings()
 * @param int|null                                                    $choice   The account's own choice (null: none)
 * @param array{shortest: int, longest: int, untilDeleted: bool}|null $limits   From codeKeepLimits() (null: cannot be told)
 * @return array{rule: string|null, days: int|null} rule null: it could not be
 *         worked out, so the code gets no date and is kept; days null: no date
 */
function codeKeepWorkOut(string $typeName, bool $hasMaker, ?array $settings, ?int $choice, ?array $limits): array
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

    if ($limits === null) {
        return $unknown;
    }
    $days = $choice;
    if ($choice === null) {
        $days = $settings[CUERCODE_SETTING_CODE_KEEP_ACCOUNT_DAYS]['value'];
        if ($days === null) {
            return $unknown;
        }
    }

    // 📏 Held to the limits as they are now.
    if ($days === CUERCODE_CODE_KEEP_UNTIL_DELETED) {
        if ($limits['untilDeleted']) {
            return ['rule' => 'account', 'days' => null];
        }
        return ['rule' => 'account', 'days' => $limits['longest']];
    }
    if ($days < CUERCODE_CODE_KEEP_MIN_DAYS) {
        return $unknown;
    }

    return ['rule' => 'account', 'days' => max($limits['shortest'], min($days, $limits['longest']))];
}

/**
 * 🗓️ codeKeepWorkOut() for a code being made now. Asked before the code's own
 *    transaction. Never throws: whatever cannot be read means "no date".
 *
 * @param string                                      $typeName The code's type
 * @param array{userID: int|null, apiKeyID: int|null} $actor    From requestActor()
 * @param int|null                                    $keepDays The request's own "keep_days", already
 *                                                              checked against the limits (-1 = until deleted)
 * @return array{rule: string|null, days: int|null}
 */
function codeKeepForNew(string $typeName, array $actor, ?int $keepDays = null): array
{
    $hasMaker = ($actor['userID'] !== null || $actor['apiKeyID'] !== null);

    // 🙋 Asked for with this very code. (Nobody without an account may, and a
    //    dynamic code's picture has no time of its own.)
    if ($keepDays !== null && $hasMaker && strtolower(trim($typeName)) !== 'dynamic_url') {
        if ($keepDays >= CUERCODE_CODE_KEEP_MIN_DAYS) {
            return ['rule' => 'chosen', 'days' => $keepDays];
        }
        return ['rule' => 'chosen', 'days' => null];
    }

    $choice   = null;
    $limits   = null;
    $settings = codeKeepSettings();
    if ($settings !== null && $hasMaker) {
        try {
            if ($actor['userID'] !== null) {
                $choice = codeKeepAccountChoice((int) $actor['userID']);
            }
            $limits = codeKeepLimits($settings, codeKeepPlanLongest($actor['userID']));
        } catch (\Throwable $e) {
            $settings = null;
        }
    }

    $worked = codeKeepWorkOut($typeName, $hasMaker, $settings, $choice, $limits);
    if ($worked['rule'] === null && function_exists('logError')) {
        logError('warning', 'How long a new code is kept could not be worked out, so it has no date and is kept', 'type: ' . $typeName);
    }

    return $worked;
}

/**
 * 🗓️ Until when a stored code is kept, for an answer to its maker.
 *
 * @param string $uuid
 * @return array{known: bool, until: string|null} until null: until deleted
 */
function codeKeepUntilOf(string $uuid): array
{
    try {
        if (!codeRetentionColumnsReady()) {
            return ['known' => false, 'until' => null];
        }
        $stmt = dbQuery('SELECT `keepUntil` FROM `tblQRCodes` WHERE `qrUUID` = ? AND `deletedAt` IS NULL LIMIT 1', 's', [$uuid]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return ['known' => false, 'until' => null];
    }
    if (!is_array($row)) {
        return ['known' => false, 'until' => null];
    }

    return ['known' => true, 'until' => $row['keepUntil']];
}

// ==============================================================================
// 🔎 What the job may delete
// ("Deleted" here and below: the contents and the picture go. The bare record
// stays, flagged with deletedAt - decision 0120.)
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

    return is_array($row) && isset($row['found']) && (int) $row['found'] === 3;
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
 * ⏳ The condition "this code's time has passed, it may be deleted, and that has
 *    not been done yet". PURE. A kept record of a deleted code (deletedAt) is
 *    never due again: without that, the kept ones would fill every run and new
 *    ones would not be emptied on time.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function codeRetentionDueSql(): string
{
    return '`tblQRCodes`.`deletedAt` IS NULL AND ' . codeRetentionTimeUpSql();
}

/**
 * 🖼️ The condition "deleted because its time had passed, but a picture file of
 *    it could not be removed yet". PURE. The stored path is the mark
 *    (codeRetentionBlankSql()).
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function codeRetentionStuckSql(): string
{
    return '`tblQRCodes`.`deletedAt` IS NOT NULL AND `tblQRCodes`.`qrFilePath` IS NOT NULL AND ' . codeRetentionTimeUpSql();
}

/**
 * ⏳ The condition "this code's time has passed, and it is a kind of code that
 *    may be deleted for that". PURE.
 *    The date alone is not enough: the code must be unsaved with a rule that
 *    dates such codes, or saved with "keep_days" (rule "saved"), and have
 *    nothing to do with a dynamic code. (A copy still running an older program
 *    may save a code without clearing its date; the rule then does not match
 *    the owner, and the code is kept.)
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function codeRetentionTimeUpSql(): string
{
    return '`tblQRCodes`.`keepUntil` IS NOT NULL AND `tblQRCodes`.`keepUntil` <= NOW() '
        . "AND ((`tblQRCodes`.`userID` IS NULL AND `tblQRCodes`.`keepRule` IN ('anonymous', 'account', 'chosen')) "
        . "OR (`tblQRCodes`.`userID` IS NOT NULL AND `tblQRCodes`.`keepRule` = 'saved')) "
        . "AND `tblQRCodes`.`qrTypeID` NOT IN (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url') "
        . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)';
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
    // 🔖 The app's own reference (upgrade 0064).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $sealed .= appReferenceBlankSql();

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
//   3. The bare record stays for good, flagged with the date it expired and
//      the date it was deleted (decision 0120). codeRetentionIsFinished() says
//      whether its pictures are all gone too.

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
            $stmt   = dbQuery('SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `qrID` = ? LIMIT 1 LOCK IN SHARE MODE', 'i', [$qrID]);
            $linked = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if (!is_array($row) || is_array($linked)) {
            $db->rollback();
            return false;
        }

        $stmt = dbQuery(
            'UPDATE `tblQRCodes` SET `deletedAt` = NOW(), ' . codeRetentionBlankSql() . ' WHERE `qrID` = ? AND `deletedAt` IS NULL',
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
 * ✅ Step 3: is this code dealt with - deleted, and with no picture file left?
 *    Its bare record stays (decision 0120).
 *
 * @param int $qrID The code
 * @return bool False when a picture is still there (its mark is), or the code
 *              was not deleted
 */
function codeRetentionIsFinished(int $qrID): bool
{
    $stmt = dbQuery('SELECT `qrID` FROM `tblQRCodes` WHERE `qrID` = ? AND `deletedAt` IS NOT NULL AND `qrFilePath` IS NULL', 'i', [$qrID]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return is_array($row);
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
// 👤 Codes an account made and did not save
// ==============================================================================

/**
 * 👤 The condition "this account made it, and nobody has saved it". The one
 *    place that decides whose unsaved codes are whose. A dynamic code's
 *    picture is not one: it belongs with the dynamic code. A failed read of
 *    the account's keys THROWS.
 *
 * @param int $userID The account
 * @return array{sql: string, types: string, params: array<int, int>} SQL for tblQRCodes
 */
function codeUnsavedMadeBySql(int $userID): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $keyIds = qrAccountApiKeyIds($userID);
    $made   = '1 = 0';
    $types  = '';
    $params = [];
    $noMaker = '';
    if (qrMadeByColumnReady()) {
        $made    = '`tblQRCodes`.`madeByUserID` = ?';
        $types   = 'i';
        $params  = [$userID];
        $noMaker = '`tblQRCodes`.`madeByUserID` IS NULL AND ';
    }
    // 🔑 Made with one of its keys before upgrade 0046 recorded the maker.
    if ($keyIds !== []) {
        $made  .= ' OR (' . $noMaker . '`tblQRCodes`.`apiKeyID` IN (' . implode(', ', array_fill(0, count($keyIds), '?')) . '))';
        $types .= str_repeat('i', count($keyIds));
        $params = array_merge($params, $keyIds);
    }

    return [
        'sql' => '(' . $made . ') AND `tblQRCodes`.`userID` IS NULL AND `tblQRCodes`.`deletedAt` IS NULL '
            . "AND `tblQRCodes`.`qrTypeID` NOT IN (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url') "
            . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)',
        'types'  => $types,
        'params' => $params,
    ];
}

/**
 * 📋 One page of the codes an account made and did not save, newest first. A
 *    database error THROWS.
 *
 * @param int         $userID
 * @param int         $perPage
 * @param int         $offset
 * @param string|null $typeName Only this type (lower case)
 * @return array{total: int, rows: array<int, array<string, mixed>>}
 */
function codeUnsavedList(int $userID, int $perPage, int $offset, ?string $typeName = null): array
{
    $whose  = codeUnsavedMadeBySql($userID);
    $where  = $whose['sql'];
    $types  = $whose['types'];
    $values = $whose['params'];
    if ($typeName !== null) {
        $where   .= ' AND LOWER(`tblQRCodeTypes`.`typeName`) = ?';
        $types   .= 's';
        $values[] = $typeName;
    }
    $from = ' FROM `tblQRCodes` LEFT JOIN `tblQRCodeTypes` ON `tblQRCodeTypes`.`typeID` = `tblQRCodes`.`qrTypeID` WHERE ' . $where;

    $stmt = dbQuery('SELECT COUNT(*) AS `total`' . $from, $types, $values);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $keepUntil = ', NULL AS `keepUntil`';
    if (codeRetentionColumnsReady()) {
        $keepUntil = ', `tblQRCodes`.`keepUntil`';
    }
    $stmt = dbQuery(
        'SELECT `tblQRCodes`.`qrID`, `tblQRCodes`.`qrUUID`, `tblQRCodeTypes`.`typeName`, `tblQRCodes`.`qrLabel`, `tblQRCodes`.`qrOutputFormat`, '
        . '`tblQRCodes`.`isPublic`, `tblQRCodes`.`downloadCount`, `tblQRCodes`.`createdAt`, `tblQRCodes`.`updatedAt`' . $keepUntil
        . $from . ' ORDER BY `tblQRCodes`.`createdAt` DESC, `tblQRCodes`.`qrID` DESC LIMIT ? OFFSET ?',
        $types . 'ii',
        array_merge($values, [$perPage, $offset])
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return ['total' => (int) $row['total'], 'rows' => $rows];
}

/**
 * 👤 Did this account make this code, and is it still not saved? False when it
 *    cannot be told.
 *
 * @param int      $qrID
 * @param int|null $userID The account (null: nobody)
 * @return bool
 */
function codeUnsavedIsOf(int $qrID, ?int $userID): bool
{
    if ($userID === null) {
        return false;
    }

    try {
        $whose = codeUnsavedMadeBySql($userID);
        $stmt  = dbQuery(
            'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE `tblQRCodes`.`qrID` = ? AND ' . $whose['sql'] . ' LIMIT 1',
            'i' . $whose['types'],
            array_merge([$qrID], $whose['params'])
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Who made an unsaved code could not be checked', 'qrID: ' . $qrID . ' | ' . get_class($e));
        }
        return false;
    }

    return is_array($row);
}

/**
 * 🗑️ An account deletes a code it made and did not save: as
 *    codeRetentionDeleteSaved(), its contents and picture go at once and a
 *    bare record stays. The statement itself checks that the account made it
 *    and that nobody has saved it, so a save that got there first wins.
 *
 * A database error throws: nothing was deleted.
 *
 * @param int $qrID
 * @param int $userID
 * @return bool False when it was not theirs, was saved, or had gone already
 */
function codeRetentionDeleteUnsaved(int $qrID, int $userID): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    $clearDate = '';
    if (qrSiteCopyColumnReady()) {
        // 📌 No date: the bare record stays, so the job must not see it.
        $clearDate = '`keepUntil` = NULL, ';
    }

    $whose = codeUnsavedMadeBySql($userID);
    $stmt  = dbQuery(
        'UPDATE `tblQRCodes` SET `deletedAt` = NOW(), ' . $clearDate . codeRetentionBlankSql()
        . ' WHERE `tblQRCodes`.`qrID` = ? AND ' . $whose['sql'],
        'i' . $whose['types'],
        array_merge([$qrID], $whose['params'])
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
 *    never touched, nor is any code with the rule 'chosen'.
 *
 * Only a value that is really saved, and really read, is used. Otherwise
 * nothing is changed. The 7 days promised to old codes that were given a date
 * late (codeRetentionDateOldCodes()) are never cut short.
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

    // 🗓️ The date it would have: so many days after it was made; for a code
    //    that may have been dated late, not before its 7 days are over.
    $target       = 'DATE_ADD(`tblQRCodes`.`createdAt`, INTERVAL ? DAY)';
    $targetTypes  = 'i';
    $targetValues = [$days];
    $grace        = codeRetentionOldCodesGrace();
    if ($grace !== null) {
        $target       = 'IF(`tblQRCodes`.`createdAt` <= CAST(? AS DATETIME), GREATEST(DATE_ADD(`tblQRCodes`.`createdAt`, INTERVAL ? DAY), CAST(? AS DATETIME)), DATE_ADD(`tblQRCodes`.`createdAt`, INTERVAL ? DAY))';
        $targetTypes  = 'sisi';
        $targetValues = [$grace['dated'], $days, $grace['until'], $days];
    }

    $own    = codeRetentionOwnSql($copy);
    $waits  = "`tblQRCodes`.`keepRule` = 'anonymous' AND `tblQRCodes`.`userID` IS NULL AND `tblQRCodes`.`deletedAt` IS NULL "
        . 'AND `tblQRCodes`.`keepUntil` > NOW() AND `tblQRCodes`.`keepUntil` > ' . $target . $own['sql'];
    $types  = $targetTypes . $own['types'];
    $values = array_merge($targetValues, $own['params']);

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
            'UPDATE `tblQRCodes` SET `keepUntil` = ' . $target . ', `updatedAt` = `updatedAt` '
            . 'WHERE `tblQRCodes`.`qrID` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') AND ' . $waits,
            $targetTypes . str_repeat('i', count($chunk)) . $types,
            array_merge($targetValues, $chunk, $values)
        );
        $changed += $stmt->affected_rows;
        $stmt->close();
    }

    return $changed;
}

// ==============================================================================
// 🕊️ A date for old codes that never had one
// ==============================================================================

/**
 * 🕊️ When old codes were last given a date, on any copy, and until when none
 *    of them may be deleted (7 days later). A database problem throws.
 *
 * @return array{dated: string, until: string}|null Null when it never happened
 */
function codeRetentionOldCodesGrace(): ?array
{
    $keys = [];
    foreach (siteCopyNames() as $copy) {
        $keys[] = siteCopyScopedName(CUERCODE_JOB_CODE_DATED_KEY, $copy);
    }
    $stmt = dbQuery(
        'SELECT MAX(`checkedAt`) AS `dated`, DATE_ADD(MAX(`checkedAt`), INTERVAL ? DAY) AS `until` FROM `tblHumanCheckState` WHERE `stateKey` IN ('
        . implode(', ', array_fill(0, count($keys), '?')) . ')',
        'i' . str_repeat('s', count($keys)),
        array_merge([CUERCODE_CODE_OLD_GRACE_DAYS], $keys)
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || $row['dated'] === null || $row['until'] === null) {
        return null;
    }

    return ['dated' => (string) $row['dated'], 'until' => (string) $row['until']];
}

/**
 * 🕊️ The condition "an old code with no date, and nobody known to have made
 *    it". PURE. A saved code, one made by an account or with an API key, and
 *    anything to do with a dynamic code never match. Needs upgrades 0046 and
 *    0047.
 *
 * @return string SQL for tblQRCodes, with no values to bind
 */
function codeRetentionUndatedSql(): string
{
    return '`tblQRCodes`.`keepRule` IS NULL AND `tblQRCodes`.`keepUntil` IS NULL AND `tblQRCodes`.`deletedAt` IS NULL '
        . 'AND `tblQRCodes`.`userID` IS NULL AND `tblQRCodes`.`madeByUserID` IS NULL AND `tblQRCodes`.`apiKeyID` IS NULL '
        . "AND `tblQRCodes`.`qrTypeID` NOT IN (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url') "
        . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)';
}

/**
 * 🕊️ Give old codes with no known maker a date: the usual time for codes made
 *    without an account, counted from when they were made, but never sooner
 *    than 7 days from now. Nothing is deleted here, and someone can still save
 *    the code in those days.
 *
 * They get the rule 'chosen', not 'anonymous': a shorter time set later brings
 * only 'anonymous' dates forward (codeRetentionBringForward()), so nothing can
 * cut the 7 days short, not even a copy put back to an older program, which
 * knows nothing of them. When the date passes, every version deletes the code.
 * ⚠️ So no program may ever bring the date of a 'chosen' code forward.
 *
 * With a setting that cannot be read, or makes no sense, nothing is dated. The
 * note is written first: it is what the privacy page goes by, and it guards
 * codes dated before this rule was 'chosen'.
 *
 * @param string $copy The copy acting
 * @return int How many were given a date
 */
function codeRetentionDateOldCodes(string $copy): int
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    // 📌 Without upgrade 0046 nobody can tell whether a maker is known.
    if (!qrMadeByColumnReady()) {
        return 0;
    }
    $settings = codeKeepSettings();
    if ($settings === null || $settings[CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS]['value'] === null) {
        return 0;
    }
    $days = $settings[CUERCODE_SETTING_CODE_KEEP_ANONYMOUS_DAYS]['value'];

    $own  = codeRetentionOwnSql($copy);
    $stmt = dbQuery(
        'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE ' . codeRetentionUndatedSql() . $own['sql'] . ' LIMIT ' . CUERCODE_CODE_RETENTION_SHORTEN_BATCH,
        $own['types'],
        $own['params']
    );
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
    $stmt->close();
    if ($ids === [] || !codeRetentionNote(CUERCODE_JOB_CODE_DATED_KEY, (string) count($ids), $copy)) {
        return 0;
    }

    $dated = 0;
    foreach (array_chunk($ids, 100) as $chunk) {
        $stmt = dbQuery(
            "UPDATE `tblQRCodes` SET `keepRule` = 'chosen', "
            . '`keepUntil` = GREATEST(DATE_ADD(`createdAt`, INTERVAL ? DAY), DATE_ADD(NOW(), INTERVAL ? DAY)), `updatedAt` = `updatedAt` '
            . 'WHERE `tblQRCodes`.`qrID` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') AND ' . codeRetentionUndatedSql() . $own['sql'],
            'ii' . str_repeat('i', count($chunk)) . $own['types'],
            array_merge([$days, CUERCODE_CODE_OLD_GRACE_DAYS], $chunk, $own['params'])
        );
        $dated += $stmt->affected_rows;
        $stmt->close();
    }

    return $dated;
}

// ==============================================================================
// 🕰️ Do the clocks agree?
// ==============================================================================

/**
 * 🕰️ How far the database's clock is ahead of PHP's, in seconds (negative:
 *    behind). It reads NOW(), the very value the deletions are decided by, so
 *    a connection that is not on UTC shows up here too. A failed read, or an
 *    answer that is not a time, THROWS: "cannot tell" is never "they agree".
 *
 * @return int
 */
function codeRetentionClockGap(): int
{
    $stmt = dbQuery('SELECT NOW() AS `databaseNow`');
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $databaseNow = false;
    if (is_array($row)) {
        $databaseNow = strtotime((string) $row['databaseNow'] . ' UTC');
    }
    if ($databaseNow === false) {
        throw new \RuntimeException('The database gave no time.');
    }

    return $databaseNow - time();
}

/**
 * 🕰️ Are the clocks too far apart to delete anything by date? PURE.
 *
 * @param int $gap From codeRetentionClockGap()
 * @return bool
 */
function codeRetentionClockIsWrong(int $gap): bool
{
    return abs($gap) > CUERCODE_CODE_CLOCK_LIMIT;
}

/**
 * 🗣️ The clocks' disagreement in plain words. PURE.
 *
 * @param int $gap From codeRetentionClockGap()
 * @return string
 */
function codeRetentionClockWords(int $gap): string
{
    $side = 'behind';
    if ($gap > 0) {
        $side = 'ahead of';
    }

    return 'nothing was deleted, because the database\'s clock is ' . intdiv(abs($gap), 60) . ' minutes ' . $side
        . ' the web server\'s. One of them is wrong. Deleting starts again by itself once they agree.';
}

// ==============================================================================
// ⏱️ The job
// ==============================================================================

/**
 * ⏱️ One run: bring dates forward if asked to, then delete codes whose time has
 *    passed (contents and pictures; the bare record stays), and try again to
 *    remove pictures that were stuck. Running it again straight away changes
 *    nothing.
 *
 * @param bool        $dryRun True to count only: nothing is changed
 * @param string|null $copy   null = this copy
 * @param int         $limit  Most codes to delete
 * @return array{ok: bool, skipped: string, due: int, forward: int, deleted: int, stuck: int, kept: int, clockGap: int}
 *         skipped: '', 'copy_unknown', 'upgrade' (0047 is not applied),
 *         'clock' (the clocks disagree, by clockGap seconds) or 'busy'
 */
function codeRetentionRun(bool $dryRun = false, ?string $copy = null, int $limit = CUERCODE_CODE_RETENTION_BATCH): array
{
    $result = ['ok' => true, 'skipped' => '', 'due' => 0, 'forward' => 0, 'deleted' => 0, 'stuck' => 0, 'kept' => 0, 'clockGap' => 0];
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

        // 🕰️ Before anything is decided by date. Logged when it is first seen
        //    and then once an hour, not every minute.
        $result['clockGap'] = codeRetentionClockGap();
        if (codeRetentionClockIsWrong($result['clockGap'])) {
            $result['skipped'] = 'clock';
            if (!$dryRun) {
                $before = codeRetentionReadNote(CUERCODE_JOB_CODE_RETENTION_RAN_KEY, $copy);
                if (function_exists('logError') && ($before === null || $before['value'] !== CUERCODE_CODE_RETENTION_NOTE_CLOCK || gmdate('i') === '00')) {
                    logError('error', 'Codes whose time has passed were not deleted: the clocks disagree', codeRetentionClockWords($result['clockGap']));
                }
                codeRetentionNote(CUERCODE_JOB_CODE_RETENTION_RAN_KEY, CUERCODE_CODE_RETENTION_NOTE_CLOCK, $copy);
            }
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
        // 🔁 Pictures an earlier run could not remove. Only codes deleted in
        //    the last few days, so the kept records are not read every minute;
        //    older ones are tried once an hour by the live copy
        //    (dynamicQrRetryErasedPictureFiles()).
        $stmt = dbQuery(
            'SELECT `tblQRCodes`.`qrID` FROM `tblQRCodes` WHERE ' . codeRetentionStuckSql()
            . ' AND `tblQRCodes`.`deletedAt` >= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_CODE_STUCK_RECENT_DAYS . ' DAY)'
            . $own['sql'] . ' ORDER BY RAND() LIMIT ' . CUERCODE_CODE_RETENTION_GROUP,
            $own['types'],
            $own['params']
        );
        $stuckIds = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
        $stmt->close();
        dynamicQrRemovePictureFiles($stuckIds, false);
        foreach ($stuckIds as $qrID) {
            if (codeRetentionIsFinished($qrID)) {
                $result['deleted']++;
            } else {
                $result['stuck']++;
            }
        }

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
                if (codeRetentionIsFinished($qrID)) {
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
 * 🔢 How many codes may be deleted now: those not dealt with yet. (Asked for
 *    late ones, it also counts codes whose picture is still stuck.)
 *
 * @param string $copy        The copy asking
 * @param int    $lateMinutes Only those whose date passed at least this long ago
 * @return int
 */
function codeRetentionCountDue(string $copy, int $lateMinutes = 0): int
{
    $own   = codeRetentionOwnSql($copy);
    $which = codeRetentionDueSql();
    if ($lateMinutes > 0) {
        $which = '((' . $which . ') OR (' . codeRetentionStuckSql() . '))';
    }
    $stmt = dbQuery(
        'SELECT COUNT(*) AS `total` FROM `tblQRCodes` WHERE ' . $which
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
    if ($result['skipped'] === 'clock') {
        $words['problems'][] = $prefix . codeRetentionClockWords((int) $result['clockGap']);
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
// 🧹 Leftover pictures
// ==============================================================================
//
// ⚠️ A file with no record is only a leftover if the DATABASE is right. After an
// older backup is restored, the pictures of every code made since look exactly
// like leftovers. So every file is looked up before any is removed, and nothing
// at all is removed when more than a few have no record.

/**
 * 🛑 Do so many files have no record that the database is more likely to be the
 *    wrong one (or an older backup) than the files to be leftovers? PURE.
 *
 * @param int $checked Picture files looked up
 * @param int $unknown Those with no record
 * @return bool True: remove nothing
 */
function codeRetentionSweepLooksWrong(int $checked, int $unknown): bool
{
    if ($unknown <= 0) {
        return false;
    }
    // 📌 Few files in all: most of them must have a record.
    if ($unknown * 2 >= $checked) {
        return true;
    }
    if ($unknown <= CUERCODE_CODE_SWEEP_UNKNOWN_FEW) {
        return false;
    }

    return $unknown > CUERCODE_CODE_SWEEP_UNKNOWN_MOST
        || $unknown * 100 > $checked * CUERCODE_CODE_SWEEP_UNKNOWN_PERCENT;
}

/**
 * 🔎 Look some picture files up in the database, and say which could go. It
 *    changes nothing, and a database problem throws. A file could go when:
 *
 *      - no record has its id;
 *      - its code has been set aside (deletedAt); or
 *      - its code is live but uses another file of its own, and that one is there.
 *
 *    A file that any other record names, or a live one, is always kept. When a
 *    live record's own file is missing or its path makes no sense, everything
 *    of that code is kept: one of the others may be the only good picture.
 *
 * @param array<int, array{name: string, uuid: string, changed: int}> $files  Files in the folder
 * @param string                                                      $folder The real qrcodes folder
 * @return array{unknown: int, removable: array<int, array{name: string, uuid: string, changed: int}>}
 *         unknown: how many have no record at all
 */
function codeRetentionSweepLookUp(array $files, string $folder): array
{
    $answer = ['unknown' => 0, 'removable' => []];
    if ($files === []) {
        return $answer;
    }

    // 🔎 The record with each file's id.
    $uuids   = array_values(array_unique(array_column($files, 'uuid')));
    $records = [];
    $stmt    = dbQuery(
        'SELECT `qrUUID`, `qrFilePath`, `qrOutputFormat`, `deletedAt` FROM `tblQRCodes` WHERE `qrUUID` IN (' . implode(', ', array_fill(0, count($uuids), '?')) . ')',
        str_repeat('s', count($uuids)),
        $uuids
    );
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $records[strtolower((string) $row['qrUUID'])] = $row;
    }
    $stmt->close();

    $spare = [];
    foreach ($files as $file) {
        if (!isset($records[$file['uuid']]) || $records[$file['uuid']]['deletedAt'] !== null) {
            $spare[] = $file;
            continue;
        }

        // 🖼️ A live code: the file it uses, found as a download finds it.
        $record = $records[$file['uuid']];
        $stored = (string) $record['qrFilePath'];
        if ($stored === '') {
            $stored = 'qrcodes/' . (string) $record['qrUUID'] . '.' . strtolower(trim((string) $record['qrOutputFormat']));
        }
        $used = uploadsResolve($stored, 'qrcodes');
        // 📌 A file named for another code is no proof that this one's own
        //    pictures are not needed.
        if ($used === null || uploadsPictureFileUuid(basename($used)) !== $file['uuid'] || (int) @filesize($used) < 1 || $used === $folder . DIRECTORY_SEPARATOR . $file['name']) {
            continue;
        }
        $spare[] = $file;
    }
    if ($spare === []) {
        return $answer;
    }

    // 🔗 Is it named by a record after all? Compared by file name alone, so an
    //    older full path counts too. Only its own set-aside record may name it.
    $names = array_column($spare, 'name');
    $named = [];
    $stmt  = dbQuery(
        "SELECT `qrUUID`, `deletedAt`, SUBSTRING_INDEX(`qrFilePath`, '/', -1) AS `fileName` FROM `tblQRCodes` "
        . "WHERE SUBSTRING_INDEX(`qrFilePath`, '/', -1) IN (" . implode(', ', array_fill(0, count($names), '?')) . ')',
        str_repeat('s', count($names)),
        $names
    );
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $name = strtolower((string) $row['fileName']);
        if ($row['deletedAt'] === null || uploadsPictureFileUuid($name) !== strtolower((string) $row['qrUUID'])) {
            $named[$name] = true;
        }
    }
    $stmt->close();

    foreach ($spare as $file) {
        if (isset($named[strtolower($file['name'])])) {
            continue;
        }
        if (!isset($records[$file['uuid']])) {
            $answer['unknown']++;
        }
        $answer['removable'][] = $file;
    }

    return $answer;
}

/**
 * 🕰️ When the newest code was made (seconds since 1970), or null when there is
 *    none. A date in the future is not believed. A database problem throws.
 *
 * @return int|null
 */
function codeRetentionNewestCodeTime(): ?int
{
    $stmt = dbQuery('SELECT MAX(`createdAt`) AS `newest` FROM `tblQRCodes` WHERE `createdAt` <= NOW()');
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || $row['newest'] === null) {
        return null;
    }
    $newest = strtotime((string) $row['newest'] . ' UTC');
    if ($newest === false) {
        return null;
    }

    return $newest;
}

/**
 * 🧹 Remove leftover picture files (codeRetentionSweepLookUp()) that are more
 *    than 2 days old. The live copy only: the folder is shared by every copy.
 *
 * What protects live pictures when the database is the wrong one, or older than
 * the files (a restored backup):
 *   1. EVERY picture file is looked up before any is removed. If that cannot be
 *      finished in time, none is removed.
 *   2. If too many have no record (codeRetentionSweepLooksWrong()), none is
 *      removed, and it says so.
 *   3. A file newer than the newest code in the database is never removed: this
 *      database may simply not know about it. (A real leftover goes once a
 *      newer code has been made.)
 *   4. Each file is looked up again just before it is removed.
 *
 * @param string|null $copy  null = this copy
 * @param int         $batch Files looked up at a time
 * @return array{ok: bool, skipped: string, checked: int, unknown: int, removed: int, warning: string}
 *         skipped: '', 'not_live', 'no_folder' or 'clock'
 */
function codeRetentionSweepStrayFiles(?string $copy = null, int $batch = CUERCODE_CODE_SWEEP_BATCH): array
{
    $result = ['ok' => true, 'skipped' => '', 'checked' => 0, 'unknown' => 0, 'removed' => 0, 'warning' => ''];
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

    $stopAt = microtime(true) + CUERCODE_CODE_RETENTION_SECONDS;
    $batch  = max(1, $batch);
    try {
        // 🕰️ File ages are measured by PHP's clock and codes by the database's.
        $gap = codeRetentionClockGap();
        if (codeRetentionClockIsWrong($gap)) {
            $result['skipped'] = 'clock';
            $result['warning'] = codeRetentionClockWords($gap);
        } else {
            // 📂 Every picture file, new ones too: they are evidence of whether
            //    this is the right database. A code's record is written before
            //    its picture, so a file listed here already has its record.
            $names = @scandir($folder);
            if ($names === false) {
                $result['ok'] = false;
                return $result;
            }
            clearstatcache();
            $files = [];
            foreach ($names as $name) {
                $uuid = uploadsPictureFileUuid($name);
                $path = $folder . DIRECTORY_SEPARATOR . $name;
                if ($uuid === null || is_link($path) || !is_file($path)) {
                    continue;
                }
                $changed = @filemtime($path);
                if ($changed === false) {
                    // 📌 Age not known: looked up, but too new to remove.
                    $changed = PHP_INT_MAX;
                }
                $files[] = ['name' => $name, 'uuid' => $uuid, 'changed' => $changed];
            }

            // 1️⃣ Look every file up. Nothing is removed yet.
            $spare    = [];
            $finished = true;
            foreach (array_chunk($files, $batch) as $some) {
                if (microtime(true) >= $stopAt) {
                    $finished = false;
                    break;
                }
                $found              = codeRetentionSweepLookUp($some, $folder);
                $result['checked'] += count($some);
                $result['unknown'] += $found['unknown'];
                $spare              = array_merge($spare, $found['removable']);
            }

            if (!$finished) {
                $result['warning'] = 'only ' . $result['checked'] . ' of ' . count($files) . ' stored picture files could be looked up in the time allowed, so none was removed.';
            } elseif (codeRetentionSweepLooksWrong($result['checked'], $result['unknown'])) {
                // 2️⃣ Too many to be leftovers.
                $result['warning'] = $result['unknown'] . ' of ' . $result['checked'] . ' stored picture files have no record in this database. '
                    . 'That is too many to be leftovers, so none was removed. Check that the site is connected to the right database, and whether an older backup of it was restored.';
            } else {
                // 3️⃣ Old enough, and no newer than the newest code.
                $newest    = codeRetentionNewestCodeTime();
                $oldEnough = time() - CUERCODE_CODE_SWEEP_FILE_AGE;
                $going     = [];
                foreach ($spare as $file) {
                    if ($newest !== null && $file['changed'] <= $newest && $file['changed'] <= $oldEnough) {
                        $going[] = $file;
                    }
                }

                // 4️⃣ Looked up again, then removed. Mixed, so a run that stops
                //    for time starts somewhere else next day.
                shuffle($going);
                foreach (array_chunk($going, $batch) as $some) {
                    if (microtime(true) >= $stopAt) {
                        break;
                    }
                    foreach (codeRetentionSweepLookUp($some, $folder)['removable'] as $file) {
                        if (@unlink($folder . DIRECTORY_SEPARATOR . $file['name'])) {
                            $result['removed']++;
                        }
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $result['ok'] = false;
        if (function_exists('logError')) {
            logError('error', 'Looking for leftover picture files stopped part-way', get_class($e));
        }
    }

    if ($result['warning'] !== '' && function_exists('logError')) {
        logError('warning', 'Leftover picture files were not removed', $result['warning']);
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
    // 🕰️ A note from the future was made while a clock was wrong: it must not
    //    put the sweep off until then.
    if ($note !== null && $note['ago'] < 86400 && $note['ago'] >= -CUERCODE_CODE_CLOCK_LIMIT) {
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
        // 📅 #237: when the note was first made (upgrade 0062).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
        $created = recordCreatedAtSql('tblHumanCheckState');
        $stmt    = dbQuery(
            'INSERT INTO `tblHumanCheckState` (`stateKey`, `stateValue`, `checkedAt`' . $created['column'] . ') VALUES (?, ?, NOW()' . $created['value'] . ') '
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
 *         Null when it could not be read. lastRun's value is "clock" when that
 *         run stopped because the clocks disagree. overdue: codes whose date passed more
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
 * @return array{active: bool, anonymousDays: int|null, accountDays: int|null, accountUntilDeleted: bool, choice: array{shortest: int, longest: int, untilDeleted: bool}|null}
 *         choice: what an account whose plan sets no limit of its own may choose
 */
function codeKeepPrivacyFacts(): array
{
    $facts = ['active' => false, 'anonymousDays' => null, 'accountDays' => null, 'accountUntilDeleted' => false, 'choice' => null];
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
    $facts['choice'] = codeKeepLimits($settings, ['known' => true, 'days' => null]);

    return $facts;
}

/**
 * 💽 How long database backups are kept, in days (decision 0114), or null when
 *    a Global Admin has not said, it makes no sense or it could not be read.
 *    The privacy page then says nothing about backups: a wrong promise would
 *    be worse than none.
 *
 * @return int|null
 */
function codeKeepBackupDays(): ?int
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? LIMIT 1', 's', [CUERCODE_SETTING_BACKUP_KEEP_DAYS]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return codeKeepParseDays($row['settingValue']);
}
