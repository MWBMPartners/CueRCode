<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - Dynamic QR codes: create, change, switch off and on (WP4c, #166)
 * ==============================================================================
 *
 * Path: _functions/fn_api_redirects.php
 *
 * WHAT THIS IS (plain English):
 *   A dynamic QR code prints a short address such as https://QRmy.Link/Ab3dE9x.
 *   Go2My.Link (the owner's sister link service, decision 0027) answers that
 *   address and sends each scan on to the code's destination, which the owner
 *   can change later without reprinting. CueRCode keeps its own record of
 *   every code in tblQRRedirects (who owns it, a copy of the destination, its
 *   state); Go2My.Link holds the live link (lead choice L5). This file holds
 *   the database work and the flows:
 *
 *   - createDynamicRedirectForOwner() - make one code (called by
 *     POST /api/v1/generate with type "dynamic_url", fn_api_generate.php);
 *   - dynamicQrChangeForOwner()       - change where a code goes, switch it
 *     off or on (PATCH /api/v1/qrcodes/{uuid}/destination);
 *   - dynamicQrImageGate()            - may this person download this code's
 *     picture (GET /api/v1/download/{uuid}, fn_api_download.php)?
 *   - dynamicQrTidyPendingRows()      - the cron job's tidy step for codes
 *     whose create answer was lost;
 *   - the two route handlers (GET/PATCH qrcodes/{uuid}/destination).
 *
 * THE RULES (plan .claude/plans/first-launch-plan.md, WP4c):
 *   1. Only a signed-in account that is active AND has a confirmed email may
 *      make or change codes (403 EMAIL_NOT_CONFIRMED otherwise).
 *   2. The master switch dynamic_qr_enabled must be on (503 otherwise). It is
 *      off by default and an admin can only switch it on after a passing
 *      connection test (fn_admin_settings.php).
 *   3. The plan feature dynamic_qr and the limit dynamic_codes (with a
 *      person's own raised number, decisions 0031 and 0045) are checked
 *      UNDER a per-person lock, together with the count and the new row, so
 *      requests sent at the same moment cannot all pass the check.
 *   4. A code COUNTS towards the limit from the moment its row is saved
 *      ("pending", BEFORE Go2My.Link is asked) until Go2My.Link is known to
 *      have made nothing ("failed"). Everything else counts: active,
 *      switched off, suspended, waiting (pending) and held (unconfirmed). So
 *      a failure, a retry or a lost answer can never give anyone more codes
 *      than their limit, and switching codes off does not free a place.
 *   5. "active" is the ONLY state whose picture may be drawn or downloaded,
 *      by any route (dynamicQrRowIsPrintable(), fn_redirects.php).
 *   6. A code Go2My.Link holds but that cannot be confirmed ("unconfirmed")
 *      is recorded, never printed and never tried again by itself; an admin
 *      looks at it. A code whose answer was lost ("pending") is settled by
 *      the cron tidy step (dynamicQrTidyPendingRows()).
 *   7. A change calls Go2My.Link FIRST, and is saved here only once
 *      Go2My.Link has confirmed it. Changes run under the same per-person
 *      lock, so two changes at once cannot leave the two sides different.
 *   8. Other people's codes, and unknown ones, answer 404 NOT_FOUND (never
 *      403: a 403 would confirm the code exists).
 *   9. A suspended code refuses every change by its owner (409
 *      REDIRECT_SUSPENDED); only an admin can lift a suspension (WP4f, #169).
 *  10. Switching off points the Go2My.Link link at CueRCode's /unavailable/
 *      page; switching on points it back at the destination (lead choice
 *      L2: Go2My.Link's API cannot switch a link back on, and its own
 *      switched-off page says "disabled by its owner").
 *  11. The link-safety check is ONE hook, dynamicQrCheckDestinationSafety()
 *      (fn_redirects.php), called on create and on every change of where a
 *      code sends people (WP4e, #168): "unsafe" refuses with 422
 *      DESTINATION_UNSAFE, an address it cannot check with 422
 *      DESTINATION_NOT_CHECKABLE and no working check with 503
 *      LINK_SAFETY_UNAVAILABLE (#183). When it cannot be checked NOW (the
 *      day's share of the cap is used up, or the provider is not answering;
 *      decisions 0052 and 0053, #185) the destination WAITS: a new code is
 *      kept "unlinked", a change leaves the checked destination live (202),
 *      and a trusted member's goes live first; fn_link_checks.php checks
 *      them later. The answer is kept on the
 *      row (safetyVerdict, safetyCheckedAt, upgrade 0008).
 *  12. A code suspended WHILE its owner's change was being sent to
 *      Go2My.Link (the owner's change may have landed after the takedown):
 *      the change is refused (409 REDIRECT_SUSPENDED) and the takedown is
 *      sent again at once (fn_dynamic_qr_takedown.php), while this request
 *      still holds the owner's lock.
 *
 * House rules: full multi-line PHP (no ??, ternaries or arrow functions),
 * MySQLi prepared statements through dbQuery(), every SQL name in back-quotes.
 * The two flows never call errorResponse()/successResponse() (both exit, and
 * an exit would skip the lock's release); they return a plain answer that the
 * route handlers turn into a response.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     2.0.0
 * @since       Phase 4 (Epic E1a Stage S1, #27); rewritten 2026-11-28 for WP4c (#166)
 * @see         _functions/fn_redirects.php   - the pure rules this file uses
 * @see         _functions/fn_go2mylink.php   - the only place Go2My.Link is called
 * @see         _functions/fn_features.php    - featureEnabled(), limitFor(), resolveUserIdFromAuth()
 * @see         _functions/fn_api_generate.php - handleGenerateDynamic()
 * @see         SECURITY.md                   - F-023 (the per-person lock pattern)
 * @see         docs/decisions/0027, 0030, 0031, 0045
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $apiRedirectsScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $apiRedirectsScriptFilename = '';
}
if (basename($apiRedirectsScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// 🧾 #208 M3: readers here note a failed database read (fn_read_failures.php),
//    so "Download my data" can tell a complete download from a partial one.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_read_failures.php';
// 🕰️ Dates in API answers (RFC 3339): apiDateTime(), apiDateFields().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_dates.php';
unset($apiRedirectsScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================
if (!function_exists('dynamicQrRowIsPrintable')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
}
if (!function_exists('go2mylinkCreateLinkSafely')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_go2mylink.php';
}
// 🛡️ The link-safety check behind the one hook (WP4e, #168).
if (!function_exists('urlReputationCheck')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_url_reputation.php';
}
// 🏷️ #210 P4: which copy of the site made each code (upgrade 0042).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
// 🗓️ #237: the dates kept with records (upgrade 0062).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
// 🔐 Decision 0132: kinds of link, and encrypted addresses (upgrade 0065).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/**
 * @var string Prefix of the per-person MySQL lock name (SECURITY.md F-023):
 *             the count, the limit check and the new row of a create, and
 *             every change, run while it is held. The full name adds the
 *             person's userID.
 */
if (!defined('CUERCODE_DYNAMIC_LOCK_NAME_PREFIX')) {
    define('CUERCODE_DYNAMIC_LOCK_NAME_PREFIX', 'cuercode_dynamic:');
}

/** @var int Seconds GET_LOCK() waits for the per-person lock before giving up. */
if (!defined('CUERCODE_DYNAMIC_LOCK_TIMEOUT_SECONDS')) {
    define('CUERCODE_DYNAMIC_LOCK_TIMEOUT_SECONDS', 5);
}

/** @var int Retry-After (seconds) when the per-person lock was busy. */
if (!defined('CUERCODE_DYNAMIC_LOCK_RETRY_AFTER_SECONDS')) {
    define('CUERCODE_DYNAMIC_LOCK_RETRY_AFTER_SECONDS', 2);
}

/** @var string Told to a member whose direct change replaced an older one still waiting for its check (#193 M1). */
if (!defined('CUERCODE_DYNAMIC_REPLACED_WAITING_NOTE')) {
    define('CUERCODE_DYNAMIC_REPLACED_WAITING_NOTE', 'This replaces your earlier change that was still waiting for its safety check, so that one will not be made.');
}

/** @var string lastSyncError for a change Go2My.Link made but this database did not save (round-seven Low 4). */
if (!defined('CUERCODE_DYNAMIC_OUT_OF_STEP')) {
    define('CUERCODE_DYNAMIC_OUT_OF_STEP', 'local_save_failed');
}

/** @var string lastSyncError for a change whose answer AND look-up were both lost, so it may be live on Go2My.Link (round-nine review, Low 1). */
if (!defined('CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED')) {
    define('CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED', 'change_unconfirmed');
}

/** @var int Most short codes tried for one new code when Go2My.Link says a code is taken. */
if (!defined('CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS')) {
    define('CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS', 3);
}

/** @var int Minutes a "pending" row is left alone before the tidy step looks it up (far longer than any Go2My.Link call can take). */
if (!defined('CUERCODE_DYNAMIC_PENDING_STALE_MINUTES')) {
    define('CUERCODE_DYNAMIC_PENDING_STALE_MINUTES', 10);
}

/** @var int Most "pending" rows the tidy step settles in one run (bounds the calls to Go2My.Link). */
if (!defined('CUERCODE_DYNAMIC_TIDY_BATCH')) {
    define('CUERCODE_DYNAMIC_TIDY_BATCH', 25);
}

/** @var string The columns every read of a code uses. */
if (!defined('CUERCODE_DYNAMIC_ROW_COLUMNS')) {
    define(
        'CUERCODE_DYNAMIC_ROW_COLUMNS',
        '`redirectID`, `redirectUUID`, `shortCode`, `syncState`, `lastSyncError`, `qrID`, `ownerUserID`, `ownerOrgID`, '
        . '`destinationURL`, `previousDestinationURL`, `destinationUpdatedAt`, `updatedByUserID`, '
        . '`isActive`, `disabledReason`, `suspendedAt`, `suspendedByUserID`, `scheduledStartAt`, `expiresAt`, '
        . '`isDualFunction`, `hitCount`, `createdAt`, `updatedAt`'
    );
}

/**
 * 📋 The columns every read of a code uses: CUERCODE_DYNAMIC_ROW_COLUMNS
 *    plus (#210 P4, upgrade 0042) which copy of the site made it and the
 *    short-link address it was made with - stand-ins ('live', none) before
 *    the upgrade, when every code was live's.
 *
 *    And (#230, upgrade 0024) monitorDifference: what the last comparison
 *    with Go2My.Link found. Without it dynamicQrPublicView() can never say
 *    "stopped_by_link_service". NULL stands in before the upgrade.
 *
 * @param string $alias Table alias ('' = none)
 * @return string
 */
function dynamicQrRowColumns(string $alias = ''): string
{
    $prefix = '';
    if ($alias !== '') {
        $prefix = '`' . str_replace('`', '', $alias) . '`.';
    }

    $columns = [];
    foreach (explode(',', CUERCODE_DYNAMIC_ROW_COLUMNS) as $column) {
        $columns[] = $prefix . trim($column);
    }

    // 🔍 Only once upgrade 0024 is applied: naming a column that is not
    //    there yet would make every read of a code fail.
    if (dynamicQrUpgrade0024Ready()) {
        $columns[] = $prefix . '`monitorDifference`';
    } else {
        $columns[] = 'NULL AS `monitorDifference`';
    }

    // 🏷️ The kind of link, and whether it has ended (upgrade 0065).
    $columns[] = linkKindColumnSql($alias);

    return implode(', ', $columns) . ', ' . siteCopyRowRedirectColumns($alias);
}

/**
 * 🔗 #210 P4: the short-link address this copy prints in a NEW code: the
 *    dynamic_redirect_base_url setting (https://QRmy.Link on live by
 *    default; alpha's is https://alpha.QRmy.Link, decision 0030), without a
 *    trailing "/". '' on a test copy that has not set its own (never live's).
 *
 * @return string
 */
function dynamicQrConfiguredShortLinkBase(): string
{
    $base = siteCopyLiveFallback(CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE);
    if (function_exists('getConfig')) {
        $configured = getConfig('dynamic_redirect_base_url', $base);
        if (is_string($configured) && trim($configured) !== '') {
            $base = trim($configured);
        }
    }

    return rtrim($base, '/');
}

/**
 * 🔗 #210 P4: the short-link address a code is printed with: the one stored
 *    with it when it was made (upgrade 0042), so a code made on alpha always
 *    points at alpha's address; for a code made before the upgrade, the
 *    setting, as before.
 *
 * @param array<string, mixed> $row A code read with dynamicQrRowColumns()
 * @return string Without a trailing "/"; '' when there is none
 */
function dynamicQrShortLinkBaseOf(array $row): string
{
    if (isset($row['shortLinkBase']) && is_string($row['shortLinkBase']) && trim($row['shortLinkBase']) !== '') {
        return rtrim(trim($row['shortLinkBase']), '/');
    }

    return dynamicQrConfiguredShortLinkBase();
}

/**
 * 🚧 #210 P4: the refusal when a code belongs to another copy of the site
 *    (changing it or making its picture would use this copy's Go2My.Link
 *    details and short-link address for it). Null = it is this copy's.
 *
 * @param array<string, mixed> $row A code read with dynamicQrRowColumns()
 * @return array<string, mixed>|null An outcome for dynamicQrOutcome()'s facts
 */
function dynamicQrForeignCopyFacts(array $row): ?array
{
    $refusal = siteCopyRowForeignRefusal($row);
    if ($refusal === '') {
        return null;
    }

    return ['httpCode' => 409, 'errorCode' => 'MADE_ON_OTHER_SITE', 'message' => $refusal];
}

// ==============================================================================
// 🧱 Small shared pieces
// ==============================================================================

/**
 * 🧾 One flow answer, in the shape the route handlers turn into a response.
 *
 * @param bool                 $ok
 * @param array                $facts      httpCode, errorCode and message (written as 'errorCode' => 'X'
 *                                         so tests/test_error_catalogue.php finds every code)
 * @param array<string, mixed> $extra      Extra fields for the error response
 * @param int                  $retryAfter Seconds for a Retry-After header (0 = none)
 * @param array|null           $row        The code, on success
 * @return array{ok: bool, httpCode: int, errorCode: string, message: string, extra: array, retryAfter: int, row: array|null}
 */
function dynamicQrOutcome(bool $ok, array $facts, array $extra = [], int $retryAfter = 0, ?array $row = null): array
{
    return [
        'ok'         => $ok,
        'httpCode'   => (int) $facts['httpCode'],
        'errorCode'  => (string) $facts['errorCode'],
        'message'    => (string) $facts['message'],
        'extra'      => $extra,
        'retryAfter' => $retryAfter,
        'row'        => $row,
    ];
}

/**
 * ⚙️ The options a flow hands to fn_go2mylink.php: a test's stand-in
 *    ('settings', 'transport', 'caFile', 'logger') under 'go2mylink', or none
 *    (the site's own settings and the real connection).
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function dynamicQrGo2Options(#[\SensitiveParameter] array $options): array
{
    if (isset($options['go2mylink']) && is_array($options['go2mylink'])) {
        return $options['go2mylink'];
    }

    return [];
}

/**
 * 🚦 Is the master switch (dynamic_qr_enabled) on? Off when it cannot be read.
 *
 * @return bool
 */
function dynamicQrMasterSwitchOn(): bool
{
    if (!function_exists('getConfig')) {
        return false;
    }

    $value = getConfig('dynamic_qr_enabled', false);

    return ($value === true || $value === 1 || $value === '1');
}

/**
 * 🔓 May a destination be plain http? (redirect_allow_http, off by default.)
 *
 * @return bool
 */
function dynamicQrAllowHttp(): bool
{
    if (!function_exists('getConfig')) {
        return false;
    }

    $value = getConfig('redirect_allow_http', false);

    return ($value === true || $value === 1 || $value === '1');
}

/**
 * 🔗 The short-link host this site prints in codes (dynamic_redirect_base_url,
 *    for example qrmy.link or alpha.qrmy.link), as a list for
 *    validateRedirectDestination()'s 'extra_short_link_hosts' (round-seven
 *    review, Info 8, #182): a destination there is another short link, even
 *    when an admin sets a host that is not on the built-in list. Empty when
 *    the setting cannot be read.
 *
 * @return array<int, string>
 */
function dynamicQrPrintedShortHosts(): array
{
    if (!function_exists('getConfig')) {
        return [];
    }

    $host = go2mylinkHostOf((string) getConfig('dynamic_redirect_base_url', CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE));
    if ($host === '') {
        return [];
    }

    return [$host];
}

/**
 * 🔗 Every short-link address a destination may not be on, for
 *    validateRedirectDestination()'s 'extra_short_link_hosts': the host this
 *    site prints (dynamicQrPrintedShortHosts()) and the other companies'
 *    short-link services and redirect addresses a Global Admin lists in
 *    dynamic_refused_link_hosts (decision 0049, eighth-round review Low 2,
 *    #183). A list that is missing (before upgrade 0009) or cannot be read
 *    means the starting list (CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS):
 *    a typo must never switch the refusal off.
 *
 * @return array<int, string>
 */
function dynamicQrRefusedDestinationHosts(): array
{
    $listText = CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS;
    if (function_exists('getConfig')) {
        $configured = getConfig('dynamic_refused_link_hosts', CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS);
        if (is_string($configured)) {
            $listText = $configured;
        }
    }

    $parsed = dynamicQrParseRefusedHostList($listText);
    if ($parsed['ok'] !== true) {
        $parsed = dynamicQrParseRefusedHostList(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS);
    }

    return array_merge(dynamicQrPrintedShortHosts(), $parsed['entries']);
}

/**
 * 🚫 Does this owner have a SUSPENDED code on the same website as this
 *    destination (dynamicQrSameWebsite())? Eighth-round review, Low 1
 *    (#183): after a suspension (reports, an admin or the link-safety check)
 *    the owner could otherwise make a new code, or point another one, at the
 *    same page at once. #225: the addresses kept with the reports about those
 *    codes count too (not those of dismissed reports), because the owner may
 *    have changed the address after it was reported. Null when it cannot be
 *    read (the caller refuses).
 *
 * @param int    $ownerUserId
 * @param string $destination Already checked and normalised
 * @return bool|null
 */
function dynamicQrOwnerHasSuspendedSameWebsite(int $ownerUserId, string $destination): ?bool
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `destinationURL` FROM `tblQRRedirects` /* any kind of link */ WHERE `ownerUserID` = ? AND `suspendedAt` IS NOT NULL', 'i', [$ownerUserId]);
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    foreach ($rows as $row) {
        if (dynamicQrSameWebsite((string) $row['destinationURL'], $destination)) {
            return true;
        }
    }

    // 📣 #225: where those codes led when they were reported, 200 at a time.
    try {
        $ready = recordColumnReady('tblAbuseReports', 'reportedAddress');
        if ($ready === null) {
            return null;
        }
        $lastID = 0;
        $rows   = [];
        do {
            if (!$ready) {
                break;
            }
            $stmt = dbQuery(
                'SELECT `a`.`reportID`, `a`.`reportedAddress` FROM `tblQRRedirects` /* any kind of link */ AS `r` INNER JOIN `tblAbuseReports` AS `a` ON `a`.`redirectID` = `r`.`redirectID` '
                . "WHERE `r`.`ownerUserID` = ? AND `r`.`suspendedAt` IS NOT NULL AND `a`.`status` <> 'dismissed' AND `a`.`reportedAddress` IS NOT NULL AND `a`.`reportID` > ? ORDER BY `a`.`reportID` LIMIT 200",
                'ii',
                [$ownerUserId, $lastID]
            );
            $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['reportedAddress']);
            $stmt->close();
            foreach ($rows as $row) {
                $lastID = (int) $row['reportID'];
                if (dynamicQrSameWebsite((string) $row['reportedAddress'], $destination)) {
                    return true;
                }
            }
        } while (count($rows) === 200);
    } catch (\Throwable $e) {
        return null;
    }

    return false;
}

/**
 * 👯 The owner's OTHER codes that are not suspended and lead to the same
 *    website as this destination (dynamicQrSameWebsite()), as their short
 *    codes - for the abuse mailbox and /admin/abuse/ when one of them is
 *    suspended (round-ten review, Info 1, #186): an admin can then look at
 *    the "twins" too. Only WORKING codes are listed (#193 I5: not one
 *    waiting for its check, held, switched off or never made). At most 50.
 *    #225: given several addresses (where the suspended code leads now, and
 *    where it led when it was reported), one on any of their websites counts.
 *    Null when it cannot be read.
 *
 * @param int|null   $ownerUserId
 * @param string|array<int, string> $destination One address, or several
 * @param int        $excludeRedirectId The suspended code itself
 * @param array|null $preloaded         dynamicQrOwnersWorkingCodes() for several owners at once (the admin screen), or null
 * @return array<int, string>|null
 */
function dynamicQrOwnerSameWebsiteCodes(?int $ownerUserId, string|array $destination, int $excludeRedirectId, ?array $preloaded = null): ?array
{
    if ($ownerUserId === null) {
        return [];
    }

    // 🔢 #193 I5: the admin screen reads every listed owner's codes once
    //    (dynamicQrOwnersWorkingCodes()); otherwise this owner's are read now.
    if ($preloaded === null) {
        $preloaded = dynamicQrOwnersWorkingCodes([$ownerUserId]);
        if ($preloaded === null) {
            return null;
        }
    }
    $rows = [];
    if (isset($preloaded[$ownerUserId])) {
        $rows = $preloaded[$ownerUserId];
    }

    $codes = [];
    foreach ($rows as $row) {
        if (count($codes) >= 50) {
            break;
        }
        if ((int) $row['redirectID'] === $excludeRedirectId) {
            continue;
        }
        foreach ((array) $destination as $address) {
            if (dynamicQrSameWebsite((string) $row['destinationURL'], $address)) {
                $codes[] = (string) $row['shortCode'];
                break;
            }
        }
    }

    return $codes;
}

/**
 * 🔢 Round-twelve review, Info 5 (#193): the WORKING codes of each of these
 *    owners - made on Go2My.Link ("active"), switched on, not suspended -
 *    in ONE query, by owner (a code still waiting for its check, held,
 *    switched off or never made is not working). For the admin abuse screen
 *    and the suspension notice's "other working codes to the same website".
 *
 * @param array<int, int> $ownerUserIds
 * @return array<int, array<int, array{redirectID: int, shortCode: string, destinationURL: string}>>|null Null when it cannot be read
 */
function dynamicQrOwnersWorkingCodes(array $ownerUserIds): ?array
{
    $ids = [];
    foreach ($ownerUserIds as $ownerUserId) {
        if (is_int($ownerUserId) && $ownerUserId > 0) {
            $ids[$ownerUserId] = $ownerUserId;
        }
    }
    if ($ids === []) {
        return [];
    }
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            "SELECT `redirectID`, `ownerUserID`, `shortCode`, `destinationURL` FROM `tblQRRedirects` /* any kind of link */ WHERE `ownerUserID` IN (" . implode(', ', array_fill(0, count($ids), '?')) . ") "
            . "AND `syncState` = 'active' AND `isActive` = 1 AND `suspendedAt` IS NULL AND (`disabledReason` IS NULL OR `disabledReason` = '') ORDER BY `ownerUserID`, `redirectID`",
            str_repeat('i', count($ids)),
            array_values($ids)
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    $byOwner = [];
    foreach ($rows as $row) {
        if (!is_string($row['shortCode'])) {
            continue;
        }
        $byOwner[(int) $row['ownerUserID']][] = ['redirectID' => (int) $row['redirectID'], 'shortCode' => $row['shortCode'], 'destinationURL' => (string) $row['destinationURL']];
    }

    return $byOwner;
}

/**
 * 🚫 The answer when dynamicQrOwnerHasSuspendedSameWebsite() is not false:
 *    null = the destination may be used; otherwise the outcome facts.
 *    'errorCode' => 'X' written out for tests/test_error_catalogue.php.
 *
 * @param bool|null $clash
 * @return array{httpCode: int, errorCode: string, message: string}|null
 */
function dynamicQrSuspendedWebsiteRefusal(?bool $clash): ?array
{
    if ($clash === false) {
        return null;
    }
    if ($clash === null) {
        return ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The dynamic-code service is temporarily unavailable. Please try again later.'];
    }

    return ['httpCode' => 422, 'errorCode' => 'DESTINATION_ON_SUSPENDED_CODE', 'message' => 'One of your codes that leads to this website, or led to it when it was reported, is suspended, so the website cannot be used for a dynamic code until we have looked at that suspension. Contact support if you think this is a mistake.'];
}

/**
 * 🚫 #225 M1: may a dynamic code lead to this address, or is it the very address
 *    of a code our team has switched off, whoever that belongs to? The same
 *    question as for web-link codes (decision 0135); only the address itself, not
 *    its whole website. The answer never says that another code was suspended.
 *    Before database upgrade 0067 nothing is asked, as before.
 *
 * @param string $destination
 * @return array{httpCode: int, errorCode: string, message: string}|null Null = it may
 */
function dynamicQrSuspendedAddressRefusal(#[\SensitiveParameter] string $destination): ?array
{
    try {
        if (recordColumnReady('tblQRRedirects', 'suspendedAddressHash') !== true) {
            return null;
        }
    } catch (\Throwable $e) {
        return null;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $suspended = webLinkAddressSuspendedState($destination);
    if ($suspended === false) {
        return null;
    }
    if ($suspended === null) {
        return ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The dynamic-code service is temporarily unavailable. Please try again later.'];
    }

    return ['httpCode' => 422, 'errorCode' => 'DESTINATION_NOT_ALLOWED', 'message' => 'This web address cannot be used for a dynamic code. Contact support if you think this is a mistake.'];
}

/**
 * 🆔 A new random UUID v4 for a code (the generator every other record uses).
 *
 * @return string
 */
function dynamicQrNewUuid(): string
{
    if (!function_exists('generateUUIDv4')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    }

    return strtolower(generateUUIDv4());
}

/**
 * 🔁 Was this database error a duplicate key (the short code or the UUID is
 *    already used)?
 *
 * @param \Throwable $error
 * @return bool
 */
function dynamicQrIsDuplicateKey(\Throwable $error): bool
{
    if ($error instanceof \mysqli_sql_exception && (int) $error->getCode() === 1062) {
        return true;
    }

    return str_contains($error->getMessage(), 'Duplicate entry');
}

// ==============================================================================
// 🗄️ Database reads
// ==============================================================================

/**
 * 🔎 Fetch a code by its redirectUUID - the ONE look-up every route uses.
 *
 * @param string $uuid The code's UUID v4 (already checked by the caller)
 * @return array|null The row, or null when not found or the database could not be read
 */
function fetchRedirectRowByUuid(string $uuid): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . ' FROM `tblQRRedirects` WHERE `redirectUUID` = ? AND ' . linkKindSql('editable') . ' LIMIT 1',
            's',
            [strtolower($uuid)]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $row = linkAddressOpenRow($row);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code look-up by UUID failed', get_class($e));
        }
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * 🔎 Fetch a code by its row number.
 *
 * @param int $redirectId
 * @return array|null
 */
function fetchRedirectRowById(int $redirectId): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . ' FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1',
            'i',
            [$redirectId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $row = linkAddressOpenRow($row);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code look-up by number failed', get_class($e));
        }
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * 👤 The account's status and email confirmation time, read fresh.
 *
 * @param int $userId
 * @return array{status: string, emailVerifiedAt: string|null}|null Null when not found or unreadable
 */
function dynamicQrLoadAccount(int $userId): ?array
{
    return dynamicQrReadAccount($userId)['row'];
}

/**
 * 👤 The account's status and email confirmation time, read fresh, telling
 *    "could not be read" (a database failure) from "not there" (#195 L6:
 *    the tidy step must not switch a code off because a read failed).
 *
 * @param int $userId
 * @return array{readable: bool, row: array{status: string, emailVerifiedAt: string|null}|null}
 */
function dynamicQrReadAccount(int $userId): array
{
    if (!function_exists('dbQuery')) {
        return ['readable' => false, 'row' => null];
    }

    try {
        $stmt = dbQuery('SELECT `status`, `emailVerifiedAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return ['readable' => false, 'row' => null];
    }

    if (!is_array($row)) {
        return ['readable' => true, 'row' => null];
    }

    return ['readable' => true, 'row' => $row];
}

/**
 * 🔢 How many codes count towards this person's limit: every code of theirs
 *    except those Go2My.Link is known to have made nothing for ("failed").
 *    Pending, active, switched off, suspended and unconfirmed codes all
 *    count (rule 4 at the top of this file).
 *
 *    Unlike the older count, a database failure answers null and the create
 *    is REFUSED (a count that silently said 0 could hand out codes past the
 *    limit).
 *
 *    Round-eleven review, Low 1 (#190): before upgrade 0007 there is no
 *    `syncState` column, so no dynamic code can exist yet: the answer is 0
 *    (not null), and deleting an account works on such a database. Only a
 *    column that is CONFIRMED missing answers 0; any other failure is still
 *    null.
 *
 * @param int $userId
 * @return int|null
 */
function dynamicQrCountHeldCodes(int $userId): ?int
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            // 🏷️ Automatic short links use none of the member's editable codes.
            "SELECT COUNT(*) AS `heldCount` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` <> 'failed' AND " . linkKindSql('editable'),
            'i',
            [$userId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        // 🧱 Low 1: upgrade 0007 not applied yet - nothing can be held.
        //    #195 L4: decided from the database's own error number only:
        //    1054 (no such column) or 1146 (no such table). A database account
        //    that may not read the table gets a different error (1142), and
        //    the dictionary of columns simply hides such a table, which used
        //    to read as "no codes" - and let an account with codes be deleted
        //    as if it had none.
        if (dynamicQrErrorMeansMissing($e)) {
            return 0;
        }
        if (function_exists('logError')) {
            logError('error', 'Dynamic code count failed', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return null;
    }

    if (!is_array($row) || !isset($row['heldCount'])) {
        return null;
    }

    return (int) $row['heldCount'];
}

// ==============================================================================
// 🔒 The per-person lock (SECURITY.md F-023)
// ==============================================================================

/**
 * 🔒 Take this person's dynamic-code lock (a MySQL session lock). Fails safe:
 *    false on a time-out or any error, and the caller must then stop.
 *
 * @param int $userId
 * @return bool
 * @see https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_get-lock
 */
function acquireDynamicCodeLimitLock(int $userId): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $lockStmt = dbQuery(
            'SELECT GET_LOCK(?, ?) AS `lockResult`',
            'si',
            [CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $userId, CUERCODE_DYNAMIC_LOCK_TIMEOUT_SECONDS]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic-code lock could not be taken', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return false;
    }

    // 📌 1 = taken, 0 = timed out, NULL = error: only a real 1 counts.
    return is_array($lockRow) && isset($lockRow['lockResult']) && (int) $lockRow['lockResult'] === 1;
}

/**
 * 🔓 Let the lock go. Best effort: a session lock also ends with the
 *    database connection, so it can never stay stuck.
 *
 * @param int $userId
 * @return void
 */
function releaseDynamicCodeLimitLock(int $userId): void
{
    if (!function_exists('dbQuery')) {
        return;
    }

    try {
        $releaseStmt = dbQuery('SELECT RELEASE_LOCK(?) AS `releaseResult`', 's', [CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $userId]);
        $releaseStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Dynamic-code lock could not be let go', 'userID: ' . $userId . ' | ' . get_class($e));
        }
    }
}

// ==============================================================================
// 🗄️ Database writes
// ==============================================================================

/**
 * 📝 Save the outcome of a Go2My.Link create (or of the tidy step) on a row
 *    that is still "pending": its new state, the reason word on failure,
 *    and the short code Go2My.Link confirmed.
 *
 * @param int    $redirectId
 * @param string $state     go2mylinkSyncStateFor()
 * @param string $reason    '' on success, otherwise the reason word
 * @param string $shortCode The code to keep
 * @return bool True when the row was changed
 */
function dynamicQrSaveCreateState(int $redirectId, string $state, string $reason, string $shortCode): bool
{
    $lastError = null;
    if ($reason !== '') {
        $lastError = substr($reason, 0, 64);
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = ?, `lastSyncError` = ?, `shortCode` = ?, `updatedAt` = NOW() "
            . "WHERE `redirectID` = ? AND `syncState` = 'pending'",
            'sssi',
            [$state, $lastError, $shortCode, $redirectId]
        );
        $changed = ($stmt->affected_rows === 1);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code state could not be saved', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return false;
    }

    // 🧹 #195 M2: a code never made keeps no style (and no uploaded logo).
    if ($changed && $state === 'failed') {
        dynamicQrForgetStyleOfFailedCode($redirectId);
    }

    return $changed;
}

/**
 * 🧹 #195 M2: forget the kept style of ONE code that has just become
 *    "failed" (dynamicQrForgetStylesOfFailedCodes(), fn_dynamic_qr_style.php,
 *    loaded here at call time). Never throws.
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrForgetStyleOfFailedCode(int $redirectId): void
{
    if (!function_exists('dynamicQrForgetStylesOfFailedCodes')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
    }
    dynamicQrForgetStylesOfFailedCodes($redirectId, null, 1);
}

/**
 * ⚠️ Note why the last call about a code failed (a reason word, never
 *    Go2My.Link's own text), without changing its state.
 *
 * @param int    $redirectId
 * @param string $reason
 * @return void
 */
function dynamicQrNoteSyncError(int $redirectId, string $reason): void
{
    try {
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `lastSyncError` = ? WHERE `redirectID` = ?',
            'si',
            [substr($reason, 0, 64), $redirectId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Dynamic code note could not be saved', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🖼️ Link a code to the picture just drawn for it (tblQRCodes), so the
 *    download gate can find the code from the picture.
 *
 * @param int    $redirectId
 * @param string $qrUuid The picture's tblQRCodes.qrUUID
 * @return bool False when there is no such picture (the code's link is then
 *              left as it was) or the change failed
 */
function dynamicQrLinkImage(int $redirectId, string $qrUuid): bool
{
    try {
        // 🚫 An unknown id must never empty the link the code already has.
        $find = dbQuery('SELECT `qrID` FROM `tblQRCodes` WHERE `qrUUID` = ? AND `deletedAt` IS NULL LIMIT 1', 's', [$qrUuid]);
        $found = $find->get_result()->fetch_assoc();
        $find->close();
        if (!is_array($found)) {
            return false;
        }

        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `qrID` = ? WHERE `redirectID` = ?',
            'ii',
            [(int) $found['qrID'], $redirectId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code picture could not be linked', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return false;
    }

    return true;
}

/**
 * 🎨 Draw the picture of ONE working code and link it to the code (WP4c,
 *    #166; WP4d, #167). The one place a dynamic code's picture is drawn, used
 *    by POST /generate (handleGenerateDynamic()) and by the member page
 *    "My dynamic codes" (a picture for a code settled later, or a new one).
 *
 *   - Only a code whose row may be printed (dynamicQrRowIsPrintable(): "active",
 *     switched on, not suspended) is drawn; anything else draws nothing.
 *   - Permission to draw this one code is granted for the drawing and taken
 *     back straight after (dynamicQrPayloadPermit()), so the payload builder
 *     never prints a code from typed-in details.
 *   - On success the new picture is linked to the code (so the download gate
 *     can find it) and the code's earlier picture, if any, is set aside
 *     (soft-deleted: nothing could give it out any more anyway).
 *
 * The caller has already checked who is asking (owner, signed in).
 *
 * Round-eleven review, Medium 1 (#190): the drawing runs under the owner's
 * per-person lock, with the code and the account read AGAIN inside it, so a
 * picture can never be made (and linked) for a code whose owner's account was
 * deleted, suspended or lost its confirmed email while the request waited.
 *
 * #195 L3: with $hourlyLog (a member's "make a new picture"), the member's
 * hourly picture limit is counted UNDER the same lock, and the picture is
 * recorded in the activity log (the count reads those entries) before the
 * lock is let go, so requests at the same moment cannot all pass the count.
 *
 * @param array<string, mixed>      $codeRow       The code (tblQRRedirects row)
 * @param array<string, mixed>      $customization Already built and checked
 * @param array<string, mixed>|null $hourlyLog     null = not limited (the first picture of a new code);
 *                                                 otherwise the activity-log details of this picture
 * @return array{success: bool, uuid?: string, data?: string, mimeType?: string, error?: string, busy?: bool, limit?: int} generateQRCode()'s answer;
 *         limit = the hourly limit, when it was reached
 */
function dynamicQrDrawPicture(array $codeRow, array $customization, ?array $hourlyLog = null): array
{
    $notWorking = ['success' => false, 'error' => 'This dynamic code is not working just now, so its picture cannot be made.'];
    $ownerId    = dynamicQrOwnerOf($codeRow);
    if ($ownerId === null || !function_exists('generateQRCode')) {
        return $notWorking;
    }
    if (!acquireDynamicCodeLimitLock($ownerId)) {
        return ['success' => false, 'error' => 'Another request for this account is being dealt with. Please try again in a moment.', 'busy' => true];
    }

    try {
        $fresh = fetchRedirectRowById((int) $codeRow['redirectID']);
        if ($fresh === null || dynamicQrOwnerOf($fresh) !== $ownerId || !dynamicQrRowIsPrintable($fresh)
            || !dynamicQrOwnerMayActNow($ownerId) || dynamicQrErasureStateOf((int) $fresh['redirectID']) !== 'none'
        ) {
            return $notWorking;
        }

        // 🚦 #195 L3: the hourly picture limit, under the lock.
        if ($hourlyLog !== null) {
            if (!function_exists('dynamicQrPictureHourlyLimit')) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
            }
            $limit = dynamicQrPictureHourlyLimit();
            $drawnLastHour = dynamicQrPicturesDrawnLastHour($ownerId);
            if ($drawnLastHour !== null && $drawnLastHour >= $limit) {
                return ['success' => false, 'error' => 'The hourly limit of new pictures has been reached.', 'limit' => $limit];
            }
        }

        $drawn = dynamicQrDrawPictureLocked($fresh, $customization);
        if ($hourlyLog !== null && $drawn['success'] === true && function_exists('logActivity')) {
            logActivity('dynamic_code_picture', 'Drew a picture of dynamic code ' . (string) $fresh['redirectUUID'], 'redirect', (int) $fresh['redirectID'], $hourlyLog);
        }

        return $drawn;
    } finally {
        releaseDynamicCodeLimitLock($ownerId);
    }
}

/**
 * 🎨 dynamicQrDrawPicture()'s work, called ONLY while the owner's lock is
 *    held and the code has just been read again and found printable.
 *
 * @param array<string, mixed> $codeRow       The code, read under the lock
 * @param array<string, mixed> $customization Already built and checked
 * @return array generateQRCode()'s answer
 */
function dynamicQrDrawPictureLocked(array $codeRow, array $customization): array
{
    $codeId = (string) $codeRow['redirectUUID'];

    // 🎫 Draw THIS code only, and take the permission back at once.
    dynamicQrPayloadPermit('grant', $codeId);
    try {
        $result = generateQRCode('dynamic_url', ['redirect_uuid' => $codeId], $customization);
    } finally {
        dynamicQrPayloadPermit('revoke', $codeId);
    }

    if ($result['success'] !== true) {
        return $result;
    }

    $oldPictureId = null;
    if (isset($codeRow['qrID']) && $codeRow['qrID'] !== null) {
        $oldPictureId = (int) $codeRow['qrID'];
    }

    // 🛡️ Success only when the new picture's record AND file were stored and
    //    the code now points at it. Otherwise the earlier picture stays. (An
    //    unlinked new picture is set aside and its file removed, #232.)
    if (!isset($result['uuid']) || (string) $result['uuid'] === '' || !isset($result['filePath'])
        || (!dynamicQrLinkImage((int) $codeRow['redirectID'], (string) $result['uuid'])
            && !dynamicQrUnlinkedPictureIsLinkedAfterAll((int) $codeRow['redirectID'], (string) $result['uuid']))
    ) {
        return ['success' => false, 'error' => 'The picture could not be stored, so it was not made. Please try again later.'];
    }

    if ($oldPictureId !== null) {
        // 🧹 The earlier picture is no longer linked; set it aside. Emptied in
        //    the same statement (#232), because an empty record that still
        //    names a file is what the every-minute job looks for when the file
        //    cannot be removed now (dynamicQrRetryErasedPictureFiles()). One
        //    that any code still points at is left alone.
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
            $retire = dbQuery(
                'UPDATE `tblQRCodes` SET `deletedAt` = NOW(), ' . codeRetentionBlankSql() . ' WHERE `qrID` = ? AND `qrUUID` <> ? AND `deletedAt` IS NULL '
                . 'AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)',
                'is',
                [$oldPictureId, (string) $result['uuid']]
            );
            $retire->close();
            // 🧹 Round-eleven review, Low 5 (#190): and its file is removed.
            dynamicQrRemovePictureFiles([$oldPictureId]);
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('warning', 'An earlier dynamic code picture could not be set aside', 'redirectID: ' . (int) $codeRow['redirectID'] . ' | ' . get_class($e));
            }
        }
    }

    return $result;
}

/**
 * 🔎 Linking a new picture reported a failure: did it happen all the same (the
 *    answer can be lost after the change was made)? If the code does not point
 *    at the picture, nothing ever will, so its record is set aside and emptied
 *    and its file removed. When that cannot be read, nothing is touched.
 *
 * @param int    $redirectId The dynamic code
 * @param string $qrUuid     The new picture's qrUUID
 * @return bool True when the code does point at the new picture
 */
function dynamicQrUnlinkedPictureIsLinkedAfterAll(int $redirectId, string $qrUuid): bool
{
    try {
        $stmt = dbQuery('SELECT `qrID` FROM `tblQRCodes` WHERE `qrUUID` = ? LIMIT 1', 's', [$qrUuid]);
        $new  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($new)) {
            return false;
        }
        $newId = (int) $new['qrID'];

        $stmt = dbQuery('SELECT `qrID` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1', 'i', [$redirectId]);
        $code = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($code) && $code['qrID'] !== null && (int) $code['qrID'] === $newId) {
            return true;
        }

        // 🧽 Emptied as an erased one is, so the every-minute job tries again
        //    if the file cannot be removed now.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
        $clearSealed = '';
        if (contentStoreReady()) {
            $clearSealed = ', `contentSealed` = NULL, `contentKeyID` = NULL';
        }
        $stmt = dbQuery(
            "UPDATE `tblQRCodes` SET `deletedAt` = COALESCE(`deletedAt`, NOW()), `qrPayload` = '', `qrOptions` = '{}'" . $clearSealed
            . ' WHERE `qrID` = ? AND NOT EXISTS (SELECT 1 FROM `tblQRRedirects` /* any kind of link */ AS `linked` WHERE `linked`.`qrID` = `tblQRCodes`.`qrID`)',
            'i',
            [$newId]
        );
        $stmt->close();
        dynamicQrRemovePictureFiles([$newId]);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A picture that could not be linked to its dynamic code could not be tidied away', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }

    return false;
}

/**
 * 🧹 Remove EVERY stored file of pictures that have been set aside (an earlier
 *    picture of a dynamic code, and the codes of an erased account): the one
 *    the record names, and any other named for the same code
 *    (uploadsPictureFileUuid()), which a redraw that failed half-way can leave.
 *    Only a record already set aside (deletedAt) is looked at, and it only ever
 *    removes its OWN files.
 *
 *    The stored path is also the mark that there is something left to do. It is
 *    forgotten only when the folder was listed and none of the code's files is
 *    left (or a live record uses it). Otherwise it stays, or is put back, so
 *    the removal is tried again, and the record number is logged.
 *
 * @param array<int, int> $pictureIds  tblQRCodes.qrID values
 * @param bool            $logFailures False to keep a repeated retry quiet
 * @return int How many files were removed
 */
function dynamicQrRemovePictureFiles(array $pictureIds, bool $logFailures = true): int
{
    $ids = [];
    foreach ($pictureIds as $pictureId) {
        if (is_int($pictureId) && $pictureId > 0) {
            $ids[] = $pictureId;
        }
    }
    if ($ids === [] || !function_exists('dbQuery')) {
        return 0;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';

    try {
        $stmt = dbQuery(
            'SELECT `qrID`, `qrUUID`, `qrFilePath` FROM `tblQRCodes` WHERE `deletedAt` IS NOT NULL AND `qrID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            str_repeat('i', count($ids)),
            $ids
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }
    if ($rows === []) {
        return 0;
    }

    // 📂 Not being able to look is not "nothing there": every path is kept.
    $files = uploadsPictureFilesByUuid();
    if ($files === null) {
        if ($logFailures && function_exists('logError')) {
            logError('warning', 'The folder of stored pictures could not be listed, so pictures were not removed; it will be tried again', 'records: ' . count($rows));
        }
        return 0;
    }

    // 📋 Each record's files, the one it names first.
    $wanted = [];
    $paths  = [];
    foreach ($rows as $row) {
        $list = [];
        if ((string) $row['qrFilePath'] !== '') {
            $list[] = (string) $row['qrFilePath'];
        }
        $uuid = strtolower((string) $row['qrUUID']);
        if (isset($files[$uuid])) {
            foreach ($files[$uuid] as $name) {
                if (!in_array('qrcodes/' . $name, $list, true)) {
                    $list[] = 'qrcodes/' . $name;
                }
            }
        }
        $wanted[(int) $row['qrID']] = $list;
        $paths = array_merge($paths, $list);
    }

    // 🔗 A stored file that a live record also uses is kept (only the
    //    set-aside record forgets it). A failed read removes nothing.
    $inUse = [];
    try {
        foreach (array_chunk($paths, 500) as $chunk) {
            $stmt = dbQuery(
                'SELECT `qrFilePath` FROM `tblQRCodes` WHERE `deletedAt` IS NULL AND `qrFilePath` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                str_repeat('s', count($chunk)),
                $chunk
            );
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $live) {
                $inUse[(string) $live['qrFilePath']] = true;
            }
            $stmt->close();
        }
    } catch (\Throwable $e) {
        return 0;
    }

    $removed = 0;
    foreach ($rows as $row) {
        $left = null;
        foreach ($wanted[(int) $row['qrID']] as $path) {
            if (isset($inUse[$path])) {
                continue;
            }
            $state = dynamicQrRemoveOwnPictureFile($path, (string) $row['qrUUID']);
            if ($state === 'removed') {
                $removed++;
            } elseif ($state === 'kept' && $left === null) {
                $left = $path;
            }
        }
        if ($left !== null && $logFailures && function_exists('logError')) {
            logError('warning', 'A stored picture could not be removed; it will be tried again', 'qrID: ' . (int) $row['qrID']);
        }
        if ($left === $row['qrFilePath']) {
            continue;
        }
        try {
            $note = dbQuery('UPDATE `tblQRCodes` SET `qrFilePath` = ? WHERE `qrID` = ? AND `deletedAt` IS NOT NULL', 'si', [$left, (int) $row['qrID']]);
            $note->close();
        } catch (\Throwable $e) {
            // 📌 The path stays as it was, so it is looked at again.
        }
    }

    return $removed;
}

/**
 * 🗑️ Remove one record's own picture file.
 *
 * @param string $stored The record's qrFilePath
 * @param string $uuid   The record's qrUUID
 * @return string "removed", "gone" (there was no file), or "kept" (it is
 *                there, or that cannot be told: keep the path)
 */
function dynamicQrRemoveOwnPictureFile(string $stored, string $uuid): string
{
    // 📁 The folder must be reachable, or "no file there" means nothing.
    $root     = uploadsRoot();
    $rootReal = realpath($root);
    $areaReal = realpath(uploadsFolder('qrcodes', $root));
    if ($rootReal === false || $areaReal === false || !str_starts_with($areaReal, $rootReal . DIRECTORY_SEPARATOR)
        || !is_dir($areaReal) || !is_readable($areaReal) || !is_executable($areaReal)
    ) {
        return 'kept';
    }

    // 🧭 A stored value that is not a plain file name in qrcodes/ is never
    //    looked at on disk.
    $relative = uploadsRelativeFromStored($stored, 'qrcodes', $root);
    if ($relative === null || substr_count($relative, '/') !== 1) {
        return 'kept';
    }
    $name = substr($relative, strlen('qrcodes/'));
    $file = $areaReal . DIRECTORY_SEPARATOR . $name;

    clearstatcache(true, $file);
    if (!file_exists($file) && !is_link($file)) {
        return 'gone';
    }

    // 🔐 Only the record's own file, in one of the exact forms this site
    //    writes (uploadsPictureFileUuid()).
    if ($uuid === '' || uploadsPictureFileUuid($name) !== strtolower($uuid)) {
        return 'kept';
    }

    $real = uploadsResolve($stored, 'qrcodes', $root);
    if ($real === null || !@unlink($real)) {
        return 'kept';
    }
    clearstatcache(true, $file);
    if (file_exists($file)) {
        return 'kept';
    }

    return 'removed';
}

/**
 * 🔁 Try again to remove the pictures of erased accounts, deleted codes and
 *    replaced dynamic-code pictures whose record still has a path (a file
 *    could not be removed or the folder not listed, or the erasure was cut
 *    off; accountEraseCodeContent() makes sure there is one).
 *    Every file named for the code goes, not only the one in the path.
 *    Only a record emptied on purpose has an empty payload AND no sealed
 *    contents (accountEraseCodeContent(), codeRetentionBlankSql(); #225).
 *    Run by the every-minute job, on the live copy only: it is clean-up of the folder and records every copy shares.
 *    The records are taken in random order, so ones that stay stuck cannot
 *    keep the others waiting.
 *
 * The bare records stay for good, so looking through all of them every minute
 * would get slower and slower. Between the hourly full looks, only those
 * deleted in the last few days are asked for.
 *
 * @param bool $logFailures False to keep a repeated retry quiet
 * @param bool $all         False to look only at codes deleted lately
 * @return array{ok: bool, tried: int, removed: int}
 */
function dynamicQrRetryErasedPictureFiles(bool $logFailures = true, bool $all = true): array
{
    // 🔐 #225: a sealed record also has an empty payload; it is not erased.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    $notSealed = '';
    if (contentStoreReady()) {
        $notSealed = 'AND `contentSealed` IS NULL AND `contentKeyID` IS NULL ';
    }
    $since = '`deletedAt` IS NOT NULL';
    if (!$all) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
        $since = '`deletedAt` >= DATE_SUB(NOW(), INTERVAL ' . CUERCODE_CODE_STUCK_RECENT_DAYS . ' DAY)';
    }

    try {
        $stmt = dbQuery(
            'SELECT `qrID` FROM `tblQRCodes` WHERE ' . $since . " AND `qrFilePath` IS NOT NULL AND `qrPayload` = '' " . $notSealed . 'ORDER BY RAND() LIMIT 100'
        );
        $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrID'));
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Erased accounts\' pictures could not be listed', get_class($e));
        }
        return ['ok' => false, 'tried' => 0, 'removed' => 0];
    }

    return ['ok' => true, 'tried' => count($ids), 'removed' => dynamicQrRemovePictureFiles($ids, $logFailures)];
}

/**
 * 🧹 Remove the files of every set-aside picture of one owner's dynamic
 *    codes (after their account deletion, #190 Low 5): those linked to their
 *    codes, and earlier dynamic-code pictures saved under their account.
 *
 * @param int $userId
 * @return int How many files were removed
 */
function dynamicQrRemoveOwnerPictureFiles(int $userId): int
{
    try {
        $stmt = dbQuery(
            'SELECT `q`.`qrID` FROM `tblQRCodes` AS `q` LEFT JOIN `tblQRCodeTypes` AS `t` ON `t`.`typeID` = `q`.`qrTypeID` '
            . 'WHERE `q`.`deletedAt` IS NOT NULL AND `q`.`qrFilePath` IS NOT NULL '
            . "AND (`q`.`qrID` IN (SELECT `r`.`qrID` FROM `tblQRRedirects` /* any kind of link */ AS `r` WHERE `r`.`ownerUserID` = ? AND `r`.`qrID` IS NOT NULL) OR (`q`.`userID` = ? AND `t`.`typeName` = 'dynamic_url'))",
            'ii',
            [$userId, $userId]
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }

    return dynamicQrRemovePictureFiles(array_map('intval', array_column($rows, 'qrID')));
}

// ==============================================================================
// 🛡️ The link-safety answer on the row (WP4e, #168; upgrade 0008)
// ==============================================================================

/**
 * ⚙️ The options for the link-safety hook: a test's stand-ins under
 *    'linkSafety' (none on the site), plus who asked and which code, which
 *    are recorded with an "unsafe" answer.
 *
 * @param array<string, mixed> $options    The flow's options
 * @param int|null             $userId
 * @param int|null             $redirectId
 * @return array<string, mixed>
 */
function dynamicQrSafetyOptions(#[\SensitiveParameter] array $options, ?int $userId, ?int $redirectId): array
{
    $safetyOptions = [];
    if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
        $safetyOptions = $options['linkSafety'];
    }
    if ($userId !== null) {
        $safetyOptions['userID'] = $userId;
        // 👤 #193 M2: a member's own create or change counts against their
        //    daily allowance of checks too (linkCheckBudget()).
        $safetyOptions['budgetMember'] = $userId;
    }
    if ($redirectId !== null) {
        $safetyOptions['redirectID'] = $redirectId;
    }

    return $safetyOptions;
}

/**
 * 🏷️ The verdict word of a hook answer, or null when there was no check. PURE.
 *
 * @param array|null $safety From dynamicQrCheckDestinationSafety()
 * @return string|null
 */
function dynamicQrSafetyVerdictOf(?array $safety): ?string
{
    if ($safety === null) {
        return null;
    }

    return (string) $safety['verdict'];
}

/**
 * 🔎 Do tblQRRedirects' upgrade-0008 columns exist yet? Remembered once they do.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function dynamicQrUpgrade0008Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN (?, ?)',
            'sss',
            ['tblQRRedirects', 'safetyVerdict', 'suspensionAppliedAt']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 2);

    return $ready;
}

/**
 * 🔎 Do tblQRRedirects' upgrade-0009 columns exist yet (#183: the report
 *    count after a lift, the takedown retry time, the comparison time)?
 *    Remembered once they do.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function dynamicQrUpgrade0009Ready(bool $forget = false): bool
{
    static $ready = false;

    if ($forget) {
        $ready = false;
    }
    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN (?, ?, ?)',
            'ssss',
            ['tblQRRedirects', 'reportsCountAfterID', 'suspensionTriedAt', 'monitorComparedAt']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    $ready = (is_array($row) && (int) $row['found'] === 3);

    return $ready;
}

/**
 * 🔎 Do all these tblQRRedirects columns exist yet? Remembered per upgrade
 *    once they do (an upgrade is never undone). (Moved here from
 *    fn_dynamic_qr_member.php for #190, so the flows in this file can ask
 *    about upgrade 0011 without loading the member page's engine.)
 *
 * @param string             $upgradeKey A name to remember the answer under
 * @param array<int, string> $columns
 * @param bool               $forget     True to ask again (tests, after an upgrade)
 * @return bool
 */
function dynamicQrUpgradeColumnsReady(string $upgradeKey, array $columns, bool $forget = false): bool
{
    static $ready = [];

    if ($forget) {
        unset($ready[$upgradeKey]);
    }
    if (isset($ready[$upgradeKey])) {
        return true;
    }

    $found = dynamicQrCountColumns($columns);
    if ($found !== null && $found === count($columns) && $columns !== []) {
        $ready[$upgradeKey] = true;
        return true;
    }

    return false;
}

/**
 * 🔢 How many of these tblQRRedirects columns exist (null when the question
 *    itself cannot be asked).
 *
 * @param array<int, string> $columns
 * @return int|null
 */
function dynamicQrCountColumns(array $columns): ?int
{
    if (!function_exists('dbQuery') || $columns === []) {
        return null;
    }

    $placeholders = implode(', ', array_fill(0, count($columns), '?'));

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN (' . $placeholders . ')',
            str_repeat('s', count($columns) + 1),
            array_merge(['tblQRRedirects'], $columns)
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['found'];
}

/**
 * 🧱 Does this database error say the table or column is not there (its
 *    upgrade not applied yet)? Only error 1054 (unknown column) or 1146 (no
 *    such table) does (#195 L4, the same rule as SECURITY.md F-051); any
 *    other error - a missing permission, a lost connection - is "could not
 *    tell". PURE.
 *
 * @param \Throwable $error
 * @return bool
 */
function dynamicQrErrorMeansMissing(\Throwable $error): bool
{
    return $error instanceof \mysqli_sql_exception && in_array((int) $error->getCode(), [1054, 1146], true);
}

/**
 * 🔎 Has upgrade 0024 (#209: pacing, and what each comparison with
 *    Go2My.Link found) been applied? Here, beside the other upgrade checks,
 *    because the member page reads what the comparison found (#209 L6).
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0024Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0024', ['monitorDifference', 'monitorRemoteURL'], $forget);
}

/**
 * 🔎 Has upgrade 0011 (the deletion choice on each code, decision 0050) been
 *    applied? (Moved here from fn_dynamic_qr_member.php for #190.)
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0011Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0011', ['ownerErasedAt', 'erasureChoice', 'erasureSwitchOffDueAt', 'erasureSwitchedOffAt'], $forget);
}

/**
 * 👤 May this owner still make or change a dynamic code RIGHT NOW? Read
 *    fresh, and called ONLY while their per-person lock is held (round-eleven
 *    review, Medium 1, #190). Account deletion takes the same lock and marks
 *    the account deleted in its transaction, so a request that passed the
 *    first check before the lock (it may have waited for the lock while the
 *    account was being deleted, suspended or lost its confirmed email) is
 *    refused here and nothing is made or changed after the fact.
 *
 * @param int $ownerUserId
 * @return bool
 */
function dynamicQrOwnerMayActNow(int $ownerUserId): bool
{
    return dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount($ownerUserId));
}

/**
 * 🗑️ What the owner's account deletion means for one code now (decision
 *    0050), read fresh:
 *      'none' - its owner has not deleted their account (or upgrade 0011 is
 *               not applied, so no deletion can be recorded);
 *      'kept' - deleted, and the member chose to keep it working for now;
 *      'due'  - deleted, and its time is up (or it was already switched off
 *               for the deletion): it must not send people to its destination.
 *    An unreadable row answers 'due' (the safe side: never live again by mistake).
 *
 * @param int $redirectId
 * @return string none | kept | due
 */
function dynamicQrErasureStateOf(int $redirectId): string
{
    if (!dynamicQrUpgrade0011Ready()) {
        return 'none';
    }

    try {
        $stmt = dbQuery(
            'SELECT `ownerErasedAt`, `erasureSwitchedOffAt`, (`erasureSwitchOffDueAt` IS NOT NULL AND `erasureSwitchOffDueAt` <= UTC_TIMESTAMP()) AS `due` '
            . 'FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1',
            'i',
            [$redirectId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return 'due';
    }

    if (!is_array($row) || $row['ownerErasedAt'] === null) {
        return 'none';
    }
    if ($row['erasureSwitchedOffAt'] !== null || (int) $row['due'] === 1) {
        return 'due';
    }

    return 'kept';
}

/**
 * 🛡️ Keep what the link-safety check said on the row (best effort: before
 *    upgrade 0008 there is no column, and nothing is lost but the note).
 *
 *    #203 I3: the verdict is only ever about the code's CURRENT destination.
 *    $checkedDestination is the destination the code had when the check was
 *    made: when the code's destination has changed since (the member changed
 *    it while the check, the queue job or the daily re-check was running),
 *    nothing is written - an answer about an earlier address must never read
 *    as the verdict of the newer one ("already checked" short-cut,
 *    linkCheckReplacementNow()).
 *
 * @param int    $redirectId
 * @param string $verdict            safe, unsafe or unchecked
 * @param string $checkedDestination The code's destination when it was checked
 * @return void
 */
function dynamicQrNoteSafety(int $redirectId, string $verdict, string $checkedDestination): void
{
    if (!in_array($verdict, ['safe', 'unsafe', 'unchecked'], true) || !dynamicQrUpgrade0008Ready()) {
        return;
    }

    try {
        $stored = dynamicQrStoredAddressIs($redirectId, $checkedDestination);
        if ($stored === null) {
            return;
        }
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `safetyVerdict` = ?, `safetyCheckedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `destinationURL` = ?',
            'sis',
            [$verdict, $redirectId, $stored]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Dynamic code safety note could not be saved', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 📝 Keep, in the activity log, where Go2My.Link may now send a code's scans
 *    when CueRCode's own row does not say so (round-seven review, Low 4,
 *    #182). Best effort; never throws.
 *
 * @param string               $activity dynamic_code_change_unconfirmed | dynamic_code_out_of_step
 * @param array<string, mixed> $row      The code before the change
 * @param string               $target   The address sent to Go2My.Link
 * @param string               $reason   A reason word
 * @return void
 */
function dynamicQrLogChangeTarget(string $activity, array $row, string $target, string $reason): void
{
    if (!function_exists('logActivity')) {
        return;
    }

    try {
        logActivity(
            $activity,
            'Dynamic code ' . (string) $row['redirectUUID'] . ': Go2My.Link may now point somewhere CueRCode has not saved',
            'redirect',
            (int) $row['redirectID'],
            // 🔐 Decision 0132: references to encrypted copies, not addresses.
            [
                'uuid'             => (string) $row['redirectUUID'],
                'remoteTarget'     => linkAddressStoreQuietly($target, 'log', (int) $row['redirectID'], dynamicQrOwnerOf($row)),
                'savedDestination' => linkAddressStoreQuietly((string) $row['destinationURL'], 'log', (int) $row['redirectID'], dynamicQrOwnerOf($row)),
                'reason'           => $reason,
            ]
        );
    } catch (\Throwable $e) {
        // 📝 Logging must never break the answer.
    }
}

/**
 * 🧭 Is this code marked "out of step" - Go2My.Link may send its scans
 *    somewhere CueRCode's row does not say (a change it took that was not
 *    saved here, or one whose answer was lost)? Round-nine review, Low 1:
 *    then a change is always sent, even when it matches the row. PURE.
 *
 * @param array<string, mixed> $row
 * @return bool
 */
function dynamicQrRowIsOutOfStep(array $row): bool
{
    return isset($row['lastSyncError']) && in_array($row['lastSyncError'], [CUERCODE_DYNAMIC_OUT_OF_STEP, CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED], true);
}

/**
 * 🔎 The value stored in destinationURL while it stands for exactly this
 *    address (the address itself, or the reference to its encrypted copy), or
 *    null when the link now leads somewhere else. For an UPDATE that may only
 *    happen while the address is still the one that was looked at.
 *
 * @param int    $redirectId
 * @param string $address
 * @return string|null
 *
 * @throws \Throwable When it cannot be read
 */
function dynamicQrStoredAddressIs(int $redirectId, #[\SensitiveParameter] string $address): ?string
{
    $stmt = dbQuery('SELECT `destinationURL` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1', 'i', [$redirectId]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || linkAddressOpen((string) $row['destinationURL']) !== $address) {
        return null;
    }

    return (string) $row['destinationURL'];
}

/**
 * 🔎 The address Go2My.Link may really be using for a code marked out of
 *    step: the newest target kept in the activity log (dynamicQrLogChangeTarget()),
 *    or '' when there is none or it cannot be read.
 *
 * @param int $redirectId
 * @return string
 */
function dynamicQrOutOfStepTarget(int $redirectId): string
{
    try {
        $stmt = dbQuery(
            "SELECT `additionalData` FROM `tblActivityLog` WHERE `entityType` = 'redirect' AND `entityID` = ? "
            . "AND `activityType` IN ('dynamic_code_out_of_step', 'dynamic_code_change_unconfirmed') ORDER BY `activityID` DESC LIMIT 1",
            'i',
            [$redirectId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return '';
    }

    if (!is_array($row)) {
        return '';
    }
    $data = json_decode((string) $row['additionalData'], true);
    if (!is_array($data) || !isset($data['remoteTarget']) || !is_string($data['remoteTarget'])) {
        return '';
    }
    // 🔐 A reference is opened first; an older line holds the address itself.
    try {
        $target = linkAddressOpen($data['remoteTarget']);
    } catch (\Throwable $e) {
        return '';
    }
    if (!str_starts_with($target, 'https://')) {
        return '';
    }

    return $target;
}

/**
 * 🧭 Go2My.Link confirmed a change but this database did not save it (round-
 *    seven review, Low 4, #182): the row is marked out of step
 *    (lastSyncError = CUERCODE_DYNAMIC_OUT_OF_STEP), the address Go2My.Link
 *    now uses is kept in the activity log, and the member is told it was
 *    NOT saved (503 CHANGE_NOT_SAVED) - never "updated". The daily report
 *    (WP4g) lists marked codes. Called only while the owner's lock is held.
 *
 * @param array<string, mixed> $row    The code before the change
 * @param string               $target The address Go2My.Link confirmed
 * @return array Outcome
 */
function dynamicQrMarkOutOfStep(array $row, string $target): array
{
    dynamicQrNoteSyncError((int) $row['redirectID'], CUERCODE_DYNAMIC_OUT_OF_STEP);
    dynamicQrLogChangeTarget('dynamic_code_out_of_step', $row, $target, CUERCODE_DYNAMIC_OUT_OF_STEP);

    return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'CHANGE_NOT_SAVED', 'message' => 'The link service took the change, but it could not be saved here, so it has been flagged for our team to put right. Please check the code again later before changing it.']);
}

/**
 * 🚫 Rule 12: a code was suspended while its owner's change was on its way to
 *    Go2My.Link. Mark the takedown as not yet applied and send it again now.
 *    Called ONLY while the owner's lock is held (by dynamicQrApplyChange()).
 *    If it cannot be sent now, the email-queue cron job sends it.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $go2Options
 * @return void
 */
function dynamicQrTakedownAfterOwnerRace(int $redirectId, #[\SensitiveParameter] array $go2Options): void
{
    if (!function_exists('dynamicQrApplySuspensionLocked')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }

    if (function_exists('logError')) {
        logError('warning', 'Dynamic code suspended while its owner\'s change was being sent: the takedown is sent again', 'redirectID: ' . $redirectId);
    }

    dynamicQrMarkSuspensionUnapplied($redirectId);
    dynamicQrApplySuspensionLocked($redirectId, $go2Options);
}

// ==============================================================================
// 👁️ What a member is shown about a code
// ==============================================================================

/**
 * 👁️ A code as the API shows it to its owner. short_url is given only for a
 *    code Go2My.Link has confirmed (never for one that is waiting or held).
 *
 *   state: active | stopped_by_link_service (#209 L6: switched off on
 *   Go2My.Link, found by the comparison) | switched_off | suspended |
 *   not_ready (waiting for the tidy step) | held (an admin must look) |
 *   awaiting_check (a new code waiting for its link-safety check, #185) | failed
 *
 *   pending_check (#185): null, or what is waiting for its link-safety check
 *   and has NOT gone live - {destination_url, change: create | change |
 *   switch_on, switch_on (true, false or null = as it is), queued_at (RFC 3339 UTC)}.
 *
 *   Every date in the view is RFC 3339 UTC (apiDateTime()). The member's
 *   dynamic-codes page uses the view but shows none of its dates.
 *   Until it passes, the code keeps its current destination (or stays off).
 *
 * @param array<string, mixed>      $row
 * @param array<string, mixed>|null $waiting     linkCheckWaitingFor()'s entry for this code, or null
 * @param string|null               $lockedUntil Decision 0059: the end of its cooling-off (UTC), or null
 * @return array<string, mixed>
 */
function dynamicQrPublicView(array $row, ?array $waiting = null, ?string $lockedUntil = null): array
{
    $syncState = (string) $row['syncState'];

    $pendingCheck = null;
    if ($waiting !== null) {
        $switchOn = null;
        if ($waiting['wantActive'] !== null) {
            $switchOn = ((int) $waiting['wantActive'] === 1);
        } elseif ($waiting['occasion'] === 'switch_on') {
            $switchOn = true;
        }
        $pendingCheck = [
            'destination_url' => (string) $waiting['destinationURL'],
            'change'          => (string) $waiting['occasion'],
            'switch_on'       => $switchOn,
            'queued_at'       => apiDateTime((string) $waiting['queuedAt']),
        ];
    }

    $state = 'failed';
    if (dynamicQrRowIsSuspended($row)) {
        $state = 'suspended';
    } elseif ($syncState === 'unlinked' && $waiting !== null && $waiting['occasion'] === 'create') {
        $state = 'awaiting_check';
    } elseif ($syncState === CUERCODE_DYNAMIC_QR_STATE_ACTIVE && (int) $row['isActive'] === 1 && isset($row['monitorDifference']) && $row['monitorDifference'] === 'switched_off') {
        // 🔍 #209 L6: the last comparison found it switched off ON Go2My.Link,
        //    so it is not "working", whatever CueRCode's own switch says.
        $state = 'stopped_by_link_service';
    } elseif ($syncState === CUERCODE_DYNAMIC_QR_STATE_ACTIVE && (int) $row['isActive'] === 1) {
        $state = 'active';
    } elseif ($syncState === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
        $state = 'switched_off';
    } elseif ($syncState === 'pending' || $syncState === 'unlinked') {
        $state = 'not_ready';
    } elseif ($syncState === 'unconfirmed') {
        $state = 'held';
    }

    $shortCode = null;
    $shortUrl  = null;
    if ($syncState === CUERCODE_DYNAMIC_QR_STATE_ACTIVE && isset($row['shortCode']) && is_string($row['shortCode'])) {
        $shortCode = $row['shortCode'];
        // 🔌 #210 part 2: a test copy without its own short-link address
        //    shows no printed address (never live's QRmy.Link one).
        // 🔗 #210 P4: the address stored with the code when it was made
        //    (upgrade 0042), else the setting (dynamicQrShortLinkBaseOf()).
        $base = dynamicQrShortLinkBaseOf($row);
        if ($base !== '') {
            $shortUrl = $base . '/' . $shortCode;
        }
    }

    return [
        'uuid'                     => (string) $row['redirectUUID'],
        'state'                    => $state,
        'short_code'               => $shortCode,
        'short_url'                => $shortUrl,
        'destination_url'          => (string) $row['destinationURL'],
        'previous_destination_url' => $row['previousDestinationURL'],
        'destination_updated_at'   => apiDateTime($row['destinationUpdatedAt']),
        'is_active'                => ((int) $row['isActive'] === 1),
        'disabled_reason'          => $row['disabledReason'],
        'created_at'               => apiDateTime((string) $row['createdAt']),
        'updated_at'               => apiDateTime((string) $row['updatedAt']),
        'pending_check'            => $pendingCheck,
        // 🧊 Decision 0059: until when (UTC) the code is in a cooling-off, or null.
        'changes_locked_until'     => apiDateTime($lockedUntil),
    ];
}

/**
 * 👁️ dynamicQrPublicView() with what is waiting for its check read from the
 *    queue (#185). For the API routes; the member page reads a whole page of
 *    codes at once instead.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function dynamicQrPublicViewWithQueue(array $row): array
{
    if (!function_exists('linkCheckWaitingFor')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }

    $waiting = linkCheckWaitingFor([(int) $row['redirectID']]);
    $entry   = null;
    if (isset($waiting[(int) $row['redirectID']])) {
        $entry = $waiting[(int) $row['redirectID']];
    }

    // 🧊 Decision 0059: and its cooling-off, if it has one now.
    if (!function_exists('dynamicQrCoolingOffUntil')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
    }
    $locked = dynamicQrCoolingOffUntil([(int) $row['redirectID']]);
    $until  = null;
    if (isset($locked[(int) $row['redirectID']])) {
        $until = $locked[(int) $row['redirectID']];
    }

    return dynamicQrPublicView($row, $entry, $until);
}

// ==============================================================================
// ➕ createDynamicRedirectForOwner() - make one dynamic code
// ==============================================================================

/**
 * ➕ Make one dynamic code for an owner, in this order (a source test checks
 *    the order):
 *
 *   1. the account is active with a confirmed email (403 EMAIL_NOT_CONFIRMED);
 *   2. the master switch is on and Go2My.Link is set up (503 DYNAMIC_QR_UNAVAILABLE);
 *   3. the destination passes validateRedirectDestination() (400 INVALID_DESTINATION);
 *   4. the link-safety hook (422 DESTINATION_UNSAFE, 422
 *      DESTINATION_NOT_CHECKABLE, 503 LINK_SAFETY_UNAVAILABLE; #168, #183);
 *   5. UNDER THE PER-PERSON LOCK: the plan feature dynamic_qr (402
 *      FEATURE_NOT_AVAILABLE), the limit dynamic_codes with the person's own
 *      number (402 DYNAMIC_CODES_LIMIT_REACHED), the count of codes held
 *      (503 if it cannot be read), and the new row saved as "pending" with a
 *      short code CueRCode chose (lead choice L1) - then the lock is let go
 *      (429 DYNAMIC_LOCK_BUSY if another request holds it);
 *   6. Go2My.Link is asked (go2mylinkCreateLinkSafely(): a lost answer is
 *      looked up before it is ever tried again); a taken code is replaced by
 *      a new one and tried again, at most 3 codes in all;
 *   7. the outcome is saved as the row's state (go2mylinkSyncStateFor()).
 *
 * It never calls errorResponse()/successResponse() (both exit, which would
 * skip the lock's release).
 *
 * 🎨 Decision 0054: options['style'] is the picture style ALREADY CHECKED by
 * dynamicQrStyleCheck() (fn_dynamic_qr_style.php) before this is called, so a
 * style that would be refused never takes a place. It is saved with the new
 * row, and every picture of the code is drawn from it.
 *
 * @param int                  $ownerUserId    Resolved by the caller from the sign-in (never from the request)
 * @param string               $destinationUrl As typed
 * @param array<string, mixed> $options        'go2mylink' => options for fn_go2mylink.php (tests); 'style' => a checked style (decision 0054)
 * @return array Outcome (dynamicQrOutcome()); row = the code on success
 */
function createDynamicRedirectForOwner(int $ownerUserId, string $destinationUrl, #[\SensitiveParameter] array $options = []): array
{
    // 👤 1. Signed in, active, with a confirmed email.
    if (!dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount($ownerUserId))) {
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'Dynamic codes need an active account with a confirmed email address. Confirm your email address, then try again.']);
    }

    // 🚦 2. Switched on, and Go2My.Link set up.
    if (!dynamicQrMasterSwitchOn()) {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes are not available yet.']);
    }
    // 🏷️ #210 P4: this copy can record that it made the code (upgrade 0042;
    //    before it only live can - any other copy's code would look like live's).
    $copyRefusal = siteCopyRowTag('tblQRRedirects')['refusal'];
    // ⏱️ #210 P5: and, on a test copy, only while its own timed jobs run
    //    (only they can take its codes down or switch them off). Live: ''.
    if ($copyRefusal === '') {
        $copyRefusal = siteCopyJobsRunningRefusal();
    }
    if ($copyRefusal !== '') {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => $copyRefusal]);
    }
    // 🔐 #225: a dynamic code's picture has to be kept; when it could not be
    //    kept safely, no code is made.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    if (contentStorePrepareWrite()['mode'] === 'none') {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes cannot be made just now, because their pictures could not be stored safely. No dynamic code was made. Please try again later.']);
    }
    $go2Options = dynamicQrGo2Options($options);
    $settings   = go2mylinkSettingsFromOptions($go2Options);
    if ($settings['problem'] !== '') {
        if (function_exists('logError')) {
            logError('warning', 'Dynamic code refused: Go2My.Link is not set up', 'reason=' . (string) $settings['problem']);
        }
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE]);
    }

    // 🎯 3. The destination.
    $checked = validateRedirectDestination(dynamicQrPrepareDestination($destinationUrl), ['allow_http' => dynamicQrAllowHttp(), 'extra_short_link_hosts' => dynamicQrRefusedDestinationHosts()]);
    if (!$checked['valid']) {
        return dynamicQrOutcome(false, ['httpCode' => 400, 'errorCode' => 'INVALID_DESTINATION', 'message' => (string) $checked['error']]);
    }
    // 🔤 Stored and sent in the form Go2My.Link stores (#181 Low 3).
    $destination = go2mylinkEncodeDestination($checked['normalized']);

    // 🚫 #183 Low 1: not the website of one of this owner's suspended codes.
    $suspendedWebsite = dynamicQrSuspendedWebsiteRefusal(dynamicQrOwnerHasSuspendedSameWebsite($ownerUserId, $destination));
    if ($suspendedWebsite !== null) {
        return dynamicQrOutcome(false, $suspendedWebsite);
    }
    // 🚫 #225 M1: nor the very address of anybody's suspended code.
    $suspendedAddress = dynamicQrSuspendedAddressRefusal($destination);
    if ($suspendedAddress !== null) {
        return dynamicQrOutcome(false, $suspendedAddress);
    }

    // 🧮 #209 L5: a person already at their limit (or without the feature)
    //    is refused BEFORE the link-safety check, so it spends no check. The
    //    same checks run again under the lock (step 5), which stays the rule.
    $early = dynamicQrLimitPreCheck($ownerUserId);
    if ($early !== null) {
        return $early;
    }

    // 🛡️ 4. The link-safety hook (WP4e, #168): "unsafe" refuses, and so do no
    //    working check and an address it cannot check (#183). When it cannot
    //    be checked NOW (today's share of the cap is used up, or the provider
    //    is not answering; decisions 0052, 0053, #185) the code waits for
    //    its check: kept here, NOT made on Go2My.Link - unless its owner is
    //    trusted, when it is made at once and checked as soon as it can be.
    //    #193 L2: whether a trusted member's code goes live first is decided
    //    UNDER the lock (step 5), with its place in the queue, so requests
    //    at the same moment cannot pass their "live and waiting" limit.
    $safety = dynamicQrCheckDestinationSafety($destination, 'create', dynamicQrSafetyOptions($options, $ownerUserId, null));
    $deferredReason = null;
    if ($safety['deferred'] === true) {
        if (!function_exists('linkTrustMayGoLiveFirst')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        $deferredReason = (string) $safety['reason'];
    } elseif ($safety['allowed'] !== true) {
        return dynamicQrOutcome(false, ['httpCode' => $safety['httpCode'], 'errorCode' => $safety['errorCode'], 'message' => $safety['message'] . ' No dynamic code was made.']);
    }

    // 🔒 5. Feature, limit, count and the new "pending" row (or, waiting for
    //    its check, an "unlinked" row and its place in the queue), under the lock.
    if (!acquireDynamicCodeLimitLock($ownerUserId)) {
        return dynamicQrOutcome(false, ['httpCode' => 429, 'errorCode' => 'DYNAMIC_LOCK_BUSY', 'message' => 'Another request for your account is being dealt with. Please try again in a moment.'], [], CUERCODE_DYNAMIC_LOCK_RETRY_AFTER_SECONDS);
    }

    // 🎨 Decision 0054: the checked style, as the text kept with the row.
    $styleText = null;
    if (isset($options['style']) && is_array($options['style']) && $options['style'] !== []) {
        if (!function_exists('dynamicQrStyleEncode')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
        }
        $styleText = dynamicQrStyleEncode($options['style']);
    }

    $reserved = null;
    try {
        $reserved = dynamicQrReserveRow($ownerUserId, $destination, $deferredReason, $styleText);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code could not be reserved', 'userID: ' . $ownerUserId . ' | ' . get_class($e));
        }
        $reserved = dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'CREATE_FAILED', 'message' => 'The dynamic code could not be made. Please try again.']);
    } finally {
        releaseDynamicCodeLimitLock($ownerUserId);
    }

    if ($reserved['ok'] !== true) {
        return $reserved;
    }
    $row          = $reserved['row'];
    $waitForCheck = ($row['syncState'] === 'unlinked');
    $liveFirst    = ($deferredReason !== null && !$waitForCheck);

    // ⏳ Waiting for its check (#185): nothing is sent to Go2My.Link, so
    //    nobody can reach it; the every-minute job makes it once it passes.
    if ($waitForCheck) {
        // 🤝 Decision 0067: a trusted member whose own checks AND today's
        //    extra go-live-first links are used up is told so.
        $waitReason = (string) $safety['reason'];
        if (isset($reserved['waitReason']) && is_string($reserved['waitReason']) && $reserved['waitReason'] !== '') {
            $waitReason = $reserved['waitReason'];
        }
        if (function_exists('logActivity')) {
            logActivity('dynamic_code_waiting_check', 'Dynamic code ' . (string) $row['redirectUUID'] . ': waiting for its link-safety check', 'redirect', (int) $row['redirectID'], ['uuid' => (string) $row['redirectUUID'], 'safetyReason' => $waitReason]);
        }
        return dynamicQrOutcome(true, ['httpCode' => 202, 'errorCode' => '', 'message' => linkCheckQueuedMessage('create', $waitReason)], ['queued' => true], 0, $row);
    }

    // 🌐 6-7. Go2My.Link, and the outcome as the row's state.
    $made = dynamicQrCreateOnGo2MyLink($row, $destination, $safety, $go2Options);
    $result = $made['result'];
    $state  = $made['state'];
    $saved  = $made['saved'];

    // 🗑️ #195 L1: the member deleted their account while Go2My.Link was
    //    making this code (the lock is not held during that call, so the
    //    deletion could finish first). When the deletion means "switch off
    //    now", it is switched off at once, instead of working until the
    //    next cron minute; the deletion's choice to keep codes is honoured.
    if ($state !== 'failed' && dynamicQrErasureStateOf((int) $row['redirectID']) === 'due') {
        dynamicQrSwitchOffAfterLateErasure($ownerUserId, $options);
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'This account was deleted while the dynamic code was being made, so the code was switched off.']);
    }

    // 🤝 #185: a trusted member's code went live before its check; its
    //    check already waits in the queue (#193 L2: queued under the lock).
    //    A code that was not made at all needs no check, and (decision 0067)
    //    gives back the place it was counted against; one the link service
    //    made, or may have made, stays counted.
    //    #203 round-eighteen check, Low 2 (c): given back ONLY when its
    //    waiting check was really closed. If closing it failed (a database
    //    problem), or the queue job had already checked it, that check is
    //    still made, or was made, from the shared checks - so the place
    //    stays counted, as it pays for exactly that check.
    $checkNote = '';
    if ($liveFirst) {
        $place = [];
        if (isset($reserved['liveFirstPlace']) && is_array($reserved['liveFirstPlace'])) {
            $place = $reserved['liveFirstPlace'];
        }
        if ($state === 'failed') {
            if (dynamicQrCancelLiveFirstCheck((int) $row['redirectID'])) {
                linkTrustGiveBackLiveFirstPlace($ownerUserId, $place);
            }
        } else {
            $checkNote = linkTrustLiveFirstNote($place, linkCheckSettings());
        }
    }

    if ($result['ok'] === true && $saved) {
        $fresh = fetchRedirectRowById((int) $row['redirectID']);
        if ($fresh !== null && dynamicQrRowIsPrintable($fresh)) {
            return dynamicQrOutcome(true, ['httpCode' => 200, 'errorCode' => '', 'message' => 'Dynamic QR code created successfully.' . $checkNote], [], 0, $fresh);
        }
    }

    if ($result['ok'] === true) {
        // ✅ Made on Go2My.Link, but the state could not be saved here: it
        //    stays "pending" (counted, never printed) for the tidy step.
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'LINK_NOT_CONFIRMED', 'message' => 'The new dynamic code could not be finished just now. It is checked again automatically and counts towards your limit until then. Please try again later.'], ['redirect_uuid' => (string) $row['redirectUUID']]);
    }

    $facts = dynamicQrServiceErrorFacts($result, 'create');

    return dynamicQrOutcome(false, $facts, ['redirect_uuid' => (string) $row['redirectUUID'], 'state' => $state], $facts['retryAfter']);
}

/**
 * 🧮 #209 L5: the plan feature and the limit, checked WITHOUT the lock,
 *    before a create spends a link-safety check. Null = it may go on (the
 *    locked check in dynamicQrReserveRow() still decides); otherwise the
 *    same refusal the locked check gives. A count that cannot be read goes
 *    on (the locked check answers it).
 *
 * @param int $ownerUserId
 * @return array|null Outcome (dynamicQrOutcome()) or null
 */
function dynamicQrLimitPreCheck(int $ownerUserId): ?array
{
    $featureRefusal = dynamicQrFeatureRefusal($ownerUserId);
    if ($featureRefusal !== null) {
        return $featureRefusal;
    }
    if (!function_exists('limitFor')) {
        return null;
    }
    $held = dynamicQrCountHeldCodes($ownerUserId);
    if ($held === null) {
        return null;
    }

    return dynamicQrLimitRefusal($held, limitFor('dynamic_codes', $ownerUserId));
}

/**
 * 🚫 The refusal for a person whose plan does not include dynamic codes, or null.
 *
 * @param int $ownerUserId
 * @return array|null Outcome (dynamicQrOutcome()) or null
 */
function dynamicQrFeatureRefusal(int $ownerUserId): ?array
{
    if (function_exists('featureEnabled') && featureEnabled('dynamic_qr', $ownerUserId)) {
        return null;
    }

    $upgrade = [];
    if (function_exists('resolveUpgradeUrl')) {
        $upgrade['upgrade_url'] = resolveUpgradeUrl();
    }
    $upgrade['feature'] = 'dynamic_qr';

    return dynamicQrOutcome(false, ['httpCode' => 402, 'errorCode' => 'FEATURE_NOT_AVAILABLE', 'message' => 'Dynamic codes are not included in your plan.'], $upgrade);
}

/**
 * 🚫 The refusal for a person who holds as many codes as their limit, or null.
 *
 * @param int $held  Codes that count (dynamicQrCountHeldCodes())
 * @param int $limit limitFor('dynamic_codes')
 * @return array|null Outcome (dynamicQrOutcome()) or null
 */
function dynamicQrLimitRefusal(int $held, int $limit): ?array
{
    $quota = evaluateDynamicCodeQuota($held, $limit);
    if ($quota['allowed'] === true) {
        return null;
    }

    $extra = ['plan_limit' => $limit];
    if (function_exists('resolveUpgradeUrl')) {
        $extra['upgrade_url'] = resolveUpgradeUrl();
    }
    if ($quota['reason'] === 'not_permitted') {
        return dynamicQrOutcome(false, ['httpCode' => 402, 'errorCode' => 'FEATURE_NOT_AVAILABLE', 'message' => 'Dynamic codes are not included in your plan.'], $extra);
    }

    return dynamicQrOutcome(false, ['httpCode' => 402, 'errorCode' => 'DYNAMIC_CODES_LIMIT_REACHED', 'message' => 'You have reached your limit of ' . $limit . ' dynamic code(s). Switched-off codes still count. Change the destination of an existing code instead, or ask us for more.'], $extra);
}

/**
 * 🗑️ #195 L1: switch off at once the codes of a member whose account
 *    deletion landed while one of their creates was with Go2My.Link (the
 *    deletion's own step, dynamicQrApplyErasureSwitchOffs(), limited to this
 *    member, a few codes and a few seconds; the cron job does the rest, as
 *    after any deletion). Never throws.
 *
 * @param int                  $ownerUserId
 * @param array<string, mixed> $options The create's options ('go2mylink' in tests)
 * @return void
 */
function dynamicQrSwitchOffAfterLateErasure(int $ownerUserId, #[\SensitiveParameter] array $options): void
{
    try {
        if (!function_exists('dynamicQrApplyErasureSwitchOffs')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
        }
        $summary = dynamicQrApplyErasureSwitchOffs(array_merge($options, [
            'userId'             => $ownerUserId,
            'batch'              => CUERCODE_ERASURE_SWITCH_OFF_AT_ONCE,
            'stopAtFirstFailure' => true,
            'timeBudget'         => CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET,
        ]));
        if (function_exists('logActivity')) {
            logActivity('dynamic_code_late_erasure', 'A dynamic code finished after its owner deleted their account was switched off (#195)', 'user', $ownerUserId, ['off' => (int) $summary['off'], 'waiting' => (int) $summary['waiting'], 'failed' => (int) $summary['failed']]);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A code made after its owner deleted their account could not be switched off at once; the cron job will', 'userID: ' . $ownerUserId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🌐 Steps 6 and 7 of a create: ask Go2My.Link to make the link of a
 *    "pending" row (go2mylinkCreateLinkSafely(): a lost answer is looked up
 *    before it is ever tried again; a definite "code taken" draws a new code,
 *    at most 3 in all), then save the outcome as the row's state, keep what
 *    the link-safety check said, and log it. Used by the create flow and by
 *    the queue job for a code that waited for its check (#185), so both make
 *    a link the same way. Never calls errorResponse()/successResponse().
 *
 * ⏳ #209: with $keepWaitingIfNotSent (the link-check queue, whose member is
 * not waiting for an answer), a create that made NOTHING on Go2My.Link for a
 * reason that may pass later (go2mylinkResultMeansTryLater(): CueRCode's own
 * pacing, Go2My.Link's 429, no connection) is NOT marked "not made": the row
 * goes back to "unlinked" (waiting), keeping its style, and state is
 * 'unlinked', so the queue tries it again on a later run.
 *
 * @param array<string, mixed> $row                  The "pending" row
 * @param string               $destination          Checked and normalised
 * @param array<string, mixed> $safety               The hook's answer (verdict kept on the row)
 * @param array<string, mixed> $go2Options
 * @param bool                 $keepWaitingIfNotSent See above
 * @return array{result: array, state: string, saved: bool}
 */
function dynamicQrCreateOnGo2MyLink(array $row, string $destination, array $safety, #[\SensitiveParameter] array $go2Options, bool $keepWaitingIfNotSent = false): array
{
    // 🌐 6. Ask Go2My.Link; a taken code is replaced (at most 3 codes in all).
    $shortCode = (string) $row['shortCode'];
    $result    = [];
    for ($attempt = 1; $attempt <= CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS; $attempt++) {
        $result = go2mylinkCreateLinkSafely([
            'redirectID'     => (int) $row['redirectID'],
            'redirectUUID'   => (string) $row['redirectUUID'],
            'destinationUrl' => $destination,
            'shortCode'      => $shortCode,
        ], $go2Options);

        // 🎲 Only a DEFINITE "code taken" draws a new code: one whose outcome
        //    is not known may still become live under the code already sent.
        if ($result['ok'] === true || $result['reason'] !== 'code_taken' || $result['outcomeUnknown'] === true || $attempt === CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS) {
            break;
        }

        // 🎲 Taken on Go2My.Link: store a NEW code first, then ask again.
        $newCode = dynamicQrReplaceShortCode((int) $row['redirectID']);
        if ($newCode === '') {
            break;
        }
        $shortCode = $newCode;
    }

    // ⏳ #209: nothing was made and trying later may work: back to waiting.
    if ($keepWaitingIfNotSent && go2mylinkResultMeansTryLater($result)) {
        $back = false;
        try {
            $backStmt = dbQuery("UPDATE `tblQRRedirects` /* any kind of link */ SET `syncState` = 'unlinked', `lastSyncError` = ? WHERE `redirectID` = ? AND `syncState` = 'pending'", 'si', [substr((string) $result['reason'], 0, 64), (int) $row['redirectID']]);
            $back = ($backStmt->affected_rows === 1);
            $backStmt->close();
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'A waiting dynamic code could not be put back to wait after the link service was busy', 'redirectID: ' . (int) $row['redirectID'] . ' | ' . get_class($e));
            }
        }
        if ($back) {
            return ['result' => $result, 'state' => 'unlinked', 'saved' => true];
        }
    }

    // 📝 7. The outcome becomes the row's state.
    $sentCode = $shortCode;
    $state    = go2mylinkSyncStateFor($result);
    $reason = '';
    if ($result['ok'] !== true) {
        $reason = (string) $result['reason'];
    } else {
        $confirmedCode = (string) $result['data']['shortCode'];
        if ($confirmedCode !== $shortCode && function_exists('logError')) {
            // Go2My.Link chose its own code: its "CueRCode chooses the code"
            // setting is off (G2), so a lost answer could not be found again.
            logError('warning', 'Go2My.Link did not keep the short code CueRCode chose', 'redirectID: ' . (int) $row['redirectID']);
        }
        $shortCode = $confirmedCode;
    }

    $saved = dynamicQrSaveCreateState((int) $row['redirectID'], $state, $reason, $shortCode);

    // 🧩 Round-seven review, Info 6 (#182): Go2My.Link chose its OWN code
    //    (its "CueRCode chooses the code" setting is off) and that code is
    //    already another row's here, so the save above failed. Left
    //    "pending" with our code, the tidy step would find no link under it
    //    and mark it "failed" (no longer counted) while a live link exists.
    //    It is held for an admin instead, still counted, never printed.
    if ($result['ok'] === true && !$saved && $shortCode !== $sentCode) {
        $heldWord = 'no';
        if (dynamicQrSaveCreateState((int) $row['redirectID'], 'unconfirmed', 'code_not_kept', $sentCode)) {
            $heldWord = 'yes';
        }
        if (function_exists('logError')) {
            logError('error', 'Go2My.Link made a link under a code CueRCode already uses for another row: held for an admin', 'redirectID: ' . (int) $row['redirectID'] . ' | held: ' . $heldWord);
        }
    }

    // 🛡️ What the link-safety check said, kept on the row (upgrade 0008).
    //    #203 I3: only while the code still has this destination.
    dynamicQrNoteSafety((int) $row['redirectID'], $safety['verdict'], $destination);

    if (function_exists('logActivity')) {
        logActivity(
            'dynamic_code_created',
            'Dynamic code ' . (string) $row['redirectUUID'] . ': ' . $state,
            'redirect',
            (int) $row['redirectID'],
            ['uuid' => (string) $row['redirectUUID'], 'state' => $state, 'reason' => $reason, 'stateSaved' => $saved, 'safety' => $safety['verdict'], 'safetyReason' => $safety['reason']]
        );
    }

    return ['result' => $result, 'state' => $state, 'saved' => $saved];
}

/**
 * 🧮 Step 5 of the create, called ONLY while the per-person lock is held:
 *    the feature, the limit, the count, and the new "pending" row.
 *    #185: a code that must WAIT for its link-safety check is saved as
 *    "unlinked" instead (nothing on Go2My.Link: it cannot be reached,
 *    printed or changed, and it counts towards the limit), in ONE
 *    transaction with its place in the queue, so it can never be left
 *    waiting for a check nobody will make.
 *
 *    #193 L2: when the check could not be made ($deferredReason), whether
 *    a TRUSTED member's code goes live first is decided here, under the
 *    lock, and its check is queued (as already live) in the same
 *    transaction as the row - so the "live and waiting" count every later
 *    request reads already includes it.
 *
 *    Decision 0067 (#203): a code that goes live first is counted against
 *    its owner's daily numbers (linkTrustTakeLiveFirstPlace()), in the same
 *    transaction as the row and its place in the queue, so a row that is not
 *    saved is never counted (#203 round-eighteen check, Low 2 b).
 *
 * @param int         $ownerUserId
 * @param string      $destination    Already checked and normalised
 * @param string|null $deferredReason Why the check could not be made now (#185); null = it was checked
 * @param string|null $styleText      The checked style to keep with the row (decision 0054); null = the plain style
 * @return array Outcome; row = the new row on success ("unlinked" = it waits for its check);
 *               plus liveFirstPlace (the counted place, or null) and waitReason ('' or why it waits)
 */
function dynamicQrReserveRow(int $ownerUserId, string $destination, ?string $deferredReason = null, ?string $styleText = null): array
{
    // 👤 Round-eleven review, Medium 1 (#190): the account is read AGAIN
    //    under the lock. The first check (step 1) ran before this request
    //    waited for the lock, and the account may have been deleted,
    //    suspended or lost its confirmed email meanwhile - then nothing is made.
    if (!dynamicQrOwnerMayActNow($ownerUserId)) {
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'Dynamic codes need an active account with a confirmed email address. No dynamic code was made.']);
    }

    $featureRefusal = dynamicQrFeatureRefusal($ownerUserId);
    if ($featureRefusal !== null) {
        return $featureRefusal;
    }

    $limit = 0;
    if (function_exists('limitFor')) {
        $limit = limitFor('dynamic_codes', $ownerUserId);
    }

    $held = dynamicQrCountHeldCodes($ownerUserId);
    if ($held === null) {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The dynamic-code service is temporarily unavailable. Please try again later.']);
    }

    $limitRefusal = dynamicQrLimitRefusal($held, $limit);
    if ($limitRefusal !== null) {
        return $limitRefusal;
    }

    // 🚦 #193 L2: wait, or (a trusted member within their "live and
    //    waiting" limit) go live first. Decision 0061: also when it is only
    //    their OWN daily allowance that is used up. Decision 0067 (#203):
    //    each one that goes live first is COUNTED below, under the lock and
    //    only once the code is allowed (so a refusal above counts nothing) -
    //    against their own daily checks while they last, then against the
    //    extra go-live-first links a day; past both it waits.
    //    #203 round-eighteen check, Low 2 (b): the count is made INSIDE the
    //    transaction that saves the row and its place in the queue, so the
    //    three are kept together or not at all. A database problem that stops
    //    the row being saved undoes the count with it (before, it needed a
    //    separate "give back" that the same problem usually stopped too, so
    //    the place was lost). Once they are saved the place stays counted,
    //    even when the row cannot be read back: its live check is queued and
    //    will be made from the shared checks, which is what the count pays for.
    $waitForCheck = false;
    $liveFirst    = false;
    $place        = null;
    $queued       = ($deferredReason !== null);

    $outcome = dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'CREATE_FAILED', 'message' => 'The dynamic code could not be made. Please try again.']);

    // 💾 The row, "pending", with a short code CueRCode chose (L1). A clash
    //    with another row's code or UUID (vanishingly rare) draws again.
    //    (#185: "unlinked" and queued, in one transaction, when it waits.)
    //    Decision 0054: the chosen style is saved with it (upgrade 0015; before
    //    it, later pictures use the plain style).
    if ($styleText !== null) {
        if (!function_exists('dynamicQrUpgrade0015Ready')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
        }
        if (!dynamicQrUpgrade0015Ready()) {
            $styleText = null;
        }
    }
    // 🏷️ #210 P4: the row says which copy made it and keeps the short-link
    //    address it is printed with (upgrade 0042; before it, live inserts
    //    exactly as before and createDynamicRedirectForOwner() has already
    //    refused on any other copy).
    $copyTag     = siteCopyRowTag('tblQRRedirects');
    if ($copyTag['refusal'] !== '') {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => $copyTag['refusal']]);
    }
    $baseColumn  = '';
    $baseMark    = '';
    $baseTypes   = '';
    $baseParams  = [];
    if ($copyTag['column'] !== '') {
        $storedBase = dynamicQrConfiguredShortLinkBase();
        if ($storedBase === '') {
            $storedBase = null;
        }
        $baseColumn = '`shortLinkBase`, ';
        $baseMark   = '?, ';
        $baseTypes  = 's';
        $baseParams = [$storedBase];
    }
    // 🔐 Decision 0113: with encryption on, the style (frame wording and any
    //    uploaded logo) is stored encrypted. Asked before any transaction.
    $styleWrite = null;
    if ($styleText !== null) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
        $styleWrite = contentStorePrepareWrite();
        if ($styleWrite['mode'] === 'none') {
            return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes cannot be made just now, because their settings could not be stored safely. No dynamic code was made. Please try again later.']);
        }
    }
    // 🔐 Decision 0132: the same for its address.
    if (linkAddressMode() === 'none') {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes cannot be made just now, because their address could not be stored safely. No dynamic code was made. Please try again later.']);
    }
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $storedAddress = '';
        $uuid      = dynamicQrNewUuid();
        $shortCode = go2mylinkGenerateShortCode();

        try {
            if ($queued) {
                getDB()->begin_transaction();
                // 🎟️ Decision 0067: counted in this transaction (see above).
                $place        = linkTrustTakeLiveFirstPlace($ownerUserId);
                $liveFirst    = ($place['ok'] === true);
                $waitForCheck = !$liveFirst;
            }

            // 📌 The state word is one of this fixed pair (never from outside).
            $state = 'pending';
            if ($waitForCheck) {
                $state = 'unlinked';
            }

            $storedAddress = linkAddressStore($destination, 'link', null, $ownerUserId);
            if ($styleText !== null) {
                $storedStyle = $styleText;
                if ($styleWrite['mode'] === 'sealed') {
                    $storedStyle = contentStoreSealStyle($styleText, $uuid, $styleWrite['name'], $styleWrite['key']);
                }
                $insert = dbQuery(
                    "INSERT INTO `tblQRRedirects` /* an editable link */ (" . $copyTag['column'] . $baseColumn . "`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`) "
                    . "VALUES (" . $copyTag['mark'] . $baseMark . "?, ?, '" . $state . "', ?, ?, 1, ?)",
                    $copyTag['types'] . $baseTypes . 'ssiss',
                    array_merge($copyTag['params'], $baseParams, [$uuid, $shortCode, $ownerUserId, $storedAddress, $storedStyle])
                );
            } else {
                $insert = dbQuery(
                    "INSERT INTO `tblQRRedirects` /* an editable link */ (" . $copyTag['column'] . $baseColumn . "`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`) "
                    . "VALUES (" . $copyTag['mark'] . $baseMark . "?, ?, '" . $state . "', ?, ?, 1)",
                    $copyTag['types'] . $baseTypes . 'ssis',
                    array_merge($copyTag['params'], $baseParams, [$uuid, $shortCode, $ownerUserId, $storedAddress])
                );
            }
            $newId = (int) $insert->insert_id;
            $insert->close();
            linkAddressBelongsTo($storedAddress, $newId);
            if ($queued) {
                // ⏳ Waiting (not live), or #193 L2: a trusted member's code
                //    that goes live first, counted at once as live and waiting.
                linkCheckEnqueue($newId, $destination, 'create', null, $liveFirst, $ownerUserId);
                getDB()->commit();
            }
        } catch (\Throwable $e) {
            if ($queued) {
                try {
                    getDB()->rollback();
                } catch (\Throwable $rollbackError) {
                    // 📌 Nothing was committed; the connection ends the transaction anyway.
                }
                // ↩️ Low 2 (b): the go-live-first count was undone with the
                //    row, so nothing counted is reported (a clash counts again
                //    on the next try).
                $place        = null;
                $liveFirst    = false;
                $waitForCheck = false;
            }
            // 🧹 The address stored for the row that was not written.
            linkAddressEmptyStored($storedAddress);
            if (dynamicQrIsDuplicateKey($e)) {
                continue;
            }
            throw $e;
        }

        $row = fetchRedirectRowById($newId);
        if ($row !== null) {
            $outcome = dynamicQrOutcome(true, ['httpCode' => 200, 'errorCode' => '', 'message' => ''], [], 0, $row);
        }
        break;
    }

    // 📌 For the caller (never sent to anybody): the counted place, and why
    //    the code waits when its owner's go-live-first places are used up.
    $outcome['liveFirstPlace'] = $place;
    $outcome['waitReason']     = '';
    if ($place !== null && $place['ok'] !== true) {
        $outcome['waitReason'] = (string) $place['reason'];
    }

    return $outcome;
}

/**
 * 🎲 Store a NEW short code on a "pending" row whose code Go2My.Link said was
 *    taken (stored before it is sent, as lead choice L1 needs).
 *
 * @param int $redirectId
 * @return string The new code, or '' when none could be stored
 */
function dynamicQrReplaceShortCode(int $redirectId): string
{
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $newCode = go2mylinkGenerateShortCode();
        try {
            $stmt = dbQuery(
                "UPDATE `tblQRRedirects` /* any kind of link */ SET `shortCode` = ?, `lastSyncError` = 'code_taken' WHERE `redirectID` = ? AND `syncState` = 'pending'",
                'si',
                [$newCode, $redirectId]
            );
            $changed = ($stmt->affected_rows === 1);
            $stmt->close();
        } catch (\Throwable $e) {
            if (dynamicQrIsDuplicateKey($e)) {
                continue;
            }
            return '';
        }
        if ($changed) {
            return $newCode;
        }
        return '';
    }

    return '';
}

// ==============================================================================
// ✏️ dynamicQrChangeForOwner() - change, switch off, switch on
// ==============================================================================

/**
 * ✏️ Change one code for its owner: a new destination and/or switching it
 *    off or on (lead choice L2). In this order (a source test checks it):
 *
 *   1. the code exists AND belongs to the caller - otherwise 404 NOT_FOUND,
 *      before anything in the request is read;
 *   2. the account is active with a confirmed email (403 EMAIL_NOT_CONFIRMED);
 *   3. the master switch is on (503 DYNAMIC_QR_UNAVAILABLE);
 *   4. UNDER THE PER-PERSON LOCK: the code is read again, the change is
 *      planned (dynamicQrPlanChange(): suspended 409, not ready 409, bad
 *      fields 400), the link-safety hook runs on a destination about to go
 *      live, Go2My.Link is changed FIRST (and confirmed, by its answer or by
 *      looking the link up), and only then is the row here changed.
 *
 * @param int                  $callerUserId Resolved from the sign-in
 * @param string               $uuid         The code's redirectUUID
 * @param array<string, mixed> $body         destination_url and/or active
 * @param array<string, mixed> $options      'go2mylink' (tests)
 * @return array Outcome; row = the code after the change
 */
function dynamicQrChangeForOwner(int $callerUserId, string $uuid, array $body, #[\SensitiveParameter] array $options = []): array
{
    if (!isValidRedirectUuid($uuid)) {
        return dynamicQrOutcome(false, ['httpCode' => 400, 'errorCode' => 'INVALID_UUID', 'message' => 'Invalid redirect identifier format.']);
    }

    // 🔐 1. Ownership FIRST. Not yours, or unknown: the same 404.
    $row = fetchRedirectRowByUuid($uuid);
    if ($row === null || !redirectIsWritableBy(dynamicQrOwnerOf($row), null, $callerUserId)) {
        return dynamicQrOutcome(false, ['httpCode' => 404, 'errorCode' => 'NOT_FOUND', 'message' => 'QR code not found.']);
    }

    // 🏷️ #210 P4: only the copy of the site that made a code changes it.
    $foreign = dynamicQrForeignCopyFacts($row);
    if ($foreign !== null) {
        return dynamicQrOutcome(false, $foreign);
    }

    // ⏱️ #210 P5: on a test copy whose own timed jobs are not running, a
    //    code may still be switched off, but nothing else (a new destination
    //    or a switch-on could never be taken down there). Live: never refused.
    if (!dynamicQrChangeIsOnlySwitchOff($body)) {
        $jobsRefusal = siteCopyJobsRunningRefusal();
        if ($jobsRefusal !== '') {
            return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => $jobsRefusal]);
        }
    }

    // 👤 2. Active account, confirmed email.
    if (!dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount($callerUserId))) {
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'Changing dynamic codes needs an active account with a confirmed email address.']);
    }

    // 🚦 3. Switched on.
    if (!dynamicQrMasterSwitchOn()) {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes cannot be changed just now. Please try again later.']);
    }

    // 🔒 4. Everything else under the lock.
    if (!acquireDynamicCodeLimitLock($callerUserId)) {
        return dynamicQrOutcome(false, ['httpCode' => 429, 'errorCode' => 'DYNAMIC_LOCK_BUSY', 'message' => 'Another request for your account is being dealt with. Please try again in a moment.'], [], CUERCODE_DYNAMIC_LOCK_RETRY_AFTER_SECONDS);
    }

    $outcome = null;
    try {
        $outcome = dynamicQrApplyChange($callerUserId, (int) $row['redirectID'], $body, dynamicQrGo2Options($options), $options);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code change failed', 'redirectID: ' . (int) $row['redirectID'] . ' | ' . get_class($e));
        }
        $outcome = dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'UPDATE_FAILED', 'message' => 'The dynamic code could not be changed. Please try again.']);
    } finally {
        releaseDynamicCodeLimitLock($callerUserId);
    }

    return $outcome;
}

/**
 * 🔌 #210 P5: is this change nothing but switching the code off? PURE.
 *
 * @param array<string, mixed> $body The change asked for
 * @return bool
 */
function dynamicQrChangeIsOnlySwitchOff(array $body): bool
{
    return array_keys($body) === ['active'] && $body['active'] === false;
}

/**
 * 👤 The owner of a row as a number (null when it has none).
 *
 * @param array<string, mixed> $row
 * @return int|null
 */
function dynamicQrOwnerOf(array $row): ?int
{
    if (!isset($row['ownerUserID'])) {
        return null;
    }

    return (int) $row['ownerUserID'];
}

/**
 * 🚫 #193 L2: a trusted member's new code queued to go live first was not
 *    made at all on Go2My.Link, so its waiting check is closed (nothing
 *    went live). Never throws.
 *
 *    #203 round-eighteen check, Low 2 (c): says whether a waiting check was
 *    really closed, so the go-live-first place counted for it is given back
 *    only then (one still waiting, or already made, is paid for by it).
 *
 * @param int $redirectId
 * @return bool True when a waiting check was closed; false when none was
 *              waiting (already checked) or it could not be closed
 */
function dynamicQrCancelLiveFirstCheck(int $redirectId): bool
{
    try {
        $stmt = dbQuery(
            "UPDATE `tblLinkCheckQueue` SET `status` = 'cancelled', `decidedAt` = UTC_TIMESTAMP(), `lastReason` = 'not_made' WHERE `redirectID` = ? AND `status` = 'waiting' AND `occasion` = 'create'",
            'i',
            [$redirectId]
        );
        $closed = ((int) $stmt->affected_rows > 0);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'The waiting check of a code that was not made could not be closed (it is checked anyway, and its go-live-first place stays counted)', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return false;
    }

    return $closed;
}

/**
 * ⏱️ Seconds until the next midnight in UTC (a Retry-After for the daily
 *    limits, which reset then). PURE given the clock.
 *
 * @param int|null $now Unix time (tests); null = now
 * @return int 1 to 86400
 */
function dynamicQrSecondsToUtcMidnight(?int $now = null): int
{
    if ($now === null) {
        $now = time();
    }

    return 86400 - ($now % 86400);
}

/**
 * 🔁 Replace this code's changes still waiting for their check (and not
 *    live) by the direct change just made (#193 M1; linkCheckSupersedeWaitingQuietly()
 *    in fn_link_checks.php, loaded here at call time). Never throws.
 *
 * @param int $redirectId
 * @return int How many were replaced
 */
function dynamicQrReplaceWaitingChanges(int $redirectId): int
{
    if (!function_exists('linkCheckSupersedeWaitingQuietly')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }

    return linkCheckSupersedeWaitingQuietly($redirectId);
}

/**
 * ✏️ Step 4 of a change, called ONLY while the per-person lock is held.
 *
 * @param int                  $callerUserId
 * @param int                  $redirectId
 * @param array<string, mixed> $body
 * @param array<string, mixed> $go2Options
 * @param array<string, mixed> $options    The flow's options ('linkSafety' for tests)
 * @return array Outcome
 */
function dynamicQrApplyChange(int $callerUserId, int $redirectId, array $body, #[\SensitiveParameter] array $go2Options, #[\SensitiveParameter] array $options = []): array
{
    // 🔁 Read again under the lock (it may have been suspended meanwhile).
    $row = fetchRedirectRowById($redirectId);
    if ($row === null || dynamicQrOwnerOf($row) !== $callerUserId) {
        return dynamicQrOutcome(false, ['httpCode' => 404, 'errorCode' => 'NOT_FOUND', 'message' => 'QR code not found.']);
    }

    // 👤 Round-eleven review, Medium 1 (#190): the account, and the code's
    //    own deletion record, read AGAIN under the lock. A change that passed
    //    the first check and then waited for the lock while the account was
    //    deleted (or suspended, or lost its confirmed email) is refused, and
    //    so is a waiting change the queue job is applying for such an owner.
    if (!dynamicQrOwnerMayActNow($callerUserId) || dynamicQrErasureStateOf($redirectId) !== 'none') {
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'Changing dynamic codes needs an active account with a confirmed email address. Nothing was changed.']);
    }

    $siteUrl = '';
    if (function_exists('getConfig')) {
        $siteUrl = (string) getConfig('site_url', '');
    }
    $shortCode = '';
    if (isset($row['shortCode']) && is_string($row['shortCode'])) {
        $shortCode = $row['shortCode'];
    }

    $plan = dynamicQrPlanChange($row, $body, [
        'allowHttp'      => dynamicQrAllowHttp(),
        'offPageUrl'     => dynamicQrUnavailablePageUrl($siteUrl, $shortCode),
        'shortLinkHosts' => dynamicQrRefusedDestinationHosts(),
        // 🧭 Round-nine review, Low 1: out of step, so always sent.
        'forceRemote'    => dynamicQrRowIsOutOfStep($row),
    ]);
    if ($plan['ok'] !== true) {
        return dynamicQrOutcome(false, $plan);
    }
    // 🔁 Round-twelve review, Medium 1 (#193): a direct change made now
    //    replaces any older change of this code still waiting for its check
    //    (never applied over it later). The queue job applying that waiting
    //    change is the one exception ('queuedApply').
    $replacesWaiting = (!isset($options['queuedApply']) || $options['queuedApply'] !== true);

    if ($plan['nothing'] === true) {
        // 🎯 The member asked for the destination the code already has: an
        //    older waiting change to another address is no longer wanted.
        $note = '';
        if ($replacesWaiting && array_key_exists('destination_url', $body) && dynamicQrReplaceWaitingChanges($redirectId) > 0) {
            $note = ' ' . CUERCODE_DYNAMIC_REPLACED_WAITING_NOTE;
        }
        return dynamicQrOutcome(true, ['httpCode' => 200, 'errorCode' => '', 'message' => 'Nothing was different, so nothing was changed.' . $note], [], 0, $row);
    }

    // 🚫 #183 Low 1: a new destination may not be the website of one of
    //    this owner's suspended codes.
    if ($plan['destinationChanged'] === true) {
        $suspendedWebsite = dynamicQrSuspendedWebsiteRefusal(dynamicQrOwnerHasSuspendedSameWebsite($callerUserId, (string) $plan['newDestination']));
        if ($suspendedWebsite !== null) {
            return dynamicQrOutcome(false, $suspendedWebsite);
        }
    }
    // 🚫 #225 M1: nor may a new destination, or one that goes live again (an
    //    undo, a switch-on, a change that waited for its check), be the very
    //    address of anybody's suspended code.
    $wantedAddress = (string) $plan['checkDestination'];
    if ($plan['destinationChanged'] === true) {
        $wantedAddress = (string) $plan['newDestination'];
    }
    if ($wantedAddress !== '') {
        $suspendedAddress = dynamicQrSuspendedAddressRefusal($wantedAddress);
        if ($suspendedAddress !== null) {
            return dynamicQrOutcome(false, $suspendedAddress);
        }
    }

    // ↩️ Decision 0059 (#193): a code in a cooling-off cannot be changed (it
    //    can still be switched off), and an undo - back to an address used
    //    in the last 24 hours, or switched on again soon after being
    //    switched off - is allowed once a day. Only a member's own change
    //    is limited: the queue job applying a change that already waited was
    //    counted when it was asked for.
    $undo = false;
    if ($replacesWaiting) {
        if (!function_exists('dynamicQrChangeLimitCheck')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
        }
        $limits = dynamicQrChangeLimitCheck($row, $plan);
        if ($limits['ok'] !== true) {
            return dynamicQrOutcome(false, $limits, [], (int) $limits['retryAfter']);
        }
        $undo = ($limits['undo'] === true);
    }

    // ✏️ #193 M2, decision 0059: each code may be changed only so many
    //    times a day (a new address or a switch-on; a Global Admin setting),
    //    counted BEFORE the check, so changing it back and forth cannot use
    //    up the day's checks. Switching off is never limited.
    $switchesOn = ($plan['activeChanged'] === true && $plan['newActive'] === true);
    $countedDay = '';
    if (($plan['destinationChanged'] === true || $switchesOn) && $replacesWaiting) {
        if (!function_exists('linkCheckCountCodeChange')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        $counted = linkCheckCountCodeChange($redirectId, null, $countedDay);
        if ($counted === 'limit') {
            $perDay = (int) linkCheckSettings()['changesPerDay'];
            return dynamicQrOutcome(false, ['httpCode' => 429, 'errorCode' => 'DAILY_CHANGES_LIMIT_REACHED', 'message' => 'This code has been changed ' . $perDay . ' time(s) today (a new destination, or switching it on), the most allowed in one day. You can change it again after midnight (UTC). Nothing was changed; switching the code off still works.'], [], dynamicQrSecondsToUtcMidnight());
        }
        if ($counted !== 'ok') {
            return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The change could not be counted just now, so it was not made. Please try again later.']);
        }
    }

    // ↩️ #196 L2: a change counted above but NOT made (refused by the
    //    safety check, the link service refused it, a database problem, an
    //    exception) is given back, so failed changes do not use up the
    //    code's changes for the day. One that went to the link service, or
    //    may have (its answer was lost), or that waits for its check, stays
    //    counted.
    //    Decision 0067 (#203): the same for the go-live-first place counted
    //    for a trusted member's unchecked destination ($place).
    $progress = ['made' => false, 'remoteMaybeChanged' => false];
    $place    = null;
    try {
        // 🛡️ The link-safety hook, on the destination about to go live (#168).
        //    The queue job applying a destination that has just passed its
        //    check gives that answer instead ('checkedSafety', #185).
        $safety    = null;
        $liveFirst = false;
        if ($plan['checkDestination'] !== '') {
            if (isset($options['checkedSafety']) && is_array($options['checkedSafety'])) {
                $safety = $options['checkedSafety'];
            } else {
                $safety = dynamicQrCheckDestinationSafety($plan['checkDestination'], 'change', dynamicQrSafetyOptions($options, $callerUserId, $redirectId));
            }
            if (isset($safety['deferred']) && $safety['deferred'] === true) {
                // ⏳ #185, decisions 0052 and 0053: it cannot be checked now. A
                //    trusted member's destination that this change makes LIVE
                //    goes live first and is checked later (decision 0061: also
                //    past their own daily allowance, within their live-and-
                //    waiting limit, read under this lock; decision 0067:
                //    counted against their own daily checks, then against
                //    today's extra go-live-first links); anything else
                //    waits, and the code keeps its checked destination meanwhile.
                if (!function_exists('linkTrustTakeLiveFirstPlace')) {
                    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
                }
                $makesLive  = ($plan['remoteTarget'] !== null && $plan['remoteTarget'] === $plan['checkDestination']);
                $waitReason = (string) $safety['reason'];
                if ($makesLive) {
                    $place = linkTrustTakeLiveFirstPlace($callerUserId);
                    if ($place['ok'] !== true && $place['reason'] !== '') {
                        $waitReason = (string) $place['reason'];
                    }
                }
                if (!$makesLive || $place['ok'] !== true) {
                    $waits = dynamicQrQueueChangeForCheck($callerUserId, $redirectId, $plan, $body, $waitReason, $go2Options, $options, $undo);
                    // ⏳ Accepted to wait: it stays counted (decision 0059).
                    $progress['made'] = ($waits['ok'] === true);
                    return $waits;
                }
                $liveFirst = true;
            } elseif ($safety['allowed'] !== true) {
                return dynamicQrOutcome(false, ['httpCode' => $safety['httpCode'], 'errorCode' => $safety['errorCode'], 'message' => $safety['message'] . ' Nothing was changed.']);
            }
        }

        // 🔐 Decision 0132: is there somewhere safe to keep the new address?
        //    Asked BEFORE Go2My.Link is told, so the two cannot come apart.
        if ($plan['destinationChanged'] === true && linkAddressMode() === 'none') {
            return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The new address could not be stored safely just now. Nothing was changed. Please try again later.']);
        }

        // 🌐 Go2My.Link FIRST, and only a confirmed change counts.
        $remoteChanged = false;
        $target        = '';
        if ($plan['remoteTarget'] !== null) {
            $settings = go2mylinkSettingsFromOptions($go2Options);
            if ($settings['problem'] !== '') {
                return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE]);
            }

            $target    = (string) $plan['remoteTarget'];
            $result    = go2mylinkUpdateDestination($shortCode, $target, $go2Options);
            $confirmed = ($result['ok'] === true && $result['data']['destinationUrl'] === $target);

            if (!$confirmed && ($result['ok'] === true || $result['outcomeUnknown'] === true)) {
                // 🤷 The answer was lost or odd: look the link up to see where it points.
                $lookup = go2mylinkLookupLink($shortCode, $go2Options);
                if ($lookup['ok'] === true && $lookup['data']['destinationUrl'] === $target) {
                    $confirmed = true;
                } elseif ($result['ok'] === true) {
                    $result = go2mylinkFailure('bad_reply', true);
                }
            }

            if (!$confirmed) {
                if ($result['outcomeUnknown'] === true) {
                    // 🤷 #196 L2: it MAY be live, so it stays counted.
                    $progress['remoteMaybeChanged'] = true;
                    // 📝 Round-seven review, Low 4 (#182): the answer and the
                    //    look-up were both lost, so this address MAY now be live
                    //    on Go2My.Link. It is kept in the activity log (the row
                    //    keeps what CueRCode knows), and the daily comparison
                    //    with Go2My.Link (WP4g) shows any difference. Round-nine
                    //    review, Low 1: the row is marked out of step, so the next
                    //    change is always sent and the daily re-check checks it.
                    dynamicQrNoteSyncError($redirectId, CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED);
                    dynamicQrLogChangeTarget('dynamic_code_change_unconfirmed', $row, $target, (string) $result['reason']);
                } elseif (!dynamicQrRowIsOutOfStep($row)) {
                    // 🧭 A definite refusal never clears an out-of-step mark.
                    dynamicQrNoteSyncError($redirectId, (string) $result['reason']);
                }
                $facts = dynamicQrServiceErrorFacts($result, 'change');
                return dynamicQrOutcome(false, $facts, [], $facts['retryAfter']);
            }
            $remoteChanged = true;
            $progress['remoteMaybeChanged'] = true;
        }

        // 💾 Then the row here (previousDestinationURL before destinationURL:
        //    MySQL and MariaDB apply SET left to right).
        $setClauses = [];
        $types      = '';
        $values     = [];
        if ($plan['destinationChanged'] === true) {
            try {
                $newStored = linkAddressStore((string) $plan['newDestination'], 'link', $redirectId, dynamicQrOwnerOf($row));
            } catch (ContentStoreException $e) {
                if (!$remoteChanged) {
                    throw $e;
                }
                return dynamicQrMarkOutOfStep($row, $target);
            }
            $setClauses[] = '`previousDestinationURL` = `destinationURL`';
            $setClauses[] = '`destinationURL` = ?';
            $types       .= 's';
            $values[]     = $newStored;
            $setClauses[] = '`destinationUpdatedAt` = NOW()';
            $setClauses[] = '`updatedByUserID` = ?';
            $types       .= 'i';
            $values[]     = $callerUserId;
        }
        if ($plan['activeChanged'] === true) {
            // 🗓️ #237: the date goes first (SET runs left to right).
            $switchDate = rtrim(recordSwitchDateSql('tblQRRedirects', $plan['newActive'] === true), ', ');
            if ($switchDate !== '') {
                $setClauses[] = $switchDate;
            }
            $setClauses[] = '`isActive` = ?';
            $types       .= 'i';
            $disabledReason = 'owner';
            if ($plan['newActive'] === true) {
                $values[]       = 1;
                $disabledReason = null;
            } else {
                $values[] = 0;
            }
            $setClauses[] = '`disabledReason` = ?';
            $types       .= 's';
            $values[]     = $disabledReason;
        }
        $setClauses[] = '`lastSyncError` = NULL';
        $setClauses[] = '`updatedAt` = NOW()';

        $types   .= 'ii';
        $values[] = $redirectId;
        $values[] = $callerUserId;

        try {
            $stmt = dbQuery(
                'UPDATE `tblQRRedirects` /* any kind of link */ SET ' . implode(', ', $setClauses)
                . " WHERE `redirectID` = ? AND `ownerUserID` = ? AND `syncState` = 'active' AND `suspendedAt` IS NULL"
                . " AND (`disabledReason` IS NULL OR `disabledReason` = 'owner')",
                $types,
                $values
            );
            $changedRows = (int) $stmt->affected_rows;
            $stmt->close();
        } catch (\Throwable $e) {
            if (!$remoteChanged) {
                throw $e;
            }
            // 🧭 Round-seven review, Low 4: Go2My.Link HAS the change, this
            //    database refused it. Marked, never reported as done.
            if (function_exists('logError')) {
                logError('error', 'Dynamic code change confirmed by Go2My.Link but not saved here', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
            }
            return dynamicQrMarkOutOfStep($row, $target);
        }

        // 🧹 The address before last, or the new one when nothing was saved.
        linkAddressForgetUnusedQuietly($redirectId);

        $fresh = fetchRedirectRowById($redirectId);
        if ($fresh === null) {
            if ($remoteChanged) {
                return dynamicQrMarkOutOfStep($row, $target);
            }
            return dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'UPDATE_FAILED', 'message' => 'The dynamic code could not be changed. Please try again.']);
        }

        // 🚫 Rule 12: suspended while this change was on its way to Go2My.Link.
        //    The owner's change may have landed AFTER the takedown, so the
        //    takedown is sent again now - this request still holds the owner's
        //    lock, so nothing else can change the link meanwhile.
        if ($changedRows !== 1) {
            if (dynamicQrRowIsSuspended($fresh)) {
                if ($plan['remoteTarget'] !== null) {
                    dynamicQrTakedownAfterOwnerRace($redirectId, $go2Options);
                }
                return dynamicQrOutcome(false, ['httpCode' => 409, 'errorCode' => 'REDIRECT_SUSPENDED', 'message' => 'This dynamic code has been suspended and cannot be changed. Contact support if you believe this is a mistake.']);
            }
            if ($remoteChanged) {
                // 🧭 Round-seven review, Low 4: the row changed under us (not a
                //    suspension) after Go2My.Link took the change. Marked as out
                //    of step, never reported as "updated".
                return dynamicQrMarkOutOfStep($row, $target);
            }
            return dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'UPDATE_FAILED', 'message' => 'The dynamic code could not be changed. Please try again.']);
        }

        // 🛡️ What the link-safety check said about the destination now live
        //    (every new destination is checked, also one saved while the code
        //    is switched off). #203 I3: noted for the address it was about.
        if ($safety !== null) {
            dynamicQrNoteSafety($redirectId, $safety['verdict'], (string) $plan['checkDestination']);
        }

        // 🔁 Round-twelve review, Medium 1 (#193): this change is made, so an
        //    older change of this code still waiting for its check is replaced
        //    (including when this one only switched the code off).
        $checkNote = '';
        if ($replacesWaiting && dynamicQrReplaceWaitingChanges($redirectId) > 0) {
            $checkNote = ' ' . CUERCODE_DYNAMIC_REPLACED_WAITING_NOTE;
        }

        // ↩️ Decision 0059: the member's change goes into the code's history
        //    (an undo may start a cooling-off, which the member is told about).
        if ($replacesWaiting) {
            $coolingNote = dynamicQrRecordMemberChange($row, $plan, $undo);
            if ($coolingNote !== '') {
                $checkNote .= ' ' . $coolingNote;
            }
        }

        // 🤝 #185: a trusted member's destination went live before its check:
        //    the check waits in the queue.
        if ($liveFirst) {
            $occasion = 'switch_on';
            if ($plan['destinationChanged'] === true) {
                $occasion = 'change';
            }
            linkCheckEnqueueQuietly($redirectId, (string) $plan['checkDestination'], $occasion, null, true, $callerUserId);
            $checkNote .= linkTrustLiveFirstNote((array) $place, linkCheckSettings());
        }

        // 📝 The change, with the old and new values (design section 1.4).
        if (function_exists('logActivity')) {
            $previousDestination = null;
            $newDestination      = null;
            if ($plan['destinationChanged'] === true) {
                // 🔐 Decision 0132: references to encrypted copies.
                $previousDestination = linkAddressStoreQuietly((string) $row['destinationURL'], 'log', $redirectId, dynamicQrOwnerOf($row));
                $newDestination      = linkAddressStoreQuietly((string) $plan['newDestination'], 'log', $redirectId, dynamicQrOwnerOf($row));
            }
            logActivity(
                'redirect_destination_changed',
                'Changed dynamic code ' . (string) $row['redirectUUID'],
                'redirect',
                $redirectId,
                [
                    'uuid'                => (string) $row['redirectUUID'],
                    'destinationChanged'  => $plan['destinationChanged'],
                    'activeChanged'       => $plan['activeChanged'],
                    'previousDestination' => $previousDestination,
                    'newDestination'      => $newDestination,
                    'newIsActive'         => $plan['newActive'],
                    'sentToGo2MyLink'     => ($plan['remoteTarget'] !== null),
                    'safety'              => dynamicQrSafetyVerdictOf($safety),
                ]
            );
        }

        $progress['made'] = true;

        return dynamicQrOutcome(true, ['httpCode' => 200, 'errorCode' => '', 'message' => 'Dynamic redirect destination updated successfully.' . $checkNote], [], 0, $fresh);
    } finally {
        if ($countedDay !== '' && $progress['made'] !== true && $progress['remoteMaybeChanged'] !== true) {
            linkCheckUncountCodeChange($redirectId, $countedDay);
        }
        // ↩️ Decision 0067: a go-live-first place for a change that did not
        //    go live (and may not have) is given back the same way.
        if ($place !== null && $place['ok'] === true && $progress['made'] !== true && $progress['remoteMaybeChanged'] !== true) {
            linkTrustGiveBackLiveFirstPlace($callerUserId, $place);
        }
    }
}

/**
 * ⏳ A change that must WAIT for its link-safety check (#185, decisions 0052
 *    and 0053), called ONLY while the owner's lock is held (from
 *    dynamicQrApplyChange()). Nothing unchecked goes live:
 *      - the code keeps sending people to its current, checked destination
 *        (or stays switched off) - nothing is sent to Go2My.Link;
 *      - switching the code OFF never waits: if the request also switches it
 *        off, that part is done now (the safe direction);
 *      - the new destination (or the switch-on) is queued, replacing an
 *        earlier waiting one of this code, and is made exactly as asked once
 *        it passes (linkCheckProcessQueue()); the member is emailed.
 *    The answer is 202 (accepted, waiting), with the code as it is now.
 *
 * @param int                  $callerUserId
 * @param int                  $redirectId
 * @param array<string, mixed> $plan       dynamicQrPlanChange()
 * @param array<string, mixed> $body       The request
 * @param string               $reason     Why it could not be checked (cap_reached, or an outage word)
 * @param array<string, mixed> $go2Options
 * @param array<string, mixed> $options
 * @return array Outcome
 */
function dynamicQrQueueChangeForCheck(int $callerUserId, int $redirectId, array $plan, array $body, string $reason, #[\SensitiveParameter] array $go2Options, #[\SensitiveParameter] array $options, bool $undo = false): array
{
    // 📸 The code as it was, for the change history (decision 0059).
    $before = fetchRedirectRowById($redirectId);

    $wantActive = null;
    if (array_key_exists('active', $body) && is_bool($body['active'])) {
        $wantActive = $body['active'];
    }

    // 🔌 Switching off never waits.
    if ($plan['activeChanged'] === true && $plan['newActive'] === false) {
        $off = dynamicQrApplyChange($callerUserId, $redirectId, ['active' => false], $go2Options, $options);
        if ($off['ok'] !== true) {
            return $off;
        }
    }

    $occasion = 'switch_on';
    if ($plan['destinationChanged'] === true) {
        $occasion = 'change';
    }

    try {
        linkCheckEnqueue($redirectId, (string) $plan['checkDestination'], $occasion, $wantActive, false, $callerUserId);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A change waiting for its link-safety check could not be queued', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'SERVICE_UNAVAILABLE', 'message' => 'The change could not be saved to wait for its link-safety check. Nothing else was changed. Please try again later.']);
    }

    // ↩️ Decision 0059: the waiting change is counted now, as asked for (the
    //    switch-off part above was recorded by its own change); it is not
    //    counted again when the queue job applies it.
    $coolingNote = '';
    if ($before !== null) {
        if (!function_exists('dynamicQrRecordMemberChange')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
        }
        $recordPlan = $plan;
        $recordPlan['activeChanged'] = ($plan['activeChanged'] === true && $plan['newActive'] === true);
        $coolingNote = dynamicQrRecordMemberChange($before, $recordPlan, $undo);
        if ($coolingNote !== '') {
            $coolingNote = ' ' . $coolingNote;
        }
    }

    if (function_exists('logActivity')) {
        logActivity('redirect_change_waiting_check', 'Dynamic code change waiting for its link-safety check', 'redirect', $redirectId, ['occasion' => $occasion, 'newDestination' => linkAddressStoreQuietly((string) $plan['checkDestination'], 'log', $redirectId, $callerUserId), 'wantActive' => $wantActive, 'reason' => $reason]);
    }

    $fresh = fetchRedirectRowById($redirectId);

    return dynamicQrOutcome(true, ['httpCode' => 202, 'errorCode' => '', 'message' => linkCheckQueuedMessage($occasion, $reason) . $coolingNote], ['queued' => true], 0, $fresh);
}

// ==============================================================================
// 🖼️ dynamicQrImageGate() - may this person have this code's picture?
// ==============================================================================

/**
 * 🖼️ For a picture (tblQRCodes row) of type dynamic_url: only its owner, and
 *    only while the code is "active" (rule 5). Every other case is refused:
 *    no code linked to the picture or not the owner -> 404 NOT_FOUND; a
 *    suspended code -> 409 REDIRECT_SUSPENDED; switched off, waiting, held or
 *    failed -> 409 DYNAMIC_CODE_NOT_ACTIVE.
 *
 * @param int      $qrId         tblQRCodes.qrID of the picture
 * @param int|null $callerUserId
 * @return array{allowed: bool, httpCode: int, errorCode: string, message: string, ownerUserID: int|null}
 */
function dynamicQrImageGate(int $qrId, ?int $callerUserId): array
{
    $hidden = ['allowed' => false, 'httpCode' => 404, 'errorCode' => 'NOT_FOUND', 'message' => 'QR code not found. The identifier may be invalid or the code may have been deleted.', 'ownerUserID' => null];

    if (!function_exists('dbQuery')) {
        return $hidden;
    }

    try {
        $stmt = dbQuery('SELECT ' . dynamicQrRowColumns() . ' FROM `tblQRRedirects` WHERE `qrID` = ? AND ' . linkKindSql('editable') . ' LIMIT 1', 'i', [$qrId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $row = linkAddressOpenRow($row);
        }
    } catch (\Throwable $e) {
        return $hidden;
    }

    if (!is_array($row) || !redirectIsWritableBy(dynamicQrOwnerOf($row), null, $callerUserId)) {
        return $hidden;
    }

    if (dynamicQrRowIsSuspended($row)) {
        return ['allowed' => false, 'httpCode' => 409, 'errorCode' => 'REDIRECT_SUSPENDED', 'message' => 'This dynamic code has been suspended, so its picture cannot be downloaded.', 'ownerUserID' => dynamicQrOwnerOf($row)];
    }

    if (!dynamicQrRowIsPrintable($row)) {
        return ['allowed' => false, 'httpCode' => 409, 'errorCode' => 'DYNAMIC_CODE_NOT_ACTIVE', 'message' => 'This dynamic code is switched off or not ready, so its picture cannot be downloaded.', 'ownerUserID' => dynamicQrOwnerOf($row)];
    }

    return ['allowed' => true, 'httpCode' => 200, 'errorCode' => '', 'message' => '', 'ownerUserID' => dynamicQrOwnerOf($row)];
}

// ==============================================================================
// 🧹 dynamicQrTidyPendingRows() - the cron job's tidy step
// ==============================================================================

/**
 * 🧹 Settle codes left "pending" (their create answer was lost) for more than
 *    10 minutes, at most 25 a run. For each, the short code is looked up on
 *    Go2My.Link (dynamicQrTidyActionFor()):
 *      - no such link: "failed" (nothing was made; it stops counting);
 *      - a link: settled by the safe create (go2mylinkCreateLinkSafely(),
 *        same code, same QR id - Go2My.Link refuses a second link for it, so
 *        nothing is made twice), which marks it active only on a confirmed
 *        short domain and otherwise "unconfirmed" for an admin;
 *      - no answer: left pending (still counted), tried on a later run.
 *    Nothing is sent when Go2My.Link is not set up, or when a command-line
 *    copy of the site cannot tell which copy it is (siteCopyCurrent(), #210;
 *    #181 Low 4: skipped = 'copy_unknown').
 *
 * @param array<string, mixed> $options 'go2mylink' (tests), 'staleMinutes', 'batch' and 'siteCopy' (tests)
 * @return array{ok: bool, skipped: string, looked: int, active: int, unconfirmed: int, failed: int, waiting: int, paced: bool}
 *         paced: the run stopped early because the calls to Go2My.Link this minute were used up (#209)
 */
function dynamicQrTidyPendingRows(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'looked' => 0, 'active' => 0, 'unconfirmed' => 0, 'failed' => 0, 'waiting' => 0, 'paced' => false];

    if (!function_exists('dbQuery')) {
        return $summary;
    }

    $staleMinutes = CUERCODE_DYNAMIC_PENDING_STALE_MINUTES;
    if (isset($options['staleMinutes']) && is_int($options['staleMinutes']) && $options['staleMinutes'] >= 0) {
        $staleMinutes = $options['staleMinutes'];
    }
    $batch = CUERCODE_DYNAMIC_TIDY_BATCH;
    if (isset($options['batch']) && is_int($options['batch']) && $options['batch'] > 0) {
        $batch = $options['batch'];
    }

    // 🧱 Before upgrade 0007 there is nothing to tidy (and no column to read).
    try {
        $columnStmt = dbQuery(
            'SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            'ss',
            ['tblQRRedirects', 'syncState']
        );
        $columnRow = $columnStmt->get_result()->fetch_assoc();
        $columnStmt->close();
    } catch (\Throwable $e) {
        return $summary;
    }
    if (!is_array($columnRow) || (int) $columnRow['found'] !== 1) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }

    // 🧹 #195 M2: codes never made keep no style (older rows, and any whose
    //    style could not be forgotten at the moment they failed).
    if (!function_exists('dynamicQrForgetStylesOfFailedCodes')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
    }
    dynamicQrForgetStylesOfFailedCodes();

    // ⏳ #214 round 24 L4: a suspended code's settling is a takedown, so it
    //    follows the takedown step's rules: it uses the calls kept for
    //    takedowns only when its back-off allows (the same clock,
    //    suspensionTriedAt) and only for a few codes a run. The takedown
    //    file holds those rules.
    if (!function_exists('dynamicQrTakedownDueSql')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }
    $due       = dynamicQrTakedownDueSql();
    $triedSql  = '';
    if (dynamicQrUpgrade0009Ready()) {
        $triedSql = ', `suspensionTriedAt`';
    }

    // 🏷️ #210 P5: only this copy's codes (each copy settles its own, with
    //    its own Go2My.Link details).
    $ownCopy = siteCopyRowOwnSql();

    try {
        $stmt = dbQuery(
            // 🚨 #212 round 23 L2: suspended codes first (their settling is a takedown).
            'SELECT ' . dynamicQrRowColumns() . $triedSql . ', (`suspendedAt` IS NOT NULL AND ' . $due['sql'] . ') AS `takedownDue`'
            . " FROM `tblQRRedirects` WHERE `syncState` = 'pending' AND " . linkKindSql('editable') . ' '
            // ⏳ #214 L4: and among them, those whose back-off allows a try now
            //    (so one waiting out its back-off never holds the others back).
            . 'AND `updatedAt` <= DATE_SUB(NOW(), INTERVAL ? MINUTE)' . $ownCopy['sql'] . ' ORDER BY `suspendedAt` IS NULL, `takedownDue` DESC, `redirectID` LIMIT ?',
            $due['types'] . 'i' . $ownCopy['types'] . 'i',
            array_merge($due['params'], [$staleMinutes], $ownCopy['params'], [$batch])
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL', 'previousDestinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Dynamic code tidy step could not read waiting codes', get_class($e));
        }
        return $summary;
    }

    $summary['ok'] = true;
    if ($rows === []) {
        return $summary;
    }

    // 🏷️ Round-six review, Low 4 (#181), now #210 P1: Go2My.Link is only
    //    called when this copy of the site knows which copy it is
    //    (siteCopyCurrent(): its own folder name or marker file). A test copy
    //    with the live QRmy.Link address is then refused by the settings
    //    check below (decision 0030).
    $siteCopy = '';
    if (isset($options['siteCopy']) && is_string($options['siteCopy'])) {
        $siteCopy = $options['siteCopy'];
    } else {
        $siteCopy = siteCopyCurrent();
    }
    if (!siteCopyIsKnown($siteCopy)) {
        $summary['skipped'] = 'copy_unknown';
        $summary['waiting'] = count($rows);
        return $summary;
    }

    $go2Options = dynamicQrGo2Options($options);
    $settings   = go2mylinkSettingsFromOptions($go2Options);
    if ($settings['problem'] !== '') {
        $summary['skipped'] = (string) $settings['problem'];
        $summary['waiting'] = count($rows);
        return $summary;
    }

    // 🚦 #214 round 24 L4: at most this many suspended codes a run use the
    //    calls kept for takedowns (the same number as the takedown step's
    //    cap, "Of those, calls a minute kept for takedowns"; at least 1).
    $priorityCap = (int) go2mylinkPaceSettings()['priorityReserve'];
    if (isset($options['priorityCap']) && is_int($options['priorityCap'])) {
        $priorityCap = $options['priorityCap'];
    }
    $priorityCap  = max(1, $priorityCap);
    $priorityUsed = 0;

    $tidyGo2Options = $go2Options;
    foreach ($rows as $row) {
        $summary['looked']++;
        $redirectId = (int) $row['redirectID'];
        $shortCode  = (string) $row['shortCode'];

        // 🚨 #212 round 23 L2: settling a SUSPENDED code points its link at
        //    the neutral page - it is a takedown, so its calls use the share
        //    of each minute kept for takedowns ("priority"), as the takedown
        //    step's do. Every other code uses the scheduled jobs' share.
        //    #214 round 24 L4: only while its back-off allows and within the
        //    run's cap; otherwise it uses the jobs' share like any code. A
        //    priority try is noted as the takedown's try (and put back if
        //    CueRCode's own pacing held it back before any call).
        //    A settling that went through is not a refused try either, so its
        //    try time is put back too: the takedown step then confirms it on
        //    its next run instead of waiting out a back-off.
        $go2Options  = $tidyGo2Options;
        $priorityTry = false;
        $previousTry = null;
        if ($row['suspendedAt'] !== null && (int) $row['takedownDue'] === 1 && $priorityUsed < $priorityCap) {
            $go2Options['paceKind'] = 'priority';
            $priorityTry            = true;
            $priorityUsed++;
            if (array_key_exists('suspensionTriedAt', $row) && $row['suspensionTriedAt'] !== null) {
                $previousTry = (string) $row['suspensionTriedAt'];
            }
            dynamicQrNoteSuspensionTried($redirectId);
        }

        $lookup = go2mylinkLookupLink($shortCode, $go2Options);
        $action = dynamicQrTidyActionFor($lookup);
        if ($priorityTry && $lookup['reason'] === 'paced') {
            dynamicQrNoteSuspensionTried($redirectId, $previousTry, true);
        }

        if ($action === 'wait') {
            // ⏳ #209: held back by the pacing: nothing was asked, the last
            //    reason is kept, and the rest of this run waits too.
            if ($lookup['reason'] === 'paced' || $lookup['reason'] === 'rate_limited') {
                $summary['waiting'] += count($rows) - $summary['looked'] + 1;
                $summary['paced'] = true;
                break;
            }
            dynamicQrNoteSyncError($redirectId, (string) $lookup['reason']);
            $summary['waiting']++;
            continue;
        }

        if ($action === 'failed') {
            dynamicQrSaveCreateState($redirectId, 'failed', 'not_found', $shortCode);
            $summary['failed']++;
            continue;
        }

        // 🎯 Where Go2My.Link must point once settled (dynamicQrSettleTargetFor()).
        $target = dynamicQrSettleTargetFor($row);
        if ($target['wait'] !== '') {
            dynamicQrNoteSyncError($redirectId, $target['wait']);
            $summary['waiting']++;
            continue;
        }
        $settleTo = $target['target'];
        $offAfter = $target['offAfter'];

        $result = go2mylinkCreateLinkSafely([
            'redirectID'     => $redirectId,
            'redirectUUID'   => (string) $row['redirectUUID'],
            'destinationUrl' => $settleTo,
            'shortCode'      => $shortCode,
        ], $go2Options);
        $state  = go2mylinkSyncStateFor($result);
        $reason = '';
        if ($result['ok'] === true) {
            $shortCode = (string) $result['data']['shortCode'];
        } else {
            $reason = (string) $result['reason'];
        }

        // ⏳ #209: the look-up FOUND a link, so a settle that could not run
        //    now (CueRCode's pacing, Go2My.Link busy, no connection) is never
        //    "not made": it waits for a later run, like a lost answer. Held
        //    back by the pacing, the rest of this run waits too.
        if ($state === 'pending' || go2mylinkResultMeansTryLater($result)) {
            dynamicQrNoteSyncError($redirectId, $reason);
            $summary['waiting']++;
            if ($reason === 'paced' || $reason === 'rate_limited') {
                $summary['paced'] = true;
                break;
            }
            continue;
        }

        dynamicQrSaveCreateState($redirectId, $state, $reason, $shortCode);
        if ($priorityTry) {
            dynamicQrNoteSuspensionTried($redirectId, $previousTry, true);
        }
        if ($offAfter && $state === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
            dynamicQrTidyMarkOff($redirectId);
        }
        if ($state === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
            $summary['active']++;
        } elseif ($state === 'unconfirmed') {
            $summary['unconfirmed']++;
        } else {
            $summary['failed']++;
        }
    }

    return $summary;
}

/**
 * 🎯 Where Go2My.Link must point a code that is being settled (the tidy
 *    step, and an admin's "Confirm it exists" on /admin/held-codes/, #209):
 *
 *   - #183 Low 4: a SUSPENDED code points at the neutral page, never at its
 *     destination (the takedown step then confirms it);
 *   - round-eleven review, Medium 1 (#190): so does a code whose owner has
 *     deleted their account and whose time is up (decision 0050), or whose
 *     owner may no longer make codes (account suspended, or its email no
 *     longer confirmed) - it is settled switched off (offAfter) and never
 *     goes live after the fact; a code the departed member chose to keep
 *     working is settled as usual;
 *   - #195 L6: an account that could not be READ is not an account that may
 *     not act: the code waits (wait = account_unreadable);
 *   - no usable neutral page (site_url not https): wait = no_site_url;
 *   - otherwise its own destination.
 *
 * @param array<string, mixed> $row A tblQRRedirects row (CUERCODE_DYNAMIC_ROW_COLUMNS)
 * @return array{target: string, offAfter: bool, wait: string}
 */
function dynamicQrSettleTargetFor(array $row): array
{
    $redirectId = (int) $row['redirectID'];
    $shortCode  = (string) $row['shortCode'];
    $answer     = ['target' => (string) $row['destinationURL'], 'offAfter' => false, 'wait' => ''];

    $ownerId = dynamicQrOwnerOf($row);
    $erasure = dynamicQrErasureStateOf($redirectId);
    $ownerMayAct = true;
    if ($erasure === 'none' && $ownerId !== null) {
        $account = dynamicQrReadAccount($ownerId);
        if (!$account['readable']) {
            $answer['wait'] = 'account_unreadable';
            return $answer;
        }
        $ownerMayAct = dynamicQrAccountMayChangeCodes($account['row']);
    }
    if (!dynamicQrRowIsSuspended($row) && ($erasure === 'due' || !$ownerMayAct)) {
        $answer['offAfter'] = true;
    }
    if (dynamicQrRowIsSuspended($row) || $answer['offAfter']) {
        $answer['target'] = dynamicQrUnavailablePageUrl((string) getConfig('site_url', ''), $shortCode);
        if ($answer['target'] === '') {
            $answer['wait'] = 'no_site_url';
        }
    } elseif (isset($row['addressUnreadable'])) {
        // 🔑 Its own address is wanted, and cannot be opened here.
        $answer['wait'] = 'address_unreadable';
    }

    return $answer;
}

/**
 * 🔌 Mark a code the tidy step settled pointing at the neutral page as
 *    switched off here too (#190 Medium 1), keeping any reason it already has.
 *    Best effort: the daily comparison with Go2My.Link shows a difference.
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrTidyMarkOff(int $redirectId): void
{
    try {
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET ' . recordSwitchDateSql('tblQRRedirects', false) . "`isActive` = 0, `disabledReason` = COALESCE(`disabledReason`, 'owner') WHERE `redirectID` = ?",
            'i',
            [$redirectId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A code the tidy step switched off could not be marked off here', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🗒️ The tidy step's summary as plain lines for the cron output (counts and
 *    reason words only - never a code, an address or a destination). PURE.
 *
 * @param array<string, mixed> $summary From dynamicQrTidyPendingRows()
 * @return array<int, string> Empty when there was nothing to say
 */
function dynamicQrTidyLines(array $summary): array
{
    $lines = [];

    if ($summary['ok'] !== true) {
        $lines[] = 'CueRCode dynamic codes: the tidy step could not read the waiting codes (database problem, see the error log).';
        return $lines;
    }

    if ($summary['skipped'] === 'copy_unknown') {
        $lines[] = 'CueRCode dynamic codes: ' . (int) $summary['waiting'] . ' waiting code(s) were not checked, because ' . siteCopyUnknownAdvice();
        return $lines;
    }

    if ($summary['skipped'] !== '' && $summary['skipped'] !== 'upgrade_waiting') {
        $lines[] = 'CueRCode dynamic codes: ' . (int) $summary['waiting'] . ' waiting code(s) were not checked (Go2My.Link: ' . $summary['skipped'] . ').';
        return $lines;
    }

    if ($summary['looked'] > 0) {
        $lines[] = 'CueRCode dynamic codes: checked ' . (int) $summary['looked'] . ' waiting code(s): '
            . (int) $summary['active'] . ' working, ' . (int) $summary['unconfirmed'] . ' held for an admin, '
            . (int) $summary['failed'] . ' not made (no longer counted), ' . (int) $summary['waiting'] . ' still waiting.';
        if (isset($summary['paced']) && $summary['paced'] === true) {
            $lines[] = 'CueRCode dynamic codes: the tidy step stopped early, because this minute\'s calls to Go2My.Link were used up (or it asked CueRCode to wait); the rest wait for the next run.';
        }
    }

    return $lines;
}

// ==============================================================================
// 🔎 handleGetRedirectDestination() - GET /api/v1/qrcodes/{uuid}/destination
// ==============================================================================

/**
 * 🔎 GET /api/v1/qrcodes/{uuid}/destination - one code, for its owner only.
 *    Not yours or unknown: the same 404. {uuid} is the code's redirectUUID
 *    (the "dynamic.uuid" in the generate answer), not a picture's UUID.
 *
 * @param string $uuid
 * @param array  $auth The router's sign-in details
 * @return void (sends the response and exits)
 */
function handleGetRedirectDestination(string $uuid, array $auth): void
{
    if (!isValidRedirectUuid($uuid)) {
        errorResponse('Invalid redirect identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $currentUserId = null;
    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    }
    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The dynamic-redirect service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $row = fetchRedirectRowByUuid($uuid);

    // 🔐 Checked HERE, on THIS row, right before it is shown.
    if ($row === null || !redirectIsWritableBy(dynamicQrOwnerOf($row), null, $currentUserId)) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    successResponse(dynamicQrPublicViewWithQueue($row), 'Dynamic redirect destination retrieved successfully.');
}

// ==============================================================================
// ✏️ handlePatchRedirectDestination() - PATCH /api/v1/qrcodes/{uuid}/destination
// ==============================================================================

/**
 * ✏️ PATCH /api/v1/qrcodes/{uuid}/destination - change where a code goes
 *    ("destination_url") and/or switch it off or on ("active": true/false).
 *    The work is dynamicQrChangeForOwner(); this turns its answer into the
 *    response.
 *
 * @param string $uuid
 * @param array  $requestBody
 * @param array  $auth
 * @return void (sends the response and exits)
 */
function handlePatchRedirectDestination(string $uuid, array $requestBody, array $auth): void
{
    if (!isValidRedirectUuid($uuid)) {
        errorResponse('Invalid redirect identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $currentUserId = null;
    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    }
    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The dynamic-redirect service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $outcome = dynamicQrChangeForOwner($currentUserId, $uuid, $requestBody);

    if ($outcome['ok'] !== true) {
        dynamicQrSendErrorResponse($outcome);
        return;
    }

    // ⏳ #185: 202 when the change waits for its link-safety check.
    successResponse(dynamicQrPublicViewWithQueue($outcome['row']), $outcome['message'], (int) $outcome['httpCode']);
}

/**
 * ❌ Send a failed flow answer as the error response (with Retry-After when
 *    it has one). Never called while the per-person lock is held.
 *
 * @param array $outcome From dynamicQrOutcome()
 * @return void (exits)
 */
function dynamicQrSendErrorResponse(array $outcome): void
{
    if ($outcome['retryAfter'] > 0 && !headers_sent()) {
        header('Retry-After: ' . (int) $outcome['retryAfter']);
    }

    errorResponse((string) $outcome['message'], (int) $outcome['httpCode'], (string) $outcome['errorCode'], $outcome['extra']);
}

// ==============================================================================
// 🔀 handleQrDestinationItem() - the router's entry for GET/PATCH
// ==============================================================================

/**
 * 🔀 GET and PATCH on "qrcodes/{uuid}/destination" share one route entry
 *    (the router matches by pattern), so this picks by method.
 *
 * @param string $uuid
 * @param array  $requestBody
 * @param array  $auth
 * @return void
 */
function handleQrDestinationItem(string $uuid, array $requestBody, array $auth): void
{
    if (isset($_SERVER['REQUEST_METHOD'])) {
        $method = strtoupper($_SERVER['REQUEST_METHOD']);
    } else {
        $method = 'GET';
    }

    if ($method === 'PATCH') {
        handlePatchRedirectDestination($uuid, $requestBody, $auth);
        return;
    }

    handleGetRedirectDestination($uuid, $auth);
}
