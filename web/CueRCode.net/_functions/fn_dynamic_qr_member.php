<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - Dynamic QR codes: what a member can see and do (WP4d, #167)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_member.php
 *
 * WHAT THIS IS (plain English):
 *   The engine behind the "My dynamic codes" page (public_html/account/dynamic-codes/)
 *   and the generator's "Dynamic (editable) link" option. A dynamic code
 *   prints a short address on QRmy.Link; Go2My.Link sends each scan on to the
 *   code's destination, which the member can change later without reprinting.
 *
 *   Every change goes through the SAME flows the JSON API uses
 *   (fn_api_redirects.php): createDynamicRedirectForOwner() to make a code,
 *   dynamicQrChangeForOwner() to change where it goes or switch it off and on,
 *   and dynamicQrDrawPicture() to draw its picture. So the page can never do
 *   something the API refuses: the owner check, the confirmed email, the
 *   master switch, the plan and the limit (under the per-person lock), the
 *   destination check and the link-safety check all apply unchanged.
 *
 *   What this file adds:
 *     - the list of a member's codes, with each code's picture and total
 *       scans (decision 0033: the total only);
 *     - each state in plain words (working, switched off, suspended, being
 *       set up, waiting for our team);
 *     - a way to get the picture of a code that was settled later (its
 *       create answer was lost, and the cron tidy step finished it), or a new
 *       picture in another format;
 *     - refreshing the scan totals from Go2My.Link, a bounded number at a time;
 *     - one dispatcher for the page's form posts (no JavaScript needed).
 *
 * House rules: full multi-line PHP (no ??, ternaries or arrow functions),
 * MySQLi prepared statements through dbQuery(), every SQL name in back-quotes.
 * Nothing here calls errorResponse()/successResponse() (both exit).
 *
 * @package     CueRCode
 * @subpackage  Dynamic QR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (WP4d, #167)
 * @see         _functions/fn_api_redirects.php - the flows this file calls
 * @see         public_html/account/dynamic-codes/index.php - the page
 * @see         docs/decisions/0031, 0033, 0045, 0047
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $dynamicMemberScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $dynamicMemberScriptFilename = '';
}
if (basename($dynamicMemberScriptFilename) === basename(__FILE__)) {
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
// 🗓️ #237: the dates kept with records (upgrade 0062).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
// 🔐 Decision 0132: kinds of link, and encrypted addresses (upgrade 0065).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';
unset($dynamicMemberScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================
if (!function_exists('createDynamicRedirectForOwner')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
}
// 🎨 buildCustomizationFromRequest(), validateCustomization(), loadQRGenerationFunctions().
if (!function_exists('buildCustomizationFromRequest')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_generate.php';
}
// 🎨 Decision 0054: the style kept with each code.
if (!function_exists('dynamicQrStyleCheck')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
}

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var int Codes shown on one page of "My dynamic codes". */
if (!defined('CUERCODE_DYNAMIC_MEMBER_PAGE_SIZE')) {
    define('CUERCODE_DYNAMIC_MEMBER_PAGE_SIZE', 20);
}

/** @var array<int, string> Picture formats a member may choose (all drawn by the same engine). */
if (!defined('CUERCODE_DYNAMIC_PICTURE_FORMATS')) {
    define('CUERCODE_DYNAMIC_PICTURE_FORMATS', ['png', 'svg', 'pdf']);
}

/** @var int Minutes a scan total is treated as fresh: "Update scan totals" skips codes counted more recently. */
if (!defined('CUERCODE_DYNAMIC_SCAN_FRESH_MINUTES')) {
    define('CUERCODE_DYNAMIC_SCAN_FRESH_MINUTES', 5);
}

/** @var int Most codes one "Update scan totals" asks Go2My.Link about (bounds the calls). */
if (!defined('CUERCODE_DYNAMIC_SCAN_REFRESH_BATCH')) {
    define('CUERCODE_DYNAMIC_SCAN_REFRESH_BATCH', 25);
}

/**
 * @var int #212 H1: most scan totals one member may ask Go2My.Link for in an
 *          hour (UTC), until a Global Admin saves another number. Each is
 *          one call to Go2My.Link, from the calls every member shares.
 */
if (!defined('CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR')) {
    define('CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR', 50);
}

/** @var string tblSettings key - that limit, set by a Global Admin (#212; no seeded row). */
if (!defined('CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR')) {
    define('CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR', 'dynamic_scan_totals_per_hour');
}

/** @var int Most new pictures of their dynamic codes one member may have drawn in an hour, until a Global Admin saves another (#190 Low 5). */
if (!defined('CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT')) {
    define('CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT', 30);
}

/** @var string tblSettings key - that limit, set by a Global Admin (#195 L3; no seeded row). */
if (!defined('CUERCODE_SETTING_PICTURES_PER_HOUR')) {
    define('CUERCODE_SETTING_PICTURES_PER_HOUR', 'dynamic_code_pictures_per_hour');
}

/** @var int Seconds a member waits at most for calls to Go2My.Link made while they wait (#190 Info 3: scan totals, deletion); the rest are left for later. */
if (!defined('CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET')) {
    define('CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET', 8);
}

// ==============================================================================
// 🧱 Database upgrades this file needs
// ==============================================================================

// 📌 dynamicQrUpgradeColumnsReady() and dynamicQrUpgrade0011Ready() live in
//    fn_api_redirects.php (#190), which this file loads first.

/**
 * 🔎 Has upgrade 0010 (the scan totals) been applied?
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0010Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0010', ['scanTotal', 'scanTotalAt'], $forget);
}

// ==============================================================================
// 🗂️ The list of a member's codes
// ==============================================================================

/**
 * 🗂️ One page of a member's dynamic codes, newest first, each with its
 *    picture (when it has one that has not been set aside) and its last scan
 *    total. Codes Go2My.Link is known to have made nothing for ("failed") are
 *    left out: they never worked and do not count towards the limit.
 *
 * @param int $userId Resolved from the sign-in (never from the request)
 * @param int $limit
 * @param int $offset
 * @return array<int, array<string, mixed>>|null Null when it cannot be read
 */
function dynamicQrMemberListCodes(int $userId, int $limit, int $offset): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    // 📊 Before upgrade 0010 there are no scan columns: NULL stands in.
    $scanColumns = 'NULL AS `scanTotal`, NULL AS `scanTotalAt`';
    if (dynamicQrUpgrade0010Ready()) {
        $scanColumns = '`r`.`scanTotal`, `r`.`scanTotalAt`';
    }
    // 📊 #209 M2: the first day a windowed total counts from.
    if (dynamicQrUpgrade0025Ready()) {
        $scanColumns .= ', `r`.`scanTotalSince`';
    } else {
        $scanColumns .= ', NULL AS `scanTotalSince`';
    }
    // 🔍 #209 L6: what the last comparison with Go2My.Link found comes with
    //    dynamicQrRowColumns() below (#230).
    // 🎨 Decision 0054: whether the code keeps a chosen style (upgrade 0015).
    if (dynamicQrUpgrade0015Ready()) {
        $scanColumns .= ', (`r`.`styleJSON` IS NOT NULL) AS `styled`';
    } else {
        $scanColumns .= ', 0 AS `styled`';
    }

    try {
        $stmt = dbQuery(
            // 🏷️ #210 P4: with which copy made each code (dynamicQrRowColumns()).
            'SELECT ' . dynamicQrRowColumns('r') . ', ' . $scanColumns . ', `q`.`qrUUID` AS `pictureUUID`, `q`.`qrOutputFormat` AS `pictureFormat` '
            . 'FROM `tblQRRedirects` AS `r` '
            . 'LEFT JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `r`.`qrID` AND `q`.`deletedAt` IS NULL '
            . "WHERE `r`.`ownerUserID` = ? AND `r`.`syncState` <> 'failed' AND " . linkKindSql('editable', 'r') . ' '
            . 'ORDER BY `r`.`createdAt` DESC, `r`.`redirectID` DESC LIMIT ? OFFSET ?',
            'iii',
            [$userId, $limit, $offset]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The list of a member\'s dynamic codes could not be read', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return null;
    }

    return $rows;
}

/**
 * 📤 Every dynamic code a member owns, for "Download my data" (#188,
 *    collectAccountExportData(), fn_api_account.php): each as the API shows
 *    it to its owner (dynamicQrPublicView(): state, short address, current
 *    and earlier destination, switched on or off, and any change waiting for
 *    its link-safety check, #185), plus when it was suspended, its total
 *    scans (decision 0033), the picture style kept with it (decision 0054)
 *    and, after an account deletion, the choice made
 *    (decision 0050). Codes that were never made are included too, as
 *    "failed". Never included: anything internal (sync notes, picture ids,
 *    report counters), the wording of a suspension (an administrator's note),
 *    and nothing about the people who scanned or reported a code. Scoped to
 *    `ownerUserID = ?` only. An empty list when it cannot be read.
 *    An uploaded logo in a style is named by logo_data_ref; the pictures
 *    themselves come from dynamicQrMemberExportLogosEach() (#197 M2).
 *
 * @param int               $userId Resolved server-side by the export handler (never from the request)
 * @param \ArrayObject|null $logos  Filled with each uploaded logo met (see dynamicQrMemberExportCodesEach())
 * @return array<int, array<string, mixed>>
 */
function dynamicQrMemberExportCodes(int $userId, ?\ArrayObject $logos = null): array
{
    if ($logos === null) {
        $logos = new \ArrayObject();
    }

    return iterator_to_array(dynamicQrMemberExportCodesEach($userId, $logos), false);
}

/**
 * 📤 The same codes as dynamicQrMemberExportCodes(), ONE AT A TIME (#197
 *    M2), so "Download my data" can write each code out as soon as it is
 *    read instead of holding every code (and every logo) in memory at once.
 *
 * Each uploaded logo is written ONCE (#197 M2): in a code's style,
 * logo_data (the picture, up to about 2.7 MB) is replaced by logo_data_ref,
 * a name made from the picture itself ('sha256-' and its SHA-256), and
 * $logos records, for each name, the first code that holds it, so
 * dynamicQrMemberExportLogosEach() can read each picture again, once, for
 * the download's uploaded_logos list.
 *
 * @param int          $userId Resolved server-side by the export handler (never from the request)
 * @param \ArrayObject $logos  Filled: logo_data_ref => the redirectID that holds it
 * @return \Generator<int, array<string, mixed>>
 */
function dynamicQrMemberExportCodesEach(int $userId, \ArrayObject $logos): \Generator
{
    if (!function_exists('dbQuery')) {
        return;
    }

    // 📊 Columns added by later upgrades: NULL stands in until they exist.
    //    #195 M2: the kept style is NOT read here: each can be about 2.7 MB,
    //    so it is read one code at a time below, and codes never made keep
    //    none (forgotten first).
    $extra = ['NULL AS `scanTotal`', 'NULL AS `scanTotalAt`', 'NULL AS `erasureChoice`', 'NULL AS `erasureSwitchOffDueAt`', '0 AS `styled`', 'NULL AS `scanTotalSince`'];
    if (dynamicQrUpgrade0010Ready()) {
        $extra[0] = '`scanTotal`';
        $extra[1] = '`scanTotalAt`';
    }
    if (dynamicQrUpgrade0025Ready()) {
        $extra[5] = '`scanTotalSince`';
    }
    if (dynamicQrUpgrade0011Ready()) {
        $extra[2] = '`erasureChoice`';
        $extra[3] = '`erasureSwitchOffDueAt`';
    }
    if (dynamicQrUpgrade0015Ready()) {
        $extra[4] = '(`styleJSON` IS NOT NULL) AS `styled`';
        dynamicQrForgetStylesOfFailedCodes(null, $userId, PHP_INT_MAX);
    }

    try {
        $stmt = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . ', ' . implode(', ', $extra) . ' FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND ' . linkKindSql('editable') . ' ORDER BY `createdAt`, `redirectID`',
            'i',
            [$userId]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'Account export: dynamic codes lookup failed', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return;
    }

    if (!function_exists('linkCheckWaitingFor')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }
    $waiting = linkCheckWaitingFor(array_map('intval', array_column($rows, 'redirectID')));
    // 🧊 Decision 0059: any code's cooling-off is part of its record.
    if (!function_exists('dynamicQrCoolingOffUntil')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
    }
    $cooling = dynamicQrCoolingOffUntil(array_map('intval', array_column($rows, 'redirectID')));

    foreach ($rows as $row) {
        $entry = null;
        if (isset($waiting[(int) $row['redirectID']])) {
            $entry = $waiting[(int) $row['redirectID']];
        }
        $until = null;
        if (isset($cooling[(int) $row['redirectID']])) {
            $until = $cooling[(int) $row['redirectID']];
        }
        $view = dynamicQrPublicView($row, $entry, $until);

        $scanTotal = null;
        if ($row['scanTotal'] !== null) {
            $scanTotal = (int) $row['scanTotal'];
        }
        $view['suspended_at']                 = apiDateTime($row['suspendedAt']);
        $view['scan_total']                   = $scanTotal;
        $view['scan_total_at']                = apiDateTime($row['scanTotalAt']);
        // 📊 #209 M2: null = the total counts every scan; otherwise the first day (UTC) it counts from.
        $view['scan_total_since']             = null;
        if (isset($row['scanTotalSince'])) {
            $view['scan_total_since'] = apiDateTime($row['scanTotalSince']);
        }
        $view['account_deletion_choice']      = $row['erasureChoice'];
        $view['account_deletion_switch_off_at'] = apiDateTime($row['erasureSwitchOffDueAt']);
        // 🎨 Decision 0054: the style kept with the code (an uploaded logo
        //    included, as the member's own picture); null = the plain style.
        //    #195 M2: read for this one code only.
        $view['style'] = null;
        if ((int) $row['styled'] === 1) {
            try {
                $view['style'] = dynamicQrStyleForExport(dynamicQrStyleTextOf((int) $row['redirectID']));
            } catch (ContentStoreException $e) {
                // 🔐 Decision 0113: never left out without saying. One damaged
                //    value is marked; a key this copy lacks fails the download.
                if (function_exists('logError')) {
                    logError('error', 'A saved style could not be decrypted', 'redirectID: ' . (int) $row['redirectID']);
                }
                if (contentStoreRowKeyIsProven(['contentKeyID' => $e->keyName])) {
                    $view['style_could_not_be_read'] = true;
                } else {
                    readFailureNote($e);
                }
            }
        }
        // 🖼️ #197 M2: an uploaded logo is written once, in uploaded_logos.
        if (is_array($view['style']) && isset($view['style']['logo_data']) && is_string($view['style']['logo_data'])) {
            $logoRef = 'sha256-' . hash('sha256', $view['style']['logo_data']);
            if (!isset($logos[$logoRef])) {
                $logos[$logoRef] = (int) $row['redirectID'];
            }
            unset($view['style']['logo_data']);
            $view['style']['logo_data_ref'] = $logoRef;
        }
        yield $view;
    }
}

/**
 * 🖼️ Each uploaded logo met by dynamicQrMemberExportCodesEach(), once
 *    (#197 M2): logo_data_ref => the picture's data address, read again
 *    from the code that holds it, one at a time. A picture that has changed
 *    or gone since (its name no longer matches) is left out.
 *
 * @param \ArrayObject $logos From dynamicQrMemberExportCodesEach()
 * @return \Generator<string, string>
 */
function dynamicQrMemberExportLogosEach(\ArrayObject $logos): \Generator
{
    foreach ($logos as $logoRef => $redirectId) {
        try {
            $style = dynamicQrStyleForExport(dynamicQrStyleTextOf((int) $redirectId));
        } catch (ContentStoreException $e) {
            // 📌 It opened a moment ago: the download must not look complete.
            readFailureNote($e);
            continue;
        }
        if (!is_array($style) || !isset($style['logo_data']) || !is_string($style['logo_data'])) {
            continue;
        }
        if ('sha256-' . hash('sha256', $style['logo_data']) !== $logoRef) {
            continue;
        }
        yield (string) $logoRef => $style['logo_data'];
    }
}

/**
 * 🚦 What the page may offer this member right now.
 *
 *   switchOn   - the master switch (dynamic_qr_enabled) is on;
 *   held       - codes that count towards the limit (null = could not be read);
 *   limit      - the person's limit (plan or own number, decisions 0031, 0045; -1 = no limit);
 *   planAllows - the plan includes dynamic codes;
 *   emailOk    - the account is active with a confirmed email;
 *   mayCreate  - all of the above allow a new code now;
 *   why        - '' or a word for why not: off | plan | email | limit | unreadable.
 *
 * @param int $userId
 * @return array{switchOn: bool, held: int|null, limit: int, planAllows: bool, emailOk: bool, mayCreate: bool, why: string}
 */
function dynamicQrMemberAvailability(int $userId): array
{
    $answer = [
        'switchOn'   => dynamicQrMasterSwitchOn(),
        'held'       => dynamicQrCountHeldCodes($userId),
        'limit'      => 0,
        'planAllows' => false,
        'emailOk'    => dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount($userId)),
        'mayCreate'  => false,
        'why'        => '',
    ];

    if (function_exists('featureEnabled')) {
        $answer['planAllows'] = featureEnabled('dynamic_qr', $userId);
    }
    if (function_exists('limitFor')) {
        $answer['limit'] = (int) limitFor('dynamic_codes', $userId);
    }

    if (!$answer['switchOn']) {
        $answer['why'] = 'off';
    } elseif (!$answer['planAllows']) {
        $answer['why'] = 'plan';
    } elseif (!$answer['emailOk']) {
        $answer['why'] = 'email';
    } elseif ($answer['held'] === null) {
        $answer['why'] = 'unreadable';
    } elseif (evaluateDynamicCodeQuota($answer['held'], $answer['limit'])['allowed'] !== true) {
        $answer['why'] = 'limit';
    } else {
        $answer['mayCreate'] = true;
    }

    return $answer;
}

// ==============================================================================
// 🗣️ Each state in plain words
// ==============================================================================

/**
 * 🗣️ A code's state as the member is shown it. PURE.
 *
 *   state       - dynamicQrPublicView()'s word (active | stopped_by_link_service | switched_off | suspended | not_ready | held | awaiting_check | failed)
 *   label       - a short name for the badge
 *   badge       - the Bootstrap badge class (colour is never the only sign: the label is always shown)
 *   explanation - what it means for people who scan it, and what the member can do
 *   mayChange   - the change and switch forms are offered
 *   mayPicture  - its picture may be shown, downloaded or drawn again
 *
 * @param array<string, mixed>      $row     A tblQRRedirects row
 * @param string                    $promise The takedown promise (decision 0034)
 * @param string                    $mailbox The abuse mailbox ('' = none set)
 * @param array<string, mixed>|null $waiting linkCheckWaitingFor()'s entry for this code (#185)
 * @return array{state: string, label: string, badge: string, explanation: string, mayChange: bool, mayPicture: bool}
 */
function dynamicQrMemberStateFacts(array $row, string $promise, string $mailbox, ?array $waiting = null): array
{
    $view = dynamicQrPublicView($row, $waiting);

    $facts = [
        'state'       => (string) $view['state'],
        'label'       => 'Not made',
        'badge'       => 'text-bg-secondary',
        'explanation' => 'The link service did not make this code, so it does not work and does not count towards your limit.',
        'mayChange'   => false,
        'mayPicture'  => false,
    ];

    if ($view['state'] === 'stopped_by_link_service') {
        // 🔍 #209 L6: the daily comparison found the link switched off on Go2My.Link.
        $facts['label']       = 'Not working just now';
        $facts['badge']       = 'text-bg-warning';
        $facts['explanation'] = 'The link service has switched this code off, so people who scan it do not reach your destination just now. Our team has been told. You cannot switch it back on from here; you can still change its destination, and pictures you have already printed will work again once the link service switches it back on.';
        $facts['mayChange']   = true;
        $facts['mayPicture']  = true;
    } elseif ($view['state'] === 'active') {
        $facts['label']       = 'Working';
        $facts['badge']       = 'text-bg-success';
        $facts['explanation'] = 'People who scan it are sent to the destination below. You can change the destination at any time without reprinting.';
        $facts['mayChange']   = true;
        $facts['mayPicture']  = true;
    } elseif ($view['state'] === 'switched_off') {
        $facts['label']       = 'Switched off';
        $facts['badge']       = 'text-bg-secondary';
        // 🗣️ #209 L2: switching on is checked, and can wait or be refused.
        $facts['explanation'] = 'People who scan it see a page saying the code is not in use. You can switch it back on here: its destination is checked for safety first (that can take a while when the checking service is busy), and switching on is not possible during a cooling-off or past the day\'s number of changes (you are told when). It still counts towards your limit.';
        $facts['mayChange']   = true;
    } elseif ($view['state'] === 'suspended') {
        $contact = 'contact us';
        if ($mailbox !== '') {
            $contact = 'email ' . $mailbox;
        }
        $facts['label']       = 'Suspended';
        $facts['badge']       = 'text-bg-danger';
        $facts['explanation'] = 'We have stopped this code, after reports or a safety check of its destination. People who scan it see a neutral page that does not show the destination. You cannot change it or switch it back on. If you think this is a mistake, ' . $contact . '. ' . $promise;
    } elseif ($view['state'] === 'not_ready') {
        $facts['label']       = 'Being set up';
        $facts['badge']       = 'text-bg-warning';
        $facts['explanation'] = 'The link service did not confirm this code in time. We check it again automatically every few minutes. When it is working you can make its picture here. Until then it cannot be printed, and it counts towards your limit.';
    } elseif ($view['state'] === 'held') {
        $facts['label']       = 'Waiting for our team';
        $facts['badge']       = 'text-bg-warning';
        // 🧑‍🔧 #209: our team settles it on /admin/held-codes/ either way, and the member is emailed.
        $facts['explanation'] = 'The link service holds this code, but we could not confirm it, so our team checks it by hand. Either it is confirmed (then it works and you can make its picture here) or it is marked as not made (then it no longer counts towards your limit and you can make a new one). We will email you either way. Until then it cannot be printed or changed, and it counts towards your limit.';
    } elseif ($view['state'] === 'awaiting_check') {
        // ⏳ #185: a new code waiting for its link-safety check.
        $facts['label']       = 'Waiting for its safety check';
        $facts['badge']       = 'text-bg-warning';
        $facts['explanation'] = 'Every new web address is checked for safety before people can be sent to it. This check could not be made yet (the day\'s number of checks was used up, or the checking service was not answering), so the code waits; it is checked as soon as it can be, usually within a day (it can take longer when many links are waiting), and we will email you. Until then it has no picture and cannot be scanned. It counts towards your limit.';
    }

    return $facts;
}

/**
 * 📊 A code's total scans in plain words (decision 0033: the total only). PURE.
 *
 * @param array<string, mixed> $row      With scanTotal and scanTotalAt
 * @param string|null          $timezone Zone to show the time in; null = the site's
 * @return string
 */
function dynamicQrMemberScanText(array $row, ?string $timezone = null): string
{
    if (!isset($row['scanTotal']) || $row['scanTotal'] === null || !is_numeric($row['scanTotal'])) {
        return 'Not counted yet. Press "Update scan totals" to count them.';
    }

    $total = (int) $row['scanTotal'];
    $words = number_format($total) . ' scans';
    if ($total === 1) {
        $words = '1 scan';
    }

    // 📊 #209 M2 (decision 0033 kept honestly): a total the link service
    //    counts only within a window says so - "since <day>" - because it can
    //    go down as old days leave the window. Only an all-time total is "in total".
    $span = ' in total';
    if (isset($row['scanTotalSince']) && is_string($row['scanTotalSince']) && $row['scanTotalSince'] !== '') {
        $sinceDay = $row['scanTotalSince'];
        $sinceDate = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $row['scanTotalSince'], new \DateTimeZone('UTC'));
        if ($sinceDate !== false) {
            $sinceDay = $sinceDate->format('j M Y');
        }
        $span = ' since ' . $sinceDay . ' (the link service counts only recent scans for this code)';
    }

    $when = '';
    if (isset($row['scanTotalAt']) && is_string($row['scanTotalAt']) && function_exists('siteFormatDatabaseTime')) {
        $when = siteFormatDatabaseTime($row['scanTotalAt'], 'j M Y, H:i', $timezone);
    }
    if ($when === '') {
        return $words . $span . '.';
    }

    return $words . $span . ', counted ' . $when . '.';
}

/**
 * 🔎 Has upgrade 0025 (the first day a kept scan total counts from, #209 M2) been applied?
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0025Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0025', ['scanTotalSince'], $forget);
}

// ==============================================================================
// 📊 Scan totals from Go2My.Link
// ==============================================================================

/**
 * 📊 Keep the total Go2My.Link just gave for a code (best effort; before
 *    upgrade 0010 there is nowhere to keep it).
 *
 *    #209 M2: $since is the first day the total counts from when Go2My.Link
 *    counts only a window ('' = all-time). Such a total is kept only with
 *    its day (upgrade 0025); before that upgrade it is not kept at all, so
 *    a falling total is never shown as an all-time one.
 *
 * @param int    $redirectId
 * @param int    $total
 * @param string $since ''  = all-time; otherwise 'Y-m-d H:i:s' (UTC)
 * @return void
 */
function dynamicQrNoteScanTotal(int $redirectId, int $total, string $since = ''): void
{
    if ($total < 0 || !dynamicQrUpgrade0010Ready()) {
        return;
    }
    $windowReady = dynamicQrUpgrade0025Ready();
    if ($since !== '' && !$windowReady) {
        return;
    }

    try {
        if ($windowReady) {
            $sinceValue = null;
            if ($since !== '') {
                $sinceValue = $since;
            }
            $stmt = dbQuery(
                'UPDATE `tblQRRedirects` /* any kind of link */ SET `scanTotal` = ?, `scanTotalAt` = UTC_TIMESTAMP(), `scanTotalSince` = ? WHERE `redirectID` = ?',
                'isi',
                [$total, $sinceValue, $redirectId]
            );
        } else {
            $stmt = dbQuery(
                'UPDATE `tblQRRedirects` /* any kind of link */ SET `scanTotal` = ?, `scanTotalAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?',
                'ii',
                [$total, $redirectId]
            );
        }
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A dynamic code scan total could not be kept', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🚦 Most scan totals one member may ask for in an hour: the Global Admin
 *    setting (/admin/settings/, dynamic QR codes), 1 to 10000, or
 *    CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR until one is saved (#212 H1).
 *
 * @return int
 */
function dynamicQrScanTotalsHourlyLimit(): int
{
    $raw = '';
    if (function_exists('getConfig')) {
        $raw = trim((string) getConfig(CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR, ''));
    }
    if (preg_match('/^[0-9]{1,5}$/D', $raw) === 1 && (int) $raw >= 1 && (int) $raw <= 10000) {
        return (int) $raw;
    }

    return CUERCODE_DYNAMIC_SCAN_TOTALS_PER_HOUR;
}

/**
 * 🎫 Take one place in the member's scan totals for this hour (#212 H1):
 *    ONE statement raises their count only while it is under the limit, so
 *    two presses at the same moment cannot both pass it. Earlier hours are
 *    kept (decision 0120); only this hour's row is ever read.
 *
 * @param int $userId
 * @param int $limit  dynamicQrScanTotalsHourlyLimit()
 * @return string 'taken' | 'full' | 'not_counted' (upgrade 0026 not applied) | 'unreadable'
 */
function dynamicQrTakeScanTotalPlace(int $userId, int $limit): string
{
    try {
        // 📌 mysqli reports 1 for a new row, 2 for a raised count and 0 when
        //    the row was left as it was (the hour's limit is reached).
        $stmt = dbQuery(
            'INSERT INTO `tblScanTotalRefreshes` (`userID`, `refreshHour`, `totalsAsked`) VALUES (?, DATE_FORMAT(UTC_TIMESTAMP(), \'%Y-%m-%d %H:00:00\'), 1) '
            . 'ON DUPLICATE KEY UPDATE `totalsAsked` = IF(`totalsAsked` < ?, `totalsAsked` + 1, `totalsAsked`)',
            'ii',
            [$userId, $limit]
        );
        $changed = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        if ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1146) {
            return 'not_counted';
        }
        if (function_exists('logError')) {
            logError('warning', 'A member\'s scan totals for the hour could not be counted', 'userID: ' . $userId . ' | ' . get_class($e));
        }
        return 'unreadable';
    }

    if ($changed > 0) {
        return 'taken';
    }

    return 'full';
}

/**
 * 🕐 #212 L5: a wait in plain words ("a minute", "about 5 minutes",
 *    "about 3 hours"), rounded up. PURE.
 *
 * @param int $seconds
 * @return string
 */
function dynamicQrWaitWords(int $seconds): string
{
    if ($seconds <= 90) {
        return 'a minute';
    }
    if ($seconds <= 5400) {
        return 'about ' . (int) ceil($seconds / 60) . ' minutes';
    }

    return 'about ' . (int) ceil($seconds / 3600) . ' hours';
}

/**
 * ↩️ #212 L5: give back one place in the member's scan totals for this hour
 *    (a call held back before it was sent). Best effort.
 *
 * @param int $userId
 * @return void
 */
function dynamicQrGiveBackScanTotalPlace(int $userId): void
{
    try {
        $stmt = dbQuery(
            'UPDATE `tblScanTotalRefreshes` SET `totalsAsked` = `totalsAsked` - 1 WHERE `userID` = ? AND `refreshHour` = DATE_FORMAT(UTC_TIMESTAMP(), \'%Y-%m-%d %H:00:00\') AND `totalsAsked` > 0',
            'i',
            [$userId]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        // 🤷 Before upgrade 0026 nothing was counted; otherwise one place stays used (the safe direction).
    }
}

/**
 * 📊 Ask Go2My.Link for the total scans of this member's codes that it holds
 *    ("active", switched on or off) and were not counted in the last few
 *    minutes - at most 25, the longest-ago first. It stops at the first code
 *    Go2My.Link cannot answer about (no point waiting for every time-out),
 *    and when the member's scan totals for the hour are used up (#212 H1).
 *
 * @param int                  $userId
 * @param array<string, mixed> $options 'go2mylink' (tests)
 * @return array{ok: bool, problem: string, counted: int, notCounted: int, limit: int}
 *         problem: '' | upgrade_waiting | off | not_set_up | unreachable | slow (#190 Info 3) | unreadable
 *         | hour_used (#212 H1: limit = the hourly number)
 *         | busy (#212 L5: held back or "too many"; retryAfter = seconds to wait)
 */
function dynamicQrRefreshScanTotals(int $userId, #[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'problem' => '', 'counted' => 0, 'notCounted' => 0, 'limit' => 0, 'retryAfter' => 0];

    if (!dynamicQrUpgrade0010Ready()) {
        $summary['problem'] = 'upgrade_waiting';
        return $summary;
    }
    if (!dynamicQrMasterSwitchOn()) {
        $summary['problem'] = 'off';
        return $summary;
    }

    $go2Options = dynamicQrGo2Options($options);
    if (go2mylinkSettingsFromOptions($go2Options)['problem'] !== '') {
        $summary['problem'] = 'not_set_up';
        return $summary;
    }

    // 🏷️ #210 P4: only the codes this copy of the site made (another copy's
    //    are counted by that copy, with its own Go2My.Link details).
    $ownCopy = siteCopyRowOwnSql();

    try {
        $stmt = dbQuery(
            "SELECT `redirectID`, `shortCode` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'active' AND `suspendedAt` IS NULL AND " . linkKindSql('editable') . ' '
            . 'AND (`scanTotalAt` IS NULL OR `scanTotalAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? MINUTE))' . $ownCopy['sql'] . ' '
            . 'ORDER BY `scanTotalAt` IS NOT NULL, `scanTotalAt`, `redirectID` LIMIT ?',
            'ii' . $ownCopy['types'] . 'i',
            array_merge([$userId, CUERCODE_DYNAMIC_SCAN_FRESH_MINUTES], $ownCopy['params'], [CUERCODE_DYNAMIC_SCAN_REFRESH_BATCH])
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        $summary['problem'] = 'unreadable';
        return $summary;
    }

    $summary['ok'] = true;
    $summary['limit'] = dynamicQrScanTotalsHourlyLimit();
    // ⏱️ Round-eleven review, Info 3 (#190): a slow (but answering) link
    //    service cannot keep the member waiting for 25 answers: after
    //    CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET seconds the rest wait for the next press.
    $deadline = microtime(true) + CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET;
    foreach ($rows as $index => $row) {
        if ($index > 0 && microtime(true) > $deadline) {
            $summary['problem']    = 'slow';
            $summary['notCounted'] = count($rows) - $index;
            break;
        }
        // 🚦 #212 H1: each total is one call from the minute every member
        //    shares, so a member may ask for only so many an hour. The place
        //    is taken BEFORE the call (counted even if Go2My.Link fails).
        $place = dynamicQrTakeScanTotalPlace($userId, $summary['limit']);
        if ($place === 'full' || $place === 'unreadable') {
            $summary['problem']    = 'hour_used';
            if ($place === 'unreadable') {
                $summary['problem'] = 'unreadable';
            }
            $summary['notCounted'] = count($rows) - $index;
            break;
        }
        $total = go2mylinkScanTotal((string) $row['shortCode'], $go2Options);
        if ($total['ok'] !== true) {
            // 🛑 Go2My.Link cannot answer: the rest are left for later.
            $summary['problem']    = 'unreachable';
            $summary['notCounted'] = count($rows) - $index;
            // ⏳ #212 L5: held back by CueRCode's own pacing (or Go2My.Link
            //    said "too many"): nothing is wrong with the connection, so
            //    the member is told to wait, not that it is unreachable. A
            //    call that was never sent gives its place in the hour back.
            if ($total['reason'] === 'paced' || $total['reason'] === 'rate_limited') {
                $summary['problem']    = 'busy';
                $summary['retryAfter'] = max(1, (int) $total['retryAfter']);
                if ($total['reason'] === 'paced') {
                    dynamicQrGiveBackScanTotalPlace($userId);
                }
            }
            break;
        }
        dynamicQrNoteScanTotal((int) $row['redirectID'], (int) $total['data']['total'], (string) $total['data']['since']);
        $summary['counted']++;
    }

    return $summary;
}

// ==============================================================================
// 🎨 A picture for a code (also one settled later)
// ==============================================================================

/**
 * 🎨 Draw a new picture of one of the caller's codes, in the chosen format.
 *    For a code whose create answer was lost and which the cron tidy step
 *    finished later (it has no picture), or for a picture in another format.
 *    In this order:
 *      1. the code exists AND belongs to the caller (404 NOT_FOUND otherwise);
 *      2. the account is active with a confirmed email (403 EMAIL_NOT_CONFIRMED);
 *      3. the master switch is on (503 DYNAMIC_QR_UNAVAILABLE);
 *      4. the format is one offered (400 INVALID_FORMAT);
 *      5. the code is working: suspended 409 REDIRECT_SUSPENDED, anything else
 *         409 DYNAMIC_CODE_NOT_ACTIVE (only a working code is ever drawn);
 *      6. dynamicQrDrawPicture() draws it and links it to the code.
 *
 * @param int                  $callerUserId Resolved from the sign-in
 * @param string               $uuid         The code's redirectUUID
 * @param string               $format       png | svg | pdf
 * @return array Outcome (dynamicQrOutcome()); row = the code, extra.picture_uuid on success
 */
function dynamicQrDrawPictureForOwner(int $callerUserId, string $uuid, string $format): array
{
    if (!isValidRedirectUuid($uuid)) {
        return dynamicQrOutcome(false, ['httpCode' => 404, 'errorCode' => 'NOT_FOUND', 'message' => 'That dynamic code could not be found.']);
    }

    $row = fetchRedirectRowByUuid($uuid);
    if ($row === null || !redirectIsWritableBy(dynamicQrOwnerOf($row), null, $callerUserId)) {
        return dynamicQrOutcome(false, ['httpCode' => 404, 'errorCode' => 'NOT_FOUND', 'message' => 'That dynamic code could not be found.']);
    }

    // 🏷️ #210 P4: only the copy of the site that made a code draws it (its
    //    short-link address and Go2My.Link link are that copy's).
    $foreign = dynamicQrForeignCopyFacts($row);
    if ($foreign !== null) {
        return dynamicQrOutcome(false, $foreign);
    }

    if (!dynamicQrAccountMayChangeCodes(dynamicQrLoadAccount($callerUserId))) {
        return dynamicQrOutcome(false, ['httpCode' => 403, 'errorCode' => 'EMAIL_NOT_CONFIRMED', 'message' => 'Dynamic codes need an active account with a confirmed email address.']);
    }

    if (!dynamicQrMasterSwitchOn()) {
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'DYNAMIC_QR_UNAVAILABLE', 'message' => 'Dynamic codes are not available just now. Please try again later.']);
    }

    if (!in_array($format, CUERCODE_DYNAMIC_PICTURE_FORMATS, true)) {
        return dynamicQrOutcome(false, ['httpCode' => 400, 'errorCode' => 'INVALID_FORMAT', 'message' => 'Choose PNG, SVG or PDF for the picture.']);
    }

    if (dynamicQrRowIsSuspended($row)) {
        return dynamicQrOutcome(false, ['httpCode' => 409, 'errorCode' => 'REDIRECT_SUSPENDED', 'message' => 'This dynamic code has been suspended, so its picture cannot be made.']);
    }
    if (!dynamicQrRowIsPrintable($row)) {
        return dynamicQrOutcome(false, ['httpCode' => 409, 'errorCode' => 'DYNAMIC_CODE_NOT_ACTIVE', 'message' => 'This dynamic code is switched off or not ready yet, so its picture cannot be made.']);
    }

    // 🎨 Decision 0054: drawn from the style kept with the code, checked
    //    again now (a style that no longer passes is replaced by the plain
    //    style, and the member is told).
    loadQRGenerationFunctions();
    // 🔐 Decision 0113: a style that cannot be decrypted draws nothing (never
    //    the plain style in its place).
    try {
        $styled = dynamicQrStyleCustomization(dynamicQrStyleTextOf((int) $row['redirectID']), $format);
    } catch (ContentStoreException $e) {
        if (function_exists('logError')) {
            logError('error', 'A saved style could not be decrypted', 'redirectID: ' . (int) $row['redirectID']);
        }
        return dynamicQrOutcome(false, ['httpCode' => 503, 'errorCode' => 'CONTENT_UNREADABLE', 'message' => 'The style saved with this code cannot be read at the moment, so no picture was made. Please try again later.'], [], 0, $row);
    }
    $customization = $styled['customization'];
    $problem       = validateCustomization($customization);
    if ($problem !== null) {
        return dynamicQrOutcome(false, ['httpCode' => 400, 'errorCode' => 'INVALID_CUSTOMIZATION', 'message' => $problem]);
    }

    // 🚦 Round-eleven review, Low 5 (#190): at most so many new pictures an
    //    hour for one member (each is drawn and stored on the server); a
    //    Global Admin setting (#195 L3). #195 L3: counted, and this picture
    //    recorded, UNDER the member's lock (dynamicQrDrawPicture()), so
    //    requests at the same moment cannot all pass the count.
    $drawn = dynamicQrDrawPicture($row, $customization, ['uuid' => (string) $row['redirectUUID'], 'format' => $format, 'styled' => $styled['styled']]);
    if ($drawn['success'] !== true) {
        if (isset($drawn['limit']) && is_int($drawn['limit'])) {
            return dynamicQrOutcome(false, ['httpCode' => 429, 'errorCode' => 'PICTURE_LIMIT_REACHED', 'message' => 'You have made ' . $drawn['limit'] . ' new pictures in the last hour, which is the most at a time. Your codes keep working, and the pictures you already made can still be downloaded. Please try again later.'], [], 600);
        }
        if (isset($drawn['busy']) && $drawn['busy'] === true) {
            return dynamicQrOutcome(false, ['httpCode' => 429, 'errorCode' => 'DYNAMIC_LOCK_BUSY', 'message' => 'Another request for your account is being dealt with. Please try again in a moment.'], [], CUERCODE_DYNAMIC_LOCK_RETRY_AFTER_SECONDS);
        }
        return dynamicQrOutcome(false, ['httpCode' => 500, 'errorCode' => 'GENERATION_FAILED', 'message' => 'The picture could not be made just now. Please try again.']);
    }

    $ready = 'The picture is ready. Download it below.';
    if ($styled['problem'] !== '') {
        $ready = 'The picture is ready, in the plain style: ' . $styled['problem'] . ' Download it below.';
    }
    // 📐 Decision 0070 (#207): for example a kept size over the picture cap.
    if (isset($drawn['notes']) && is_array($drawn['notes']) && $drawn['notes'] !== []) {
        $ready .= ' ' . implode(' ', $drawn['notes']);
    }

    return dynamicQrOutcome(true, ['httpCode' => 200, 'errorCode' => '', 'message' => $ready], ['picture_uuid' => (string) $drawn['uuid'], 'styled' => $styled['styled']], 0, $row);
}

/**
 * 🚦 Most new pictures of their dynamic codes one member may have drawn in
 *    an hour: the Global Admin setting (/admin/settings/, dynamic QR codes),
 *    1 to 1000, or CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT until one is saved
 *    (#195 L3).
 *
 * @return int
 */
function dynamicQrPictureHourlyLimit(): int
{
    $raw = '';
    if (function_exists('getConfig')) {
        $raw = trim((string) getConfig(CUERCODE_SETTING_PICTURES_PER_HOUR, ''));
    }
    if (preg_match('/^[0-9]{1,4}$/D', $raw) === 1 && (int) $raw >= 1 && (int) $raw <= 1000) {
        return (int) $raw;
    }

    return CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT;
}

/**
 * 🔢 How many pictures of this member's dynamic codes were drawn in the last
 *    hour (from the activity log's "dynamic_code_picture" entries, one per
 *    picture), or null when it cannot be read (then the limit is not applied:
 *    a picture is no danger to anyone, and drawing would fail too).
 *
 * @param int $userId
 * @return int|null
 */
function dynamicQrPicturesDrawnLastHour(int $userId): ?int
{
    try {
        $stmt = dbQuery(
            "SELECT COUNT(*) AS `drawn` FROM `tblActivityLog` AS `a` INNER JOIN `tblQRRedirects` AS `r` ON `r`.`redirectID` = `a`.`entityID` "
            . "WHERE `a`.`activityType` = 'dynamic_code_picture' AND `a`.`entityType` = 'redirect' AND `r`.`ownerUserID` = ? AND `a`.`createdAt` >= DATE_SUB(NOW(), INTERVAL 1 HOUR) AND " . linkKindSql('editable', 'r'),
            'i',
            [$userId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['drawn'];
}

// ==============================================================================
// 📮 The page's form posts
// ==============================================================================

/**
 * 📮 Carry out one form post from "My dynamic codes" (or the generator's
 *    "Dynamic (editable) link" form) for the signed-in member. The caller has
 *    already checked the CSRF token. Every change goes through the API's own
 *    flows (see the file header).
 *
 *   action=create       destination_url, picture_format, style_json (optional; decision 0054)
 *   action=destination  uuid, destination_url
 *   action=switch_off   uuid
 *   action=switch_on    uuid
 *   action=picture      uuid, picture_format
 *   action=scans        (no fields)
 *
 * @param int                  $userId  Resolved from the sign-in (never from the post)
 * @param array<string, mixed> $post    The form fields
 * @param array<string, mixed> $options 'go2mylink' and 'linkSafety' (tests only)
 * @return array{success: bool, text: string, uuid: string, errorCode: string}
 *         uuid: the code the message is about ('' for none)
 */
function dynamicQrMemberAction(int $userId, array $post, #[\SensitiveParameter] array $options = []): array
{
    $answer = static function (bool $success, string $text, string $uuid = '', string $errorCode = ''): array {
        return ['success' => $success, 'text' => $text, 'uuid' => $uuid, 'errorCode' => $errorCode];
    };

    $action = '';
    if (isset($post['action']) && is_string($post['action'])) {
        $action = $post['action'];
    }
    $uuid = '';
    if (isset($post['uuid']) && is_string($post['uuid'])) {
        $uuid = strtolower(trim($post['uuid']));
    }
    $format = 'png';
    if (isset($post['picture_format']) && is_string($post['picture_format'])) {
        $format = strtolower(trim($post['picture_format']));
    }
    $destination = '';
    if (isset($post['destination_url']) && is_string($post['destination_url'])) {
        $destination = trim($post['destination_url']);
    }

    if ($action === 'create') {
        if ($destination === '') {
            return $answer(false, 'Type the web address the code should send people to.', '', 'MISSING_FIELD');
        }
        if (!in_array($format, CUERCODE_DYNAMIC_PICTURE_FORMATS, true)) {
            return $answer(false, 'Choose PNG, SVG or PDF for the picture.', '', 'INVALID_FORMAT');
        }
        // 🎨 Decision 0054: the style chosen on the generator page (sent by
        //    its form as style_json), checked BEFORE the code is made, so a
        //    style that would be refused never takes a place. No style = the
        //    plain style.
        $styleField = null;
        if (array_key_exists('style_json', $post)) {
            $styleField = $post['style_json'];
        }
        $styleCheck = dynamicQrStyleFromPostedText($styleField, $format);
        if ($styleCheck['ok'] !== true) {
            return $answer(false, (string) $styleCheck['message'] . ' No dynamic code was made.', '', (string) $styleCheck['errorCode']);
        }
        $options['style'] = $styleCheck['style'];
        $made = createDynamicRedirectForOwner($userId, $destination, $options);
        if ($made['ok'] !== true) {
            $about = '';
            if (isset($made['extra']['redirect_uuid']) && is_string($made['extra']['redirect_uuid'])) {
                $about = $made['extra']['redirect_uuid'];
            }
            return $answer(false, (string) $made['message'], $about, (string) $made['errorCode']);
        }
        $code    = (string) $made['row']['redirectUUID'];
        // ⏳ #185: waiting for its link-safety check - no picture yet.
        if ((int) $made['httpCode'] === 202) {
            return $answer(true, (string) $made['message'], $code);
        }
        $picture = dynamicQrDrawPictureForOwner($userId, $code, $format);
        if ($picture['ok'] !== true) {
            return $answer(true, 'Your dynamic code is working, but its picture could not be made just now. Use "Make the picture" below to try again.', $code);
        }
        return $answer(true, 'Your dynamic code is working. Download its picture below.', $code);
    }

    if ($action === 'destination' || $action === 'switch_off' || $action === 'switch_on') {
        $body = [];
        if ($action === 'destination') {
            if ($destination === '') {
                return $answer(false, 'Type the new web address the code should send people to.', $uuid, 'MISSING_FIELD');
            }
            $body['destination_url'] = $destination;
        } elseif ($action === 'switch_off') {
            $body['active'] = false;
        } else {
            $body['active'] = true;
        }

        $changed = dynamicQrChangeForOwner($userId, $uuid, $body, $options);
        if ($changed['ok'] !== true) {
            $message = (string) $changed['message'];
            if ($changed['errorCode'] === 'NOT_FOUND' || $changed['errorCode'] === 'INVALID_UUID') {
                $message = 'That dynamic code could not be found.';
            }
            return $answer(false, $message, $uuid, (string) $changed['errorCode']);
        }
        if ($changed['message'] === 'Nothing was different, so nothing was changed.') {
            return $answer(true, 'Nothing was different, so nothing was changed.', $uuid);
        }
        // ⏳ #185: the change waits for its link-safety check; the code keeps
        //    its current destination (or stays off) until then.
        if ((int) $changed['httpCode'] === 202) {
            return $answer(true, (string) $changed['message'], $uuid);
        }
        if ($action === 'destination') {
            return $answer(true, 'The destination is changed. People who scan the code now go to the new address.', $uuid);
        }
        if ($action === 'switch_off') {
            return $answer(true, 'The code is switched off. People who scan it now see a page saying it is not in use.', $uuid);
        }
        return $answer(true, 'The code is switched on again. People who scan it go to its destination.', $uuid);
    }

    if ($action === 'picture') {
        $picture = dynamicQrDrawPictureForOwner($userId, $uuid, $format);
        return $answer($picture['ok'] === true, (string) $picture['message'], $uuid, (string) $picture['errorCode']);
    }

    if ($action === 'scans') {
        $scans = dynamicQrRefreshScanTotals($userId, $options);
        if ($scans['ok'] !== true) {
            if ($scans['problem'] === 'off') {
                return $answer(false, 'Dynamic codes are not available just now, so the scans could not be counted.', '', 'DYNAMIC_QR_UNAVAILABLE');
            }
            return $answer(false, 'The scans could not be counted just now. Please try again later.', '', 'SERVICE_UNAVAILABLE');
        }
        // ⏳ #212 L5: held back - the link service is busy, not unreachable.
        if ($scans['problem'] === 'busy') {
            return $answer($scans['counted'] > 0, 'The link service is busy just now, so ' . (int) $scans['notCounted'] . ' code(s) were not counted. Please press "Update scan totals" again in ' . dynamicQrWaitWords((int) $scans['retryAfter']) . '.', '', 'LINK_SERVICE_BUSY');
        }
        if ($scans['problem'] === 'unreachable') {
            return $answer(false, 'The link service could not be reached, so ' . (int) $scans['notCounted'] . ' code(s) were not counted. Please try again in a few minutes.', '', 'LINK_SERVICE_UNREACHABLE');
        }
        if ($scans['problem'] === 'slow') {
            return $answer(true, 'The link service was slow, so ' . (int) $scans['notCounted'] . ' code(s) were not counted this time. Press "Update scan totals" again to count the rest.');
        }
        // 🚦 #212 H1: the member's scan totals for this hour are used up.
        if ($scans['problem'] === 'hour_used') {
            return $answer($scans['counted'] > 0, 'You can update up to ' . (int) $scans['limit'] . ' scan totals an hour, and this hour\'s are used up, so ' . (int) $scans['notCounted'] . ' code(s) were not counted. The number starts again at the beginning of each hour (UTC).', '', 'SCAN_TOTALS_HOUR_USED');
        }
        if ($scans['problem'] === 'unreadable') {
            return $answer(false, 'The scans could not be counted just now. Please try again later.', '', 'SERVICE_UNAVAILABLE');
        }
        if ($scans['counted'] === 0) {
            return $answer(true, 'The scan totals are up to date.');
        }
        return $answer(true, 'The scan totals are updated.');
    }

    return $answer(false, 'That request was not recognised. Please reload the page and try again.', '', 'INVALID_REQUEST');
}

// ==============================================================================
// 🗑️ Deleting the account: what happens to the member's dynamic codes (decision 0050, #184)
// ==============================================================================
//
// The member chooses, for ALL their codes at once: switched off now (the
// default), or kept working for 30 days, 90 days, 1 year, or for ever. In
// order:
//   1. eraseUserAccount() (fn_api_account.php) checks the choice, holds the
//      member's per-person dynamic-code lock (so a change of theirs still on
//      its way cannot land after the deletion), and inside its ONE
//      transaction calls dynamicQrMarkOwnerErased(): each code keeps when its
//      owner left, the choice, and when it is to be switched off; the earlier
//      destination copy is removed and the code's pictures are set aside.
//      Go2My.Link is never called inside the transaction.
//   2. Straight after, for "switch off", a few codes are switched off at once
//      (dynamicQrApplyErasureSwitchOffs(), stopping at the first that
//      Go2My.Link cannot take); every other one, and every kept code when its
//      time comes, is switched off by the every-minute cron job - so a
//      Go2My.Link that cannot be reached at deletion only delays it.
//   3. Switching off = Go2My.Link points the short address at CueRCode's
//      neutral /unavailable/ page (lead choice L2), then the code is marked
//      off here and its destination is removed (it can never be switched on
//      again: nobody owns it). A code suspended for abuse stays suspended:
//      nothing is sent (the takedown already points it at the neutral page),
//      it is marked off so lifting the suspension later keeps it off, and its
//      destination is kept as part of the abuse record. A code still being
//      set up waits for the tidy step; a held code whose link is not proved
//      ours waits for an admin (nothing is ever sent to a link that may be
//      someone else's).
//   4. A kept code keeps working as it was: it can be reported, the daily
//      link-safety re-check keeps checking it, and it can be suspended.
//      Nobody is emailed about it (the account's address is gone).
// ==============================================================================

/** @var array<string, string> The choices, each with the date step after which the code is switched off ('' = at once, 'never' = for ever). */
if (!defined('CUERCODE_ERASURE_DYNAMIC_CHOICES')) {
    define('CUERCODE_ERASURE_DYNAMIC_CHOICES', [
        'switch_off'   => '',
        'keep_30_days' => '+30 days',
        'keep_90_days' => '+90 days',
        'keep_1_year'  => '+1 year',
        'keep_forever' => 'never',
    ]);
}

/** @var string The choice when none is given (decision 0050: switched off). */
if (!defined('CUERCODE_ERASURE_DYNAMIC_DEFAULT')) {
    define('CUERCODE_ERASURE_DYNAMIC_DEFAULT', 'switch_off');
}

/** @var int Most codes the cron step switches off in one run (bounds the calls to Go2My.Link). */
if (!defined('CUERCODE_ERASURE_SWITCH_OFF_BATCH')) {
    define('CUERCODE_ERASURE_SWITCH_OFF_BATCH', 25);
}

/** @var int Most codes switched off at once while the member waits for the deletion to finish (the rest go to the cron step). */
if (!defined('CUERCODE_ERASURE_SWITCH_OFF_AT_ONCE')) {
    define('CUERCODE_ERASURE_SWITCH_OFF_AT_ONCE', 3);
}

/**
 * 🗳️ Each choice in the words the deletion screen shows. PURE.
 *
 * @return array<string, array{label: string, help: string}>
 */
function dynamicQrErasureChoiceLabels(): array
{
    return [
        'switch_off'   => ['label' => 'Switch them off now', 'help' => 'People who scan them see a page saying the code is not in use.'],
        'keep_30_days' => ['label' => 'Keep them working for 30 days, then switch them off', 'help' => 'They keep sending people to their destinations until then.'],
        'keep_90_days' => ['label' => 'Keep them working for 90 days, then switch them off', 'help' => 'They keep sending people to their destinations until then.'],
        'keep_1_year'  => ['label' => 'Keep them working for 1 year, then switch them off', 'help' => 'They keep sending people to their destinations until then.'],
        'keep_forever' => ['label' => 'Keep them working for ever', 'help' => 'Nobody will be able to change where they go or switch them off, because your account will be gone.'],
    ];
}

/**
 * 🗳️ The choice from a form field or a JSON value: one of the five words
 *    exactly, or null when it is anything else. PURE.
 *
 * @param mixed $value
 * @return string|null
 */
function dynamicQrErasureChoiceFrom(mixed $value): ?string
{
    if (!is_string($value) || !array_key_exists($value, CUERCODE_ERASURE_DYNAMIC_CHOICES)) {
        return null;
    }

    return $value;
}

/**
 * ⏰ When codes are to be switched off for a choice made at $now (UTC,
 *    "Y-m-d H:i:s"), or null for "for ever". "1 year" is a calendar year.
 *    PURE.
 *
 * @param string $choice A word from CUERCODE_ERASURE_DYNAMIC_CHOICES
 * @param int    $now    Unix time of the deletion
 * @return string|null
 */
function dynamicQrErasureDueAt(string $choice, int $now): ?string
{
    $step = CUERCODE_ERASURE_DYNAMIC_DEFAULT;
    if (array_key_exists($choice, CUERCODE_ERASURE_DYNAMIC_CHOICES)) {
        $step = CUERCODE_ERASURE_DYNAMIC_CHOICES[$choice];
    } else {
        $step = CUERCODE_ERASURE_DYNAMIC_CHOICES[CUERCODE_ERASURE_DYNAMIC_DEFAULT];
    }

    if ($step === 'never') {
        return null;
    }

    $moment = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('UTC'));
    if ($step !== '') {
        $moment = $moment->modify($step);
    }

    return $moment->format('Y-m-d H:i:s');
}

/**
 * 🗑️ Record the owner's deletion on every one of their codes. Called ONLY
 *    inside eraseUserAccount()'s transaction, while the member's per-person
 *    lock is held. Throws on a database problem (the transaction is then
 *    rolled back and nothing is deleted).
 *
 *   - ownerErasedAt, erasureChoice and erasureSwitchOffDueAt are set;
 *   - the earlier destination copy (previousDestinationURL) is removed - only
 *     the destination in use is needed to forward scans;
 *   - every picture of these codes is set aside (nobody can download it now);
 *   - the style kept with each code is removed (decision 0054).
 *
 * Due NOW, whatever the choice (round-eleven review, Low 4, #190): a code
 * there is nothing to keep working for - one its owner had switched off
 * (nobody can switch it on again), and one never made or still waiting for
 * its first check (its waiting check is cancelled below) - so its
 * destination is removed by the next switch-off step, as privacy notice
 * section 7.2 says, instead of being kept for the chosen period.
 * "Now" is the DATABASE's clock (UTC_TIMESTAMP(); Info 2): the switch-off
 * step compares with that clock, so a web server whose clock runs ahead can
 * no longer leave a "switch off now" code waiting.
 *
 * @param int    $userId
 * @param string $choice A word from CUERCODE_ERASURE_DYNAMIC_CHOICES
 * @param int    $now    Unix time of the deletion
 * @return int The number of codes marked
 */
function dynamicQrMarkOwnerErased(int $userId, string $choice, int $now): int
{
    $due    = dynamicQrErasureDueAt($choice, $now);
    // 🎨 Decision 0054: the kept style (and any uploaded logo in it) goes
    //    now - no picture can be drawn after the deletion.
    $styleSql = '';
    if (dynamicQrUpgrade0015Ready()) {
        $styleSql = ', `styleJSON` = NULL';
    }
    $offNow = 0;
    if (dynamicQrErasureChoiceFrom($choice) === CUERCODE_ERASURE_DYNAMIC_DEFAULT) {
        $offNow = 1;
    }

    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` /* any kind of link */ SET `ownerErasedAt` = ?, `erasureChoice` = ?, '
        . "`erasureSwitchOffDueAt` = CASE WHEN ? = 1 OR (`isActive` = 0 AND `suspendedAt` IS NULL AND COALESCE(`disabledReason`, '') = 'owner') "
        . "OR `syncState` NOT IN ('active', 'pending', 'unconfirmed') THEN UTC_TIMESTAMP() ELSE ? END, "
        . '`previousDestinationURL` = NULL' . $styleSql . ' '
        . 'WHERE `ownerUserID` = ? AND `ownerErasedAt` IS NULL',
        'ssisi',
        [gmdate('Y-m-d H:i:s', $now), $choice, $offNow, $due, $userId]
    );
    $marked = (int) $stmt->affected_rows;
    $stmt->close();

    // 🖼️ Only pictures that are nobody else's (the same rule as
    //    accountEraseCodeContent()).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $sql    = 'UPDATE `tblQRCodes` AS `q` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`qrID` = `q`.`qrID` '
        . 'SET `q`.`deletedAt` = NOW() WHERE `r`.`ownerUserID` = ? AND `q`.`deletedAt` IS NULL '
        . 'AND (`q`.`userID` IS NULL OR `q`.`userID` = ?)';
    $values = [$userId, $userId];
    if (qrMadeByColumnReady()) {
        $sql     .= ' AND (`q`.`madeByUserID` IS NULL OR `q`.`madeByUserID` = ?)';
        $values[] = $userId;
    }
    $pictures = dbQuery($sql, str_repeat('i', count($values)), $values);
    $pictures->close();

    // ⏳ #185: their changes still waiting for a link-safety check are never
    //    made (nobody owns the codes now; each keeps its checked
    //    destination); destinations that already went live are still
    //    checked. Their trust ends with the account.
    if (!function_exists('linkCheckCancelWaiting')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }
    linkCheckCancelWaiting('owner', $userId, 'account_deleted');
    // 🧹 #193 L4: and the closed entries of their codes go now (their
    //    addresses are not kept after the deletion; a live one still
    //    waiting for its check stays until it is checked).
    linkCheckForgetClosedForErasedOwners(5000, $userId);
    if (linkCheckUpgrade0013Ready()) {
        // 🗃️ Decision 0120: the record stays, flagged. Only "trusted" ever
        //    counts as trust. The administrator's words about the person go.
        // 🗓️ #237: dated only when it was not removed before (upgrade 0062).
        $removedAt = '';
        if (recordColumnReady('tblLinkTrust', 'removedAt') === true) {
            $removedAt = "`removedAt` = CASE WHEN `status` = 'removed' THEN `removedAt` ELSE UTC_TIMESTAMP() END, ";
        }
        $trust = dbQuery('UPDATE `tblLinkTrust` SET ' . $removedAt . "`status` = 'removed', `reason` = 'The account was erased', `changedByUserID` = NULL WHERE `subjectType` = 'user' AND `subjectID` = ?", 'i', [$userId]);
        $trust->close();
    }

    // 🔐 Decision 0132: empty the encrypted addresses kept for this member,
    //    except those their links still need until they are switched off; and
    //    the plain ones in log lines written before addresses were encrypted.
    // 🔗 Short links of web-link codes: those not to be kept working end now,
    //    and this empties every address of the account nothing needs.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    webLinkEndErased($userId);
    linkAddressForgetForUser($userId);
    linkAddressEmptyLogLinesOf($userId);

    return $marked;
}

/**
 * 🧭 What the switch-off step does with one due code. PURE.
 *
 *   done      - nothing on Go2My.Link sends people anywhere (never made, or
 *               "failed"): marked switched off here;
 *   suspended - suspended: nothing is sent (the takedown handles Go2My.Link);
 *               marked off here, so a later lift keeps it off;
 *   wait      - still being set up: the tidy step settles it first;
 *   admin     - held, and its link is not proved ours: an admin deals with it;
 *   send      - Go2My.Link holds it: point it at the neutral page.
 *
 * @param array<string, mixed> $row
 * @return string
 */
function dynamicQrErasureActionFor(array $row): string
{
    if (dynamicQrRowIsSuspended($row)) {
        return 'suspended';
    }

    $state = '';
    if (isset($row['syncState']) && is_string($row['syncState'])) {
        $state = $row['syncState'];
    }
    if ($state === 'pending') {
        return 'wait';
    }
    if ($state === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
        return 'send';
    }
    if ($state === 'unconfirmed') {
        if (dynamicQrRemoteLinkIsOurs($row)) {
            return 'send';
        }
        return 'admin';
    }

    return 'done';
}

/**
 * ✅ Mark one code switched off for its owner's deletion. The switched-off
 *    reason "owner" is set unless it already has one (abuse or admin stay).
 *
 * @param int  $redirectId
 * @param bool $removeDestination True to remove the destination too (not for a suspended code)
 * @param bool $clearSyncNote     True after a confirmed answer from Go2My.Link about an "active" code
 * @return bool True when the row was changed
 */
function dynamicQrErasureMarkSwitchedOff(int $redirectId, bool $removeDestination, bool $clearSyncNote): bool
{
    $extra = '';
    if ($removeDestination) {
        $extra .= ", `destinationURL` = '', `previousDestinationURL` = NULL";
    }
    if ($clearSyncNote) {
        $extra .= ", `lastSyncError` = NULL";
    }

    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` /* any kind of link */ SET ' . recordSwitchDateSql('tblQRRedirects', false) . "`isActive` = 0, `disabledReason` = COALESCE(`disabledReason`, 'owner'), `erasureSwitchedOffAt` = UTC_TIMESTAMP()" . $extra . ' '
        . 'WHERE `redirectID` = ? AND `erasureSwitchedOffAt` IS NULL',
        'i',
        [$redirectId]
    );
    $changed = ($stmt->affected_rows === 1);
    $stmt->close();
    // 🧹 Decision 0132: and the encrypted copies nothing refers to any more.
    linkAddressForgetUnusedQuietly($redirectId);

    return $changed;
}

/**
 * 🔎 One code with the deletion columns (upgrade 0011), or null.
 *
 * @param int $redirectId
 * @return array<string, mixed>|null
 */
function dynamicQrLoadErasureRow(int $redirectId): ?array
{
    $stmt = dbQuery(
        'SELECT ' . dynamicQrRowColumns() . ', `ownerErasedAt`, `erasureChoice`, `erasureSwitchOffDueAt`, `erasureSwitchedOffAt`, '
        . '(`erasureSwitchOffDueAt` IS NOT NULL AND `erasureSwitchOffDueAt` <= UTC_TIMESTAMP()) AS `erasureDue` '
        . 'FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1',
        'i',
        [$redirectId]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * 🔌 Switch off one due code, called ONLY while its owner's per-person lock
 *    is held (so a lift or a takedown cannot be sent at the same moment).
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $go2Options
 * @param string               $go2Problem '' when Go2My.Link may be called; otherwise why not
 * @return array{outcome: string, reason: string} outcome: off | waiting | admin | failed | not_due
 */
function dynamicQrApplyErasureSwitchOffLocked(int $redirectId, #[\SensitiveParameter] array $go2Options, string $go2Problem): array
{
    $row = dynamicQrLoadErasureRow($redirectId);
    if ($row === null || $row['erasureSwitchedOffAt'] !== null || (int) $row['erasureDue'] !== 1) {
        return ['outcome' => 'not_due', 'reason' => ''];
    }
    // 🏷️ #210 P5: only the copy that made the code can reach its link on
    //    Go2My.Link; another copy leaves it for that copy's job.
    if (siteCopyRowForeignRefusal($row) !== '') {
        return ['outcome' => 'waiting', 'reason' => 'other_copy'];
    }

    // 🔗 The short link of a web-link code is ended for good. The every-minute
    //    job tells Go2My.Link and has it erased there (webLinkTidy()).
    if (isset($row['linkKind']) && $row['linkKind'] === 'automatic') {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
        webLinkEndErased(null, $redirectId, true);
        return ['outcome' => 'off', 'reason' => 'web_link_ended'];
    }

    $action = dynamicQrErasureActionFor($row);
    if ($action === 'wait') {
        return ['outcome' => 'waiting', 'reason' => 'pending'];
    }
    if ($action === 'admin') {
        return ['outcome' => 'admin', 'reason' => (string) $row['lastSyncError']];
    }
    if ($action === 'suspended') {
        dynamicQrErasureMarkSwitchedOff($redirectId, false, false);
        return ['outcome' => 'off', 'reason' => 'suspended'];
    }
    if ($action === 'done') {
        dynamicQrErasureMarkSwitchedOff($redirectId, true, false);
        return ['outcome' => 'off', 'reason' => 'nothing_on_go2mylink'];
    }

    // 🌐 send: Go2My.Link holds it, so point it at the neutral page FIRST.
    if ($go2Problem !== '') {
        return ['outcome' => 'waiting', 'reason' => $go2Problem];
    }
    $shortCode = (string) $row['shortCode'];
    $siteUrl   = '';
    if (function_exists('getConfig')) {
        $siteUrl = (string) getConfig('site_url', '');
    }
    $target = dynamicQrUnavailablePageUrl($siteUrl, $shortCode);
    if ($target === '') {
        return ['outcome' => 'failed', 'reason' => 'no_site_url'];
    }

    $result    = go2mylinkUpdateDestination($shortCode, $target, $go2Options);
    $confirmed = ($result['ok'] === true && $result['data']['destinationUrl'] === $target);

    if (!$confirmed && $result['ok'] !== true && $result['reason'] === 'not_found') {
        // 🤷 Go2My.Link has no such link: nothing sends people anywhere.
        dynamicQrErasureMarkSwitchedOff($redirectId, true, false);
        return ['outcome' => 'off', 'reason' => 'not_found'];
    }
    if (!$confirmed && ($result['ok'] === true || $result['outcomeUnknown'] === true)) {
        // 🤷 The answer was lost or odd: look the link up.
        $lookup = go2mylinkLookupLink($shortCode, $go2Options);
        if ($lookup['ok'] === true && $lookup['data']['destinationUrl'] === $target) {
            $confirmed = true;
        }
    }
    if (!$confirmed) {
        if ((string) $row['syncState'] === CUERCODE_DYNAMIC_QR_STATE_ACTIVE) {
            dynamicQrNoteSyncError($redirectId, (string) $result['reason']);
        }
        return ['outcome' => 'failed', 'reason' => (string) $result['reason']];
    }

    dynamicQrErasureMarkSwitchedOff($redirectId, true, ((string) $row['syncState'] === CUERCODE_DYNAMIC_QR_STATE_ACTIVE));

    return ['outcome' => 'off', 'reason' => ''];
}

/**
 * 🔁 Switch off every code whose owner deleted their account and whose time
 *    has come (the every-minute cron job's step, and the deletion itself for
 *    "switch off"). At most 25 a run, the longest-due first. Codes still being
 *    set up, and held codes not proved ours, are not picked (they cannot
 *    move on by themselves, so they never block the others); they are counted.
 *    Go2My.Link is only called when this copy of the site knows which copy
 *    it is (siteCopyCurrent(), #210 P1) and Go2My.Link is set up; codes that
 *    need no call are still switched off here.
 *
 * @param array<string, mixed> $options 'userId' (only this owner's codes), 'batch', 'stopAtFirstFailure' (bool), 'timeBudget' (seconds, #190),
 *                                      'go2mylink', 'siteCopy' (tests)
 * @return array{ok: bool, skipped: string, looked: int, off: int, waiting: int, admin: int, failed: int, stuck: int}
 *         stuck: due codes left for the tidy step or an admin
 */
function dynamicQrApplyErasureSwitchOffs(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 0];

    if (!function_exists('dbQuery')) {
        return $summary;
    }
    if (!dynamicQrUpgrade0011Ready()) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }
    if (!function_exists('dynamicQrCronCopyProblem')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
    }

    $batch = CUERCODE_ERASURE_SWITCH_OFF_BATCH;
    if (isset($options['batch']) && is_int($options['batch']) && $options['batch'] > 0) {
        $batch = $options['batch'];
    }
    $ownerSql   = '';
    $types      = '';
    $parameters = [];
    if (isset($options['userId']) && is_int($options['userId'])) {
        $ownerSql     = ' AND `ownerUserID` = ?';
        $types       .= 'i';
        $parameters[] = $options['userId'];
    }
    // 🏷️ #210 P5: only this copy's codes. A deleted member's codes made on
    //    another copy are switched off by that copy's every-minute job, with
    //    its own Go2My.Link details (the live copy's alerts say so when one
    //    stays waiting, dynamicQrCopyJobsWatch()).
    $ownCopy      = siteCopyRowOwnSql();
    $ownerSql    .= $ownCopy['sql'];
    $types       .= $ownCopy['types'];
    $parameters   = array_merge($parameters, $ownCopy['params']);

    // 🧑‍🔧 Not picked: still being set up, or held and not proved ours.
    $proved       = CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS;
    $placeholders = implode(', ', array_fill(0, count($proved), '?'));
    $dueSql = '`erasureSwitchOffDueAt` IS NOT NULL AND `erasureSwitchOffDueAt` <= UTC_TIMESTAMP() AND `erasureSwitchedOffAt` IS NULL' . $ownerSql;
    $movableSql = " AND (`suspendedAt` IS NOT NULL OR COALESCE(`disabledReason`, '') IN ('abuse', 'admin') OR (`syncState` <> 'pending' "
        . "AND NOT (`syncState` = 'unconfirmed' AND COALESCE(`lastSyncError`, '') NOT IN (" . $placeholders . '))))';

    // 🔁 Round-eleven review, Low 2 (#190): codes never tried first, then the
    //    ones tried longest ago (upgrade 0014), so codes Go2My.Link keeps
    //    refusing can no longer hold up every code behind them.
    $orderSql = ' ORDER BY `erasureSwitchOffDueAt`, `redirectID`';
    $noteTries = dynamicQrUpgrade0014Ready();
    if ($noteTries) {
        $orderSql = ' ORDER BY `erasureSwitchOffTriedAt` IS NOT NULL, `erasureSwitchOffTriedAt`, `erasureSwitchOffDueAt`, `redirectID`';
    }

    try {
        $stmt = dbQuery(
            'SELECT `redirectID`, `ownerUserID` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . $dueSql . $movableSql . $orderSql . ' LIMIT ?',
            $types . str_repeat('s', count($proved)) . 'i',
            array_merge($parameters, $proved, [$batch])
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $countStmt = dbQuery('SELECT COUNT(*) AS `due` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . $dueSql, $types, $parameters);
        $dueCount  = (int) $countStmt->get_result()->fetch_assoc()['due'];
        $countStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Codes of deleted accounts could not be read', get_class($e));
        }
        return $summary;
    }

    $summary['ok']    = true;
    $summary['stuck'] = max(0, $dueCount - count($rows));
    if ($rows === []) {
        return $summary;
    }

    // 🏷️ May Go2My.Link be called by this run at all?
    $go2Options = dynamicQrGo2Options($options);
    $go2Problem = dynamicQrCronCopyProblem($options);
    if ($go2Problem === '') {
        $go2Problem = (string) go2mylinkSettingsFromOptions($go2Options)['problem'];
    }
    if ($go2Problem !== '') {
        $summary['skipped'] = $go2Problem;
    }

    $stopAtFirstFailure = (isset($options['stopAtFirstFailure']) && $options['stopAtFirstFailure'] === true);
    // ⏱️ #190 Info 3: the deletion (the member is waiting) stops after a few
    //    seconds of slow answers; the cron job does the rest.
    $deadline = null;
    if (isset($options['timeBudget']) && is_int($options['timeBudget']) && $options['timeBudget'] > 0) {
        $deadline = microtime(true) + $options['timeBudget'];
    }

    foreach ($rows as $row) {
        if ($deadline !== null && $summary['looked'] > 0 && microtime(true) > $deadline) {
            break;
        }
        $summary['looked']++;
        $redirectId = (int) $row['redirectID'];
        $ownerId    = null;
        if ($row['ownerUserID'] !== null) {
            $ownerId = (int) $row['ownerUserID'];
        }

        if ($ownerId !== null && !acquireDynamicCodeLimitLock($ownerId)) {
            $summary['waiting']++;
            continue;
        }
        try {
            $step = dynamicQrApplyErasureSwitchOffLocked($redirectId, $go2Options, $go2Problem);
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'A code of a deleted account could not be switched off', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
            }
            $step = ['outcome' => 'failed', 'reason' => 'crashed'];
        } finally {
            if ($ownerId !== null) {
                releaseDynamicCodeLimitLock($ownerId);
            }
        }

        if ($step['outcome'] !== 'off' && $step['outcome'] !== 'not_due' && $noteTries) {
            dynamicQrNoteErasureTried($redirectId);
        }

        if ($step['outcome'] === 'off') {
            $summary['off']++;
            if (function_exists('logActivity')) {
                logActivity('dynamic_code_owner_gone_off', 'Switched off a dynamic code of a deleted account (decision 0050)', 'redirect', $redirectId, ['reason' => $step['reason']]);
            }
        } elseif ($step['outcome'] === 'waiting' || $step['outcome'] === 'not_due') {
            $summary['waiting']++;
        } elseif ($step['outcome'] === 'admin') {
            $summary['admin']++;
        } elseif ($step['reason'] === 'paced' || $step['reason'] === 'rate_limited') {
            // ⏳ #209: this minute's calls to Go2My.Link are used up (or it
            //    asked CueRCode to wait): this one and the rest wait for the next run.
            $summary['waiting']++;
            break;
        } else {
            $summary['failed']++;
            if ($stopAtFirstFailure) {
                break;
            }
        }
    }

    return $summary;
}

/**
 * 🔎 Has upgrade 0014 (when switching off a deleted account's code was last
 *    tried, #190 Low 2) been applied?
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0014Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0014', ['erasureSwitchOffTriedAt'], $forget);
}

/**
 * 🔁 Note that switching one code off was tried and could not be done, so it
 *    goes to the back of the line (#190 Low 2). Best effort.
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrNoteErasureTried(int $redirectId): void
{
    try {
        $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `erasureSwitchOffTriedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `erasureSwitchedOffAt` IS NULL', 'i', [$redirectId]);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A try to switch off a code of a deleted account could not be noted', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🗒️ The switch-off step's summary as plain lines for the cron output
 *    (counts and reason words only - never a code, an address or a
 *    destination). PURE.
 *
 * @param array<string, mixed> $summary From dynamicQrApplyErasureSwitchOffs()
 * @return array<int, string>
 */
function dynamicQrApplyErasureSwitchOffLines(array $summary): array
{
    if ($summary['ok'] !== true) {
        return ['CueRCode deleted accounts: the codes to switch off could not be read (database problem, see the error log).'];
    }

    $lines = [];
    if ($summary['skipped'] === 'copy_unknown' && ($summary['waiting'] > 0 || $summary['failed'] > 0)) {
        $lines[] = 'CueRCode deleted accounts: ' . (int) $summary['waiting'] . ' code(s) still send people to their destinations and were NOT switched off, because ' . siteCopyUnknownAdvice();
    } elseif ($summary['skipped'] !== '' && $summary['skipped'] !== 'upgrade_waiting' && ($summary['waiting'] > 0 || $summary['failed'] > 0)) {
        $lines[] = 'CueRCode deleted accounts: ' . (int) $summary['waiting'] . ' code(s) were not switched off on Go2My.Link (' . $summary['skipped'] . ').';
    }
    if ($summary['looked'] > 0) {
        $lines[] = 'CueRCode deleted accounts: looked at ' . (int) $summary['looked'] . ' code(s) due to be switched off: ' . (int) $summary['off'] . ' switched off, '
            . (int) $summary['waiting'] . ' still waiting, ' . (int) $summary['admin'] . ' need an admin, ' . (int) $summary['failed'] . ' failed (tried again next run).';
    }
    if ($summary['stuck'] > 0) {
        // 🗣️ #190 Low 3, #209 L1: the daily email lists one only once it has
        //    been due for an hour, so this says "once", never "is listed".
        $lines[] = 'CueRCode deleted accounts: ' . (int) $summary['stuck'] . ' code(s) due to be switched off are waiting for the tidy step or an admin. Held codes are on /admin/held-codes/ now; any still due an hour after its time is also listed in the next daily dynamic-codes email, under "Codes of deleted accounts still to switch off".';
    }

    return $lines;
}
