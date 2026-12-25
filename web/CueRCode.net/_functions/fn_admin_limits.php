<?php
/**
 * ==============================================================================
 * 🎚️ CueRCode - A Global Admin sets one person's own limit (decision 0031)
 * ==============================================================================
 *
 * Path: _functions/fn_admin_limits.php
 *
 * WHAT THIS IS (plain English):
 *   Decision 0031: everyone keeps their plan's number of dynamic codes (3 on
 *   Free), and a Global Admin can approve more for one named person. This
 *   file saves (or removes) such a number in tblUserLimitOverrides (upgrade
 *   0007), with a written reason, in ONE transaction with its row in the
 *   admin change log ("entitlement.update"), so a change never exists
 *   without its record. limitFor() in fn_features.php then uses it.
 *
 *   Decision 0045: the number only ever RAISES the plan's number (the person
 *   gets the higher of the two) and is ignored while a payment is overdue.
 *
 *   Any limit that some plan has can be set this way (plan 1.4: the screen
 *   lists them all, except the few in adminLimitsPlanOnly()), so no
 *   commercial rule is fixed in code; a number for a name no plan has is
 *   refused, but one already held can still be removed. The
 *   function checks itself that the caller is a working Global Admin. The
 *   screen that calls it is /admin/limits/ (WP4c, #166), which also uses
 *   adminLimitsPersonOverview() and adminLimitsListOverrides() below.
 *
 * House rules: full multi-line PHP; MySQLi prepared statements (through
 * dbQuery()); back-quoted SQL names. Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4a, #164)
 * @see         _includes/sql/migrations/0007_dynamic_qr_go2mylink.php - tblUserLimitOverrides
 * @see         _functions/fn_features.php - limitFor(), userLimitOverrideFor()
 * @see         _functions/fn_admin.php - the audit trail
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $adminLimitsScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $adminLimitsScriptFilename = '';
}
if (basename($adminLimitsScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($adminLimitsScriptFilename);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
// 🏷️ #210 P1: siteCopySaveRefusal() - may this copy of the site save?
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';
// 👥 #210 package B: siteCopyMemberLimitRefusal() (decision 0078).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_plans.php';

/**
 * @var int The number a REMOVED own limit is kept with (decision 0120: a record
 *          is flagged, not deleted). A person can never be given 0, and 0
 *          raises nothing, so an older program reads it correctly too. The
 *          row keeps when it was first set (createdAt), when it was removed
 *          (updatedAt), who removed it and why; the number it held is in the
 *          admin change log.
 */
if (!defined('CUERCODE_ADMIN_LIMIT_REMOVED')) {
    define('CUERCODE_ADMIN_LIMIT_REMOVED', 0);
}

/** @var int The largest number a person's own limit may be (-1 means no limit). */
if (!defined('CUERCODE_ADMIN_LIMIT_OVERRIDE_MAX')) {
    define('CUERCODE_ADMIN_LIMIT_OVERRIDE_MAX', 1000000);
}

/**
 * ✅ Check what an admin typed for one person's limit. PURE.
 *
 *   - the limit name: lower-case letters, digits and underscores (a plan limit key);
 *   - the number: empty = remove the person's own number (back to the plan),
 *     -1 = no limit, or a whole number 1 to 1,000,000 written plainly (0 is
 *     refused: decision 0045 makes it a raise only, and 0 raises nothing);
 *   - the reason: required, up to 500 characters, one line.
 *
 * @param string $limitKey
 * @param string $valueText
 * @param string $reason
 * @return array{ok: bool, value: int|null, reason: string, error: string}
 */
function adminUserLimitOverrideCheck(string $limitKey, string $valueText, string $reason): array
{
    $refuse = static function (string $message): array {
        return ['ok' => false, 'value' => null, 'reason' => '', 'error' => $message];
    };

    if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $limitKey) !== 1) {
        return $refuse('That limit was not recognised.');
    }

    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return $refuse('Write a short reason on one line (up to 500 characters). It is kept in the admin change log.');
    }

    $valueText = trim($valueText);
    if ($valueText === '') {
        return ['ok' => true, 'value' => null, 'reason' => $reason, 'error' => ''];
    }
    if ($valueText === '-1') {
        return ['ok' => true, 'value' => -1, 'reason' => $reason, 'error' => ''];
    }
    if (preg_match('/^[1-9][0-9]{0,6}$/D', $valueText) !== 1 || (int) $valueText > CUERCODE_ADMIN_LIMIT_OVERRIDE_MAX) {
        return $refuse('Type a whole number from 1 to ' . number_format(CUERCODE_ADMIN_LIMIT_OVERRIDE_MAX) . ', -1 for no limit, or leave it empty to use the plan\'s number again. A person\'s own number only ever raises their plan\'s number.');
    }

    return ['ok' => true, 'value' => (int) $valueText, 'reason' => $reason, 'error' => ''];
}

/**
 * 🏷️ Plain names for the limits this program knows, in the order the screen
 *    shows them, each with a short explanation. A plan limit that is not
 *    listed here still appears, under a name made from its key
 *    (adminLimitsDescribe()). PURE.
 *
 * @return array<string, array{name: string, help: string}>
 */
function adminLimitsNames(): array
{
    return [
        'api_rate_limit_per_min' => ['name' => 'API calls a minute', 'help' => 'For each of their API keys. Keys they already have follow it from their next call.'],
        'api_rate_limit_per_day' => ['name' => 'API calls a day', 'help' => 'For each of their API keys. Keys they already have follow it from their next call.'],
        'api_keys'               => ['name' => 'API keys', 'help' => 'How many working keys they may have at once.'],
        'saved_codes'            => ['name' => 'Saved codes', 'help' => 'How many codes they may keep in their account.'],
        'bulk_batch_size'        => ['name' => 'Codes in one bulk request', 'help' => 'How many codes they may ask for in one go.'],
        'dynamic_codes'          => ['name' => 'Dynamic codes', 'help' => 'Codes they can change after printing. Every code counts except one that was never made; switched-off codes count.'],
        'link_checks_per_day'    => ['name' => 'Link checks a day', 'help' => 'New web-link codes with a short link, and new or changed dynamic codes, each use one. Everybody already has the number in Settings (its own for trusted members), so only a higher one makes a difference. Meant for apps that make many codes. All accounts together stay within the daily cap in Settings.'],
        'analytics_days'         => ['name' => 'Days of scan history', 'help' => 'Not used yet: scan history is not built.'],
    ];
}

/**
 * 🚫 Plan limits that a person's own number cannot raise, with the reason.
 *    They are shown on the screen but cannot be set there. PURE.
 *
 * @return array<string, string> limit key => plain reason
 */
function adminLimitsPlanOnly(): array
{
    return [
        // 🗓️ codeKeepPlanLongest() reads the plan alone (fn_code_retention.php).
        'code_keep_longest_days' => 'This is a length of time that belongs to the plan, so it cannot be set for one person.',
    ];
}

/**
 * 🏷️ One limit's name and explanation for the screen. PURE.
 *
 * @param string $limitKey A plan limit key
 * @return array{name: string, help: string}
 */
function adminLimitsDescribe(string $limitKey): array
{
    $names = adminLimitsNames();
    if (isset($names[$limitKey])) {
        return $names[$limitKey];
    }

    $planOnly = adminLimitsPlanOnly();
    if ($limitKey === 'code_keep_longest_days') {
        return ['name' => 'Longest time an unsaved code is kept (days)', 'help' => $planOnly[$limitKey]];
    }

    return ['name' => ucfirst(str_replace('_', ' ', $limitKey)), 'help' => 'A limit added to a plan ("' . $limitKey . '").'];
}

/**
 * 🔤 The limits found in the plans, in the order the screen shows them: the
 *    known ones first (adminLimitsNames()), then any other by name. PURE.
 *
 * @param array<int, string|null> $limitsJsonList Each plan's limitsJSON
 * @return array<int, string>
 */
function adminLimitsKeysFrom(array $limitsJsonList): array
{
    $found = [];
    foreach ($limitsJsonList as $limitsJson) {
        $limits = json_decode((string) $limitsJson, true);
        if (!is_array($limits)) {
            continue;
        }
        foreach (array_keys($limits) as $limitKey) {
            // 🔒 Only a name that could also be saved.
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', (string) $limitKey) === 1) {
                $found[(string) $limitKey] = true;
            }
        }
    }
    ksort($found);

    $ordered = [];
    foreach (array_keys(adminLimitsNames()) as $limitKey) {
        if (isset($found[$limitKey])) {
            $ordered[] = $limitKey;
            unset($found[$limitKey]);
        }
    }

    return array_merge($ordered, array_keys($found));
}

/**
 * 📋 Every limit any plan has (tblSubscriptionPlans.limitsJSON), and "Link
 *    checks a day", which can be set for one person only. The list
 *    comes from the plans themselves, so a new limit added to a plan
 *    appears with no code change.
 *
 * @return array<int, string>|null Null when the plans could not be read
 */
function adminLimitsKnownKeys(): ?array
{
    try {
        $stmt = dbQuery('SELECT * FROM `tblSubscriptionPlans`', '', []);
        // 🗑️ Not those of a removed plan (#237).
        $rows = array_filter($stmt->get_result()->fetch_all(MYSQLI_ASSOC), static function (array $plan): bool {
            return !isset($plan['removedAt']);
        });
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The plan limits could not be read', get_class($e));
        }
        return null;
    }

    // 👤 "Link checks a day" can be set for one person although no plan names it:
    //    its usual numbers are in Settings (linkCheckMemberAllowance()).
    $limitsJson   = array_column($rows, 'limitsJSON');
    $limitsJson[] = '{"link_checks_per_day": 0}';

    return adminLimitsKeysFrom($limitsJson);
}

/**
 * 🏷️ Does any plan have this limit?
 *
 * @param string $limitKey Already checked by adminUserLimitOverrideCheck()
 * @return bool|null Null when the plans could not be read
 */
function adminLimitKeyIsKnown(string $limitKey): ?bool
{
    $known = adminLimitsKnownKeys();
    if ($known === null) {
        return null;
    }

    return in_array($limitKey, $known, true);
}

/**
 * 💾 Save (or, with null, remove) one person's own number for one limit,
 *    with its audit row, in one transaction. A removed number's row is kept,
 *    marked as removed (CUERCODE_ADMIN_LIMIT_REMOVED).
 *
 * @param array<string, mixed> $admin    From requireGlobalAdminPage()
 * @param int                  $userID   The person
 * @param string               $limitKey For example dynamic_codes
 * @param int|null             $value    The number (-1 = no limit); null = remove
 * @param string               $reason   Checked by adminUserLimitOverrideCheck()
 * @return array{ok: bool, message: string}
 */
function adminSetUserLimitOverride(array $admin, int $userID, string $limitKey, ?int $value, string $reason): array
{
    $valueText = '';
    if ($value !== null) {
        $valueText = (string) $value;
    }
    $checked = adminUserLimitOverrideCheck($limitKey, $valueText, $reason);
    if (!$checked['ok']) {
        return ['ok' => false, 'message' => $checked['error']];
    }

    // 🏷️ #210 P1: an unknown copy, or a test copy (shared live database,
    //    decisions 0073 and 0078), changes nobody's limit. #210 package B:
    //    on a test site only test accounts could be changed (0078), and
    //    there are none yet, so it refuses with that reason.
    $copyRefusal = siteCopyMemberLimitRefusal(null, $userID);
    if ($copyRefusal !== '') {
        return ['ok' => false, 'message' => $copyRefusal];
    }

    if (!adminTableExists('tblUserLimitOverrides') || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be saved yet.'];
    }

    // 🛡️ Review M3: checked HERE, not only by the page that calls this: the
    //    caller must be a working Global Admin, read fresh from the database.
    $adminUserID = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserID = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserID], adminLoadAccessRow($adminUserID)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can set a person\'s own limit, so nothing was saved.'];
    }

    // 🏷️ Review M3: only a limit some plan actually has (a typo would be
    //    saved and do nothing). Removing is always allowed: a plan may have
    //    lost a limit after somebody was given their own number for it.
    $known = true;
    if ($checked['value'] !== null) {
        $known = adminLimitKeyIsKnown($limitKey);
    }
    if ($known === null) {
        return ['ok' => false, 'message' => 'The plans could not be read, so nothing was saved. Please try again.'];
    }
    if ($known === false) {
        return ['ok' => false, 'message' => 'That limit was not recognised: no plan has a limit called "' . $limitKey . '", so nothing was saved.'];
    }
    // 🚫 Never save a number that would do nothing (removing one is fine).
    $planOnly = adminLimitsPlanOnly();
    if ($checked['value'] !== null && isset($planOnly[$limitKey])) {
        return ['ok' => false, 'message' => $planOnly[$limitKey] . ' Nothing was saved.'];
    }

    try {
        getDB()->begin_transaction();
    } catch (\Throwable $e) {
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    try {
        // 👤 The person must exist.
        $userStmt = dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userID]);
        $userRow  = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();
        if (!is_array($userRow)) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That person was not found, so nothing was saved.'];
        }

        // 📥 What is there now (locked until the end of the transaction).
        $oldStmt = dbQuery('SELECT `limitValue` FROM `tblUserLimitOverrides` WHERE `userID` = ? AND `limitKey` = ? FOR UPDATE', 'is', [$userID, $limitKey]);
        $oldRow  = $oldStmt->get_result()->fetch_assoc();
        $oldStmt->close();
        $oldValue = null;
        if (is_array($oldRow) && (int) $oldRow['limitValue'] !== CUERCODE_ADMIN_LIMIT_REMOVED) {
            $oldValue = (int) $oldRow['limitValue'];
        }

        if ($oldValue === $checked['value']) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'Nothing was different, so nothing was saved.'];
        }

        if ($checked['value'] === null) {
            $writeStmt = dbQuery(
                'UPDATE `tblUserLimitOverrides` SET `limitValue` = ?, `reason` = ?, `setByUserID` = ? WHERE `userID` = ? AND `limitKey` = ?',
                'isiis',
                [CUERCODE_ADMIN_LIMIT_REMOVED, $checked['reason'], (int) $admin['userID'], $userID, $limitKey]
            );
        } else {
            $writeStmt = dbQuery(
                'INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`, `setByUserID`) VALUES (?, ?, ?, ?, ?)'
                // (Placeholders again rather than VALUES(), which MySQL 8.0.20+ marks as going away.)
                . ' ON DUPLICATE KEY UPDATE `limitValue` = ?, `reason` = ?, `setByUserID` = ?',
                'isisiisi',
                [$userID, $limitKey, $checked['value'], $checked['reason'], (int) $admin['userID'], $checked['value'], $checked['reason'], (int) $admin['userID']]
            );
        }
        $writeStmt->close();

        $audited = adminAuditWrite(adminAuditEntryForAdmin(
            $admin,
            'entitlement.update',
            'user',
            (string) $userID,
            'success',
            [$limitKey => ['old' => $oldValue, 'new' => $checked['value']]],
            $checked['reason']
        ));
        if (!$audited) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was saved.'];
        }

        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'A person\'s own limit could not be saved', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    // 🧹 This request's cached answer is now out of date.
    if (function_exists('featuresCacheStore')) {
        featuresCacheStore('clear', 'limit_override:' . $userID . ':' . $limitKey);
    }

    // 🔑 Plan 1.4: their keys already follow the new number (it is read on each
    //    call). The copy on the key rows is refreshed too, for a copy of the
    //    site still running an older program and for when the plan cannot be
    //    read. A failure is logged there and does not undo the save.
    if (in_array($limitKey, ['api_rate_limit_per_min', 'api_rate_limit_per_day'], true) && function_exists('syncApiKeyLimitsForUser')) {
        syncApiKeyLimitsForUser($userID);
    }

    $limitName = adminLimitsDescribe($limitKey)['name'];
    if ($checked['value'] === null) {
        return ['ok' => true, 'message' => 'Saved: this person uses their plan\'s number again (' . $limitName . ').'];
    }

    return ['ok' => true, 'message' => 'Saved: this person\'s own limit is now ' . $checked['value'] . ' (' . $limitName . ').'];
}

// ==============================================================================
// 👀 What the /admin/limits/ screen shows (WP4c, #166)
// ==============================================================================

/**
 * 👤 One person, for the limits screen: their plan's number, their own
 *    number (with the reason, who set it and when), the number that applies
 *    (limitFor(): the higher of the two, decision 0045; the plan's alone
 *    while a payment is overdue) and how many dynamic codes count against it.
 *
 * @param int    $userID
 * @param string $limitKey A plan limit, for example dynamic_codes
 * @return array|null Null when the person is not found or the database could not be read
 */
function adminLimitsFindPerson(int $userID, string $limitKey = 'dynamic_codes'): ?array
{
    try {
        $userStmt = dbQuery(
            'SELECT `userID`, `email`, `displayName`, `status`, `emailVerifiedAt`, `createdAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
            'i',
            [$userID]
        );
        $user = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($user)) {
        return null;
    }

    $own     = null;
    $removed = null;
    if (adminTableExists('tblUserLimitOverrides')) {
        try {
            $ownStmt = dbQuery(
                'SELECT `o`.`limitValue`, `o`.`reason`, `o`.`updatedAt`, `s`.`email` AS `setByEmail` FROM `tblUserLimitOverrides` AS `o` '
                . 'LEFT JOIN `tblUsers` AS `s` ON `s`.`userID` = `o`.`setByUserID` WHERE `o`.`userID` = ? AND `o`.`limitKey` = ? LIMIT 1',
                'is',
                [$userID, $limitKey]
            );
            $ownRow = $ownStmt->get_result()->fetch_assoc();
            $ownStmt->close();
        } catch (\Throwable $e) {
            return null;
        }
        if (is_array($ownRow)) {
            if ((int) $ownRow['limitValue'] === CUERCODE_ADMIN_LIMIT_REMOVED) {
                $removed = $ownRow;
            } else {
                $own = $ownRow;
            }
        }
    }

    $plan = effectivePlanForGating($userID);
    $planNumber = 0;
    $planHas    = array_key_exists($limitKey, $plan['limits']);
    if ($planHas) {
        $planNumber = (int) $plan['limits'][$limitKey];
    }

    // 🧹 Read fresh: an earlier read in this request may be cached.
    featuresCacheStore('clear', 'limit_override:' . $userID . ':' . $limitKey);

    $applies = limitFor($limitKey, $userID);
    if ($limitKey === 'link_checks_per_day') {
        // 👤 The number in Settings counts too, so show what is really used.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        $applies = linkCheckMemberAllowance($userID, linkTrustIsTrusted($userID), linkCheckSettings());
        if ($applies === PHP_INT_MAX) {
            $applies = -1;
        }
    }

    $held = null;
    if ($limitKey === 'dynamic_codes' && function_exists('dynamicQrCountHeldCodes')) {
        $held = dynamicQrCountHeldCodes($userID);
    }

    // 🧪 #210 package B: on a test copy, live's own plan number too (the
    //    number above is the stricter of this test site's and live's).
    $livePlanNumber = $planNumber;
    if (isset($plan['liveLimits']) && is_array($plan['liveLimits'])) {
        $livePlanNumber = 0;
        if (array_key_exists($limitKey, $plan['liveLimits'])) {
            $livePlanNumber = (int) $plan['liveLimits'][$limitKey];
        }
    }

    return [
        'user'       => $user,
        'livePlanNumber' => $livePlanNumber,
        'planName'   => (string) $plan['planName'],
        'pastDue'    => ($plan['subscriptionStatus'] === 'past_due'),
        'planNumber' => $planNumber,
        // 🕳️ False = the plan says nothing about this limit (counted as 0).
        'planHas'    => $planHas,
        'own'        => $own,
        // 🗂️ The kept record of a number that was removed (reason, when, by whom).
        'removed'    => $removed,
        'applies'    => $applies,
        'held'       => $held,
    ];
}

/**
 * 👤 One person with EVERY plan limit, for the limits screen (plan 1.4).
 *
 * @param int                $userID
 * @param array<int, string> $limitKeys From adminLimitsKnownKeys()
 * @return array{person: array<string, mixed>, limits: array<string, array<string, mixed>>}|null
 *         Null when the person is not found, or something could not be read
 *         (numbers that may be wrong are never shown)
 */
function adminLimitsPersonOverview(int $userID, array $limitKeys): ?array
{
    $person = adminLimitsFindPerson($userID, 'dynamic_codes');
    if ($person === null) {
        return null;
    }

    $limits = [];
    foreach ($limitKeys as $limitKey) {
        $one = adminLimitsFindPerson($userID, $limitKey);
        if ($one === null) {
            return null;
        }
        $limits[$limitKey] = $one;
    }

    if (featuresReadFailed()) {
        return null;
    }

    return ['person' => $person, 'limits' => $limits];
}

/**
 * 🗂️ The limits one person has, or had, their own number for. The screen
 *    shows these even when no plan has the limit any more.
 *
 * @param int $userID
 * @return array<int, string>|null Null when it could not be read
 */
function adminLimitsPersonOwnKeys(int $userID): ?array
{
    if (!adminTableExists('tblUserLimitOverrides')) {
        return [];
    }

    try {
        $stmt = dbQuery('SELECT `limitKey` FROM `tblUserLimitOverrides` WHERE `userID` = ? ORDER BY `limitKey`', 'i', [$userID]);
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return array_map('strval', array_column($rows, 'limitKey'));
}

/**
 * 🔎 Find a person by their email address, typed exactly (fn_email_match.php).
 *
 * @param string $email As typed
 * @return int|null The userID, or null when not found (or not one address)
 */
function adminLimitsFindUserIdByEmail(string $email): ?int
{
    $email = adminNormaliseEmail($email);
    if ($email === '') {
        return null;
    }

    $rows = adminCliFindAccounts($email);
    if (!is_array($rows) || count($rows) !== 1) {
        return null;
    }

    return (int) $rows[0]['userID'];
}

/**
 * 📋 Everyone with their own number, newest change first (at most 200),
 *    with the reason and when it was set.
 *
 * @param string|null $limitKey One limit, or null for all of them
 * @return array<int, array<string, mixed>>|null Null when it could not be read
 */
function adminLimitsListOverrides(?string $limitKey = null): ?array
{
    if (!adminTableExists('tblUserLimitOverrides')) {
        return [];
    }

    // 🗂️ Not the ones removed since (their rows are kept as records).
    $where  = 'WHERE `o`.`limitValue` <> ? ';
    $types  = 'i';
    $values = [CUERCODE_ADMIN_LIMIT_REMOVED];
    if ($limitKey !== null) {
        $where   .= 'AND `o`.`limitKey` = ? ';
        $types   .= 's';
        $values[] = $limitKey;
    }

    try {
        $stmt = dbQuery(
            'SELECT `o`.`userID`, `o`.`limitKey`, `o`.`limitValue`, `o`.`reason`, `o`.`updatedAt`, `u`.`email` FROM `tblUserLimitOverrides` AS `o` '
            . 'INNER JOIN `tblUsers` AS `u` ON `u`.`userID` = `o`.`userID` ' . $where . 'ORDER BY `o`.`updatedAt` DESC, `o`.`userID`, `o`.`limitKey` LIMIT 200',
            $types,
            $values
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}

/**
 * 🔢 A limit number in plain words: "no limit" for -1. PURE.
 *
 * @param int $number
 * @return string
 */
function adminLimitsNumberText(int $number): string
{
    if ($number === -1) {
        return 'no limit';
    }

    return number_format($number);
}
