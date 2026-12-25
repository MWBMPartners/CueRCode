<?php
/**
 * ==============================================================================
 * 🚫 CueRCode - Taking a dynamic code down, and the daily link-safety re-check (WP4e, #168)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_takedown.php
 *
 * WHAT THIS IS (plain English):
 *   A "takedown" (suspension) stops a dynamic QR code from sending people to a
 *   harmful page. Lead choice L2: CueRCode points the code's Go2My.Link link
 *   at its own neutral /unavailable/ page (Go2My.Link's switched-off page
 *   says "disabled by its owner", and its API cannot switch a link back on).
 *
 *   THE ORDER, so a takedown can never be lost:
 *     1. HERE FIRST: the row is marked suspended (suspendedAt, who, why) in
 *        one transaction with its row in the admin change log - an action
 *        never exists without its record. From that moment the owner can
 *        change nothing (409 REDIRECT_SUSPENDED) and no picture is drawn.
 *        suspensionAppliedAt is left empty: "Go2My.Link not told yet".
 *     2. THEN Go2My.Link is told (under the owner's per-person lock, so an
 *        owner's change cannot be sent at the same moment). Only a confirmed
 *        answer - or a look-up showing the link points at the neutral page -
 *        fills suspensionAppliedAt.
 *     3. Anything left empty is sent again by the email-queue cron job every
 *        minute (dynamicQrApplyPendingSuspensions()): Go2My.Link was
 *        unreachable, the owner's lock was busy, or an owner's change that
 *        was already on its way landed after the takedown (the change flow
 *        notices that and sends the takedown again itself, rule 12 in
 *        fn_api_redirects.php).
 *   A cron run only calls Go2My.Link or Google when this copy of the site
 *   knows which copy it is (siteCopyCurrent(), #210 P1).
 *
 *   The owner and the abuse mailbox (abuse@cuercode.net, decision 0034) are
 *   emailed about every suspension. Only an admin can lift one (WP4f, #169).
 *
 *   THE DAILY RE-CHECK (dynamicQrRecheckAllDue(), run by
 *   _includes/cron/dynamic_qr_daily.php): every code in use is checked again
 *   through the link-safety hook, oldest check first, batch after batch
 *   until none is due (within a time limit; #183 Medium 5), so every code
 *   really is checked every day. A destination now listed as unsafe is
 *   SUSPENDED automatically (the must-list item b, "also on a link-safety
 *   hit"). If the provider cannot answer three times in a row the run stops
 *   early (it is down) and says so.
 *
 * House rules: full multi-line PHP; MySQLi prepared statements through
 * dbQuery(); every SQL name back-quoted. Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4e, #168)
 * @see         _functions/fn_api_redirects.php - the create and change flows, the per-person lock
 * @see         _functions/fn_url_reputation.php - the link-safety check
 * @see         _includes/sql/migrations/0008_link_safety_and_takedown.php - suspensionAppliedAt, safetyVerdict
 * @see         docs/decisions/0029, 0034, 0035
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $takedownScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $takedownScriptFilename = '';
}
if (basename($takedownScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($takedownScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================
if (!function_exists('dynamicQrApplyChange')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
}
// 🧾 The admin change log (adminAuditWrite()) and the access check.
if (!function_exists('adminAuditWrite')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
}
// 🏷️ #210 P1: siteCopyCurrent() - which copy of the site this is.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';
// 👥 #210 round 25 M2: siteCopyMemberActionRefusal() (decision 0078).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
// 🏷️ #210 P4/P5: which copy made each code; each copy's jobs act on its own.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';
// 🗓️ #237: the dates kept with records (upgrade 0062).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var int Most waiting takedowns sent to Go2My.Link in one cron run (bounds the calls). */
if (!defined('CUERCODE_TAKEDOWN_REAPPLY_BATCH')) {
    define('CUERCODE_TAKEDOWN_REAPPLY_BATCH', 25);
}

/** ⏳ #212 round 23 M2: the shortest and longest wait between two tries of one takedown (seconds). */
if (!defined('CUERCODE_TAKEDOWN_BACKOFF_MIN_SECONDS')) {
    define('CUERCODE_TAKEDOWN_BACKOFF_MIN_SECONDS', 60);
}
if (!defined('CUERCODE_TAKEDOWN_BACKOFF_MAX_SECONDS')) {
    define('CUERCODE_TAKEDOWN_BACKOFF_MAX_SECONDS', 3600);
}

/** @var string Fixed first part of the daily job's lock name; the rest is the database's (#183 Low 3). */
if (!defined('CUERCODE_DYNAMIC_DAILY_LOCK_PREFIX')) {
    define('CUERCODE_DYNAMIC_DAILY_LOCK_PREFIX', 'cuercode_dynamic_daily:');
}

/** @var string #212 Info: fixed first part of the every-minute job's lock around its dynamic-code steps. */
if (!defined('CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX')) {
    define('CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX', 'cuercode_dynamic_minute:');
}

/**
 * @var string The daily job's lock name, worked out inside MySQL (eighth-round
 * review, Low 3, #183): the prefix (a bound ?) and part of a hash of the
 * database's name, as the email queue's lock does. Alpha, beta and live on
 * one database server each have their own lock. Fixed text only - nothing
 * from outside is joined into SQL.
 */
if (!defined('CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL')) {
    define('CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL', "CONCAT(?, LEFT(SHA2(COALESCE(DATABASE(), ''), 256), 32))");
}

/** @var int Most codes the daily re-check asks about in one run. */
if (!defined('CUERCODE_TAKEDOWN_RECHECK_BATCH')) {
    define('CUERCODE_TAKEDOWN_RECHECK_BATCH', 200);
}

/** @var int Seconds the daily job keeps running re-check batches before it stops and says how many are left (#183 Medium 5). */
if (!defined('CUERCODE_TAKEDOWN_RECHECK_TIME_LIMIT_SECONDS')) {
    define('CUERCODE_TAKEDOWN_RECHECK_TIME_LIMIT_SECONDS', 900);
}

/** @var int A code is due for the daily re-check when its last check is older than this many hours. */
if (!defined('CUERCODE_TAKEDOWN_RECHECK_AFTER_HOURS')) {
    define('CUERCODE_TAKEDOWN_RECHECK_AFTER_HOURS', 20);
}

/** @var int The re-check stops early after this many unanswered checks in a row (the provider is down). */
if (!defined('CUERCODE_TAKEDOWN_RECHECK_STOP_AFTER')) {
    define('CUERCODE_TAKEDOWN_RECHECK_STOP_AFTER', 3);
}

/** @var int Scans from which a code counts as busy, and is checked again sooner (dynamicQrRecheckOrderSql()). */
if (!defined('CUERCODE_TAKEDOWN_RECHECK_BUSY_SCANS')) {
    define('CUERCODE_TAKEDOWN_RECHECK_BUSY_SCANS', 100);
}

/** @var int Longest suspension note kept (tblQRRedirects.suspensionNote is VARCHAR(1000)). */
if (!defined('CUERCODE_TAKEDOWN_NOTE_MAX')) {
    define('CUERCODE_TAKEDOWN_NOTE_MAX', 1000);
}

/** @var string The columns a takedown reads (upgrade 0008's included). */
if (!defined('CUERCODE_TAKEDOWN_ROW_COLUMNS')) {
    define('CUERCODE_TAKEDOWN_ROW_COLUMNS', CUERCODE_DYNAMIC_ROW_COLUMNS . ', `suspensionNote`, `suspensionAppliedAt`, `safetyVerdict`, `safetyCheckedAt`');
}

/**
 * 📋 #210 P4: CUERCODE_TAKEDOWN_ROW_COLUMNS with which copy of the site made
 *    the code and its stored short-link address (dynamicQrRowColumns()).
 *
 * @return string
 */
function dynamicQrTakedownRowColumns(): string
{
    return dynamicQrRowColumns() . ', `suspensionNote`, `suspensionAppliedAt`, `safetyVerdict`, `safetyCheckedAt`';
}

// ==============================================================================
// 🧠 PURE: words for the notices
// ==============================================================================

/**
 * 🧯 An address written so a mail program does not turn it into a link
 *    ("defanged"): https[:]//example[.]com/path. For addresses that may be
 *    harmful, in emails to admins. PURE.
 *
 * @param string $url
 * @return string
 */
function dynamicQrDefangUrl(string $url): string
{
    $host = parse_url($url, PHP_URL_HOST);
    $text = str_replace('://', '[:]//', $url);
    if (is_string($host) && $host !== '') {
        $text = str_replace($host, str_replace('.', '[.]', $host), $text);
    }

    return $text;
}

/**
 * ☣️ Web Risk's list names in plain words. PURE.
 *
 * @param array<int, string> $threatTypes
 * @return string
 */
function dynamicQrThreatWords(array $threatTypes): string
{
    $words = [
        'MALWARE'                              => 'malware',
        'SOCIAL_ENGINEERING'                   => 'phishing or another trick',
        'SOCIAL_ENGINEERING_EXTENDED_COVERAGE' => 'phishing or another trick',
        'UNWANTED_SOFTWARE'                    => 'unwanted software',
    ];

    $out = [];
    foreach ($threatTypes as $type) {
        $word = 'a harmful page';
        if (isset($words[$type])) {
            $word = $words[$type];
        }
        if (!in_array($word, $out, true)) {
            $out[] = $word;
        }
    }

    if ($out === []) {
        return 'a harmful page';
    }

    return implode(', ', $out);
}

/**
 * 📣 Why a code was suspended, in plain words, for both notices. PURE.
 *
 * @param string               $source link_safety, reports or admin
 * @param array<string, mixed> $facts  provider, threatTypes (link_safety); reports, hours (reports)
 * @return string
 */
function dynamicQrSuspensionWhy(string $source, array $facts): string
{
    if ($source === 'link_safety') {
        $provider = 'A link-safety service';
        if (isset($facts['providerName']) && is_string($facts['providerName']) && $facts['providerName'] !== '') {
            $provider = $facts['providerName'];
        }
        $threats = [];
        if (isset($facts['threatTypes']) && is_array($facts['threatTypes'])) {
            $threats = $facts['threatTypes'];
        }
        return $provider . ' lists its destination as harmful (' . dynamicQrThreatWords($threats) . '). Codes are checked again and again for as long as they work.';
    }

    if ($source === 'reports') {
        $reports = 0;
        if (isset($facts['reports']) && is_int($facts['reports'])) {
            $reports = $facts['reports'];
        }
        $hours = 24;
        if (isset($facts['hours']) && is_int($facts['hours'])) {
            $hours = $facts['hours'];
        }
        return $reports . ' different people reported it as harmful within ' . $hours . ' hours, so it was suspended automatically until a person has looked at the reports.';
    }

    return 'An administrator suspended it after looking into it.';
}

/**
 * 📮 #225: a line of an email that shows where a code leads. Waiting emails are
 *    stored, and an address must not be readable there (decision 0132), so the
 *    line holds only the code's number; emailLinkLineText() fetches the address
 *    when the email is made. PURE.
 *
 * @param array<string, mixed> $row    The code
 * @param string               $before The words before the address
 * @param string               $after  ...and after it
 * @return array{text: string, linkID: int, after: string}
 */
function dynamicQrDestinationLine(array $row, string $before, string $after = ''): array
{
    return ['text' => $before, 'linkID' => (int) $row['redirectID'], 'after' => $after];
}

/**
 * 📮 #225: the same for a line with several addresses, or one that is kept with
 *    another record. Each address is given as ['source', number]; the sources
 *    are CUERCODE_EMAIL_ADDRESS_SOURCES. PURE.
 *
 * @param string|array{0: string, 1: int} ...$parts Words and addresses, in order
 * @return array{parts: array<int, string|array{address: string, id: int}>}
 */
function dynamicQrAddressLine(string|array ...$parts): array
{
    $line = [];
    foreach ($parts as $part) {
        if (is_array($part)) {
            $part = ['address' => (string) $part[0], 'id' => (int) $part[1]];
        }
        $line[] = $part;
    }

    return ['parts' => $line];
}

/**
 * 🗣️ #225: which addresses a suspension blocks, in words, when that is not simply
 *    the address the code leads to now. PURE.
 *
 * @param array<string, mixed> $blocked What webLinkNoteBlockedAddresses() answered
 * @param array<string, mixed> $row     The code, with its address opened (addressUnreadable when it could not be)
 * @param bool                 $byAdmin Whether an admin suspended it
 * @return array{said: string, notes: array<int, string>} said: for the admin's screen, '' or starting with a space;
 *         notes: lines for the abuse mailbox, below the address the code leads to now
 */
function dynamicQrBlockedAddressWords(array $blocked, array $row, bool $byAdmin): array
{
    $said  = '';
    $notes = [];

    // 📣 The addresses that were reported or listed.
    $which = '';
    if ($blocked['reported'] > 0 && $blocked['listed']) {
        $which = 'The reported address and the one the link-safety check listed get';
        $not   = 'the address that was reported or listed';
    } elseif ($blocked['reported'] > 0) {
        $which = 'The reported address gets';
        if ($blocked['reported'] > 1) {
            $which = 'The ' . $blocked['reported'] . ' reported addresses get';
        }
        $not = 'the address that was reported';
    } elseif ($blocked['listed']) {
        $which = 'The address the link-safety check listed gets';
        $not   = 'the address that was listed';
    }
    $rule = ' no new short link and no new dynamic code';

    // 🎯 ...and the one it leads to now.
    if ($blocked['currentLeftOut']) {
        $why = 'it was reported, but nobody who reported it passed the human check';
        if ($byAdmin) {
            $why = 'it was reported, but the admin chose not to block it';
        }
        if ($which !== '') {
            $said    = ' ' . $which . $rule . '.';
            $notes[] = $which . $rule . ' while this code is suspended.';
        }
        $said   .= ' The address it leads to now is not blocked.';
        $notes[] = 'The address above is not blocked: ' . $why . '.';
    } elseif ($which !== '' && !$blocked['current']) {
        if ((string) $row['destinationURL'] !== '') {
            $said    = ' ' . $which . $rule . '; the one it leads to now is a different address and is not blocked.';
            $notes[] = 'This is not ' . $not . ': the code\'s owner has changed it since. ' . $which . $rule . ' while this code is suspended. The address above is not blocked.';
        } elseif (isset($row['addressUnreadable'])) {
            // 🔑 Never "a different address": nobody can tell.
            $after = 'could not be compared, because it cannot be opened here at the moment. It is not blocked';
            if ($blocked['currentPending']) {
                $after = 'could not be compared, because it cannot be opened here at the moment. It is blocked as soon as it can be';
            }
            $said    = ' ' . $which . $rule . '. The address it leads to now ' . $after . '.';
            $notes[] = $which . $rule . ' while this code is suspended. The address it leads to now ' . $after . '.';
        } else {
            $said    = ' ' . $which . $rule . '.';
            $notes[] = $which . $rule . ' while this code is suspended.';
        }
    }

    // ⚖️ Reported addresses that were left out.
    if ($blocked['unchecked'] > 0) {
        $notes[] = $blocked['unchecked'] . ' reported address(es) are not blocked, because nobody who reported them passed the human check. An admin can look at them, and block them too, on the abuse screen.';
    }
    if ($blocked['leftOut'] > 0) {
        $said   .= ' ' . $blocked['leftOut'] . ' reported address(es) were left out as asked: they are not blocked, and the reports about them are dismissed.';
        $notes[] = 'The admin left out ' . $blocked['leftOut'] . ' reported address(es) as harmless: they are not blocked, and the reports about them are dismissed.';
    }

    return ['said' => $said, 'notes' => $notes];
}

/**
 * ✉️ The two suspension notices: to the code's owner and to the abuse
 *    mailbox. The owner's never shows who reported it. PURE.
 *
 * @param array<string, mixed> $row     The code (shortCode, ownerUserID, destinationURL, redirectUUID)
 * @param string               $shortUrl The printed address, for example https://QRmy.Link/Ab3dE9x
 * @param string               $why     dynamicQrSuspensionWhy()
 * @param string               $by      'automatically' or 'by <admin email>'
 * @param string               $promise The takedown promise setting
 * @param string               $mailbox The abuse mailbox setting
 * @param array<int, string>   $twins   The owner's other working codes to the same website (#186 Info 1)
 * @param bool                 $ownerTold #209 L4: whether the owner's notice was really queued
 * @return array{owner: array{subject: string, lines: array<int, string>}, abuse: array{subject: string, lines: array<int, string|array{text: string, linkID: int, after: string}>}}
 */
function dynamicQrSuspensionNotices(array $row, string $shortUrl, string $why, string $by, string $promise, string $mailbox, array $twins = [], bool $ownerTold = true): array
{
    // 🔗 #27: a web-link code is not one its owner can change; and a visitor's
    //    has no owner to write to at all.
    $word       = linkRowWord($row);
    $hasOwner   = isset($row['ownerUserID']);
    $hasEnded   = isset($row['endedAt']);
    // 🔐 #225 L3: an ended code's address may have been emptied already. Only one
    //    that is held is kept, and only one that can be read is blocked.
    $canBlock   = ((string) $row['destinationURL'] !== '');
    $isHeld     = ($canBlock || isset($row['addressUnreadable']));
    $ownerLines = [
        'Your ' . linkRowOwnerWord($row) . ' ' . $shortUrl . ' has been suspended. People who scan it now see a neutral page instead of your destination.',
        'Why: ' . $why,
    ];
    if ($hasEnded) {
        // 🛑 #225: it had been stopped already; only new links are affected.
        $ownerLines[0] = 'Your ' . linkRowOwnerWord($row) . ' ' . $shortUrl . ', which had already been stopped, has been suspended.';
        $staysLine     = 'It stays stopped.';
        if ($canBlock) {
            $staysLine .= ' While it is suspended, a new code for the same website holds the web address itself instead of a short link.';
        }
        $ownerLines[] = $staysLine;
    } elseif (linkRowIsAutomatic($row)) {
        $ownerLines[] = 'Only our team can make it work again.';
    } else {
        $ownerLines[] = 'While it is suspended you cannot change it or switch it back on yourself.';
    }
    if ($mailbox !== '') {
        $ownerLines[] = 'If you think this is a mistake, email ' . $mailbox . '. ' . $promise;
    }

    $abuseLines = [
        ucfirst($word) . ' ' . $shortUrl . ' (' . linkRowOwnerWords($row) . ', code id ' . (string) $row['redirectUUID'] . ') was suspended ' . $by . '.',
        'Why: ' . $why,
        dynamicQrDestinationLine($row, 'Destination (written so it is not a link - do not open it on an unprotected computer): '),
    ];
    if ($hasEnded) {
        $endedLine = 'It had already been ended for good. Its web address had been removed by then, so new codes for that address cannot be recognised.';
        if ($canBlock && isset($row['currentBlocked']) && $row['currentBlocked'] === false) {
            $endedLine = 'It had already been ended for good. We keep its web address until the suspension is lifted.';
        } elseif ($canBlock) {
            $endedLine = 'It had already been ended for good. We keep its web address until the suspension is lifted, and that address gets no new short link and no new dynamic code.';
        } elseif ($isHeld) {
            $endedLine = 'It had already been ended for good. We keep its web address until the suspension is lifted, but it cannot be opened here at the moment, so new codes for that address are not recognised yet.';
        }
        $abuseLines[] = $endedLine;
    }
    // 📣 #225: what is blocked, when that is not simply the address above
    //    (dynamicQrBlockedAddressWords()).
    if (isset($row['blockedNotes']) && is_array($row['blockedNotes'])) {
        $abuseLines = array_merge($abuseLines, $row['blockedNotes']);
    }
    // 🗣️ #209 L4: say the owner was told only when they really were.
    if (!$hasOwner) {
        $abuseLines[] = 'A visitor without an account made it, so there is nobody to email. Only an admin can lift a suspension, with a written reason.';
    } elseif ($ownerTold) {
        $abuseLines[] = 'The owner has been emailed. Only an admin can lift a suspension, with a written reason.';
    } else {
        $abuseLines[] = 'The owner was NOT emailed (their account has been deleted, or no email to them could be queued). Only an admin can lift a suspension, with a written reason.';
    }
    // 👯 #186 Info 1: the same owner's other working codes to the same
    //    website are NOT suspended by this; an admin may want to look at them.
    if ($twins !== []) {
        $abuseLines[] = 'The same owner has ' . count($twins) . ' other working code(s) to the same website, not suspended by this: ' . implode(', ', $twins) . '. Look at them on the admin screen.';
    }
    // 🧑‍🔧 Round-nine review, Medium 1: a held link not proved ours is never
    //    sent the takedown; an admin must deal with it on the dashboard.
    $heldNote = dynamicQrHeldLinkNote($row);
    if ($heldNote !== '') {
        $abuseLines[] = 'ACTION NEEDED: ' . $heldNote;
    }

    return [
        'owner' => ['subject' => 'Your CueRCode ' . linkRowOwnerWord($row) . ' has been suspended', 'lines' => $ownerLines],
        'abuse' => ['subject' => 'CueRCode: ' . $word . ' ' . (string) $row['shortCode'] . ' suspended', 'lines' => $abuseLines],
    ];
}

// ==============================================================================
// ⚙️ Settings and small reads
// ==============================================================================

/**
 * 📮 The abuse mailbox (decision 0034), or '' when the setting is not a
 *    usable address.
 *
 * @return string
 */
function dynamicQrAbuseMailbox(): string
{
    $mailbox = trim(humanCheckText(humanCheckSiteConfig('abuse_mailbox', 'abuse@cuercode.net')));
    if ($mailbox === '' || filter_var($mailbox, FILTER_VALIDATE_EMAIL) === false) {
        return '';
    }

    return $mailbox;
}

/**
 * 🤝 The takedown promise shown with every notice (decision 0034).
 *
 * @return string
 */
function dynamicQrTakedownPromise(): string
{
    $promise = trim(humanCheckText(humanCheckSiteConfig('abuse_takedown_promise', 'We act on reports within one working day.')));
    if ($promise === '') {
        return 'We act on reports within one working day.';
    }

    return $promise;
}

/**
 * 🔗 The printed short address of a code (dynamic_redirect_base_url + code).
 *
 * @param array<string, mixed> $row
 * @return string
 */
function dynamicQrPrintedAddress(array $row): string
{
    // 🔗 #210 P4: the address stored with the code when it was made
    //    (upgrade 0042) - the one really printed in its picture.
    if (isset($row['shortLinkBase']) && is_string($row['shortLinkBase']) && trim($row['shortLinkBase']) !== '') {
        return rtrim(trim($row['shortLinkBase']), '/') . '/' . (string) $row['shortCode'];
    }

    // 🔌 #210 part 2: a test copy never falls back to live's short-link
    //    address; without its own, the notice names the bare short code.
    $fallback = siteCopyLiveFallback('https://QRmy.Link');
    $base     = trim(humanCheckText(humanCheckSiteConfig('dynamic_redirect_base_url', $fallback)));
    if ($base === '') {
        $base = $fallback;
    }
    if ($base === '') {
        return (string) $row['shortCode'];
    }

    return rtrim($base, '/') . '/' . (string) $row['shortCode'];
}

/**
 * 👤 An account's email address, or '' when it cannot be read - and '' for an
 *    account its owner has deleted (decision 0050: a code kept working after
 *    the deletion can still be reported and suspended, but nobody is emailed
 *    about it; the stored address is only a placeholder).
 *
 * @param int|null $userId
 * @return string
 */
function dynamicQrAccountEmail(?int $userId): string
{
    if ($userId === null || !function_exists('dbQuery')) {
        return '';
    }

    try {
        $stmt = dbQuery("SELECT `email` FROM `tblUsers` WHERE `userID` = ? AND `status` <> 'deleted' LIMIT 1", 'i', [$userId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return '';
    }

    if (!is_array($row) || !is_string($row['email'])) {
        return '';
    }

    return $row['email'];
}

/**
 * ✉️ Queue one notice (template dynamic_qr_notice). Never throws.
 *
 * @param string                                                   $to
 * @param string                                                   $subject
 * @param array<int, string|array<string, mixed>>                      $lines Text, a dynamicQrDestinationLine() or a dynamicQrAddressLine()
 * @param array<int, array{title: string, lines: array<int, string|array<string, mixed>>}> $sections
 * @param string                                                   $linkUrl   '' = none
 * @param string                                                   $linkLabel
 * @return bool True when it was queued
 */
function dynamicQrQueueNotice(string $to, string $subject, array $lines, array $sections = [], string $linkUrl = '', string $linkLabel = ''): bool
{
    if ($to === '' || !function_exists('queueEmail')) {
        return false;
    }

    try {
        $queued = queueEmail($to, 'dynamic_qr_notice', [
            'subject'   => $subject,
            'heading'   => $subject,
            'lines'     => $lines,
            'sections'  => $sections,
            'linkUrl'   => $linkUrl,
            'linkLabel' => $linkLabel,
        ]);
    } catch (\Throwable $e) {
        return false;
    }

    return ($queued !== false);
}

/**
 * 🔗 An address on this site (site_url + path), or '' when site_url is not https.
 *
 * @param string $path Starting with /
 * @return string
 */
function dynamicQrSitePage(string $path): string
{
    $siteUrl = trim(humanCheckText(humanCheckSiteConfig('site_url', '')));
    if (!str_starts_with($siteUrl, 'https://')) {
        return '';
    }

    return rtrim($siteUrl, '/') . $path;
}

// ==============================================================================
// 🗄️ Reading and marking a code
// ==============================================================================

/**
 * 🔎 One code with the takedown columns (upgrade 0008).
 *
 * @param int  $redirectId
 * @param bool $forUpdate  Lock the row until the end of the open transaction
 * @return array|null Null when not found or unreadable
 */
function dynamicQrLoadTakedownRow(int $redirectId, bool $forUpdate = false): ?array
{
    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready()) {
        return null;
    }

    $sql = 'SELECT ' . dynamicQrTakedownRowColumns() . ' FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = dbQuery($sql, 'i', [$redirectId]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!is_array($row)) {
        return null;
    }

    // 🚨 A link must be stoppable even when its address cannot be opened
    //    (addressUnreadable is then true); only lifting needs the address.
    return linkAddressOpenRow($row, ['destinationURL', 'previousDestinationURL'], true);
}

/**
 * 📝 Go2My.Link has been confirmed to point the suspended code at the
 *    neutral page (or there is nothing on Go2My.Link to point).
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrMarkSuspensionApplied(int $redirectId): void
{
    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` /* any kind of link */ SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL',
        'i',
        [$redirectId]
    );
    $stmt->close();
}

/**
 * 🔁 The takedown must be sent to Go2My.Link again (an owner's change
 *    landed after it, or the daily comparison found the link pointing
 *    elsewhere). The cron job, or the caller, sends it.
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrMarkSuspensionUnapplied(int $redirectId): void
{
    if (!dynamicQrUpgrade0008Ready()) {
        return;
    }

    // ⏱️ #214 round 24 M2: a takedown that had been confirmed starts waiting
    //    again NOW, so its back-off and the stuck-takedown email count from
    //    here, not from a suspension that may be days old (upgrade 0041).
    //    MySQL and MariaDB assign left to right, so suspensionAppliedAt is
    //    read before it is emptied; a takedown already waiting keeps its time.
    $sql = 'UPDATE `tblQRRedirects` /* any kind of link */ SET `suspensionAppliedAt` = NULL WHERE `redirectID` = ? AND `suspendedAt` IS NOT NULL';
    if (dynamicQrUpgrade0041Ready()) {
        $sql = 'UPDATE `tblQRRedirects` /* any kind of link */ SET `suspensionWaitingSince` = IF(`suspensionAppliedAt` IS NULL, `suspensionWaitingSince`, UTC_TIMESTAMP()), '
            . '`suspensionAppliedAt` = NULL WHERE `redirectID` = ? AND `suspendedAt` IS NOT NULL';
    }

    try {
        $stmt = dbQuery($sql, 'i', [$redirectId]);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A takedown could not be marked to be sent again', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🔎 Has upgrade 0041 (#214 M2: when a takedown started waiting again) been
 *    applied? Remembered once it has.
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function dynamicQrUpgrade0041Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0041', ['suspensionWaitingSince'], $forget);
}

/**
 * ⏱️ #214 round 24 M2: the SQL for "when this takedown started waiting":
 *    the later of the suspension and the moment it had to be sent again
 *    (upgrade 0041). Before 0041, the suspension. Fixed text only.
 *
 * @return string
 */
function dynamicQrTakedownClockSql(): string
{
    if (dynamicQrUpgrade0041Ready()) {
        return 'GREATEST(`suspendedAt`, COALESCE(`suspensionWaitingSince`, `suspendedAt`))';
    }

    return '`suspendedAt`';
}

/**
 * ⏳ The SQL condition "this takedown may be tried at priority now" (#212
 *    round 23 M2, measured since #214 from dynamicQrTakedownClockSql()):
 *    never tried, or as long has passed since its last try as had passed
 *    between it starting to wait and that try - at least 1 minute, at most
 *    60. A try made before it started waiting again counts as long ago.
 *    Before upgrade 0009 (no try time) every takedown is due. Fixed text
 *    with two bound numbers.
 *
 * @return array{sql: string, types: string, params: array<int, int>}
 */
function dynamicQrTakedownDueSql(): array
{
    if (!dynamicQrUpgrade0009Ready()) {
        return ['sql' => '1 = 1', 'types' => '', 'params' => []];
    }

    return [
        'sql'    => '(`suspensionTriedAt` IS NULL OR `suspensionTriedAt` <= UTC_TIMESTAMP() - INTERVAL '
            . 'LEAST(?, GREATEST(?, TIMESTAMPDIFF(SECOND, ' . dynamicQrTakedownClockSql() . ', `suspensionTriedAt`))) SECOND)',
        'types'  => 'ii',
        'params' => [CUERCODE_TAKEDOWN_BACKOFF_MAX_SECONDS, CUERCODE_TAKEDOWN_BACKOFF_MIN_SECONDS],
    ];
}

// ==============================================================================
// 🚫 dynamicQrSuspend() - take one code down
// ==============================================================================

/**
 * 🚫 Suspend one dynamic code (see the file header for the order).
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $actor   ['type' => 'admin', 'admin' => from requireGlobalAdminPage()]
 *                                      or ['type' => 'system', 'label' => 'link-safety check' | 'abuse reports']
 * @param string               $note    Why, in plain words (shown to admins; an admin's is required)
 * @param array<string, mixed> $options 'source' (link_safety | reports | admin), 'facts' (for the notices),
 *                                      'applyNow' (default true), 'notify' (default true),
 *                                      'blockCurrent' (an admin says the address it leads to now is harmful
 *                                      as well as the reported ones; ignored for the system, #225),
 *                                      'notBlocked' (numbers of reports whose address an admin leaves out as
 *                                      harmless; those reports are dismissed; ignored for the system, #225),
 *                                      'listedAddress' (the link-safety check only: the address it has just
 *                                      found listed as harmful; always blocked, decision 0137),
 *                                      'go2mylink' (tests)
 * @return array{ok: bool, outcome: string, message: string, applied: string}
 *         outcome: suspended | already | not_found | refused | failed; applied: the Go2My.Link step's outcome
 */
function dynamicQrSuspend(int $redirectId, array $actor, string $note, #[\SensitiveParameter] array $options = []): array
{
    $answer = static function (bool $ok, string $outcome, string $message, string $applied = ''): array {
        return ['ok' => $ok, 'outcome' => $outcome, 'message' => $message, 'applied' => $applied];
    };

    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready() || !adminTableExists('tblAdminAuditLog')) {
        return $answer(false, 'failed', 'Database upgrades are waiting, so the code cannot be suspended yet. Apply them on /admin/upgrades/.');
    }
    // 👤 Who is acting. An admin is checked HERE, read fresh from the database.
    $actorType = '';
    if (isset($actor['type']) && is_string($actor['type'])) {
        $actorType = $actor['type'];
    }

    // 👥 #210 round 25 M2 (decision 0078): an ADMIN never suspends on a test
    //    site, where every code, report and account is a real member's.
    //    #210 P5: CueRCode's own automatic suspension (a destination found
    //    harmful by the copy's re-check or waiting check) is NOT refused: a
    //    test copy's jobs look after the codes it made, and stopping a
    //    harmful code is never the risky direction.
    $memberRefusal = siteCopyCodeActionRefusal($redirectId);
    if ($memberRefusal !== '' && $actorType !== 'system') {
        return $answer(false, 'refused', $memberRefusal);
    }
    $adminUserId = null;
    $actorLabel  = '';
    if ($actorType === 'admin') {
        $adminUserId = 0;
        if (isset($actor['admin']['userID']) && is_int($actor['admin']['userID'])) {
            $adminUserId = $actor['admin']['userID'];
        }
        if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
            return $answer(false, 'refused', 'Only a Global Admin can suspend a code, so nothing was changed.');
        }
        $actorLabel = (string) $actor['admin']['email'];
    } elseif ($actorType === 'system') {
        $actorLabel = 'CueRCode';
        if (isset($actor['label']) && is_string($actor['label']) && $actor['label'] !== '') {
            $actorLabel = 'CueRCode (' . $actor['label'] . ')';
        }
    } else {
        return $answer(false, 'refused', 'That suspension was not understood, so nothing was changed.');
    }

    // 📝 The note: one line, required.
    $note = trim($note);
    if ($note === '' || mb_strlen($note, 'UTF-8') > CUERCODE_TAKEDOWN_NOTE_MAX || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $note) !== 0) {
        return $answer(false, 'refused', 'Write a short reason on one line (up to ' . CUERCODE_TAKEDOWN_NOTE_MAX . ' characters). It is kept in the admin change log.');
    }

    $source = 'admin';
    if (isset($options['source']) && in_array($options['source'], ['link_safety', 'reports', 'admin'], true)) {
        $source = $options['source'];
    }

    // 💾 1. Here first, with its audit row, in one transaction.
    try {
        getDB()->begin_transaction();
    } catch (\Throwable $e) {
        return $answer(false, 'failed', 'Not suspended: the database could not start the change. Please try again.');
    }

    try {
        $row = dynamicQrLoadTakedownRow($redirectId, true);
        if ($row === null) {
            adminRollbackQuietly(getDB());
            return $answer(false, 'not_found', 'That code was not found.');
        }
        if ($row['suspendedAt'] !== null) {
            adminRollbackQuietly(getDB());
            return $answer(true, 'already', 'That code is already suspended.');
        }
        // 🔗 Nothing on Go2My.Link (never made, or not asked yet): nothing to send.
        $nothingRemote = in_array((string) $row['syncState'], ['failed', 'unlinked'], true);
        if (isset($row['endedAt'])) {
            // 🛑 #27: a link that was ended for good can still be suspended
            //    while Go2My.Link has not confirmed the end (the printed code
            //    may still work: it is then sent at once), or while we have its
            //    address (which then gets no new short link).
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
            $endedFacts = webLinkEndedSuspendFacts($redirectId);
            if (!$endedFacts['possible']) {
                adminRollbackQuietly(getDB());
                return $answer(true, 'already', 'That code has already been ended for good and its web address has been removed, so there was nothing to suspend.');
            }
            if ($endedFacts['applied']) {
                $nothingRemote = true;
            }
        }
        $appliedSql    = 'NULL';
        if ($nothingRemote) {
            $appliedSql = 'UTC_TIMESTAMP()';
        }

        $update = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `suspendedAt` = UTC_TIMESTAMP(), `suspendedByUserID` = ?, `suspensionNote` = ?, `suspensionAppliedAt` = ' . $appliedSql . ' '
            . 'WHERE `redirectID` = ? AND `suspendedAt` IS NULL',
            'isi',
            [$adminUserId, $note, $redirectId]
        );
        $changed = ($update->affected_rows === 1);
        $update->close();
        if (!$changed) {
            adminRollbackQuietly(getDB());
            return $answer(false, 'failed', 'Not suspended: the code changed at the same moment. Please try again.');
        }

        // 🚫 #225: no new code for the addresses that were reported (upgrade
        //    0071), noted while the reports about it are still open.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
        $alsoCurrent = ($actorType === 'admin' && isset($options['blockCurrent']) && $options['blockCurrent'] === true);
        $notBlocked  = [];
        if ($actorType === 'admin' && isset($options['notBlocked']) && is_array($options['notBlocked'])) {
            $notBlocked = array_filter($options['notBlocked'], 'is_int');
        }
        $listed = '';
        if ($actorType === 'system' && $source === 'link_safety' && isset($options['listedAddress']) && is_string($options['listedAddress'])) {
            // 🛡️ Decision 0137: Google has just listed this address, so it is
            //    blocked, whatever was reported. The code may lead elsewhere
            //    since the check (the row locked above says where): the new one
            //    was not listed, and is not blocked for it.
            $listed = $options['listedAddress'];
        }
        $blocked = webLinkNoteBlockedAddresses($redirectId, (string) $row['destinationURL'], $alsoCurrent, $listed, $actorType === 'system', $notBlocked);

        // 📣 An admin's suspension deals with the open reports about the code
        //    (decision 0046: their handled date starts the 12 months). The
        //    address kept with each stays until the suspension is lifted, for
        //    when the owner appeals (decision 0137).
        if ($actorType === 'admin' && adminTableExists('tblAbuseReports')) {
            // ⚖️ #225: those about an address the admin left out are dismissed.
            foreach (array_chunk($blocked['leftOutReports'], 500) as $group) {
                $reports = dbQuery(
                    "UPDATE `tblAbuseReports` SET `status` = 'dismissed', `handledByUserID` = ?, `handledAt` = UTC_TIMESTAMP() "
                    . "WHERE `redirectID` = ? AND `status` IN ('new', 'reviewing') AND `reportID` IN (" . implode(', ', array_fill(0, count($group), '?')) . ')',
                    str_repeat('i', count($group) + 2),
                    array_merge([$adminUserId, $redirectId], $group)
                );
                $reports->close();
            }
            $reports = dbQuery(
                "UPDATE `tblAbuseReports` SET `status` = 'actioned', `handledByUserID` = ?, `handledAt` = UTC_TIMESTAMP() "
                . "WHERE `redirectID` = ? AND `status` IN ('new', 'reviewing')",
                'ii',
                [$adminUserId, $redirectId]
            );
            $reports->close();
        }

        // ⏳ #185: a change of the owner's still waiting for its link-safety
        //    check is never made now (the code is stopped); one that already
        //    went live is still checked.
        if (!function_exists('linkCheckCancelWaiting')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        linkCheckCancelWaiting('code', $redirectId, 'suspended');

        $changes = [
            'suspended'                => ['old' => false, 'new' => true],
            'source'                   => ['old' => null, 'new' => $source],
            'reportedAddressesBlocked' => ['old' => 0, 'new' => $blocked['reported']],
            'reportedAddressesLeftOut' => ['old' => 0, 'new' => $blocked['leftOut'] + $blocked['unchecked']],
            'listedAddressBlocked'     => ['old' => false, 'new' => $blocked['listed']],
            'currentAddressBlocked'    => ['old' => false, 'new' => $blocked['current']],
        ];
        if ($actorType === 'admin') {
            $entry = adminAuditEntryForAdmin($actor['admin'], 'dynamic_code.suspend', 'dynamic_code', (string) $row['redirectUUID'], 'success', $changes, $note);
        } else {
            $entry = [
                'actorType'   => 'system',
                'actorUserID' => null,
                'actorLabel'  => $actorLabel,
                'action'      => 'dynamic_code.suspend',
                'entityType'  => 'dynamic_code',
                'entityKey'   => (string) $row['redirectUUID'],
                'outcome'     => 'success',
                'changes'     => $changes,
                'reason'      => $note,
            ];
        }
        if (!adminAuditWrite($entry)) {
            adminRollbackQuietly(getDB());
            return $answer(false, 'failed', 'Not suspended: it could not be recorded in the admin change log. Please try again.');
        }

        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'A dynamic code could not be suspended', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return $answer(false, 'failed', 'Not suspended: the database refused the change. Nothing was changed. Please try again.');
    }

    if (function_exists('logActivity')) {
        logActivity('dynamic_code_suspended', 'Suspended dynamic code ' . (string) $row['redirectUUID'], 'redirect', $redirectId, ['uuid' => (string) $row['redirectUUID'], 'source' => $source, 'by' => $actorLabel]);
    }

    // 🔐 #225: the address it leads to now, if that is blocked too (upgrade 0067).
    dynamicQrNoteSuspendedAddress($redirectId);
    $blockedWords = dynamicQrBlockedAddressWords($blocked, $row, $actorType === 'admin');

    // ✉️ The owner and the abuse mailbox are told.
    $notify = true;
    if (isset($options['notify']) && $options['notify'] === false) {
        $notify = false;
    }
    if ($notify) {
        $facts = [];
        if (isset($options['facts']) && is_array($options['facts'])) {
            $facts = $options['facts'];
        }
        $by = 'automatically by ' . $actorLabel;
        if ($actorType === 'admin') {
            $by = 'by ' . $actorLabel;
        }
        $mailbox = dynamicQrAbuseMailbox();
        $noticeOwnerId = null;
        if (isset($row['ownerUserID'])) {
            $noticeOwnerId = (int) $row['ownerUserID'];
        }
        // 🗣️ #225: the abuse mailbox is told what is blocked, when that is not the address below.
        $row['blockedNotes']   = $blockedWords['notes'];
        $row['currentBlocked'] = $blocked['current'];
        // 👯 Its other codes to the website it leads to now, or led to when it was reported.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
        $websites = [(string) $row['destinationURL']];
        $kept     = abuseReportedAddressesOf([$redirectId]);
        if (isset($kept[$redirectId])) {
            $websites = array_merge($websites, abuseReportedWebsites($kept[$redirectId]['list']));
        }
        $twins = dynamicQrOwnerSameWebsiteCodes($noticeOwnerId, $websites, $redirectId);
        if ($twins === null) {
            $twins = [];
        }
        $notices = dynamicQrSuspensionNotices($row, dynamicQrPrintedAddress($row), dynamicQrSuspensionWhy($source, $facts), $by, dynamicQrTakedownPromise(), $mailbox, $twins);
        $ownerTold = ($noticeOwnerId !== null) && dynamicQrQueueNotice(dynamicQrAccountEmail($noticeOwnerId), $notices['owner']['subject'], $notices['owner']['lines']);
        if (!$ownerTold && $noticeOwnerId !== null) {
            // 🗣️ #209 L4: the abuse mailbox is told the owner was NOT emailed.
            $notices = dynamicQrSuspensionNotices($row, dynamicQrPrintedAddress($row), dynamicQrSuspensionWhy($source, $facts), $by, dynamicQrTakedownPromise(), $mailbox, $twins, false);
        }
        dynamicQrQueueNotice($mailbox, $notices['abuse']['subject'], $notices['abuse']['lines'], [], dynamicQrSitePage('/admin/'), 'Open the admin area');
    }

    // 🌐 2. Then Go2My.Link (the cron job sends it again if this does not work).
    $applied = '';
    $applyNow = true;
    if (isset($options['applyNow']) && $options['applyNow'] === false) {
        $applyNow = false;
    }
    if ($applyNow && !$nothingRemote) {
        $step    = dynamicQrApplySuspension($redirectId, $options);
        $applied = $step['outcome'];
    }

    return $answer(true, 'suspended', 'The code was suspended.' . $blockedWords['said'], $applied);
}

/**
 * 🚫 #225: an admin says that one more address of a suspended code is harmful:
 *    the one it leads to now, or one that was reported. It gets no new short link
 *    and no new dynamic code until the suspension is lifted. For what an
 *    automatic suspension, or an admin, did not block at first. Written to the
 *    admin change log in the same transaction, without the address.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin  From requireGlobalAdminPage() (the page checks the password)
 * @param string               $reason Written by the admin (one line, up to 500 characters)
 * @param string               $choice 'now:' and the fingerprint of the address the page showed, or 'report:' and
 *                                     the number of a report about this code
 * @return array{ok: bool, message: string}
 */
function dynamicQrBlockAddress(int $redirectId, array $admin, string $reason, string $choice): array
{
    if (!function_exists('dbQuery') || !adminTableExists('tblAdminAuditLog') || recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') !== true) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so nothing was changed. Apply them on /admin/upgrades/.'];
    }
    $memberRefusal = siteCopyCodeActionRefusal($redirectId);
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }
    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can block an address, so nothing was changed.'];
    }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > CUERCODE_TAKEDOWN_NOTE_MAX || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return ['ok' => false, 'message' => 'Write why this address is blocked, on one line (up to ' . CUERCODE_TAKEDOWN_NOTE_MAX . ' characters). It is kept in the admin change log.'];
    }
    if (preg_match('/^(?:now:([0-9a-f]{8}:[0-9a-f]{64})|report:([1-9][0-9]{0,18}))$/D', $choice, $parts) !== 1) {
        return ['ok' => false, 'message' => 'Choose the address to block. Nothing was changed.'];
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    try {
        getDB()->begin_transaction();
        // 🔒 Nobody may lift the suspension while this is being saved.
        $row = dynamicQrLoadTakedownRow($redirectId, true);
        if ($row === null || $row['suspendedAt'] === null) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That code is not suspended (any more), so nothing was changed.'];
        }

        $current = (string) $row['destinationURL'];
        $address = $current;
        $what    = 'the address it leads to now';
        if (isset($parts[2]) && $parts[2] !== '') {
            $what    = 'the address of report #' . $parts[2];
            $address = '';
            $stmt    = dbQuery('SELECT `reportedAddress` FROM `tblAbuseReports` WHERE `reportID` = ? AND `redirectID` = ? AND `reportedAddress` IS NOT NULL', 'ii', [(int) $parts[2], $redirectId]);
            foreach (linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['reportedAddress'], true) as $report) {
                $address = (string) $report['reportedAddress'];
            }
            $stmt->close();
        } elseif ($current !== '' && !hash_equals(webLinkAddressFingerprint($current), $parts[1])) {
            // 👀 Lifted, changed and suspended again since the page was shown.
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'The code leads to another address than this page showed, so nothing was blocked. Reload the page and look again.'];
        }
        if ($address === '') {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That address is not kept any more, or it cannot be opened here, so nothing was blocked.'];
        }

        if (!webLinkBlockAlso($redirectId, $address, webLinkIsSameAddress($address, $current))) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'That address was blocked already, so nothing was changed.'];
        }
        $changes = ['addressBlocked' => ['old' => null, 'new' => $what]];
        if (!adminAuditWrite(adminAuditEntryForAdmin($admin, 'dynamic_code.block_address', 'dynamic_code', (string) $row['redirectUUID'], 'success', $changes, $reason))) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was changed.'];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'An address of a suspended code could not be blocked', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        return ['ok' => false, 'message' => 'Not blocked. Nothing was changed. Please try again.'];
    }

    return ['ok' => true, 'message' => 'Blocked: ' . $what . ' gets no new short link and no new dynamic code until the suspension is lifted.'];
}

/**
 * 🔐 #225: note the fingerprint of the address a suspended code leads to now,
 *    when its suspension blocks that one too. Best effort: the
 *    every-minute job and the next new link fill in any that is missing.
 *
 * @param int $redirectId
 * @return void
 */
function dynamicQrNoteSuspendedAddress(int $redirectId): void
{
    try {
        if (recordColumnReady('tblQRRedirects', 'suspendedAddressHash') === true) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
            webLinkFingerprintSuspended($redirectId);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'The address of a suspended code could not be noted yet', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

// ==============================================================================
// ↩️ dynamicQrRestore() - an admin lifts a suspension (WP4f, #169)
// ==============================================================================

/**
 * ↩️ Lift a suspension. Only a Global Admin, with a written reason and a
 *    fresh password (the page checks the password; this checks the admin
 *    again, fresh from the database). The owner can never do this. In order,
 *    under the owner's per-person lock:
 *      1. what Go2My.Link must point at again: the destination when the owner
 *         had the code switched on, otherwise the neutral page;
 *      2. a destination that goes live again is checked again through the
 *         link-safety hook: still listed = refused, nothing changes;
 *      3. Go2My.Link FIRST (confirmed by its answer or a look-up): not
 *         confirmed = refused, the code stays suspended;
 *      4. then here, in one transaction with the admin change log row: the
 *         suspension is cleared, the code's open reports UP TO THE ONE THE
 *         ADMIN SAW are dismissed (their handled date set, decision 0046),
 *         and no report up to it counts again, whatever its status
 *         (reportsCountAfterID, upgrade 0009; eighth-round review Medium 1,
 *         #183). If that fails, the takedown is sent to Go2My.Link again.
 *      5. the code's reports are counted again (abuseReportEvaluate()):
 *         reports that arrived while the lift was being made stay open and
 *         unread, and if they are enough the code is suspended again at
 *         once (Medium 2).
 *    The owner and the abuse mailbox are told.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin   From requireGlobalAdminPage()
 * @param string               $reason  Written by the admin (one line, up to 500 characters)
 * @param array<string, mixed> $options 'seenReportID' (the newest report about the code the admin's
 *                                      screen showed; reports after it are left open), and
 *                                      'go2mylink' and 'linkSafety' (tests)
 * @return array{ok: bool, outcome: string, message: string}
 *         outcome: restored | not_suspended | refused | unsafe | busy | failed
 */
function dynamicQrRestore(int $redirectId, array $admin, string $reason, #[\SensitiveParameter] array $options = []): array
{
    $answer = static function (bool $ok, string $outcome, string $message): array {
        return ['ok' => $ok, 'outcome' => $outcome, 'message' => $message];
    };

    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready() || !dynamicQrUpgrade0009Ready() || !adminTableExists('tblAdminAuditLog')) {
        return $answer(false, 'failed', 'Database upgrades are waiting, so the suspension cannot be lifted yet.');
    }
    // 👥 #210 round 25 M2 (decision 0078): never on a test site, where every
    //    code, report and account is a real member's.
    $memberRefusal = siteCopyCodeActionRefusal($redirectId);
    if ($memberRefusal !== '') {
        return $answer(false, 'refused', $memberRefusal);
    }

    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return $answer(false, 'refused', 'Only a Global Admin can lift a suspension, so nothing was changed.');
    }

    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return $answer(false, 'refused', 'Write why the suspension is lifted, on one line (up to 500 characters). It is kept in the admin change log.');
    }

    $row = dynamicQrLoadTakedownRow($redirectId);
    if ($row === null) {
        return $answer(false, 'refused', 'That code was not found.');
    }
    // 🏷️ #210 P5: lifting a suspension points the code back at its
    //    destination on Go2My.Link, which only the copy that made it can
    //    reach (its own Go2My.Link details). Suspending is never refused.
    $foreign = siteCopyRowForeignRefusal($row);
    if ($foreign !== '') {
        return $answer(false, 'refused', $foreign);
    }
    if (!dynamicQrRowIsSuspended($row)) {
        return $answer(false, 'not_suspended', 'That code is not suspended, so nothing was changed.');
    }

    // 👀 #183 Medium 2: the newest report the lift covers, taken BEFORE
    //    anything is sent: the one the admin's screen showed, never later
    //    than the newest there is now. A report that arrives after this
    //    stays open, and still counts.
    $reportsUpTo = dynamicQrLatestReportId($redirectId);
    if ($reportsUpTo === null) {
        return $answer(false, 'failed', 'The code\'s reports could not be read, so the suspension was not lifted. Please try again.');
    }
    if (isset($options['seenReportID']) && is_int($options['seenReportID']) && $options['seenReportID'] >= 0) {
        $reportsUpTo = min($reportsUpTo, $options['seenReportID']);
    }

    $ownerId = dynamicQrOwnerOf($row);
    if ($ownerId !== null && !acquireDynamicCodeLimitLock($ownerId)) {
        return $answer(false, 'busy', 'The code\'s owner has a change on its way just now. Please try again in a moment; nothing was changed.');
    }

    try {
        $outcome = dynamicQrRestoreLocked($redirectId, $admin, $adminUserId, $reason, $reportsUpTo, $options);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A suspension could not be lifted', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        $outcome = $answer(false, 'failed', 'Not lifted: something went wrong. The code stays suspended. Please try again.');
    } finally {
        if ($ownerId !== null) {
            releaseDynamicCodeLimitLock($ownerId);
        }
    }

    if ($outcome['ok'] === true) {
        $fresh = dynamicQrLoadTakedownRow($redirectId);
        if ($fresh !== null) {
            $printed = dynamicQrPrintedAddress($fresh);
            $promise = dynamicQrTakedownPromise();
            $word    = linkRowWord($fresh);
            if ($ownerId !== null && !isset($fresh['endedAt'])) {
                $again = 'It sends people to its destination again (if you had switched it off yourself, it stays switched off). You can change it as usual.';
                if (linkRowIsAutomatic($fresh)) {
                    $again = 'It sends people to its web address again.';
                }
                dynamicQrQueueNotice(dynamicQrAccountEmail($ownerId), 'Your CueRCode ' . linkRowOwnerWord($fresh) . ' is working again', [
                    'The suspension of your ' . linkRowOwnerWord($fresh) . ' ' . $printed . ' has been lifted after a person looked at it. ' . $promise,
                    $again,
                ]);
            }
            dynamicQrQueueNotice(dynamicQrAbuseMailbox(), 'CueRCode: suspension of ' . $word . ' ' . (string) $fresh['shortCode'] . ' lifted', [
                'The suspension of ' . $word . ' ' . $printed . ' (' . linkRowOwnerWords($fresh) . ') was lifted by ' . (string) $admin['email'] . '.',
                'Their reason: ' . $reason,
            ]);
        }

        // 🧮 5. Reports sent while the lift was on its way still count.
        if (!function_exists('abuseReportEvaluate')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
        }
        $again = abuseReportEvaluate($redirectId, true, abuseReportSettings(), $options);
        if ($again['suspended'] === true) {
            // 🗣️ #186 Low 1: "after this page was shown" is true both for
            //    reports sent during the lift and for those sent between
            //    loading the page and pressing the button.
            $outcome['message'] .= ' Reports sent after this page was shown have suspended it again; they are open on this page.';
        }
    }

    return $outcome;
}

/**
 * 🔢 The newest report number about a code (0 when it has none), or null when
 *    the reports cannot be read.
 *
 * @param int $redirectId
 * @return int|null
 */
function dynamicQrLatestReportId(int $redirectId): ?int
{
    if (!adminTableExists('tblAbuseReports')) {
        return 0;
    }

    try {
        $stmt = dbQuery('SELECT COALESCE(MAX(`reportID`), 0) AS `latest` FROM `tblAbuseReports` WHERE `redirectID` = ?', 'i', [$redirectId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return (int) $row['latest'];
}

/**
 * ↩️ Steps 1-4 of dynamicQrRestore(), called ONLY while the owner's lock is held.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $admin
 * @param int                  $adminUserId
 * @param string               $reason
 * @param int                  $reportsUpTo The newest report the lift covers (dynamicQrRestore())
 * @param array<string, mixed> $options
 * @return array{ok: bool, outcome: string, message: string}
 */
function dynamicQrRestoreLocked(int $redirectId, array $admin, int $adminUserId, string $reason, int $reportsUpTo, #[\SensitiveParameter] array $options): array
{
    $row = dynamicQrLoadTakedownRow($redirectId);
    if ($row === null || !dynamicQrRowIsSuspended($row)) {
        return ['ok' => false, 'outcome' => 'not_suspended', 'message' => 'That code is not suspended (any more), so nothing was changed.'];
    }

    // 🎯 1. Where Go2My.Link must point again. A code switched off by an admin
    //    or for abuse in the older way counts as the owner's "on".
    //    Round-eleven review, Medium 1 and Low 4 (#190): a code whose owner
    //    has deleted their account and whose time is up (decision 0050)
    //    never goes back to its destination: it stays pointing at the neutral
    //    page, is marked switched off for the deletion, and its destination
    //    is removed now (it was kept only as part of the abuse record, which
    //    this lift closes; privacy notice section 7.2).
    $ownerGone    = (dynamicQrErasureStateOf($redirectId) === 'due');
    $automatic    = linkRowIsAutomatic($row);
    // 🛑 #27: a web-link code that has ended stays ended; its address was kept
    //    only for our team, so it is emptied below, unless a report that this
    //    lift does not cover is still open.
    $ended        = isset($row['endedAt']);
    $ownerHadItOn = (!$ownerGone && !$ended && (int) $row['isActive'] === 1 && ($row['disabledReason'] === null || in_array($row['disabledReason'], ['abuse', 'admin'], true)));
    $checkWaits   = false;
    // ✅ #196 L1: true only when THIS lift's own check said "safe" just now.
    $checkedSafe  = false;
    $shortCode    = (string) $row['shortCode'];
    $target       = dynamicQrUnavailablePageUrl((string) humanCheckText(humanCheckSiteConfig('site_url', '')), $shortCode);
    if ($ownerHadItOn) {
        if (isset($row['addressUnreadable'])) {
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Its stored address could not be opened (the key it was encrypted with is missing here), so the suspension cannot be lifted. Nothing was changed. Ask a developer to check the content keys.'];
        }
        $target = (string) $row['destinationURL'];

        // 🎯 #186 Info 5: today's destination rules first - for example a
        //    code made before decision 0049 that points at another company's
        //    short link. A destination no longer allowed never goes live again.
        $stillAllowed = validateRedirectDestination($target, ['allow_http' => ($automatic || dynamicQrAllowHttp()), 'extra_short_link_hosts' => dynamicQrRefusedDestinationHosts()]);
        if ($stillAllowed['valid'] !== true) {
            return ['ok' => false, 'outcome' => 'refused', 'message' => 'Its destination is no longer allowed (' . (string) $stillAllowed['error'] . ') The code stays suspended; nothing was changed.'];
        }

        // 🛡️ 2. Still listed? Then it stays suspended.
        $safetyOptions = [];
        if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
            $safetyOptions = $options['linkSafety'];
        }
        $safetyOptions['redirectID'] = $redirectId;
        $safetyOptions['userID']     = $adminUserId;
        $safety = dynamicQrCheckDestinationSafety($target, 'restore', $safetyOptions);
        if ($automatic && $safety['deferred'] === true) {
            // 🔗 #27: only dynamic codes have a queue to wait in.
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Its address could not be checked for safety just now, so the code stays suspended. Please try again later.'];
        }
        if ($safety['deferred'] === true) {
            // ⏳ #185: it cannot be checked just now (the cap, or an outage).
            //    A lift is a person's own review, so it goes ahead, and the
            //    check waits in the queue (a harmful answer suspends it again).
            $checkWaits = true;
        } elseif ($safety['allowed'] !== true) {
            dynamicQrNoteSafety($redirectId, $safety['verdict'], $target);
            return ['ok' => false, 'outcome' => 'unsafe', 'message' => $safety['message'] . ' The code stays suspended; nothing was changed.'];
        } else {
            $checkedSafe = true;
        }
        dynamicQrNoteSafety($redirectId, $safety['verdict'], $target);
    }

    // 🌐 3. Go2My.Link FIRST, when it holds the link AND the link is proved
    //    ours (round-nine review, Medium 1: never a change to a link that may
    //    be someone else's; then only CueRCode's row changes, and the admin
    //    is told to check the dashboard).
    $go2Options = dynamicQrGo2Options($options);
    $remoteChanged = false;
    $heldNote = dynamicQrHeldLinkNote($row);
    if (dynamicQrRemoteLinkIsOurs($row)) {
        if ($target === '') {
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'The website address (site_url) is not an https address, so Go2My.Link cannot be updated. Nothing was changed.'];
        }
        $settings = go2mylinkSettingsFromOptions($go2Options);
        if ($settings['problem'] !== '') {
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Go2My.Link is not set up (' . $settings['problem'] . '), so the suspension cannot be lifted. Nothing was changed.'];
        }
        $result    = go2mylinkUpdateDestination($shortCode, $target, $go2Options);
        $confirmed = ($result['ok'] === true && $result['data']['destinationUrl'] === go2mylinkEncodeDestination($target));
        if (!$confirmed && ($result['ok'] === true || $result['outcomeUnknown'] === true)) {
            $lookup = go2mylinkLookupLink($shortCode, $go2Options);
            $confirmed = ($lookup['ok'] === true && $lookup['data']['destinationUrl'] === go2mylinkEncodeDestination($target));
        }
        if (!$confirmed && $ended && $result['ok'] !== true && $result['reason'] === 'not_found') {
            // 🧹 Go2My.Link has erased it since, because its account was erased.
            $confirmed = true;
        }
        if (!$confirmed) {
            if ((string) $row['syncState'] === 'active') {
                dynamicQrNoteSyncError($redirectId, (string) $result['reason']);
            }
            // 🔁 The neutral page may be gone already (a lost answer): send it again.
            dynamicQrMarkSuspensionUnapplied($redirectId);
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Go2My.Link did not confirm the change (' . (string) $result['reason'] . '), so the code stays suspended. Please try again later.'];
        }
        $remoteChanged = true;
    }

    // 💾 4. Then here, with its audit row, in one transaction.
    try {
        getDB()->begin_transaction();
        // 🛑 #225 L1: its maker may have stopped it while Go2My.Link was being
        //    asked. Read again, and locked until this is saved.
        $endedMeanwhile = false;
        $now            = dynamicQrLoadTakedownRow($redirectId, true);
        if (!$ended && $now !== null && isset($now['endedAt'])) {
            $ended          = true;
            $endedMeanwhile = true;
        }
        $clearDisabled = '';
        if ($ownerGone && !$ended) {
            // 🗑️ #190: off for the owner's deletion, destination removed.
            $clearDisabled = ', ' . recordSwitchDateSql('tblQRRedirects', false) . "`isActive` = 0, `disabledReason` = 'owner', `destinationURL` = '', `previousDestinationURL` = NULL, "
                . '`erasureSwitchedOffAt` = COALESCE(`erasureSwitchedOffAt`, UTC_TIMESTAMP())';
        } elseif ($ended) {
            $clearDisabled = ', `previousDestinationURL` = NULL';
            if ($endedMeanwhile && $remoteChanged) {
                // 🔁 We have just sent it back to its old address, perhaps after
                //    the every-minute job had led it away: that is to be done again.
                $clearDisabled .= ', `endAppliedAt` = NULL, `endTriedAt` = NULL';
            } elseif ($remoteChanged) {
                // 🛑 #225: Go2My.Link has just confirmed the neutral page.
                $clearDisabled .= ', `endAppliedAt` = COALESCE(`endAppliedAt`, UTC_TIMESTAMP())';
            }
        } elseif (in_array($row['disabledReason'], ['abuse', 'admin'], true)) {
            $clearDisabled = ', `disabledReason` = NULL';
        }
        if (recordColumnReady('tblQRRedirects', 'suspendedAddressHash') === true) {
            // 🔐 #225: its address may have short links again.
            $clearDisabled .= ', `suspendedAddressHash` = NULL';
        }
        // 🔐 ...and so may the ones that were reported (upgrade 0071).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
        webLinkUnblockAddresses($redirectId);
        // 🧮 #183 Medium 1: no report up to $reportsUpTo counts again,
        //    whatever its status (an earlier lift's number is never lowered).
        $update = dbQuery(
            'UPDATE `tblQRRedirects` /* any kind of link */ SET `suspendedAt` = NULL, `suspendedByUserID` = NULL, `suspensionNote` = NULL, `suspensionAppliedAt` = NULL, `suspensionTriedAt` = NULL, `lastSyncError` = NULL, '
            . '`reportsCountAfterID` = GREATEST(COALESCE(`reportsCountAfterID`, 0), ?)' . $clearDisabled . ' '
            . 'WHERE `redirectID` = ? AND (`suspendedAt` IS NOT NULL OR `disabledReason` IN (\'abuse\', \'admin\'))',
            'ii',
            [$reportsUpTo, $redirectId]
        );
        $changed = ($update->affected_rows === 1);
        $update->close();

        // 👀 #183 Medium 2: only the open reports up to the one the admin saw.
        if ($changed && adminTableExists('tblAbuseReports')) {
            $reports = dbQuery(
                "UPDATE `tblAbuseReports` SET `status` = 'dismissed', `handledByUserID` = ?, `handledAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `reportID` <= ? AND `status` IN ('new', 'reviewing')",
                'iii',
                [$adminUserId, $redirectId, $reportsUpTo]
            );
            $reports->close();
            // 🧹 Decision 0137: kept for this suspension, so emptied with it. A
            //    report that is still open keeps its own.
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
            abuseReportForgetSettledAddresses($redirectId);
        }
        if ($changed && $ended) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
            webLinkForgetSettledAddress($redirectId);
        }

        $audited = false;
        if ($changed) {
            $audited = adminAuditWrite(adminAuditEntryForAdmin($admin, 'dynamic_code.restore', 'dynamic_code', (string) $row['redirectUUID'], 'success', [
                'suspended'      => ['old' => true, 'new' => false],
                'suspensionNote' => ['old' => (string) $row['suspensionNote'], 'new' => null],
            ], $reason));
        }
        if (!$changed || !$audited) {
            adminRollbackQuietly(getDB());
            if ($remoteChanged) {
                // 🔁 Go2My.Link already points at the destination: take it down again.
                dynamicQrMarkSuspensionUnapplied($redirectId);
                dynamicQrApplySuspensionLocked($redirectId, $go2Options);
            }
            return ['ok' => false, 'outcome' => 'failed', 'message' => 'Not lifted: it could not be recorded in the admin change log. The code stays suspended.'];
        }
        getDB()->commit();
        linkAddressForgetUnusedQuietly($redirectId);
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if ($remoteChanged) {
            dynamicQrMarkSuspensionUnapplied($redirectId);
            dynamicQrApplySuspensionLocked($redirectId, $go2Options);
        }
        throw $e;
    }

    if (function_exists('logActivity')) {
        logActivity('dynamic_code_restored', 'Lifted the suspension of dynamic code ' . (string) $row['redirectUUID'], 'redirect', $redirectId, ['uuid' => (string) $row['redirectUUID'], 'by' => (string) $admin['email']]);
    }

    // 🆕 Round-twelve review, Low 3 (#193): a code that was never made (it
    //    was still waiting for its check when it was suspended) has nothing
    //    live to lift: it goes back in the queue as a new code waiting for
    //    its check, asked for by its owner, and is made once it passes. When
    //    the lift's own check just said "safe", that answer is kept for the
    //    queue job (no second check is spent). #196 L1: ONLY then - a lift
    //    that made no check (the code was not on, so nothing was checked)
    //    or could not make one leaves it to be checked by the queue job.
    $neverMadeOwner = dynamicQrOwnerOf($row);
    if ((string) $row['syncState'] === 'unlinked' && !$ownerGone && $neverMadeOwner !== null) {
        if (!function_exists('linkCheckEnqueue')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
        }
        $requeued = false;
        try {
            $queueId = linkCheckEnqueue($redirectId, (string) $row['destinationURL'], 'create', null, false, $neverMadeOwner);
            if ($checkedSafe) {
                $safeStmt = dbQuery('UPDATE `tblLinkCheckQueue` SET `safeAt` = UTC_TIMESTAMP() WHERE `queueID` = ?', 'i', [$queueId]);
                $safeStmt->close();
            }
            $requeued = true;
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'A lifted code that was never made could not be put back in the link-check queue', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
            }
        }
        if (!$requeued) {
            return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted, but this code was never made (it was still waiting for its safety check) and it could not be put back in the queue. Ask a developer to check the error log.'];
        }
        return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted. This code was never made on the link service (it was still waiting for its safety check when it was suspended), so it waits again and is made once its check has passed; its owner is emailed then.'];
    }

    // ⏳ #185: the destination went live again before its check.
    $checkNote = '';
    if ($checkWaits && !$ended) {
        linkCheckEnqueueQuietly($redirectId, $target, 'restore', null, true, $adminUserId);
        $checkNote = ' The link-safety check could not be made just now, so it waits in the queue; if it finds the destination harmful, the code is suspended again.';
    }

    if ($heldNote !== '') {
        return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted here. ' . $heldNote . $checkNote];
    }
    if ($endedMeanwhile) {
        return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted. The code was ended for good at the same moment, so it stays ended: Go2My.Link is told within a few minutes to lead it to the neutral page. Its web address is removed as soon as no report about it is open.'];
    }
    if ($ended) {
        return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted. The code had been ended for good meanwhile, so it stays ended (it points at the neutral page). Its web address is removed as soon as no report about it is open.'];
    }
    if ($ownerGone) {
        return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted. Its owner has deleted their account and, by the choice they made then, it is due to be switched off, so it stays switched off (it points at the neutral page) and its destination has been removed.'];
    }

    return ['ok' => true, 'outcome' => 'restored', 'message' => 'The suspension was lifted. Go2My.Link points the code at its destination again (or at the neutral page if its owner had switched it off).' . $checkNote];
}

// ==============================================================================
// 🌐 Telling Go2My.Link
// ==============================================================================

/**
 * 🌐 Send one takedown to Go2My.Link, under the owner's per-person lock (so
 *    an owner's change cannot be sent at the same moment). Never throws.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $options 'go2mylink' (tests)
 * @return array{outcome: string, reason: string} outcome: applied | waiting | busy | not_needed | not_found | failed
 */
function dynamicQrApplySuspension(int $redirectId, #[\SensitiveParameter] array $options = []): array
{
    try {
        $row = dynamicQrLoadTakedownRow($redirectId);
    } catch (\Throwable $e) {
        return ['outcome' => 'failed', 'reason' => 'database'];
    }
    if ($row === null) {
        return ['outcome' => 'not_found', 'reason' => ''];
    }

    $ownerId = dynamicQrOwnerOf($row);
    if ($ownerId !== null && !acquireDynamicCodeLimitLock($ownerId)) {
        // 🔒 The owner's lock is busy (a change of theirs is being sent):
        //    the change flow, or the next cron run, sends the takedown.
        return ['outcome' => 'busy', 'reason' => 'lock_busy'];
    }

    try {
        $go2Options = dynamicQrGo2Options($options);
        if (isset($options['takedownPaceKind']) && $options['takedownPaceKind'] === 'background') {
            $go2Options['takedownPaceKind'] = 'background';
        }
        $result = dynamicQrApplySuspensionLocked($redirectId, $go2Options);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A takedown could not be sent to Go2My.Link', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
        $result = ['outcome' => 'failed', 'reason' => 'crashed'];
    } finally {
        if ($ownerId !== null) {
            releaseDynamicCodeLimitLock($ownerId);
        }
    }

    return $result;
}

/**
 * 🌐 The takedown itself, called ONLY while the owner's lock is held: point
 *    the Go2My.Link link at the neutral page and confirm it (by the answer, or
 *    by looking the link up), then fill suspensionAppliedAt.
 *
 * @param int                  $redirectId
 * @param array<string, mixed> $go2Options
 * @return array{outcome: string, reason: string}
 */
function dynamicQrApplySuspensionLocked(int $redirectId, #[\SensitiveParameter] array $go2Options): array
{
    $row = dynamicQrLoadTakedownRow($redirectId);
    if ($row === null) {
        return ['outcome' => 'not_found', 'reason' => ''];
    }
    if ($row['suspendedAt'] === null || $row['suspensionAppliedAt'] !== null) {
        return ['outcome' => 'not_needed', 'reason' => ''];
    }
    // 🏷️ #210 P5: only the copy that made the code can reach its link on
    //    Go2My.Link (its own address and key). Another copy leaves the
    //    takedown waiting for that copy's every-minute job; the live copy's
    //    alerts say so if it stays waiting (dynamicQrStuckTakedownAlert(),
    //    dynamicQrCopyJobsWatch()).
    if (siteCopyRowForeignRefusal($row) !== '') {
        return ['outcome' => 'waiting', 'reason' => 'other_copy'];
    }

    $state = (string) $row['syncState'];
    if ($state === 'pending') {
        // ⏳ Not known yet whether Go2My.Link made it: the tidy step settles
        //    it first, then the next run sends the takedown.
        return ['outcome' => 'waiting', 'reason' => 'pending'];
    }
    if (!in_array($state, ['active', 'unconfirmed'], true)) {
        dynamicQrMarkSuspensionApplied($redirectId);
        return ['outcome' => 'not_needed', 'reason' => 'nothing_on_go2mylink'];
    }
    if (!dynamicQrRemoteLinkIsOurs($row)) {
        // 🧑‍🔧 Round-nine review, Medium 1: the link under this code is not
        //    proved ours, so nothing is sent (it could be someone else's).
        //    Suspended here, NOT marked applied, and flagged for an admin on
        //    the Go2My.Link dashboard (dynamicQrHeldLinkNote()).
        return ['outcome' => 'needs_admin', 'reason' => (string) $row['lastSyncError']];
    }

    $shortCode = '';
    if (isset($row['shortCode']) && is_string($row['shortCode'])) {
        $shortCode = $row['shortCode'];
    }
    $target = dynamicQrUnavailablePageUrl((string) humanCheckText(humanCheckSiteConfig('site_url', '')), $shortCode);
    if ($target === '') {
        if (function_exists('logError')) {
            logError('error', 'A takedown cannot be sent: the website address (site_url) is not an https address', 'redirectID: ' . $redirectId);
        }
        return ['outcome' => 'failed', 'reason' => 'no_site_url'];
    }

    $settings = go2mylinkSettingsFromOptions($go2Options);
    if ($settings['problem'] !== '') {
        return ['outcome' => 'failed', 'reason' => (string) $settings['problem']];
    }

    // 🚨 #212 H1: a takedown's calls (the change and any look-up) are
    //    "priority": they may use the calls of each minute kept for
    //    takedowns, which members and the scheduled jobs can never use
    //    (go2mylinkPaceTake()). Every suspension - by an admin, by abuse
    //    reports, by the link-safety check or its daily re-check - is sent
    //    from here, by a web request or by the every-minute job.
    //    #212 round 23 M2: the every-minute job sends at most a few
    //    takedowns a run this way (dynamicQrApplyPendingSuspensions()); the
    //    rest of its batch use the scheduled jobs' share ("background").
    $paceKind = 'priority';
    if (isset($go2Options['takedownPaceKind']) && $go2Options['takedownPaceKind'] === 'background') {
        $paceKind = 'background';
    }
    unset($go2Options['takedownPaceKind']);
    $go2Options['paceKind'] = $paceKind;

    $result    = go2mylinkUpdateDestination($shortCode, $target, $go2Options);
    $confirmed = ($result['ok'] === true && $result['data']['destinationUrl'] === $target);

    if (!$confirmed && $result['ok'] !== true && $result['reason'] === 'not_found') {
        // 🤷 Go2My.Link has no such link: nothing sends people anywhere.
        if ($state === 'active') {
            dynamicQrNoteSyncError($redirectId, 'not_found');
        }
        dynamicQrMarkSuspensionApplied($redirectId);
        return ['outcome' => 'not_found', 'reason' => 'not_found'];
    }

    // 🤷 The answer was lost or odd: look the link up. #212 round 23 M2: NOT
    //    after an error answer (a status such as 500 or 503). Pointing a link
    //    at the neutral page can safely be sent again, so the next try (after
    //    its back-off) settles it; a look-up straight after an error only
    //    doubled the calls of a takedown Go2My.Link keeps refusing.
    $errorAnswer = ($result['ok'] !== true && (int) $result['httpStatus'] > 0);
    if (!$confirmed && !$errorAnswer && ($result['ok'] === true || $result['outcomeUnknown'] === true)) {
        $lookup = go2mylinkLookupLink($shortCode, $go2Options);
        if ($lookup['ok'] === true && $lookup['data']['destinationUrl'] === $target) {
            $confirmed = true;
        }
    }

    if (!$confirmed) {
        // 📝 A held row keeps its reason (it decides whether the link is ours).
        if ($state === 'active') {
            dynamicQrNoteSyncError($redirectId, (string) $result['reason']);
        }
        return ['outcome' => 'failed', 'reason' => (string) $result['reason']];
    }

    dynamicQrMarkSuspensionApplied($redirectId);

    return ['outcome' => 'applied', 'reason' => ''];
}

/**
 * 🏷️ May this run call Go2My.Link or Google? Only when the copy of the site
 *    knows which copy it is (#210 P1, siteCopyCurrent(): from its own folder
 *    name or marker file; it used to need CUERCODE_SITE_COPY on the cron
 *    line, #181). '' = yes; otherwise the reason word 'copy_unknown'. The
 *    cron jobs themselves already stop on an unknown copy
 *    (siteCopyMayRunJobs()); this is the same rule kept at each step. A
 *    test copy runs its steps on its own codes only (#210 P5).
 *
 * @param array<string, mixed> $options 'siteCopy' (tests; otherwise siteCopyCurrent())
 * @return string
 */
function dynamicQrCronCopyProblem(array $options): string
{
    $siteCopy = '';
    if (isset($options['siteCopy']) && is_string($options['siteCopy'])) {
        $siteCopy = $options['siteCopy'];
    } else {
        $siteCopy = siteCopyCurrent();
    }

    if (!siteCopyIsKnown($siteCopy)) {
        return 'copy_unknown';
    }

    return '';
}

/**
 * 🔁 The email-queue cron job's step: send every takedown Go2My.Link has not
 *    confirmed yet (the one tried longest ago first, never-tried before all
 *    others, #183 Low 6; at most 25 a run).
 *
 * @param array<string, mixed> $options 'go2mylink', 'batch', 'siteCopy' (tests)
 * @return array{ok: bool, skipped: string, looked: int, applied: int, waiting: int, failed: int}
 */
function dynamicQrApplyPendingSuspensions(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'looked' => 0, 'applied' => 0, 'waiting' => 0, 'failed' => 0];

    if (!function_exists('dbQuery')) {
        return $summary;
    }
    if (!dynamicQrUpgrade0008Ready()) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }

    $batch = CUERCODE_TAKEDOWN_REAPPLY_BATCH;
    if (isset($options['batch']) && is_int($options['batch']) && $options['batch'] > 0) {
        $batch = $options['batch'];
    }

    // 🔁 #183 Low 6: the one waiting longest since it was last TRIED goes
    //    first (never tried before all others), so a few that keep failing
    //    cannot block every newer takedown (upgrade 0009's suspensionTriedAt).
    //    #212 round 23 M2: and each code BACKS OFF. It is tried again only
    //    once as long has passed since its last try as had passed between its
    //    suspension and that try - at least 1 minute, at most 60 - so a code
    //    tried every time it is due is tried 1, 2, 4, 8 ... minutes apart, then
    //    once an hour (CUERCODE_TAKEDOWN_BACKOFF_*). A takedown Go2My.Link
    //    keeps refusing can no longer use every minute, all day.
    //    #214 round 24 M2: the gap is measured from when the takedown last
    //    STARTED WAITING (dynamicQrTakedownClockSql()), so one that must be
    //    sent again days after its suspension starts again at 1 minute.
    //    #214 round 26 L1: a code still being SETTLED ('pending': not known
    //    yet whether Go2My.Link made it) goes LAST. Its step only waits and
    //    puts its last try back, so it would stay at the front for ever, and
    //    25 or more of them filled every run and starved the takedowns that
    //    are due. The tidy step settles them; then they are sent in turn.
    $orderSql   = "(`syncState` = 'pending'), `suspendedAt`, `redirectID`";
    $triedSql   = '';
    $backOffSql = '';
    $backOffArg = [];
    if (dynamicQrUpgrade0009Ready()) {
        $due        = dynamicQrTakedownDueSql();
        $orderSql   = "(`syncState` = 'pending'), `suspensionTriedAt` IS NOT NULL, `suspensionTriedAt`, `suspendedAt`, `redirectID`";
        $triedSql   = ', `suspensionTriedAt`';
        $backOffSql = 'AND ' . $due['sql'] . ' ';
        $backOffArg = $due['params'];
    }

    // 🧑‍🔧 Round-nine review, Medium 1: a held code whose link is not proved
    //    ours is never sent (it waits for an admin), so it is not picked.
    $proved       = CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS;
    $placeholders = implode(', ', array_fill(0, count($proved), '?'));

    // 🏷️ #210 P5: only this copy's codes (the others' are sent by theirs).
    $ownCopy = siteCopyRowOwnSql();

    try {
        $stmt = dbQuery(
            'SELECT `redirectID`' . $triedSql . ' FROM `tblQRRedirects` /* any kind of link */ WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL '
            . "AND NOT (`syncState` = 'unconfirmed' AND COALESCE(`lastSyncError`, '') NOT IN (" . $placeholders . ')) '
            . $backOffSql
            . ltrim($ownCopy['sql']) . ' '
            . 'ORDER BY ' . $orderSql . ' LIMIT ?',
            str_repeat('s', count($proved)) . str_repeat('i', count($backOffArg)) . $ownCopy['types'] . 'i',
            array_merge($proved, $backOffArg, $ownCopy['params'], [$batch])
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Waiting takedowns could not be read', get_class($e));
        }
        return $summary;
    }

    $summary['ok'] = true;
    if ($rows === []) {
        return $summary;
    }

    $copyProblem = dynamicQrCronCopyProblem($options);
    if ($copyProblem !== '') {
        $summary['skipped'] = $copyProblem;
        $summary['waiting'] = count($rows);
        return $summary;
    }

    $settings = go2mylinkSettingsFromOptions(dynamicQrGo2Options($options));
    if ($settings['problem'] !== '') {
        $summary['skipped'] = (string) $settings['problem'];
        $summary['waiting'] = count($rows);
        return $summary;
    }

    // 🚦 #212 round 23 M2: at most this many takedowns a run use the calls
    //    of each minute kept for takedowns (that number, "Of those, calls a
    //    minute kept for takedowns"; at least 1). The rest of the batch use
    //    the scheduled jobs' share, so members keep theirs. A takedown sent
    //    from a web request (an admin suspending, reports, the link check)
    //    still uses the kept calls.
    $priorityCap = (int) go2mylinkPaceSettings()['priorityReserve'];
    if (isset($options['priorityCap']) && is_int($options['priorityCap'])) {
        $priorityCap = $options['priorityCap'];
    }
    $priorityCap  = max(1, $priorityCap);
    $priorityUsed = 0;

    foreach ($rows as $row) {
        $summary['looked']++;
        dynamicQrNoteSuspensionTried((int) $row['redirectID']);
        $stepOptions = $options;
        if ($priorityUsed >= $priorityCap) {
            $stepOptions['takedownPaceKind'] = 'background';
        }
        $step = dynamicQrApplySuspension((int) $row['redirectID'], $stepOptions);
        // 🕒 #214 round 24 L3: a step that called nobody - held back by
        //    CueRCode's own pacing, the owner's lock busy, or the code still
        //    being settled - was not a try, so its last try time is put back
        //    and it does not wait out a back-off it never earned. (It is
        //    noted before the step, so a step that crashes the run still
        //    counts and cannot hold the front of the queue for ever.)
        if ($step['reason'] === 'paced' || in_array($step['outcome'], ['waiting', 'busy'], true)) {
            $previousTry = null;
            if (array_key_exists('suspensionTriedAt', $row) && $row['suspensionTriedAt'] !== null) {
                $previousTry = (string) $row['suspensionTriedAt'];
            }
            dynamicQrNoteSuspensionTried((int) $row['redirectID'], $previousTry, true);
        }
        // 🔢 Only a takedown that called Go2My.Link counts towards the cap
        //    (one settled here, waiting, or held for an admin calls nobody).
        if (!in_array($step['outcome'], ['not_needed', 'waiting', 'busy', 'needs_admin'], true)) {
            $priorityUsed++;
        }
        if (in_array($step['outcome'], ['applied', 'not_needed', 'not_found'], true)) {
            $summary['applied']++;
        } elseif (in_array($step['outcome'], ['waiting', 'busy'], true)) {
            $summary['waiting']++;
        } elseif ($step['reason'] === 'paced' || $step['reason'] === 'rate_limited') {
            // ⏳ #209: this minute's calls to Go2My.Link are used up (or it
            //    asked CueRCode to wait): this one and the rest wait for the next run.
            $summary['waiting'] += count($rows) - $summary['looked'] + 1;
            break;
        } else {
            $summary['failed']++;
        }
    }

    return $summary;
}

/**
 * 🕒 Note that a takedown was just tried (suspensionTriedAt, upgrade 0009;
 *    #183 Low 6). Best effort; before upgrade 0009 there is nothing to note.
 *    #214 L3: with $restore, put back the time it had before instead (a step
 *    that turned out to call nobody).
 *
 * @param int         $redirectId
 * @param string|null $previous   With $restore: the earlier time (null = never tried)
 * @param bool        $restore    True to put $previous back
 * @return void
 */
function dynamicQrNoteSuspensionTried(int $redirectId, ?string $previous = null, bool $restore = false): void
{
    if (!dynamicQrUpgrade0009Ready()) {
        return;
    }

    // 📅 #214: `updatedAt` = `updatedAt` keeps the code's own change time as
    //    it was (a takedown try changes nothing about the code). Without it,
    //    every try restarted the 10 minutes after which the tidy step
    //    settles a code still "pending", so a suspended pending code tried
    //    every minute was never settled.
    try {
        if ($restore) {
            $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `suspensionTriedAt` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'si', [$previous, $redirectId]);
        } else {
            $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `suspensionTriedAt` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'i', [$redirectId]);
        }
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A takedown attempt could not be noted', 'redirectID: ' . $redirectId . ' | ' . get_class($e));
        }
    }
}

/**
 * 🗒️ The takedown step's summary as plain lines for the cron output (counts
 *    and reason words only). PURE.
 *
 * @param array<string, mixed> $summary From dynamicQrApplyPendingSuspensions()
 * @return array<int, string>
 */
function dynamicQrApplyPendingLines(array $summary): array
{
    if ($summary['ok'] !== true) {
        return ['CueRCode takedowns: the waiting takedowns could not be read (database problem, see the error log).'];
    }
    if ($summary['skipped'] === 'copy_unknown') {
        return ['CueRCode takedowns: ' . (int) $summary['waiting'] . ' suspended code(s) still point at their destination on Go2My.Link and were NOT sent, because ' . siteCopyUnknownAdvice()];
    }
    if ($summary['skipped'] !== '' && $summary['skipped'] !== 'upgrade_waiting') {
        return ['CueRCode takedowns: ' . (int) $summary['waiting'] . ' suspended code(s) were not sent to Go2My.Link (' . $summary['skipped'] . ').'];
    }
    if ($summary['looked'] > 0) {
        return ['CueRCode takedowns: sent ' . (int) $summary['looked'] . ' waiting takedown(s): ' . (int) $summary['applied'] . ' confirmed, '
            . (int) $summary['waiting'] . ' still waiting, ' . (int) $summary['failed'] . ' failed (tried again next run).'];
    }

    return [];
}

/**
 * 🚨 #212 round 23 M2: email every Global Admin when a takedown is still not
 *    confirmed "takedown_stuck_alert_minutes" (60 by default) after the code
 *    was suspended - at most once every 6 hours (humanCheckStateLogDue()).
 *    Until a takedown is confirmed the printed code may still send people to
 *    the harmful address, and a takedown Go2My.Link keeps refusing is only
 *    tried with longer and longer gaps. Run by the every-minute job after
 *    the takedowns. Only reads the count and queues an email; calls nobody.
 *
 * @param array<string, mixed> $options 'minutes' and 'due' (a stand-in for humanCheckStateLogDue()) (tests)
 * @return array{stuck: int, sent: int}
 */
function dynamicQrStuckTakedownAlert(array $options = []): array
{
    $answer = ['stuck' => 0, 'sent' => 0];
    if (!function_exists('dbQuery') || !dynamicQrUpgrade0008Ready()) {
        return $answer;
    }
    // 📮 Who is emailed: dynamicQrGlobalAdminEmails() lives with the daily email.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';

    $minutes = go2mylinkPaceNumber('humanCheckSiteConfig', CUERCODE_SETTING_TAKEDOWN_STUCK_ALERT, CUERCODE_TAKEDOWN_STUCK_ALERT_DEFAULT, 5, 1440);
    if (isset($options['minutes']) && is_int($options['minutes'])) {
        $minutes = $options['minutes'];
    }
    $due = 'humanCheckStateLogDue';
    if (isset($options['due']) && is_callable($options['due'])) {
        $due = $options['due'];
    }

    // ⏱️ #214 round 24 M2: counted from when each takedown last started
    //    waiting (a takedown that must be sent again days after its
    //    suspension is not "stuck" the moment it starts waiting again).
    $clock = dynamicQrTakedownClockSql();
    $stmt  = dbQuery(
        'SELECT COUNT(*) AS `stuck`, MIN(' . $clock . ') AS `oldest` FROM `tblQRRedirects` /* any kind of link */ '
        . 'WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL AND ' . $clock . ' <= UTC_TIMESTAMP() - INTERVAL ? MINUTE',
        'i',
        [$minutes]
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return $answer;
    }
    $answer['stuck'] = (int) $row['stuck'];
    if ($answer['stuck'] === 0) {
        return $answer;
    }

    if ($due('log:takedown_stuck', CUERCODE_TAKEDOWN_STUCK_ALERT_GAP_SECONDS) !== true) {
        return $answer;
    }

    $lines = [
        number_format($answer['stuck']) . ' suspended dynamic code(s) have waited more than ' . $minutes . ' minutes for Go2My.Link to confirm the takedown (the longest has waited since ' . (string) $row['oldest'] . ' UTC).',
        'Until a takedown is confirmed, the printed code may still send people to its destination.',
        'CueRCode keeps trying, with longer gaps each time (1, 2, 4 ... minutes, then once an hour), so Go2My.Link is not flooded.',
        'What to check: /admin/held-codes/ and the suspended codes on /admin/abuse/, the Go2My.Link connection on /admin/settings/ (Dynamic QR codes, "Test the connection"), and the link itself on the Go2My.Link dashboard, where it can be switched off by hand. You are emailed about this at most once every 6 hours.',
    ];
    foreach (dynamicQrGlobalAdminEmails() as $recipient) {
        if (dynamicQrQueueNotice($recipient, 'CueRCode: a takedown is not confirmed yet', $lines, [], dynamicQrSitePage('/admin/held-codes/'), 'Open held codes')) {
            $answer['sent']++;
        }
    }

    return $answer;
}

/**
 * 🔒 Take (true) or let go of (false) the daily job's one-run-at-a-time lock,
 *    named per database (CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL). Throws on a
 *    database problem when taking it (the caller reports it).
 *
 * @param bool $take
 * @return bool Taking: true when this run holds it; letting go: always true
 */
function dynamicQrDailyLock(bool $take): bool
{
    return dynamicQrJobLock(CUERCODE_DYNAMIC_DAILY_LOCK_PREFIX, $take);
}

/**
 * 🔒 Take (true) or let go of (false) a scheduled job's one-run-at-a-time
 *    lock: the fixed prefix (a bound ?) and part of a hash of the database's
 *    name, so alpha, beta and live on one database server never block each
 *    other. Taking never waits. Throws on a database problem when taking it
 *    (the caller reports it). Used by the daily job, and by the every-minute
 *    job around its dynamic-code steps (#212 Info).
 *
 * @param string $prefix A CUERCODE_DYNAMIC_*_LOCK_PREFIX constant
 * @param bool   $take
 * @return bool Taking: true when this run holds it; letting go: always true
 */
function dynamicQrJobLock(string $prefix, bool $take): bool
{
    // 🏷️ #210 P5: each copy runs its own jobs on its own rows, so each has
    //    its own lock: live's name exactly as before, "alpha:<prefix>..." for
    //    alpha (siteCopyScopedName()). The copies never block each other.
    $prefix = siteCopyScopedName($prefix, siteCopyValuesCopy());

    if (!$take) {
        try {
            $releaseStmt = dbQuery('SELECT RELEASE_LOCK(' . CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL . ') AS `releaseResult`', 's', [$prefix]);
            $releaseStmt->close();
        } catch (\Throwable $e) {
            // The lock belongs to this connection and ends with it anyway.
        }
        return true;
    }

    $lockStmt = dbQuery('SELECT GET_LOCK(' . CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL . ', 0) AS `lockResult`', 's', [$prefix]);
    $lockRow  = $lockStmt->get_result()->fetch_assoc();
    $lockStmt->close();

    return is_array($lockRow) && (int) $lockRow['lockResult'] === 1;
}

// ⏱️ #210 P5, P6: how many hours overdue another copy's code must be before
//    live re-checks it is a Global Admin setting now (siteCopyJobLimits(),
//    fn_site_copy_rows.php; CUERCODE_RECHECK_TAKEOVER_HOURS is its default).

/** ⏱️ #212 round 23 L3: the dynamic-code steps not run for this long while their lock is busy is said on the error output. */
if (!defined('CUERCODE_DYNAMIC_MINUTE_STUCK_SECONDS')) {
    define('CUERCODE_DYNAMIC_MINUTE_STUCK_SECONDS', 600);
}

/**
 * 🕒 #212 round 23 L3: note that the every-minute job's dynamic-code steps
 *    ran just now (they hold their lock). Kept in the small state table the
 *    alerts use (tblHumanCheckState). Best effort.
 *
 * @return void
 */
function dynamicQrMinuteStepsRan(): void
{
    // 🏷️ #210 P5: one note per copy ('job:dynamic_minute_ran' on live, as
    //    before); a test copy's also says its jobs are running
    //    (siteCopyJobsRunningRefusal()).
    siteCopyJobNoteRan(CUERCODE_JOB_MINUTE_RAN_KEY);
}

/**
 * 📣 #212 round 23 L3: what to say on the error output when the dynamic-code
 *    steps' lock is busy: '' while an earlier run is simply still working,
 *    a plain warning once they have not run for
 *    CUERCODE_DYNAMIC_MINUTE_STUCK_SECONDS (an earlier run seems stuck), at
 *    most once an hour (humanCheckStateLogDue()). Until then the steps were
 *    skipped silently on a quiet cron line.
 *
 * @param callable|null $due A stand-in for humanCheckStateLogDue() (tests)
 * @return string
 */
function dynamicQrMinuteLockBusyMessage(?callable $due = null): string
{
    if ($due === null) {
        $due = 'humanCheckStateLogDue';
    }
    if (!function_exists('humanCheckStateTableReady') || !humanCheckStateTableReady()) {
        return '';
    }

    $since = null;
    try {
        // 🏷️ #210 P5: this copy's own note (siteCopyScopedName()).
        $stmt = dbQuery('SELECT TIMESTAMPDIFF(SECOND, `checkedAt`, NOW()) AS `since` FROM `tblHumanCheckState` WHERE `stateKey` = ?', 's', [siteCopyScopedName(CUERCODE_JOB_MINUTE_RAN_KEY, siteCopyValuesCopy())]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $since = (int) $row['since'];
        }
    } catch (\Throwable $e) {
        return '';
    }

    if ($since === null || $since < CUERCODE_DYNAMIC_MINUTE_STUCK_SECONDS || $due(siteCopyScopedName('log:dynamic_minute_busy', siteCopyValuesCopy()), 3600) !== true) {
        return '';
    }
    if (function_exists('logError')) {
        logError('warning', 'The every-minute job\'s dynamic-code steps have not run for ' . (int) floor($since / 60) . ' minutes: their lock is still held', '');
    }

    return 'CueRCode dynamic codes: these steps (settling codes, deleted accounts\' codes, waiting link checks, the comparison, the hold-up alert) have not run for '
        . (int) floor($since / 60) . ' minutes, because an earlier run still holds their lock. If this keeps appearing, an earlier run is stuck: look for a long-running '
        . 'process_email_queue.php on the server and the error log. Takedowns are still sent. (Said at most once an hour.)';
}

// ==============================================================================
// 🔁 dynamicQrRecheckSafety() - the daily re-check (WP4e)
// ==============================================================================

/**
 * 🔢 The order codes are checked again in. Every short link of a web-link code
 *    is in this list too (#27), so there can be far more of them than the day's
 *    re-checks. A code never checked comes first. For the others the time since
 *    their last check counts more when harm is more likely or would reach more
 *    people: 30 times for a code with an open report, 7 times for one made in
 *    the last week or scanned often. So those are checked about daily, and every
 *    other code still gets its turn, however many there are.
 *
 * @return string For ORDER BY
 */
function dynamicQrRecheckOrderSql(): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
    $busy = '';
    if (dynamicQrUpgrade0010Ready()) {
        $busy = ' OR `scanTotal` >= ' . CUERCODE_TAKEDOWN_RECHECK_BUSY_SCANS;
    }

    return '`safetyCheckedAt` IS NOT NULL, TIMESTAMPDIFF(MINUTE, `safetyCheckedAt`, UTC_TIMESTAMP()) * CASE '
        . "WHEN EXISTS (SELECT 1 FROM `tblAbuseReports` AS `open` WHERE `open`.`redirectID` = `tblQRRedirects`.`redirectID` AND `open`.`status` IN ('new', 'reviewing')) THEN 30 "
        . 'WHEN `createdAt` >= DATE_SUB(NOW(), INTERVAL 7 DAY)' . $busy . ' THEN 7 ELSE 1 END DESC, `redirectID`';
}

/**
 * 🔁 Check every code in use again (active, switched on, not suspended), in the
 *    order of dynamicQrRecheckOrderSql(), at most 200 a run; a destination now listed as
 *    unsafe is suspended automatically. Stops early after three unanswered
 *    checks in a row that show the provider is down (an outage reason,
 *    urlReputationReasonIsOutage(); a refusal of one address never counts,
 *    #183 Medium 4).
 *
 * @param array<string, mixed> $options 'linkSafety' and 'go2mylink' (tests), 'batch',
 *                                      'afterHours', 'siteCopy'
 * @return array{ok: bool, skipped: string, checked: int, safe: int, unsafe: int, unchecked: int, notCheckable: int, suspended: int, stoppedEarly: bool, left: int, reason: string}
 *         notCheckable: of the unchecked, those the provider refused as not valid addresses (#183)
 */
function dynamicQrRecheckSafety(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ok' => false, 'skipped' => '', 'checked' => 0, 'safe' => 0, 'unsafe' => 0, 'unchecked' => 0, 'notCheckable' => 0, 'suspended' => 0, 'stoppedEarly' => false, 'left' => 0, 'reason' => ''];

    if (!function_exists('dbQuery')) {
        return $summary;
    }
    if (!dynamicQrUpgrade0008Ready()) {
        $summary['ok']      = true;
        $summary['skipped'] = 'upgrade_waiting';
        return $summary;
    }

    $batch = CUERCODE_TAKEDOWN_RECHECK_BATCH;
    if (isset($options['batch']) && is_int($options['batch']) && $options['batch'] > 0) {
        $batch = $options['batch'];
    }
    $afterHours = CUERCODE_TAKEDOWN_RECHECK_AFTER_HOURS;
    if (isset($options['afterHours']) && is_int($options['afterHours']) && $options['afterHours'] >= 0) {
        $afterHours = $options['afterHours'];
    }

    // 🏷️ #210 P5: this copy's codes; live also takes over any other copy's
    //    code whose own re-check is long overdue (dynamicQrRecheckCopySql()).
    $copySql = dynamicQrRecheckCopySql();
    $due = "`syncState` = 'active' AND `isActive` = 1 AND `disabledReason` IS NULL AND `suspendedAt` IS NULL "
        . 'AND (`safetyCheckedAt` IS NULL OR `safetyCheckedAt` <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR))' . $copySql['sql'];

    try {
        $stmt = dbQuery(
            'SELECT `redirectID`, `redirectUUID`, `ownerUserID`, `destinationURL`, `lastSyncError` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . $due . ' ORDER BY ' . dynamicQrRecheckOrderSql() . ' LIMIT ?',
            'i' . $copySql['types'] . 'i',
            array_merge([$afterHours], $copySql['params'], [$batch])
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The daily link-safety re-check could not read the codes', get_class($e));
        }
        return $summary;
    }

    $summary['ok'] = true;
    if ($rows === []) {
        return $summary;
    }

    $copyProblem = dynamicQrCronCopyProblem($options);
    if ($copyProblem !== '') {
        $summary['skipped'] = $copyProblem;
        $summary['left']    = dynamicQrRecheckCountDue($due, $afterHours, $copySql);
        return $summary;
    }

    $safetyBase = [];
    if (isset($options['linkSafety']) && is_array($options['linkSafety'])) {
        $safetyBase = $options['linkSafety'];
    }
    $settings = urlReputationReadSettings();
    if (isset($safetyBase['settings']) && is_array($safetyBase['settings'])) {
        $settings = $safetyBase['settings'];
    }
    if (!urlReputationHasUsableProvider($settings)) {
        $summary['skipped'] = 'not_configured';
        $summary['left']    = dynamicQrRecheckCountDue($due, $afterHours, $copySql);
        return $summary;
    }

    $unansweredInARow = 0;
    foreach ($rows as $row) {
        $redirectId = (int) $row['redirectID'];
        // 🔑 An address that cannot be opened here cannot be checked. Dated as
        //    "unchecked", so that it waits its turn (the error log says why).
        if (isset($row['addressUnreadable'])) {
            $noteStmt = dbQuery("UPDATE `tblQRRedirects` /* any kind of link */ SET `safetyVerdict` = 'unchecked', `safetyCheckedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?", 'i', [$redirectId]);
            $noteStmt->close();
            $summary['checked']++;
            $summary['unchecked']++;
            $summary['notCheckable']++;
            continue;
        }
        $safetyOptions = $safetyBase;
        $safetyOptions['redirectID'] = $redirectId;
        if ($row['ownerUserID'] !== null) {
            $safetyOptions['userID'] = (int) $row['ownerUserID'];
        }

        $safety  = dynamicQrCheckDestinationSafety((string) $row['destinationURL'], 'recheck', $safetyOptions);
        $checked = (string) $row['destinationURL'];
        // 🧭 Round-nine review, Low 1: for a code marked out of step, the
        //    address Go2My.Link may really be using is checked too; an unsafe
        //    answer about either suspends the code.
        if ($safety['verdict'] !== 'unsafe' && $safety['reason'] !== 'cap_reached' && dynamicQrRowIsOutOfStep($row)) {
            $liveTarget = dynamicQrOutOfStepTarget($redirectId);
            if ($liveTarget !== '' && $liveTarget !== (string) $row['destinationURL']) {
                $liveSafety = dynamicQrCheckDestinationSafety($liveTarget, 'recheck', $safetyOptions);
                if ($liveSafety['verdict'] === 'unsafe' || $liveSafety['reason'] === 'cap_reached' || $safety['verdict'] === 'safe') {
                    $safety  = $liveSafety;
                    $checked = $liveTarget;
                }
            }
        }
        // 🔢 #185, decision 0052: the re-check's share of today's cap is used
        //    up. The run stops; this code and the rest stay due (nothing is
        //    marked checked) and are the first checked after midnight (UTC).
        if ($safety['reason'] === 'cap_reached') {
            $summary['stoppedEarly'] = true;
            $summary['reason']       = 'cap_reached';
            break;
        }
        $summary['checked']++;
        // 🛡️ #203 I3: noted only while the code still has the destination
        //    read for this check (the member may have changed it meanwhile).
        dynamicQrNoteSafety($redirectId, $safety['verdict'], (string) $row['destinationURL']);

        if ($safety['verdict'] === 'unsafe') {
            $summary['unsafe']++;
            $unansweredInARow = 0;
            $providerName = $safety['provider'];
            $providers    = urlReputationProviders();
            if (isset($providers[$safety['provider']])) {
                $providerName = $providers[$safety['provider']]['name'];
            }
            $suspended = dynamicQrSuspend(
                $redirectId,
                ['type' => 'system', 'label' => 'link-safety check'],
                'Suspended automatically by the daily link-safety re-check: ' . $providerName . ' lists the destination (' . implode(', ', $safety['threatTypes']) . ').',
                array_merge($options, ['source' => 'link_safety', 'listedAddress' => $checked, 'facts' => ['providerName' => $providerName, 'threatTypes' => $safety['threatTypes']]])
            );
            if ($suspended['outcome'] === 'suspended') {
                $summary['suspended']++;
            }
            continue;
        }

        if ($safety['verdict'] === 'safe') {
            $summary['safe']++;
            $unansweredInARow = 0;
            continue;
        }

        $summary['unchecked']++;
        if (!urlReputationReasonIsOutage((string) $safety['reason'])) {
            // 🧾 #183 Medium 4: the provider refused THIS address (or the
            //    check said something else about it alone). Not a sign the
            //    provider is down, so it never counts towards stopping early:
            //    a few such codes cannot stop every daily run. Counted and
            //    shown in the daily email.
            $summary['notCheckable']++;
            $unansweredInARow = 0;
            continue;
        }
        $summary['reason'] = $safety['reason'];
        $unansweredInARow++;
        if ($unansweredInARow >= CUERCODE_TAKEDOWN_RECHECK_STOP_AFTER) {
            $summary['stoppedEarly'] = true;
            break;
        }
    }

    $summary['left'] = dynamicQrRecheckCountDue($due, $afterHours, $copySql);

    return $summary;
}

/**
 * 🔁 The WHOLE daily re-check (eighth-round review, Medium 5, #183): runs
 *    dynamicQrRecheckSafety() batch after batch until no code is due, so
 *    "every code in use is checked again every day" stays true however many
 *    codes there are (Google allows 6000 look-ups a minute). It stops early
 *    when a batch was skipped, the provider is down (stoppedEarly), a batch
 *    checked nothing, or the time limit (15 minutes by default) is reached -
 *    then 'timeUp' is true and the lines say how many are still due, so the
 *    owner sees it in the cron email.
 *
 * @param array<string, mixed> $options As for dynamicQrRecheckSafety(), plus 'timeLimitSeconds' (tests)
 * @return array<string, mixed> The summed summary, plus batches (int) and timeUp (bool)
 */
function dynamicQrRecheckAllDue(#[\SensitiveParameter] array $options = []): array
{
    $timeLimit = CUERCODE_TAKEDOWN_RECHECK_TIME_LIMIT_SECONDS;
    if (isset($options['timeLimitSeconds']) && is_int($options['timeLimitSeconds']) && $options['timeLimitSeconds'] >= 0) {
        $timeLimit = $options['timeLimitSeconds'];
    }
    $started = microtime(true);

    $total = null;
    $batches = 0;
    $timeUp = false;
    while (true) {
        $batch = dynamicQrRecheckSafety($options);
        $batches++;
        if ($total === null) {
            $total = $batch;
        } else {
            foreach (['checked', 'safe', 'unsafe', 'unchecked', 'notCheckable', 'suspended'] as $countKey) {
                $total[$countKey] += $batch[$countKey];
            }
            $total['ok']           = ($total['ok'] && $batch['ok']);
            $total['skipped']      = $batch['skipped'];
            $total['stoppedEarly'] = $batch['stoppedEarly'];
            $total['left']         = $batch['left'];
            if ($batch['reason'] !== '') {
                $total['reason'] = $batch['reason'];
            }
        }

        if ($batch['ok'] !== true || $batch['skipped'] !== '' || $batch['stoppedEarly'] === true || $batch['checked'] === 0 || $batch['left'] === 0) {
            break;
        }
        if ((microtime(true) - $started) >= $timeLimit) {
            $timeUp = true;
            break;
        }
    }

    $total['batches'] = $batches;
    $total['timeUp']  = $timeUp;

    return $total;
}

/**
 * 🏷️ #210 P5: which codes the daily re-check of THIS copy looks at.
 *
 *   - A test copy: its own codes only (it checks them with its own key).
 *   - Live: its own codes, AND any other copy's working code whose own
 *     re-check is more than siteCopyJobLimits()['takeoverHours'] (48 unless a
 *     Global Admin changed it, #210 P6) hours overdue (that
 *     copy's daily job has stopped). Live then finds a code that has become
 *     dangerous and suspends it here; the takedown itself waits for the
 *     code's own copy (only it can reach that link), and live's alerts say
 *     so while it waits. This is the safest choice: a dangerous code is
 *     never left unnoticed because its copy's jobs are not running.
 *   - Live before upgrade 0042: nothing is added (every code is live's).
 *
 * @return array{sql: string, types: string, params: array<int, mixed>}
 */
function dynamicQrRecheckCopySql(): array
{
    $copy = siteCopyValuesCopy();
    if ($copy !== 'live' || !siteCopyRowsReady()) {
        return siteCopyRowOwnSql();
    }

    return [
        'sql'    => ' AND (`siteCopy` = ? OR COALESCE(`safetyCheckedAt`, `createdAt`) <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR))',
        'types'  => 'si',
        'params' => ['live', siteCopyJobLimits()['takeoverHours']],
    ];
}

/**
 * 🔢 How many codes are still due for the re-check (0 when it cannot be read).
 *
 * @param string $due        The WHERE condition (one ? for the hours, then the copy's, dynamicQrRecheckCopySql())
 * @param int    $afterHours
 * @param array  $copySql    dynamicQrRecheckCopySql() ('types' and 'params' are used)
 * @return int
 */
function dynamicQrRecheckCountDue(string $due, int $afterHours, array $copySql = ['types' => '', 'params' => []]): int
{
    try {
        $stmt = dbQuery('SELECT COUNT(*) AS `due` FROM `tblQRRedirects` /* any kind of link */ WHERE ' . $due, 'i' . $copySql['types'], array_merge([$afterHours], $copySql['params']));
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }

    if (!is_array($row)) {
        return 0;
    }

    return (int) $row['due'];
}

/**
 * 🗒️ The re-check's summary as plain lines (counts and reason words only). PURE.
 *
 * @param array<string, mixed> $summary From dynamicQrRecheckSafety()
 * @return array<int, string>
 */
function dynamicQrRecheckLines(array $summary): array
{
    if ($summary['ok'] !== true) {
        return ['Link-safety re-check: the codes could not be read (database problem, see the error log).'];
    }
    if ($summary['skipped'] === 'copy_unknown') {
        return ['Link-safety re-check: NOT run (' . (int) $summary['left'] . ' code(s) due), because ' . siteCopyUnknownAdvice()];
    }
    if ($summary['skipped'] === 'not_configured') {
        return ['Link-safety re-check: NOT run, because no link-safety provider has a key saved (' . (int) $summary['left'] . ' code(s) due). Enter the Google Web Risk key on /admin/settings/ (Dynamic QR codes).'];
    }
    if ($summary['skipped'] === 'upgrade_waiting') {
        return ['Link-safety re-check: waiting for database upgrade 0008.'];
    }

    $lines = ['Link-safety re-check: checked ' . (int) $summary['checked'] . ' code(s): ' . (int) $summary['safe'] . ' safe, '
        . (int) $summary['unsafe'] . ' listed as unsafe (' . (int) $summary['suspended'] . ' suspended), ' . (int) $summary['unchecked'] . ' could not be checked. '
        . (int) $summary['left'] . ' still due.'];
    if (isset($summary['notCheckable']) && (int) $summary['notCheckable'] > 0) {
        $lines[] = 'Link-safety re-check: ' . (int) $summary['notCheckable'] . ' code(s) have a destination the link-safety service refused as not a valid address, so they could not be checked (new and changed destinations like that are refused; these are older).';
        // 🩺 #186 Info 3: when EVERY answer was such a refusal (three or
        //    more), the likelier cause is a change at the service (its API),
        //    not that many addresses went bad at once.
        if ((int) $summary['notCheckable'] >= CUERCODE_TAKEDOWN_RECHECK_STOP_AFTER && (int) $summary['notCheckable'] === (int) $summary['checked']) {
            $lines[] = 'Link-safety re-check: WARNING - every address checked was refused as not valid. That usually means something changed at the link-safety service (for example its API), not that the addresses are wrong: new and changed destinations are being refused until it is put right. Check the error log and the service\'s status.';
        }
    }
    if ($summary['stoppedEarly'] === true && $summary['reason'] === 'cap_reached') {
        // 🔢 #185, decision 0052: not a fault - the cap the owner chose.
        $lines[] = 'Link-safety re-check: stopped - today\'s share of link-safety checks for the re-check is used up (decision 0052). The ' . (int) $summary['left'] . ' code(s) still due are checked first after midnight (UTC); if this happens every day, raise the daily cap or the re-check\'s share on /admin/settings/.';
    } elseif ($summary['stoppedEarly'] === true) {
        $lines[] = 'Link-safety re-check: stopped early - the provider could not answer ' . CUERCODE_TAKEDOWN_RECHECK_STOP_AFTER . ' times in a row (' . urlReputationReasonText((string) $summary['reason']) . ').';
    }
    if (isset($summary['timeUp']) && $summary['timeUp'] === true) {
        $lines[] = 'Link-safety re-check: stopped at its time limit with ' . (int) $summary['left'] . ' code(s) still due, so not every code was checked today. The next run carries on with them; if this happens often, run the job more often (it is safe to run every hour).';
    }

    return $lines;
}

// ==============================================================================
// 👀 #210 P5: the live copy watches the test copies' own jobs
// ==============================================================================

/** @var int Gap (seconds) between two "a test site's jobs need attention" emails about the same copy. */
if (!defined('CUERCODE_COPY_JOBS_WATCH_GAP_SECONDS')) {
    define('CUERCODE_COPY_JOBS_WATCH_GAP_SECONDS', 21600);
}

/**
 * 🧠 What the watch says about one test copy, from its numbers. PURE.
 *    [] = nothing to say. Something overdue is always said; working codes
 *    only while the copy's own jobs are not running (nothing would take
 *    them down, switch them off or re-check them).
 *
 * @param string               $copy    A test copy
 * @param array<string, int>   $numbers takedowns, erasures, liveChecks, working
 * @param string               $stopped siteCopyJobsRunningFrom(): '' = its jobs run
 * @return array<int, string>
 */
function dynamicQrCopyJobsWatchLines(string $copy, array $numbers, string $stopped): array
{
    $lines = [];
    $label = 'The ' . siteCopyLabel($copy) . ' test site';
    if ($numbers['takedowns'] > 0) {
        $lines[] = $label . ': ' . $numbers['takedowns'] . ' suspended code(s) still wait for their takedown on Go2My.Link (only that site\'s every-minute job can send it).';
    }
    if ($numbers['erasures'] > 0) {
        $lines[] = $label . ': ' . $numbers['erasures'] . ' code(s) of deleted accounts are past the time they should have been switched off.';
    }
    if ($numbers['liveChecks'] > 0) {
        $lines[] = $label . ': ' . $numbers['liveChecks'] . ' destination(s) already live have waited more than an hour for their safety check.';
    }
    // 🔎 Round 28 Info: codes held for an admin there (only that site can
    //    look them up and settle them, on its own Go2My.Link account).
    if (isset($numbers['held']) && $numbers['held'] > 0) {
        $lines[] = $label . ': ' . $numbers['held'] . ' dynamic code(s) are held for an admin; only that site can look them up and settle them (Held dynamic codes, on that site).';
    }
    // 🔎 Round 28 Info: a stopped site's codes still being made (pending)
    //    count too: nothing there will finish or take them down.
    $pending = 0;
    if (isset($numbers['pending'])) {
        $pending = (int) $numbers['pending'];
    }
    if ($stopped !== '' && $pending > 0) {
        $lines[] = $label . ': its timed jobs are not running, and ' . $pending . ' dynamic code(s) there are still being made; nothing will finish them until its jobs run again.';
    }
    if ($stopped !== '' && $numbers['working'] > 0) {
        $lines[] = $label . ': its timed jobs are not running, and it has ' . $numbers['working'] . ' working dynamic code(s) that nothing re-checks, takes down or switches off. '
            . 'The live site re-checks them for danger once they are ' . siteCopyJobLimits()['takeoverHours'] . ' hours overdue, but only that site can take one down.';
    }
    if ($lines !== []) {
        $lines[] = 'What to do: check that site\'s cron jobs (docs/INSTALL.md, section 1) and its Go2My.Link connection; a link can also be switched off by hand on the Go2My.Link dashboard. '
            . 'You are emailed about each test site at most once every 6 hours.';
    }

    return $lines;
}

/**
 * 👀 The live copy's every-minute watch on the test copies (#210 P5).
 *
 *    Why: a test copy's dynamic codes live on its own Go2My.Link account and
 *    only its own jobs can take them down or switch them off. The live copy
 *    cannot do it for them, so it makes sure nobody is left unaware:
 *    for each test copy it counts overdue takedowns, overdue switch-offs of
 *    deleted accounts' codes, live destinations waiting over an hour for
 *    their check, and (when the copy's own jobs have stopped) its working
 *    codes; when there is something, every Global Admin is emailed, at most
 *    once every 6 hours for each copy. It reads and queues email only.
 *    Live only (the caller checks); before upgrade 0042 there is nothing to
 *    watch (every code is live's).
 *
 * @param array<string, mixed> $options 'due' (a stand-in for humanCheckStateLogDue(), tests)
 * @return array{lines: array<int, string>, sent: int}
 */
function dynamicQrCopyJobsWatch(array $options = []): array
{
    $answer = ['lines' => [], 'sent' => 0];
    if (!function_exists('dbQuery') || !siteCopyRowsReady() || !dynamicQrUpgrade0008Ready()) {
        return $answer;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
    $due = 'humanCheckStateLogDue';
    if (isset($options['due']) && is_callable($options['due'])) {
        $due = $options['due'];
    }

    $erasureSql = '0';
    if (dynamicQrUpgrade0011Ready()) {
        $erasureSql = 'COALESCE(SUM(`erasureSwitchOffDueAt` <= UTC_TIMESTAMP() - INTERVAL ? MINUTE AND `erasureSwitchedOffAt` IS NULL), 0)';
    }
    $waitingCheckSql = function_exists('linkCheckUpgrade0013Ready') && linkCheckUpgrade0013Ready();

    // ⚙️ #210 P6: the Global Admin's time limits (decision 0087 item 6).
    $limits = siteCopyJobLimits();

    foreach (['alpha', 'beta', 'rc'] as $copy) {
        $types  = 'i';
        $params = [$limits['minuteMinutes']];
        if ($erasureSql !== '0') {
            $types   .= 'i';
            $params[] = $limits['minuteMinutes'];
        }
        $types   .= 's';
        $params[] = $copy;
        // 🧯 Round 28 Info: one copy's count that fails must not stop the
        //    watch on the others; it is logged, and that copy is skipped.
        try {
            $stmt = dbQuery(
                'SELECT COALESCE(SUM(`suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL AND ' . dynamicQrTakedownClockSql() . ' <= UTC_TIMESTAMP() - INTERVAL ? MINUTE), 0) AS `takedowns`, '
                . $erasureSql . ' AS `erasures`, '
                . "COALESCE(SUM(`syncState` = 'active' AND `isActive` = 1 AND `suspendedAt` IS NULL), 0) AS `working`, "
                . "COALESCE(SUM(`syncState` = 'pending'), 0) AS `pending`, "
                . "COALESCE(SUM(`syncState` = 'unconfirmed'), 0) AS `held` "
                . 'FROM `tblQRRedirects` /* any kind of link */ WHERE `siteCopy` = ?',
                $types,
                $params
            );
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $liveChecks = 0;
            if ($waitingCheckSql) {
                $checkStmt = dbQuery(
                    "SELECT COUNT(*) AS `waiting` FROM `tblLinkCheckQueue` WHERE `status` = 'waiting' AND `wentLive` = 1 AND `queuedAt` <= UTC_TIMESTAMP() - INTERVAL 1 HOUR "
                    . 'AND `redirectID` IN (SELECT `redirectID` FROM `tblQRRedirects` /* any kind of link */ WHERE `siteCopy` = ?)',
                    's',
                    [$copy]
                );
                $liveChecks = (int) $checkStmt->get_result()->fetch_assoc()['waiting'];
                $checkStmt->close();
            }
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'The watch on a test site\'s codes could not count them', $copy . ' | ' . get_class($e));
            }
            continue;
        }

        $numbers = [
            'takedowns'  => (int) $row['takedowns'],
            'erasures'   => (int) $row['erasures'],
            'liveChecks' => $liveChecks,
            'working'    => (int) $row['working'],
            'pending'    => (int) $row['pending'],
            'held'       => (int) $row['held'],
        ];
        $stopped = siteCopyJobsRunningFrom(
            $copy,
            siteCopyJobSecondsSinceRan(CUERCODE_JOB_MINUTE_RAN_KEY, $copy),
            siteCopyJobSecondsSinceRan(CUERCODE_JOB_DAILY_RAN_KEY, $copy),
            $limits
        );
        $lines = dynamicQrCopyJobsWatchLines($copy, $numbers, $stopped);
        if ($lines === [] || $due('log:copy_jobs_watch:' . $copy, CUERCODE_COPY_JOBS_WATCH_GAP_SECONDS) !== true) {
            continue;
        }

        foreach ($lines as $line) {
            $answer['lines'][] = 'CueRCode test sites: ' . $line;
        }
        foreach (dynamicQrGlobalAdminEmails() as $recipient) {
            if (dynamicQrQueueNotice($recipient, 'CueRCode: the ' . siteCopyLabel($copy) . ' test site needs attention', $lines, [], dynamicQrSitePage('/admin/held-codes/'), 'Open held codes')) {
                $answer['sent']++;
            }
        }
    }

    return $answer;
}
