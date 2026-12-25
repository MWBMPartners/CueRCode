<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - Short links for ordinary web-link codes ("automatic links")
 * ==============================================================================
 *
 * Path: _functions/fn_web_links.php
 *
 * WHAT IT DOES (plain English):
 *   While a Global Admin has "web_links_enabled" on (it is OFF by default), a
 *   QR code for an ordinary web address does not hold the address itself. It
 *   holds a short address on Go2My.Link, which sends people on. This is the ONE
 *   shared step for the website's form (with and without JavaScript), the
 *   preview, POST /generate and small bulk requests. With the switch off,
 *   nothing here runs and codes are made as they always were.
 *
 *   Plan:      .claude/plans/web-link-short-links-plan.md
 *   Decisions: 0127 (every web-link code), 0128 (when no link can be made: a
 *              direct code that says so), 0129 (a link works until somebody
 *              ends it), 0130 ("store": false still makes the link), 0131
 *              (anything that is not an ordinary web address is never
 *              shortened), 0132 (our copy of the address is encrypted).
 *
 * THE ORDER, for one code (nothing is held open in the database meanwhile):
 *   1. webLinkPlan()      - should this code have a link? Asks nobody.
 *   2. webLinkStart()     - Google checks the address; our record of the link is
 *                           saved with a short code WE choose ("pending").
 *   3. (the picture is drawn, so a failed picture leaves no stray link)
 *   4. webLinkMakeLive()  - Go2My.Link makes the link.
 *   5. (the code is saved)
 *   6. webLinkHandOver()  - the link becomes "active": it is now in use.
 *   7. (a visitor without an account is given a stop code, webLinkGiveStopCode())
 *   A link that never gets that far is "never used": it is ended, its address is
 *   emptied and the every-minute job (webLinkTidy()) switches it off on
 *   Go2My.Link, also when an answer was lost and we cannot know if it was made.
 *
 * A LINK'S RECORD is a row in tblQRRedirects with linkKind 'automatic'. The
 * code points at it (tblQRCodes.webLinkID), never the other way round, so the
 * code itself is still deleted after its keeping time while the link goes on.
 *
 * @package     CueRCode
 * @subpackage  WebLinks
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-25 (#27, #225)
 * @see         _functions/fn_qr_generate.php - generateQRCode()
 * @see         _functions/fn_api_retry.php   - one label, one link
 */

// 🚫 Included by other files only, never requested directly.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_address.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';

/** @var string The Global Admin's switch. Off until switched on. */
const CUERCODE_SETTING_WEB_LINKS = 'web_links_enabled';

/** @var string The Global Admin setting: the most web links one bulk request makes, and its default. */
const CUERCODE_SETTING_WEB_LINK_BULK_MAX = 'web_link_bulk_max_items';
const CUERCODE_WEB_LINK_BULK_MAX_DEFAULT = 20;
const CUERCODE_WEB_LINK_BULK_MAX_CEILING = 100;

/**
 * @var array<int, string> The code types that hold a web address. Decision 0131:
 *      a type is added here only when it holds an ordinary web address, so any
 *      new type is direct until somebody decides otherwise. A type here is still
 *      direct when what it holds does not start with http:// or https://.
 */
const CUERCODE_WEB_LINK_TYPES = [
    'url', 'pdf', 'video', 'mp3', 'image', 'appstore', 'facebook', 'facebook_messenger', 'youtube', 'linkedin', 'instagram',
    'rating', 'paypal', 'deeplink', 'text',
];

/** @var string What the preview's sample address says (a page of ours: public_html/p/). */
const CUERCODE_WEB_LINK_SAMPLE_PATH = '/p/';

/** @var string Shown with every code that holds a short link. */
const CUERCODE_WEB_LINK_NOTE = 'Scans pass through Go2My.Link, which counts them.';

/** @var string Shown beside the form and in the API guide. */
const CUERCODE_WEB_LINK_SECRET_WARNING = 'Do not use a web address with a secret in it, such as a password reset link or a private download link: anybody who scans the code can open it, and it is passed to Google (to check it is safe) and Go2My.Link.';

/** @var string Decision 0130: said when the caller asked for nothing to be kept. */
const CUERCODE_WEB_LINK_ADDRESS_KEPT_NOTE = 'The picture was not kept. The web address is kept, encrypted, because the short link needs it for as long as the link works.';

/** @var int Minutes after which a link that was never handed over counts as never used. */
const CUERCODE_WEB_LINK_UNUSED_AFTER_MINUTES = 10;

/**
 * @var int How long the every-minute job goes on settling ended links (seconds),
 *      the most it looks at in one run, and the minutes before one is tried
 *      again. How many it really settles follows from the time and from the
 *      calls a minute the Global Admin allows (go2mylinkPaceTake()).
 */
const CUERCODE_WEB_LINK_TIDY_SECONDS = 20;
const CUERCODE_WEB_LINK_TIDY_MOST = 300;
const CUERCODE_WEB_LINK_TIDY_AGAIN_MINUTES = 10;

/**
 * @var int #225 M2: once Go2My.Link has clearly REFUSED to switch a link off for
 *      this many minutes (a day), the waits between tries grow, up to this many
 *      minutes (six hours). While it is only out of reach they stay short.
 */
const CUERCODE_WEB_LINK_REFUSED_AFTER_MINUTES = 1440;
const CUERCODE_WEB_LINK_REFUSED_WAIT_MOST = 360;

/** @var array<int, string> Why a try failed without a clear refusal: it could not be reached, or gave no usable answer. */
const CUERCODE_WEB_LINK_OUTAGE_REASONS = ['unavailable', 'unreachable', 'timeout', 'tls_failed', 'bad_reply'];

/** @var array<int, string> ...and why it was not asked at all, or only told us to wait: this says nothing either way. */
const CUERCODE_WEB_LINK_NOT_ASKED_REASONS = ['paced', 'rate_limited', 'too_many_bad_keys', 'not_configured', 'key_unreadable', 'copy_unknown', 'test_copy_live_domain'];

/** @var array<int, string> The ends a person asked for: calls to Go2My.Link are kept for these (#225 M2). */
const CUERCODE_WEB_LINK_STOPPED_BY_PERSON = ['stop_code', 'code_deleted', 'owner_stopped'];

/** @var string The way addresses are compared with those of suspended codes. A new name makes every fingerprint again. */
const CUERCODE_WEB_LINK_ADDRESS_FORM = 'which-key, form 2';

/** @var string The characters of a stop code: none that look alike (no 0, O, 1, I, L or U), and how many it has. */
const CUERCODE_WEB_LINK_STOP_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
const CUERCODE_WEB_LINK_STOP_LENGTH = 20;

/** @var string The name stop-code tries are counted under, and how many one visitor may make in an hour. */
const CUERCODE_WEB_LINK_STOP_ENDPOINT = 'web_link_stop';
const CUERCODE_WEB_LINK_STOP_TRIES_PER_HOUR = 20;

/** @var int How many short links the account page lists at a time (decision 0134). */
const CUERCODE_WEB_LINK_LIST_PAGE_SIZE = 20;

/** @var string Shown with a stop code, on the website and in a bulk request's list. */
const CUERCODE_WEB_LINK_STOP_NOTE = 'Keep it: it is shown only once. Anybody who has it can stop the code working for good.';

// ==============================================================================
// ⚙️ Is it on?
// ==============================================================================

/**
 * ⚙️ Is the switch on? With it off, nothing in this file changes any code.
 *
 * @return bool
 */
function webLinksSwitchOn(): bool
{
    if (!function_exists('getConfig')) {
        return false;
    }
    $value = getConfig(CUERCODE_SETTING_WEB_LINKS, false);

    return ($value === true || $value === 1 || $value === '1');
}

/**
 * 🧱 Can this copy make automatic links safely? Upgrade 0065 is applied, our
 *    copy of the address would be stored encrypted (decision 0132), Go2My.Link
 *    is set up and this copy's own jobs run.
 *
 * @param array $go2Options As for go2mylinkCreateLink()
 * @return string '' when it can; otherwise why not (for the log, never shown)
 */
function webLinksProblem(#[\SensitiveParameter] array $go2Options = []): string
{
    if (!linkAddressReady()) {
        return 'database upgrade 0065 is not applied';
    }
    if (recordColumnReady('tblLinkCheckVisitorUsage', 'visitorHash') !== true) {
        return 'database upgrade 0066 is not applied';
    }
    if (recordColumnReady('tblQRRedirects', 'suspendedAddressHash') !== true) {
        return 'database upgrade 0067 is not applied';
    }
    if (linkAddressMode() !== 'sealed') {
        return 'addresses cannot be stored encrypted';
    }
    if (siteCopyRowTag('tblQRRedirects')['refusal'] !== '') {
        return 'this copy cannot record a link';
    }
    if (siteCopyJobsRunningRefusal() !== '') {
        return 'this copy\'s timed jobs do not run';
    }
    $problem = (string) go2mylinkSettingsFromOptions($go2Options)['problem'];
    if ($problem !== '') {
        return 'Go2My.Link is not set up (' . $problem . ')';
    }

    return '';
}

/**
 * 🧪 The tests' pretend Go2My.Link and Google. Command line only, so a web
 *    request can never be given other services than the real ones.
 *
 * @param array<string, mixed>|null $set
 * @return array<string, mixed>
 */
function webLinkTestOptions(#[\SensitiveParameter] ?array $set = null): array
{
    static $options = [];

    if (PHP_SAPI !== 'cli') {
        return [];
    }
    if ($set !== null) {
        $options = $set;
    }

    return $options;
}

// ==============================================================================
// 1️⃣ Should this code have a link? (asks nobody)
// ==============================================================================

/**
 * 🧭 Should a code with these contents hold a short link?
 *
 * Decided from the contents alone, so the preview can ask it as well. An
 * address that stays direct is never sent to Go2My.Link or Google.
 *
 * @param string   $typeName
 * @param string   $payload     What the code would hold without a link
 * @param int|null $ownerUserID The account making it (null: a visitor without one)
 * @return array{link: bool, address: string, reason: string} address: ready to
 *         store and send. reason: '' with a link, else a word of webLinkReasonNote()
 */
function webLinkPlan(string $typeName, #[\SensitiveParameter] string $payload, ?int $ownerUserID = null): array
{
    $direct = static function (string $reason): array {
        return ['link' => false, 'address' => '', 'reason' => $reason];
    };

    // 🚫 Decision 0131: only an ordinary web address. A text code counts when
    //    it holds the address and nothing else (phones treat it as a link).
    $typeName = strtolower(trim($typeName));
    $typed    = trim($payload);
    if (!in_array($typeName, CUERCODE_WEB_LINK_TYPES, true) || preg_match('~^https?://\S+$~iD', $typed) !== 1) {
        return $direct('not_a_web_address');
    }
    if (webLinkCarriesItsOwnData($typed)) {
        return $direct('not_a_web_address');
    }

    // 📏 Go2My.Link holds at most 2,048 characters.
    if (strlen($typed) > CUERCODE_REDIRECT_DESTINATION_MAX_LEN) {
        return $direct('address_too_long');
    }
    $parts = parse_url($typed);
    if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']))) {
        return $direct('address_has_sign_in');
    }

    // 🌍 A public address, checked as a dynamic code's is, but http:// is
    //    accepted because ordinary codes always accepted it.
    $prepared = dynamicQrPrepareDestination($typed);
    if (strlen($prepared) > CUERCODE_REDIRECT_DESTINATION_MAX_LEN) {
        return $direct('address_too_long');
    }
    $checked = validateRedirectDestination($prepared, ['allow_http' => true, 'self_hosts' => [], 'short_link_hosts' => []]);
    if (!$checked['valid']) {
        return $direct('address_not_public');
    }

    // 🔗 Already one of ours or Go2My.Link's; then other companies' short links
    //    (decision 0049): our address must never vouch for a hidden page.
    $ours = validateRedirectDestination($prepared, ['allow_http' => true, 'self_hosts' => CUERCODE_REDIRECT_SELF_HOSTS, 'extra_short_link_hosts' => dynamicQrPrintedShortHosts()]);
    if (!$ours['valid']) {
        return $direct('already_short');
    }
    $others = validateRedirectDestination($prepared, ['allow_http' => true, 'self_hosts' => [], 'short_link_hosts' => [], 'extra_short_link_hosts' => dynamicQrRefusedDestinationHosts()]);
    if (!$others['valid']) {
        return $direct('other_short_link');
    }

    // 🔑 A key that belongs to no account: nobody could ever stop its links.
    if ($ownerUserID === null && requestActor()['apiKeyID'] !== null) {
        return $direct('account_needed');
    }

    // 🔁 An account whose addresses are already short (Go2My.Link's own): it
    //    must never be called back in the middle of its own request.
    if ($ownerUserID !== null && webLinkAccountSendsShortAddresses($ownerUserID)) {
        return $direct('account_setting');
    }

    $address = go2mylinkEncodeDestination($checked['normalized']);
    if (strlen($address) > CUERCODE_REDIRECT_DESTINATION_MAX_LEN) {
        return $direct('address_too_long');
    }

    return ['link' => true, 'address' => $address, 'reason' => ''];
}

/**
 * 🏷️ Is this a WhatsApp, Zoom or product (GS1 Digital Link) address, whatever
 *    type of code it was typed into? Decision 0131: those carry a phone number
 *    and message, a meeting passcode or a product number in the address itself,
 *    which the app or till reads, so they stay direct. PURE.
 *
 * @param string $address
 * @return bool
 */
function webLinkCarriesItsOwnData(#[\SensitiveParameter] string $address): bool
{
    $host = parse_url($address, PHP_URL_HOST);
    $path = parse_url($address, PHP_URL_PATH);
    if (!is_string($host)) {
        return false;
    }
    if (!is_string($path)) {
        $path = '';
    }
    $host = strtolower(rtrim($host, '.'));

    if (in_array($host, ['wa.me', 'www.wa.me', 'api.whatsapp.com', 'chat.whatsapp.com', 'web.whatsapp.com'], true)) {
        return true;
    }
    // 🎥 Zoom, and its separate service for governments (zoomgov.com). A
    //    meeting is /j/, /w/, /s/, /my/, or /wc/ (joining in the browser).
    foreach (['zoom.us', 'zoomgov.com'] as $zoom) {
        if (($host === $zoom || str_ends_with($host, '.' . $zoom)) && preg_match('~^/(?:j|w|s|my|wc)/~', $path) === 1) {
            return true;
        }
    }

    return ($host === 'id.gs1.org' || webLinkHasGs1Key($path));
}

/**
 * 🛒 Does this path hold a GS1 main number, as the address in a product code
 *    does: its two to four digit name, then the number? A company may use any
 *    host, so only a number of the right length with a valid check digit
 *    counts: "/01/20261224" in the address of a news page is a date. (One
 *    random number in ten passes the check digit all the same; that page's
 *    code is then simply made without a short link.)
 *
 * The main numbers without a check digit (401, 8004 and 8010, which may be any
 * letters and digits, and 8013) cannot be told from an ordinary page, so they
 * are recognised only on GS1's own host, id.gs1.org. PURE.
 *
 * @param string $path
 * @return bool
 */
function webLinkHasGs1Key(string $path): bool
{
    // 📏 The lengths of the part that ends in the check digit, and what may follow it.
    $keys = [
        '01'   => [[8, 12, 13, 14], ''],              // 🛒 a product (GTIN)
        'gtin' => [[8, 12, 13, 14], ''],              // 🛒 ...by its older name
        '00'   => [[18], ''],                         // 📦 a parcel or pallet (SSCC)
        '253'  => [[13], '[^/]{0,17}'],        // 📄 a document (GDTI)
        '255'  => [[13], '[0-9]{0,12}'],              // 🎟️ a coupon (GCN)
        '402'  => [[17], ''],                         // 🚚 a shipment (GSIN)
        '414'  => [[13], ''],                         // 📍 a place (GLN)
        '417'  => [[13], ''],                         // 🏢 a company (GLN)
        '8003' => [[14], '[^/]{0,16}'],        // ♻️ a crate that comes back (GRAI)
        '8006' => [[14], '[0-9]{4}'],                 // 🧩 a piece of a product (ITIP)
        '8017' => [[18], ''],                         // 🧑 who gives a service (GSRN)
        '8018' => [[18], ''],                         // 🧑 who receives it (GSRN)
    ];
    $parts = explode('/', $path);
    foreach ($parts as $place => $name) {
        $name = strtolower($name);
        if (!isset($keys[$name], $parts[$place + 1])) {
            continue;
        }
        $number = $parts[$place + 1];
        foreach ($keys[$name][0] as $length) {
            if (preg_match('~^([0-9]{' . $length . '})' . $keys[$name][1] . '$~D', $number, $found) === 1 && webLinkGs1CheckDigitIsRight($found[1])) {
                return true;
            }
        }
    }

    return false;
}

/**
 * 🔢 GS1's check digit: from the right, the digits before it count three times
 *    and once in turn, and the whole must be a multiple of ten. PURE.
 *
 * @param string $digits
 * @return bool
 */
function webLinkGs1CheckDigitIsRight(string $digits): bool
{
    $sum = 0;
    foreach (array_reverse(str_split($digits)) as $place => $digit) {
        $times = 1;
        if ($place % 2 === 1) {
            $times = 3;
        }
        $sum += $times * (int) $digit;
    }

    return ($sum % 10 === 0);
}

/**
 * 📦 The webLinkStart() options for every item of one bulk request. Links are
 *    made one at a time, so a request with more of them than the Global Admin's
 *    number gets none at all (rather than some items with and some without).
 *
 * @param array<int, mixed> $items From parseBulkInput()
 * @return array<string, mixed>
 */
function webLinkBulkOptions(#[\SensitiveParameter] array $items): array
{
    if (!webLinksSwitchOn()) {
        return [];
    }
    $most   = webLinkBulkMax();
    $userID = requestActor()['userID'];
    $links  = 0;
    foreach ($items as $item) {
        if (!is_array($item) || !isset($item['type'], $item['input']) || !is_string($item['type']) || !is_array($item['input'])) {
            continue;
        }
        if (!in_array(strtolower(trim($item['type'])), CUERCODE_WEB_LINK_TYPES, true)) {
            continue;
        }
        try {
            $payload = buildQRPayload($item['type'], $item['input']);
        } catch (\Throwable $e) {
            // 📌 The item itself fails later, with its reason.
            continue;
        }
        if (webLinkPlan($item['type'], $payload, $userID)['link']) {
            $links++;
        }
        if ($links > $most) {
            return ['noLink' => 'too_many_at_once'];
        }
    }

    return [];
}

/**
 * 📦 The most web links one bulk request makes (Global Admin setting).
 *
 * @return int
 */
function webLinkBulkMax(): int
{
    $value = CUERCODE_WEB_LINK_BULK_MAX_DEFAULT;
    if (function_exists('getConfig')) {
        $value = getConfig(CUERCODE_SETTING_WEB_LINK_BULK_MAX, CUERCODE_WEB_LINK_BULK_MAX_DEFAULT);
    }
    if (!is_numeric($value) || (int) $value < 0) {
        return CUERCODE_WEB_LINK_BULK_MAX_DEFAULT;
    }

    return min((int) $value, CUERCODE_WEB_LINK_BULK_MAX_CEILING);
}

/**
 * 🔁 Has a Global Admin ticked "addresses are already short" for this account?
 *    A question that cannot be answered counts as no.
 *
 * @param int $userID
 * @return bool
 */
function webLinkAccountSendsShortAddresses(int $userID): bool
{
    if (!linkAddressReady()) {
        return false;
    }

    try {
        $stmt = dbQuery('SELECT `linksAlreadyShort` FROM `tblUsers` WHERE `userID` = ?', 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    return (is_array($row) && (int) $row['linksAlreadyShort'] === 1);
}

/**
 * 🔁 Set or remove that tick for one account, with a reason, in the admin change
 *    log. As adminLinkTrustChange().
 *
 * @param array  $admin  requireGlobalAdminPage()'s row
 * @param int    $userID
 * @param bool   $on
 * @param string $reason
 * @return array{ok: bool, message: string}
 */
function adminLinksAlreadyShortChange(array $admin, int $userID, bool $on, string $reason): array
{
    // 👥 Never on a test site, where every account is a real member's.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_values.php';
    $memberRefusal = siteCopyMemberActionRefusal(null, $userID);
    if ($memberRefusal !== '') {
        return ['ok' => false, 'message' => $memberRefusal];
    }
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $reason) !== 0) {
        return ['ok' => false, 'message' => 'Write a reason on one line (up to 500 characters). It is kept in the admin change log.'];
    }
    if (!linkAddressReady() || !adminTableExists('tblAdminAuditLog')) {
        return ['ok' => false, 'message' => 'Database upgrades are waiting, so this cannot be saved yet.'];
    }
    $adminUserId = 0;
    if (isset($admin['userID']) && is_int($admin['userID'])) {
        $adminUserId = $admin['userID'];
    }
    if (adminAccessDecision(['userID' => $adminUserId], adminLoadAccessRow($adminUserId)) !== 'admin') {
        return ['ok' => false, 'message' => 'Only a Global Admin can change this, so nothing was saved.'];
    }

    try {
        getDB()->begin_transaction();
        $stmt = dbQuery("SELECT `linksAlreadyShort` FROM `tblUsers` WHERE `userID` = ? AND `status` <> 'deleted' FOR UPDATE", 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'That member was not found, so nothing was saved.'];
        }
        if (((int) $row['linksAlreadyShort'] === 1) === $on) {
            adminRollbackQuietly(getDB());
            return ['ok' => true, 'message' => 'Nothing was different, so nothing was saved.'];
        }
        $stmt = dbQuery('UPDATE `tblUsers` SET `linksAlreadyShort` = ? WHERE `userID` = ?', 'ii', [(int) $on, $userID]);
        $stmt->close();
        $change = ['linksAlreadyShort' => ['old' => (string) $row['linksAlreadyShort'], 'new' => (string) (int) $on]];
        if (!adminAuditWrite(adminAuditEntryForAdmin($admin, 'web_links.account', 'user', (string) $userID, 'success', $change, $reason))) {
            adminRollbackQuietly(getDB());
            return ['ok' => false, 'message' => 'This could not be recorded in the admin change log, so nothing was saved.'];
        }
        getDB()->commit();
    } catch (\Throwable $e) {
        adminRollbackQuietly(getDB());
        if (function_exists('logError')) {
            logError('error', 'An account\'s short-link choice could not be changed', get_class($e));
        }
        return ['ok' => false, 'message' => 'Not saved. Nothing was changed. Please try again.'];
    }

    if ($on) {
        return ['ok' => true, 'message' => 'Saved: this account\'s web-link codes hold its addresses themselves.'];
    }

    return ['ok' => true, 'message' => 'Saved: this account\'s web-link codes get short links again.'];
}

/**
 * 🗣️ Why a code holds the address itself, in plain words. PURE.
 *
 * @param string $reason
 * @return string '' when there is nothing worth saying (not a web address)
 */
function webLinkReasonNote(string $reason): string
{
    $why = [
        'address_too_long'      => 'the address is too long for a short link',
        'address_has_sign_in'   => 'the address has a user name or password in it',
        'address_not_public'    => 'the address only works inside a private network, or is not written in a way the link service accepts',
        'already_short'         => 'the address is already a short link',
        'other_short_link'      => 'the address is another company\'s short link, which hides where it leads',
        'account_setting'       => 'this account\'s addresses are already short',
        'service_unavailable'   => 'no short link could be made just now',
        'check_unavailable'     => 'the address could not be checked for safety just now',
        'allowance_used'        => 'today\'s number of short links has been used up',
        'website_suspended'     => 'one of your links to the same website has been switched off by our team',
        'too_many_at_once'      => 'this bulk request has more web links than can be made at once',
        'address_suspended'     => 'our team has switched off a short link to this address',
        'account_needed'        => 'this API key belongs to no account',
    ];
    if (!isset($why[$reason])) {
        return '';
    }

    return 'This code holds the web address itself, not a short link, because ' . $why[$reason] . '. It works, but its scans are not counted and we cannot switch it off.';
}

/**
 * 🧾 The "short_link" part of an answer. PURE.
 *
 * @param string $url         '' without a link
 * @param string $reason      Why there is none ('' = not known any more)
 * @param string $destination Where the link leads, only ever for the person
 *                            whose code it is
 * @return array{used: bool, url: string|null, destination: string|null, reason: string|null}
 *         For a visitor's new code, webLinkGiveStopCode() is added as "stop_code"
 */
function webLinkAnswer(string $url, string $reason, #[\SensitiveParameter] string $destination = ''): array
{
    $answer = ['used' => ($url !== ''), 'url' => null, 'destination' => null, 'reason' => null];
    if ($url !== '') {
        $answer['url'] = $url;
    } elseif ($reason !== '') {
        $answer['reason'] = $reason;
    }
    if ($destination !== '') {
        $answer['destination'] = $destination;
    }

    return $answer;
}

// ==============================================================================
// 👁️ The preview
// ==============================================================================

/**
 * 👁️ What the preview draws for a code that will hold a short link: a sample
 *    address of the same length, so the picture has the same number of squares.
 *    It leads to our own page "this was only a preview". No link is made, and
 *    nobody is given a direct code by way of the preview.
 *
 * @return string
 */
function webLinkSampleAddress(): string
{
    $base = 'https://cuercode.net';
    if (function_exists('getConfig')) {
        $configured = trim((string) getConfig('site_url', $base));
        if ($configured !== '') {
            $base = $configured;
        }
    }
    $sample = rtrim($base, '/') . CUERCODE_WEB_LINK_SAMPLE_PATH;
    $wanted = strlen(dynamicQrConfiguredShortLinkBase()) + 1 + CUERCODE_GO2MYLINK_CODE_LENGTH;
    $short  = $wanted - strlen($sample);
    if ($short > 0) {
        // 📏 Made up to length with a query our page ignores.
        $sample .= '?' . str_repeat('p', $short - 1);
    }

    return $sample;
}

/**
 * 👁️ What the preview draws, and what it says about the short link.
 *
 * @param string $typeName
 * @param string $payload
 * @return array{print: string, answer: array<string, mixed>|null, note: string}
 *         answer null while the switch is off. "sample": true means the real
 *         code will hold a short link, unless none can be made at that moment
 */
function webLinkPreview(string $typeName, #[\SensitiveParameter] string $payload): array
{
    if (!webLinksSwitchOn()) {
        return ['print' => $payload, 'answer' => null, 'note' => ''];
    }
    $plan = webLinkPlan($typeName, $payload, requestActor()['userID']);
    if (!$plan['link']) {
        return ['print' => $payload, 'answer' => array_merge(webLinkAnswer('', $plan['reason']), ['sample' => false]), 'note' => webLinkReasonNote($plan['reason'])];
    }

    return [
        'print'  => webLinkSampleAddress(),
        'answer' => ['used' => true, 'url' => null, 'destination' => $plan['address'], 'reason' => null, 'sample' => true],
        'note'   => '',
    ];
}

// ==============================================================================
// 2️⃣ Start: the safety check and our record of the link
// ==============================================================================

/**
 * 🖼️ Steps 1 to 4 for one code: decide, check, draw, make the link. When the
 *    short code turns out to be taken, or no link can be made after all, the
 *    picture is drawn again with the right text.
 *
 * @param string               $typeName
 * @param string               $payload
 * @param array<string, mixed> $options As for webLinkStart()
 * @param callable             $draw    fn (string $text): array with 'ok'
 * @return array{link: array<string, mixed>, drawn: array<string, mixed>} link
 *         'state': off, direct, refused (nothing was drawn) or live. When
 *         drawn['ok'] is false there is no link either
 */
function webLinkDrawn(string $typeName, #[\SensitiveParameter] string $payload, #[\SensitiveParameter] array $options, callable $draw): array
{
    $link = webLinkStart($typeName, $payload, $options);
    if ($link['state'] === 'refused') {
        return ['link' => $link, 'drawn' => ['ok' => false]];
    }
    while ($link['state'] === 'started') {
        $drawn = $draw($link['print']);
        if ($drawn['ok'] !== true) {
            // ♻️ Only an earlier try can have reached Go2My.Link so far.
            webLinkDrop($link, $link['again'] === true, 'not_drawn');
            return ['link' => $link, 'drawn' => $drawn];
        }
        $link = webLinkMakeLive($link);
        if ($link['state'] === 'live') {
            return ['link' => $link, 'drawn' => $drawn];
        }
    }

    return ['link' => $link, 'drawn' => $draw($payload)];
}

/**
 * 🚦 Steps 1 and 2 for one code.
 *
 * @param string               $typeName
 * @param string               $payload
 * @param array<string, mixed> $options 'noLink' (a reason word): make a direct
 *                             code for that reason, but still refuse an address
 *                             already known to be harmful
 * @return array<string, mixed> 'state':
 *         'off'     - the switch is off: go on as always;
 *         'direct'  - draw the address itself ('answer' and 'note' say why);
 *         'refused' - harmful: no code at all ('message', 'httpCode', 'errorCode');
 *         'started' - draw 'print', then call webLinkMakeLive().
 */
function webLinkStart(string $typeName, #[\SensitiveParameter] string $payload, #[\SensitiveParameter] array $options = []): array
{
    if (!webLinksSwitchOn()) {
        return ['state' => 'off'];
    }
    $options = array_merge(webLinkTestOptions(), $options);
    $actor   = requestActor();
    $plan    = webLinkPlan($typeName, $payload, $actor['userID']);
    if (!$plan['link']) {
        return webLinkDirect($plan['reason']);
    }

    $go2Options = dynamicQrGo2Options($options);
    $problem    = webLinksProblem($go2Options);
    if ($problem !== '') {
        if (function_exists('logError')) {
            logError('warning', 'Web-link codes are made without short links', $problem);
        }
        return webLinkDirect('service_unavailable');
    }

    // ♻️ The same request again after it was cut short, or one whose code was
    //    not kept: the link it already has is used again.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_retry.php';
    $earlier = webLinkOfRetry($plan['address']);
    if ($earlier !== null) {
        return webLinkStarted($earlier, $plan['address'], $go2Options, true);
    }

    // 🚫 No link is wanted, so Google is not asked; an address it has already
    //    told us is harmful still gets no code.
    $noLink = '';
    if (isset($options['noLink']) && is_string($options['noLink'])) {
        $noLink = $options['noLink'];
    } elseif ($actor['userID'] !== null && dynamicQrOwnerHasSuspendedSameWebsite($actor['userID'], $plan['address']) !== false) {
        // 🚫 #183: not the website of a link of theirs that our team switched off.
        $noLink = 'website_suspended';
    } elseif (webLinkAddressSuspended($plan['address'])) {
        // 🚫 Nor, for anybody, the very address of a code we switched off.
        $noLink = 'address_suspended';
    }
    if ($noLink !== '') {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_url_reputation.php';
        if (urlReputationCachedHit($plan['address']) !== null) {
            return webLinkRefused();
        }
        return webLinkDirect($noLink);
    }

    // 🛡️ Google. A listed address gets no code at all, never a direct one.
    $safetyOptions = dynamicQrSafetyOptions($options, $actor['userID'], null);
    if ($actor['userID'] === null) {
        // 🔢 A visitor's links are counted for their internet address.
        $visitor                 = webLinkVisitorAddress();
        $safetyOptions['budget'] = static function (string $action, string $occasion, string $day) use ($visitor): string {
            return webLinkVisitorBudget($action, $occasion, $day, $visitor);
        };
    }
    $safety = dynamicQrCheckDestinationSafety($plan['address'], 'create', $safetyOptions);
    if ($safety['verdict'] === 'unsafe') {
        return webLinkRefused();
    }
    if ($safety['allowed'] !== true) {
        if ($safety['reason'] === 'cap_reached' || $safety['reason'] === 'member_allowance') {
            return webLinkDirect('allowance_used');
        }
        return webLinkDirect('check_unavailable');
    }

    // ⏸️ Go2My.Link has just failed several times in a row: do not make this
    //    person wait for it as well.
    if (go2mylinkIsFailing($go2Options)) {
        return webLinkDirect('service_unavailable');
    }

    $row = webLinkReserve($plan['address'], $actor['userID']);
    if ($row === null) {
        return webLinkDirect('service_unavailable');
    }
    dynamicQrNoteSafety((int) $row['redirectID'], $safety['verdict'], $plan['address']);

    return webLinkStarted($row, $plan['address'], $go2Options, false);
}

/**
 * 🌐 The internet address of the visitor asking.
 *
 * @return string
 */
function webLinkVisitorAddress(): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_client_ip.php';

    return getClientIP();
}

/**
 * 🔐 What a visitor is counted under: a keyed fingerprint of their internet
 *    address and the day, so that yesterday's cannot be linked to today's. A
 *    home's whole IPv6 network counts as one (clientAddressCountingKey()).
 *
 * @param string $ip
 * @param string $day Y-m-d (UTC)
 * @return string 64 hex characters
 * @throws \RuntimeException When the site has no encryption key
 */
function webLinkVisitorHash(string $ip, string $day): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_client_ip.php';
    if (!defined('ENCRYPTION_KEY') || !is_string(ENCRYPTION_KEY) || ENCRYPTION_KEY === '') {
        throw new \RuntimeException('ENCRYPTION_KEY is not set, so a visitor cannot be counted.');
    }

    return hash_hmac('sha256', $day . '|' . clientAddressCountingKey($ip), hash_hmac('sha256', 'cuercode-link-visitor', ENCRYPTION_KEY));
}

/**
 * 🔢 As linkCheckBudget(), but first counted against the visitor's own number
 *    for the day (10 by default, a Global Admin setting; decision 0057). One
 *    statement counts and compares, so requests at the same moment can never
 *    go past it.
 *
 * @param string $action   reserve | release
 * @param string $occasion
 * @param string $day      release: the day reserve gave
 * @param string $ip
 * @return string As linkCheckBudget()
 */
function webLinkVisitorBudget(string $action, string $occasion, string $day, string $ip): string
{
    $giveBack = static function (string $onDay) use ($ip): void {
        $stmt = dbQuery('UPDATE `tblLinkCheckVisitorUsage` SET `checks` = `checks` - 1 WHERE `usageDate` = ? AND `visitorHash` = ? AND `checks` > 0', 'ss', [$onDay, webLinkVisitorHash($ip, $onDay)]);
        $stmt->close();
    };

    try {
        if ($action === 'release') {
            $released = linkCheckBudget('release', $occasion, $day);
            if ($released !== '') {
                $giveBack($day);
            }
            return $released;
        }

        $today = linkCheckTodayUtc();
        if ($today === '') {
            return '';
        }
        $hash = webLinkVisitorHash($ip, $today);
        $stmt = dbQuery('INSERT INTO `tblLinkCheckVisitorUsage` (`usageDate`, `visitorHash`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `usageDate` = `usageDate`', 'ss', [$today, $hash]);
        $stmt->close();
        $stmt = dbQuery('UPDATE `tblLinkCheckVisitorUsage` SET `checks` = `checks` + 1 WHERE `usageDate` = ? AND `visitorHash` = ? AND `checks` < ?', 'ssi', [$today, $hash, (int) linkCheckSettings()['allowanceVisitor']]);
        $counted = ((int) $stmt->affected_rows === 1);
        $stmt->close();
        if (!$counted) {
            return CUERCODE_LINK_CHECK_MEMBER_ALLOWANCE_USED;
        }

        $reserved = linkCheckBudget('reserve', $occasion);
        if ($reserved === '') {
            $giveBack($today);
        }

        return $reserved;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A visitor\'s short links today could not be counted, so none is made', get_class($e));
        }
        return '';
    }
}

/**
 * 🔐 What a suspended address is recognised by: a name for the key and the way
 *    of comparing (8 characters), a colon, and a keyed fingerprint of the
 *    address. Two ways of writing one address are the same: the form is the one
 *    used for "is this the same harmful page?" (dynamicQrHarmfulPageAddress():
 *    nothing after "#", needless %XX codes decoded, "." and ".." resolved,
 *    repeated and closing slashes left out), and http or https and "www." make
 *    no difference either.
 *
 *    When the way of comparing changes, change CUERCODE_WEB_LINK_ADDRESS_FORM:
 *    the first 8 characters then change, so older fingerprints are made again
 *    (webLinkFingerprintSuspended()).
 *
 * @param string $address
 * @return string 73 characters
 * @throws \RuntimeException When the site has no encryption key
 */
function webLinkAddressFingerprint(#[\SensitiveParameter] string $address): string
{
    if (!defined('ENCRYPTION_KEY') || !is_string(ENCRYPTION_KEY) || ENCRYPTION_KEY === '') {
        throw new \RuntimeException('ENCRYPTION_KEY is not set, so an address cannot be compared.');
    }
    $plain = dynamicQrHarmfulPageAddress(explode('#', go2mylinkEncodeDestination($address), 2)[0]);
    if (preg_match('~^https?://(?:www\.)?([^/?]*)(.*)$~Dis', $plain, $parts) === 1) {
        // 🔌 "http" on port 443 and "https" on port 80 count as the same website too.
        $plain = preg_replace('/:(?:80|443)$/D', '', strtolower($parts[1])) . $parts[2];
    }
    $key = hash_hmac('sha256', 'cuercode-suspended-address', ENCRYPTION_KEY);

    return substr(hash_hmac('sha256', CUERCODE_WEB_LINK_ADDRESS_FORM, $key), 0, 8) . ':' . hash_hmac('sha256', $plain, $key);
}

/**
 * 🔎 Are these two ways of writing one web address (webLinkAddressFingerprint())?
 *    Without an encryption key only the very same text counts.
 *
 * @param string $one
 * @param string $other
 * @return bool False when either is empty
 */
function webLinkIsSameAddress(#[\SensitiveParameter] string $one, #[\SensitiveParameter] string $other): bool
{
    if ($one === '' || $other === '') {
        return false;
    }
    if ($one === $other) {
        return true;
    }
    try {
        return hash_equals(webLinkAddressFingerprint($one), webLinkAddressFingerprint($other));
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * 🚫 Is this the address of a code our team has switched off? Both kinds of
 *    code count, whoever made them. Only the address itself, not its whole
 *    website: anybody can have a link to a well-known website reported.
 *
 * @param string $address
 * @return bool True also when it cannot be told: the code is then direct
 */
function webLinkAddressSuspended(#[\SensitiveParameter] string $address): bool
{
    return webLinkAddressSuspendedState($address) !== false;
}

/**
 * 🚫 The same question for a dynamic code, which has no direct kind to fall back
 *    on: "it cannot be told" is an answer of its own.
 *
 * @param string $address
 * @return bool|null Null when it cannot be told
 */
function webLinkAddressSuspendedState(#[\SensitiveParameter] string $address): ?bool
{
    try {
        $wanted = webLinkAddressFingerprint($address);
        // 🔁 Codes suspended before upgrade 0067, or under an older key.
        while (webLinkFingerprintSuspended() > 0) {
            continue;
        }
        $stmt = dbQuery('SELECT 1 FROM `tblQRRedirects` /* any kind of link */ WHERE `suspendedAddressHash` = ? AND `suspendedAt` IS NOT NULL LIMIT 1', 's', [$wanted]);
        $found = ($stmt->get_result()->num_rows > 0);
        $stmt->close();
        // 📣 An address that was reported, though the code has led elsewhere since.
        $several = recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash');
        if ($several === null) {
            return null;
        }
        if (!$found && $several) {
            $stmt = dbQuery(
                'SELECT 1 FROM `tblSuspendedAddresses` AS `b` INNER JOIN `tblQRRedirects` /* any kind of link */ AS `r` ON `r`.`redirectID` = `b`.`redirectID` '
                . 'WHERE `b`.`blockedAddressHash` = ? AND `b`.`liftedAt` IS NULL AND `r`.`suspendedAt` IS NOT NULL LIMIT 1',
                's',
                [$wanted]
            );
            $found = ($stmt->get_result()->num_rows > 0);
            $stmt->close();
        }
    } catch (\Throwable $e) {
        return null;
    }

    return $found;
}

/**
 * 🚫 #225: note which addresses the suspension of a code blocks (upgrade 0071).
 *    Its owner may have changed the address after it was reported, so what was
 *    REPORTED is blocked: the address kept with every open report. Two
 *    exceptions, so that nobody can have a harmless address blocked by leading a
 *    reported code to it:
 *      - an automatic suspension counts only the reports whose sender passed the
 *        human check ($checkedOnly);
 *      - an admin can leave single addresses out ($notBlocked).
 *    The address the link-safety check has just listed ($listed) is ALWAYS
 *    blocked, also when the code leads elsewhere by now (decision 0137). The
 *    address it leads to NOW is blocked too when
 *      - it is one of the blocked reported ones, or the listed one, or
 *      - an admin says that it is harmful as well ($alsoCurrent), or
 *      - nothing tells us an address: none was listed, and no report is open, or
 *        none has an address that can be read.
 *    Call it in the transaction that suspends the code, BEFORE its open reports
 *    are marked as dealt with. A database problem throws, so that the suspension
 *    is not saved without it. Before the upgrade nothing is noted, and the
 *    current address is blocked, as before.
 *
 *    🧾 `reportID` says which blocks end when their reports are dismissed
 *    (webLinkUnblockDismissed()). It is empty for a block that does not hang on a
 *    report: the listed address, one an admin has blocked, or the current one
 *    when nothing tells us an address.
 *
 *    ⚠️ Only the fingerprint of the CURRENT address is made again after a change
 *    of ENCRYPTION_KEY, or of the way addresses are compared. A reported one is
 *    then not recognised any more, although its address is still kept with the
 *    report while the suspension stands (decision 0137); an admin can block it
 *    again on /admin/abuse/ (dynamicQrBlockAddress()).
 *
 * @param int             $linkID
 * @param string          $current     Where the code leads now ('' = not known)
 * @param bool            $alsoCurrent
 * @param string          $listed      What the link-safety check has just listed ('' = nothing)
 * @param bool            $checkedOnly True for an automatic suspension
 * @param array<int, int> $notBlocked  Numbers of reports whose address an admin leaves out
 * @return array{reported: int, listed: bool, current: bool, currentPending: bool, currentLeftOut: bool, unchecked: int, leftOut: int, leftOutReports: array<int, int>}
 *         How many reported addresses are blocked; whether the listed and the current one are;
 *         currentPending: it is blocked as soon as it can be opened; currentLeftOut: it was reported,
 *         but is not blocked because of one of the two exceptions; how many addresses each exception
 *         left out; and every open report about those an admin left out
 */
function webLinkNoteBlockedAddresses(int $linkID, #[\SensitiveParameter] string $current, bool $alsoCurrent, #[\SensitiveParameter] string $listed = '', bool $checkedOnly = false, array $notBlocked = []): array
{
    $result = ['reported' => 0, 'listed' => false, 'current' => false, 'currentPending' => false, 'currentLeftOut' => false, 'unchecked' => 0, 'leftOut' => 0, 'leftOutReports' => []];
    if (recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') !== true || recordColumnReady('tblAbuseReports', 'reportedAddress') !== true) {
        $result['current'] = ($current !== '');
        return $result;
    }

    // 🧹 What an earlier suspension may have left behind must not count for this one.
    webLinkUnblockAddresses($linkID);

    // 🔒 Locked: a report that comes in now waits until the code is suspended.
    $stmt = dbQuery("SELECT `reportID`, `reportedAddress`, `countedForSuspension` FROM `tblAbuseReports` WHERE `redirectID` = ? AND `status` IN ('new', 'reviewing') AND `reportedAddress` IS NOT NULL ORDER BY `reportID` FOR UPDATE", 'i', [$linkID]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // 🗂️ The reports of each different address, by its fingerprint.
    $reported    = [];
    $currentHash = '';
    $listedHash  = '';
    try {
        foreach (linkAddressOpenRows($rows, ['reportedAddress'], true) as $row) {
            // 🔑 One that cannot be opened here is left out.
            if (isset($row['addressUnreadable']) || (string) $row['reportedAddress'] === '') {
                continue;
            }
            $reported[webLinkAddressFingerprint((string) $row['reportedAddress'])][(int) $row['reportID']] = ((int) $row['countedForSuspension'] === 1);
        }
        if ($current !== '') {
            $currentHash = webLinkAddressFingerprint($current);
        }
        if ($listed !== '') {
            $listedHash = webLinkAddressFingerprint($listed);
        }
    } catch (\mysqli_sql_exception $e) {
        throw $e;
    } catch (\Throwable $e) {
        // 🚨 A harmful code is stopped even when no fingerprint can be made.
        if (function_exists('logError')) {
            logError('error', 'The addresses a suspension blocks could not be noted', 'redirectID: ' . $linkID . ' | ' . get_class($e));
        }
        return $result;
    }

    // 🛡️ Listed, and the code still leads there: that is the current address.
    if ($listedHash !== '' && $listedHash === $currentHash) {
        $alsoCurrent = true;
    }

    // ⚖️ Which of the reported ones are blocked, and for which report.
    $blocked = [];
    foreach ($reported as $hash => $reports) {
        $saidHarmful = ($hash === $listedHash || ($alsoCurrent && $hash === $currentHash));
        if (!$saidHarmful && array_intersect(array_keys($reports), $notBlocked) !== []) {
            $result['leftOut']++;
            $result['leftOutReports'] = array_merge($result['leftOutReports'], array_keys($reports));
            continue;
        }
        if ($checkedOnly) {
            $reports = array_filter($reports);
        }
        if ($reports === []) {
            if (!$saidHarmful) {
                $result['unchecked']++;
            }
            continue;
        }
        $blocked[$hash] = array_key_first($reports);
    }
    $nothingKnown = ($reported === [] && $listedHash === '');

    foreach ($blocked as $hash => $reportID) {
        webLinkStoreBlock($linkID, 'reported', $hash, $reportID);
    }
    if ($listedHash !== '' && $listedHash !== $currentHash) {
        // 🛡️ Its own record, also when it was reported: dismissing that report
        //    does not make a listed address harmless.
        webLinkStoreBlock($linkID, 'reported', $listedHash, null);
    }
    $currentToo = ($currentHash !== '' && ($alsoCurrent || $nothingKnown || isset($blocked[$currentHash])));
    if ($currentToo || $alsoCurrent) {
        // 🔑 An address that cannot be opened now has no fingerprint yet; the
        //    record still says that it is to be blocked, once it can be read.
        $storedHash = null;
        if ($currentHash !== '') {
            $storedHash = $currentHash;
        }
        $becauseOf = null;
        if (!$alsoCurrent && isset($blocked[$currentHash])) {
            $becauseOf = $blocked[$currentHash];
        }
        webLinkStoreBlock($linkID, 'current', $storedHash, $becauseOf);
    } elseif ($blocked === [] && $listedHash === '' && !$nothingKnown) {
        // 📝 Every reported address was left out, so nothing is blocked. That
        //    needs a record: a suspension with none counts as one from before
        //    upgrade 0071 (webLinkCurrentAddressBlocked()).
        webLinkStoreBlock($linkID, 'reported', null, null);
    }

    $result['reported']       = count($blocked);
    $result['listed']         = ($listedHash !== '');
    $result['current']        = $currentToo;
    $result['currentPending'] = ($alsoCurrent && $currentHash === '');
    $result['currentLeftOut'] = (!$currentToo && isset($reported[$currentHash]));

    return $result;
}

/**
 * 💾 One record of an address that a suspension blocks. Throws on a database
 *    problem.
 *
 * @param int         $linkID
 * @param string      $kind     reported | current
 * @param string|null $hash     Null = blocked as soon as the address can be opened
 * @param int|null    $reportID The first report that named it, when the block ends with its reports
 * @return void
 */
function webLinkStoreBlock(int $linkID, string $kind, ?string $hash, ?int $reportID): void
{
    $stmt = dbQuery('INSERT INTO `tblSuspendedAddresses` (`redirectID`, `reportID`, `addressKind`, `blockedAddressHash`, `createdAt`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', 'iiss', [$linkID, $reportID, $kind, $hash]);
    $stmt->close();
}

/**
 * ↩️ #225: an admin has dismissed a report while its code stays suspended. When
 *    no other report that is not dismissed names the same address, that address
 *    may have codes again: its fingerprint is emptied, the record stays. A block
 *    that does not hang on a report (webLinkNoteBlockedAddresses()) stays until
 *    the suspension is lifted. Call it in the transaction that dismisses the
 *    report, with the code's row locked. Throws on a database problem.
 *
 * @param int $linkID
 * @param int $reportID The report that has just been dismissed
 * @return array{ended: bool, unsure: bool} ended: the address is not blocked any more; unsure: another report's address cannot be opened here, so the block stays
 */
function webLinkUnblockDismissed(int $linkID, int $reportID): array
{
    $result = ['ended' => false, 'unsure' => false];
    if (recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') !== true || recordColumnReady('tblAbuseReports', 'reportedAddress') !== true) {
        return $result;
    }
    $stmt   = dbQuery('SELECT `suspendedAddressID`, `reportID`, `addressKind`, `blockedAddressHash` FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND `liftedAt` IS NULL AND `reportID` IS NOT NULL AND `blockedAddressHash` IS NOT NULL FOR UPDATE', 'i', [$linkID]);
    $blocks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($blocks === []) {
        return $result;
    }

    $stmt = dbQuery("SELECT `reportID`, `reportedAddress` FROM `tblAbuseReports` WHERE `redirectID` = ? AND `reportedAddress` IS NOT NULL AND (`status` <> 'dismissed' OR `reportID` = ?)", 'ii', [$linkID, $reportID]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $own        = '';
    $others     = [];
    $unreadable = false;
    try {
        foreach (linkAddressOpenRows($rows, ['reportedAddress'], true) as $row) {
            $isOwn = ((int) $row['reportID'] === $reportID);
            if (isset($row['addressUnreadable'])) {
                $unreadable = ($unreadable || !$isOwn);
                continue;
            }
            if ((string) $row['reportedAddress'] === '') {
                continue;
            }
            $hash = webLinkAddressFingerprint((string) $row['reportedAddress']);
            if ($isOwn) {
                $own = $hash;
            } else {
                $others[$hash] = true;
            }
        }
    } catch (\mysqli_sql_exception $e) {
        throw $e;
    } catch (\Throwable $e) {
        // 🔑 Nothing can be compared without the encryption key: the block stays.
        return ['ended' => false, 'unsure' => true];
    }

    $currentEnded = false;
    foreach ($blocks as $block) {
        $hash = (string) $block['blockedAddressHash'];
        // 🔑 By its number too: this report's own address may not open here.
        if ($hash !== $own && (int) $block['reportID'] !== $reportID) {
            continue;
        }
        if (isset($others[$hash]) || isset($others[$own])) {
            continue;
        }
        if ($unreadable) {
            $result['unsure'] = true;
            continue;
        }
        $stmt = dbQuery('UPDATE `tblSuspendedAddresses` SET `blockedAddressHash` = NULL, `liftedAt` = UTC_TIMESTAMP() WHERE `suspendedAddressID` = ?', 'i', [(int) $block['suspendedAddressID']]);
        $stmt->close();
        if ($block['addressKind'] === 'current') {
            $currentEnded = true;
        }
        $result['ended'] = true;
    }
    if ($currentEnded && recordColumnReady('tblQRRedirects', 'suspendedAddressHash') === true) {
        // 🔐 Decided again by webLinkFingerprintSuspended(): not blocked any more.
        $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `suspendedAddressHash` = NULL, `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'i', [$linkID]);
        $stmt->close();
    }

    return $result;
}

/**
 * 🚫 #225: block one more address of a code that is suspended already, because an
 *    admin says so. It stays blocked until the suspension is lifted. Call it in a
 *    transaction, with the code's row locked. Throws on a database problem, and
 *    when the site has no encryption key.
 *
 * @param int    $linkID
 * @param string $address
 * @param bool   $isCurrent Whether this is where the code leads now
 * @return bool False when it was blocked already
 */
function webLinkBlockAlso(int $linkID, #[\SensitiveParameter] string $address, bool $isCurrent): bool
{
    $hash = webLinkAddressFingerprint($address);
    $stmt = dbQuery('SELECT `addressKind`, `reportID` FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND `liftedAt` IS NULL AND `blockedAddressHash` = ?', 'is', [$linkID, $hash]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $currentStands = webLinkCurrentAddressBlocked($linkID);
    if ($rows !== [] || ($isCurrent && $currentStands)) {
        return false;
    }

    $stmt = dbQuery("SELECT 1 FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND `liftedAt` IS NULL AND `addressKind` = 'current' LIMIT 1", 'i', [$linkID]);
    $hasCurrent = ($stmt->get_result()->num_rows > 0);
    $stmt->close();
    if ($currentStands && !$hasCurrent) {
        // 🕰️ Suspended before upgrade 0071: no record at all means that the
        //    current address is blocked. Say so before there is a record.
        webLinkStoreBlock($linkID, 'current', null, null);
    }
    $kind = 'reported';
    if ($isCurrent) {
        $kind = 'current';
    }
    webLinkStoreBlock($linkID, $kind, $hash, null);
    if ($isCurrent && recordColumnReady('tblQRRedirects', 'suspendedAddressHash') === true) {
        $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `suspendedAddressHash` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'si', [$hash, $linkID]);
        $stmt->close();
    }

    return true;
}

/**
 * ↩️ The suspension of a code is lifted: its addresses may have codes again. The
 *    fingerprints are emptied and the date is noted; the records stay. Call it
 *    in the transaction that lifts it. Throws on a database problem.
 *
 * @param int $linkID
 * @return int How many were lifted
 */
function webLinkUnblockAddresses(int $linkID): int
{
    if (recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash') !== true) {
        return 0;
    }
    $stmt   = dbQuery('UPDATE `tblSuspendedAddresses` SET `blockedAddressHash` = NULL, `liftedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `liftedAt` IS NULL', 'i', [$linkID]);
    $lifted = (int) $stmt->affected_rows;
    $stmt->close();

    return $lifted;
}

/**
 * 🔎 Does the suspension of a code block the address it leads to now? It does not
 *    when webLinkNoteBlockedAddresses() decided otherwise, or when that block
 *    ended with the last report about it (webLinkUnblockDismissed()). A suspension
 *    from before upgrade 0071 has no record of its own, and does.
 *
 * @param int $linkID
 * @return bool
 */
function webLinkCurrentAddressBlocked(int $linkID): bool
{
    $ready = recordColumnReady('tblSuspendedAddresses', 'blockedAddressHash');
    if ($ready === null) {
        throw new \RuntimeException('It cannot be told which addresses a suspension blocks.');
    }
    if (!$ready) {
        return true;
    }
    // 📅 Records of an EARLIER suspension say nothing about this one.
    $stmt = dbQuery(
        'SELECT `addressKind`, `liftedAt` FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND (`liftedAt` IS NULL '
        . 'OR `createdAt` >= (SELECT `suspendedAt` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ?))',
        'ii',
        [$linkID, $linkID]
    );
    $records = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($records as $record) {
        if ($record['liftedAt'] === null && $record['addressKind'] === 'current') {
            return true;
        }
    }

    return ($records === []);
}

/**
 * 🔐 Give suspended codes that have none the fingerprint of the address they lead
 *    to now, at most 200 at a time: those from before upgrade 0067 and those made
 *    with another key. One without an address, or whose suspension does not block
 *    it (webLinkNoteBlockedAddresses()), gets the key's name with nothing after
 *    it, so that it is looked at only once.
 *
 * @param int|null $linkID Only this code
 * @return int How many got one
 */
function webLinkFingerprintSuspended(?int $linkID = null): int
{
    $keyName = substr(webLinkAddressFingerprint(''), 0, 9);
    $only    = '';
    $types   = 's';
    $values  = [$keyName . '%'];
    if ($linkID !== null) {
        $only     = ' AND `redirectID` = ?';
        $types   .= 'i';
        $values[] = $linkID;
    }
    $stmt = dbQuery(
        'SELECT `redirectID`, `destinationURL` FROM `tblQRRedirects` /* any kind of link */ '
        . 'WHERE `suspendedAt` IS NOT NULL AND (`suspendedAddressHash` IS NULL OR `suspendedAddressHash` NOT LIKE ?)' . $only . ' ORDER BY `redirectID` DESC LIMIT 200',
        $types,
        $values
    );
    $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true, 'suspended_address');
    $stmt->close();
    $done = 0;
    foreach ($rows as $row) {
        if (isset($row['addressUnreadable'])) {
            // 🔑 Its content key is missing here. Tried again when it is back.
            continue;
        }
        $hash = $keyName;
        if ((string) $row['destinationURL'] !== '' && webLinkCurrentAddressBlocked((int) $row['redirectID'])) {
            $hash = webLinkAddressFingerprint((string) $row['destinationURL']);
        }
        $stmt = dbQuery('UPDATE `tblQRRedirects` /* any kind of link */ SET `suspendedAddressHash` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ? AND `suspendedAt` IS NOT NULL', 'si', [$hash, (int) $row['redirectID']]);
        $done += (int) $stmt->affected_rows;
        $stmt->close();
    }

    return $done;
}

/**
 * 🛑 A harmful address gets no code at all. PURE.
 *
 * @return array<string, mixed>
 */
function webLinkRefused(): array
{
    return [
        'state'     => 'refused',
        'httpCode'  => 422,
        'errorCode' => 'DESTINATION_UNSAFE',
        'message'   => 'This web address is listed as harmful (for example phishing or malware), so no QR code was made.',
    ];
}

/**
 * 🧾 A code that holds its address itself, and why. PURE.
 *
 * @param string $reason
 * @return array<string, mixed>
 */
function webLinkDirect(string $reason): array
{
    return ['state' => 'direct', 'answer' => webLinkAnswer('', $reason), 'note' => webLinkReasonNote($reason)];
}

/**
 * 🧾 The answer for a started link.
 *
 * @param array<string, mixed> $row
 * @param string               $address
 * @param array                $go2Options
 * @param bool                 $again   True: its first try may have reached Go2My.Link
 * @return array<string, mixed>
 */
function webLinkStarted(array $row, #[\SensitiveParameter] string $address, #[\SensitiveParameter] array $go2Options, bool $again): array
{
    return [
        'state'      => 'started',
        'row'        => $row,
        'address'    => $address,
        'print'      => dynamicQrShortLinkBaseOf($row) . '/' . (string) $row['shortCode'],
        'again'      => $again,
        'tries'      => 0,
        'go2Options' => $go2Options,
    ];
}

/**
 * 💾 Save our record of a new link: "pending", with a short code we choose, the
 *    address encrypted. The account is checked by the same statement, so an
 *    erasure either sees the record or has finished first.
 *
 * @param string   $address
 * @param int|null $ownerUserID
 * @return array<string, mixed>|null The row; null when it could not be saved
 */
function webLinkReserve(#[\SensitiveParameter] string $address, ?int $ownerUserID): ?array
{
    $copyTag = siteCopyRowTag('tblQRRedirects');
    if ($copyTag['refusal'] !== '' || $copyTag['column'] === '') {
        return null;
    }

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $stored = '';
        $open   = false;
        try {
            $stored = linkAddressStore($address, 'link', null, $ownerUserID);
            if (!linkAddressIsReference($stored)) {
                // 🔐 Never a readable address, even if encryption was switched
                //    off a moment ago.
                return null;
            }

            getDB()->begin_transaction();
            $open   = true;
            $marks  = $copyTag['mark'] . "?, ?, ?, 'pending', ?, ?, 1, 'automatic'";
            $source = 'VALUES (' . $marks . ')';
            $types  = $copyTag['types'] . 'sssis';
            $values = array_merge($copyTag['params'], [dynamicQrConfiguredShortLinkBase(), dynamicQrNewUuid(), go2mylinkGenerateShortCode(), $ownerUserID, $stored]);
            if ($ownerUserID !== null) {
                $source   = 'SELECT ' . $marks . " FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LOCK IN SHARE MODE";
                $types   .= 'i';
                $values[] = $ownerUserID;
            }
            $stmt = dbQuery(
                'INSERT INTO `tblQRRedirects` /* an automatic link */ (' . $copyTag['column']
                . '`shortLinkBase`, `redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `linkKind`) ' . $source,
                $types,
                $values
            );
            $made  = (int) $stmt->affected_rows;
            $newID = (int) $stmt->insert_id;
            $stmt->close();
            if ($made !== 1) {
                // 🗑️ The account has gone meanwhile.
                getDB()->rollback();
                linkAddressEmptyStored($stored);
                return null;
            }
            // 🔁 One label, one link: noted in the same transaction.
            apiRetryAttachLink($newID);
            getDB()->commit();
            $open = false;
            linkAddressBelongsTo($stored, $newID);

            return fetchRedirectRowById($newID);
        } catch (\Throwable $e) {
            if ($open) {
                try {
                    getDB()->rollback();
                } catch (\Throwable $rollbackError) {
                    // 📌 The connection has gone; the server undoes it.
                    unset($rollbackError);
                }
            }
            webLinkQuietly('A stored address could not be emptied', static function () use ($stored): void {
                linkAddressEmptyStored($stored);
            });
            if (dynamicQrIsDuplicateKey($e)) {
                continue;
            }
            if (function_exists('logError')) {
                logError('error', 'The record of a short link could not be saved', get_class($e));
            }
            return null;
        }
    }

    return null;
}

/**
 * ♻️ The link an earlier try of this same request already has, if it can still
 *    be used: not ended, not taken down, and for the same address.
 *
 * @param string $address
 * @return array<string, mixed>|null
 */
function webLinkOfRetry(#[\SensitiveParameter] string $address): ?array
{
    $linkID = apiRetryEarlierLink();
    if ($linkID === null) {
        return null;
    }
    $row = fetchRedirectRowById($linkID);
    if ($row === null || !linkRowIsAutomatic($row) || $row['endedAt'] !== null || $row['suspendedAt'] !== null || $row['destinationURL'] !== $address) {
        return null;
    }
    if (!in_array((string) $row['syncState'], ['pending', 'active'], true)) {
        return null;
    }

    return $row;
}

// ==============================================================================
// 3️⃣ Make it live, hand it over, or drop it
// ==============================================================================

/**
 * 🌐 Step 4: ask Go2My.Link to make the link. The picture is drawn already.
 *
 * One call only: a person is waiting. When the answer is lost we cannot know
 * whether the link was made, so the code becomes direct and the every-minute
 * job finds out and switches the link off.
 *
 * @param array<string, mixed> $link From webLinkStart(), state 'started'
 * @return array<string, mixed> 'state':
 *         'live'    - made, and the picture is right;
 *         'started' - the short code was taken: draw 'print' again, call again;
 *         'direct'  - no link: draw the address itself ('answer', 'note')
 */
function webLinkMakeLive(#[\SensitiveParameter] array $link): array
{
    $row = $link['row'];
    $ask = [
        'redirectID'     => (int) $row['redirectID'],
        'redirectUUID'   => (string) $row['redirectUUID'],
        'destinationUrl' => (string) $link['address'],
        'shortCode'      => (string) $row['shortCode'],
    ];
    if ($link['again'] === true) {
        // ♻️ The first try may have made it, so look before asking again.
        if ((string) $row['syncState'] === 'active') {
            $link['state'] = 'live';
            return $link;
        }
        $result = go2mylinkLookupLink($ask['shortCode'], $link['go2Options']);
        if ($result['ok'] === true) {
            $result = go2mylinkSettleFoundLink($result, $ask, $link['go2Options']);
        } elseif ($result['reason'] === 'not_found') {
            $result = go2mylinkCreateLink($ask, $link['go2Options']);
        }
    } else {
        $result = go2mylinkCreateLink($ask, $link['go2Options']);
    }

    if ($result['ok'] === true && (string) $result['data']['shortCode'] === (string) $row['shortCode']) {
        $link['state'] = 'live';
        return $link;
    }

    // 🎲 The code is taken: choose another, and draw the picture again. (Not
    //    for a repeat: the code may be taken by its own first try.)
    if ($link['again'] !== true && $result['ok'] !== true && $result['reason'] === 'code_taken' && $result['outcomeUnknown'] !== true && $link['tries'] + 1 < CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS) {
        $newCode = dynamicQrReplaceShortCode((int) $row['redirectID']);
        if ($newCode !== '') {
            $link['row']['shortCode'] = $newCode;
            $link['print']            = dynamicQrShortLinkBaseOf($row) . '/' . $newCode;
            $link['tries']++;
            return $link;
        }
    }

    // 🧹 No link for this code. Unless Go2My.Link plainly said no, a link may
    //    exist there: the job settles that.
    $remoteCode = '';
    if ($result['ok'] === true) {
        // ⚙️ It chose a code of its own, so the picture is wrong.
        $remoteCode = (string) $result['data']['shortCode'];
        if (function_exists('logError')) {
            logError('error', 'Go2My.Link did not keep the short code CueRCode chose, so the code holds its address itself', 'redirectID: ' . (int) $row['redirectID']);
        }
    }
    $mayExist = ($link['again'] === true || $result['ok'] === true || $result['outcomeUnknown'] === true || $result['remoteExists'] === true);
    webLinkDrop($link, $mayExist, (string) $result['reason'], $remoteCode);
    if ($result['reason'] === 'own_domain') {
        return webLinkDirect('already_short');
    }

    return webLinkDirect('service_unavailable');
}

/**
 * ✅ Step 6: the code is made and about to be handed over, so the link is in
 *    use from now on (until somebody ends it, decision 0129).
 *
 * @param array<string, mixed> $link From webLinkMakeLive(), state 'live'
 * @return bool False when the link was ended meanwhile (its account was
 *              erased): the code must not be handed over
 */
function webLinkHandOver(#[\SensitiveParameter] array $link): bool
{
    $linkID = (int) $link['row']['redirectID'];
    try {
        // 🗑️ Only while its account, if it has one, is still active.
        $stmt = dbQuery(
            "UPDATE `tblQRRedirects` /* an automatic link */ SET `syncState` = 'active', `lastSyncError` = NULL, `updatedAt` = NOW() "
            . "WHERE `redirectID` = ? AND `syncState` = 'pending' AND `endedAt` IS NULL "
            . "AND (`ownerUserID` IS NULL OR EXISTS (SELECT 1 FROM `tblUsers` AS `u` WHERE `u`.`userID` = `tblQRRedirects`.`ownerUserID` AND `u`.`status` = 'active'))",
            'i',
            [$linkID]
        );
        $changed = ((int) $stmt->affected_rows === 1);
        $stmt->close();
        if (!$changed) {
            // ♻️ A repeated request: it was in use already.
            $row     = fetchRedirectRowById($linkID);
            $changed = ($row !== null && $row['syncState'] === 'active' && $row['endedAt'] === null);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A short link could not be marked as in use', 'redirectID: ' . $linkID . ' | ' . get_class($e));
        }
        return false;
    }
    if ($changed && function_exists('logActivity')) {
        logActivity('web_link_created', 'A short link was made for a web-link code', 'redirect', $linkID, ['uuid' => (string) $link['row']['redirectUUID']]);
    }

    return $changed;
}

/**
 * 🧹 This link will not be used: end its record and empty its address.
 *
 * @param array<string, mixed> $link
 * @param bool   $mayExist   True: Go2My.Link may have it, so the job asks and
 *                           switches it off there
 * @param string $reason     Why (a word of go2mylinkReasonFacts()), kept for tracing
 * @param string $remoteCode The code Go2My.Link chose itself, if it did
 * @return void
 */
function webLinkDrop(#[\SensitiveParameter] array $link, bool $mayExist, string $reason = '', string $remoteCode = ''): void
{
    $linkID = (int) $link['row']['redirectID'];
    if (isset($link['again']) && $link['again'] === true && (string) $link['row']['syncState'] === 'active') {
        // ♻️ An earlier answer already gave this link to somebody.
        return;
    }
    webLinkQuietly('A link that was not used could not be ended', static function () use ($linkID, $mayExist, $reason, $remoteCode): void {
        if ($remoteCode !== '') {
            dynamicQrSaveCreateState($linkID, 'pending', 'code_not_kept', $remoteCode);
        }
        webLinkEnd($linkID, 'unused', !$mayExist, $reason);
    });
}

/**
 * 🛑 End a link: it is flagged with when and why, stops being used here, and its
 *    address is emptied. The record stays (decision 0120). Unless there is
 *    nothing to stop, the every-minute job then tells Go2My.Link.
 *
 * A link our team has switched off, or that somebody has reported, is ended too,
 * but keeps its (encrypted) address until the team has dealt with it: ending a
 * link must not remove the evidence (webLinkForgetSettledAddress()).
 *
 * @param int    $linkID
 * @param string $reason  unused, stop_code, code_deleted, owner_stopped or account_erased
 * @param bool   $settled True: Go2My.Link never had it
 * @param string $error   Kept in lastSyncError
 * @return bool False when it is not an automatic link or had ended already
 */
function webLinkEnd(int $linkID, string $reason, bool $settled = false, string $error = ''): bool
{
    $applied = 'NULL';
    $state   = '`syncState`';
    if ($settled) {
        $applied = 'UTC_TIMESTAMP()';
        $state   = "'failed'";
    }
    $lastError = null;
    if ($error !== '') {
        $lastError = substr($error, 0, 64);
    }

    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` SET `endedAt` = UTC_TIMESTAMP(), `endedReason` = ?, `endAppliedAt` = ' . $applied . ', `syncState` = ' . $state . ', `lastSyncError` = ?, '
        . recordSwitchDateSql('tblQRRedirects', false) . "`isActive` = 0, `disabledReason` = COALESCE(`disabledReason`, 'owner'), `stopCodeHash` = NULL, "
        . "`previousDestinationURL` = NULL, `monitorRemoteURL` = NULL, `destinationURL` = IF(" . webLinkAddressNeededSql() . ", `destinationURL`, ''), `updatedAt` = NOW() "
        . 'WHERE `redirectID` = ? AND `endedAt` IS NULL AND ' . linkKindSql('automatic'),
        'ssi',
        [$reason, $lastError, $linkID]
    );
    $ended = ((int) $stmt->affected_rows === 1);
    $stmt->close();
    if ($ended) {
        linkAddressForgetUnused($linkID);
    }

    return $ended;
}

/**
 * 🔎 The SQL for "our team still needs the address of this link": it is
 *    suspended, or a report about it has not been dealt with yet.
 *
 * @return string
 */
function webLinkAddressNeededSql(): string
{
    return "(`tblQRRedirects`.`suspendedAt` IS NOT NULL OR EXISTS (SELECT 1 FROM `tblAbuseReports` AS `open` WHERE `open`.`redirectID` = `tblQRRedirects`.`redirectID` AND `open`.`status` IN ('new', 'reviewing')))";
}

/**
 * 🧹 Empty the address of ended links that was kept only for our team, now that
 *    no report about them is open and they are not suspended. Called when an
 *    admin deals with a report or lifts a suspension; the every-minute job
 *    looks as well, for any that were missed.
 *
 * @param int|null $linkID One link, or null for all (at most 200)
 * @return int How many were emptied
 */
function webLinkForgetSettledAddress(?int $linkID = null): int
{
    if (!linkAddressReady()) {
        return 0;
    }
    $only   = '';
    $types  = '';
    $values = [];
    if ($linkID !== null) {
        $only   = ' AND `redirectID` = ?';
        $types  = 'i';
        $values = [$linkID];
    }
    $stmt = dbQuery(
        "SELECT `redirectID` FROM `tblQRRedirects` WHERE `endedAt` IS NOT NULL AND `destinationURL` <> '' AND " . linkKindSql('automatic') . ' AND NOT ' . webLinkAddressNeededSql() . $only . ' LIMIT 200',
        $types,
        $values
    );
    $found = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'redirectID');
    $stmt->close();
    $emptied = 0;
    foreach ($found as $one) {
        // 🔁 Asked again by the statement itself: a report may just have come in.
        $stmt = dbQuery(
            "UPDATE `tblQRRedirects` SET `destinationURL` = '', `updatedAt` = NOW() WHERE `redirectID` = ? AND `endedAt` IS NOT NULL AND " . linkKindSql('automatic') . ' AND NOT ' . webLinkAddressNeededSql(),
            'i',
            [(int) $one]
        );
        $emptied += (int) $stmt->affected_rows;
        $stmt->close();
        linkAddressForgetUnused((int) $one);
    }

    return $emptied;
}

/**
 * 🔎 Is there still something to suspend about an ended link? Yes while we have
 *    its address (then it gets no new short link either), and while
 *    Go2My.Link has not confirmed the end, so its code may still work.
 *
 * @param int $linkID
 * @return array{possible: bool, applied: bool} applied: it already leads to our "not in use" page
 */
function webLinkEndedSuspendFacts(int $linkID): array
{
    $stmt = dbQuery("SELECT `endAppliedAt`, `destinationURL` <> '' AS `hasAddress` FROM `tblQRRedirects` WHERE `redirectID` = ? AND `endedAt` IS NOT NULL AND " . linkKindSql('automatic'), 'i', [$linkID]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row)) {
        return ['possible' => false, 'applied' => false];
    }
    $applied = ($row['endAppliedAt'] !== null);

    return ['possible' => ((int) $row['hasAddress'] === 1 || !$applied), 'applied' => $applied];
}

// ==============================================================================
// 👤 An account's links: how many, its data download, and when it is erased
// ==============================================================================

/**
 * 🔢 How many short links of web-link codes an account has that still work, or
 *    are being made.
 *
 * @param int $userID
 * @return int|null Null when it cannot be told (then nothing may be erased)
 */
function webLinkCountWorking(int $userID): ?int
{
    try {
        if (!linkAddressReady()) {
            return 0;
        }
        $stmt = dbQuery(
            "SELECT COUNT(*) AS `working` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `endedAt` IS NULL AND `syncState` <> 'failed' AND " . linkKindSql('automatic'),
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Short links of an account could not be counted', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        return null;
    }

    return (int) $row['working'];
}

/**
 * 👤 An account is erased: its links that are not to be kept working are ended
 *    and our copy of their addresses is emptied. The every-minute job then
 *    switches them off on Go2My.Link and has them erased there with their scan
 *    history, also those that had ended before.
 *
 * A link our team has switched off, or whose report they have not dealt with
 * yet, keeps its address: it is the record of the abuse, as with a dynamic code,
 * and erasing an account must not be a way to remove it. It is emptied as soon
 * as the team has dealt with it (webLinkForgetSettledAddress()).
 *
 * Called with an account inside the transaction that erases it, after
 * dynamicQrMarkOwnerErased() has noted the person's choice (decision 0050), or
 * with one link whose chosen time is over. Throws on a database problem.
 *
 * @param int|null $userID The account, or null
 * @param int|null $linkID The one link, or null
 * @param bool     $all    True: also links that were to be kept working
 * @return int Links dealt with
 */
function webLinkEndErased(?int $userID, ?int $linkID = null, bool $all = false): int
{
    if (!linkAddressReady()) {
        return 0;
    }
    $which = '`ownerUserID` = ?';
    $value = $userID;
    if ($linkID !== null) {
        $which = '`redirectID` = ?';
        $value = $linkID;
    }
    $due = '';
    if (!$all) {
        $due = " AND (`endedAt` IS NOT NULL OR `syncState` <> 'active' OR `erasureSwitchOffDueAt` <= UTC_TIMESTAMP())";
    }

    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` SET `ownerErasedAt` = COALESCE(`ownerErasedAt`, UTC_TIMESTAMP()), `erasureSwitchedOffAt` = COALESCE(`erasureSwitchedOffAt`, UTC_TIMESTAMP()), '
        . "`endedReason` = COALESCE(`endedReason`, 'account_erased'), `endedAt` = COALESCE(`endedAt`, UTC_TIMESTAMP()), "
        . recordSwitchDateSql('tblQRRedirects', false) . "`isActive` = 0, `disabledReason` = COALESCE(`disabledReason`, 'owner'), `stopCodeHash` = NULL, "
        . "`previousDestinationURL` = NULL, `monitorRemoteURL` = NULL, `destinationURL` = IF(" . webLinkAddressNeededSql() . ", `destinationURL`, ''), `updatedAt` = NOW() "
        . 'WHERE ' . $which . ' AND ' . linkKindSql('automatic') . $due,
        'i',
        [$value]
    );
    $ended = (int) $stmt->affected_rows;
    $stmt->close();

    // 🧹 The encrypted texts nothing points at any more.
    if ($linkID !== null) {
        linkAddressForgetUnused($linkID);
    } else {
        linkAddressForgetForUser((int) $userID);
    }

    return $ended;
}

/**
 * 📦 "Download my data": every short link of the account's web-link codes, a
 *    few hundred at a time, also the ended ones and those whose code has gone.
 *    ⚖️ #225 L5: the address of an ended link is given for as long as we hold it
 *    (for our team, while a report is open or it is suspended): a person has a
 *    right to a copy of what is held about them. The account page and the API
 *    show none. Listed for the legal review (#38).
 *
 * @param int $userID
 * @return \Generator<int, array<string, mixed>>
 */
function webLinkMemberExportEach(int $userID): \Generator
{
    $after = 0;
    do {
        $rows = [];
        try {
            if (linkAddressReady()) {
                $stmt = dbQuery(
                    'SELECT ' . dynamicQrRowColumns() . ', `scanTotal`, `scanTotalAt` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `redirectID` > ? AND ' . linkKindSql('automatic') . ' ORDER BY `redirectID` LIMIT 200',
                    'ii',
                    [$userID, $after]
                );
                $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
                $stmt->close();
            }
        } catch (\Throwable $e) {
            readFailureNote($e); // 🧾 "Download my data" must not look complete without this part
            if (function_exists('logError')) {
                logError('error', 'Account export: short links lookup failed', 'userID: ' . $userID . ' | ' . get_class($e));
            }
            return;
        }
        foreach ($rows as $row) {
            $after       = (int) $row['redirectID'];
            $destination = null;
            if ((string) $row['destinationURL'] !== '') {
                $destination = (string) $row['destinationURL'];
            }
            $scans = null;
            if ($row['scanTotal'] !== null) {
                $scans = (int) $row['scanTotal'];
            }
            yield [
                'uuid'          => (string) $row['redirectUUID'],
                'url'           => dynamicQrShortLinkBaseOf($row) . '/' . (string) $row['shortCode'],
                'destination'   => $destination,
                'works'         => ($row['syncState'] === 'active' && $row['endedAt'] === null && $row['suspendedAt'] === null && (int) $row['isActive'] === 1),
                'created_at'    => apiDateTime((string) $row['createdAt']),
                'updated_at'    => apiDateTime((string) $row['updatedAt']),
                'suspended_at'  => apiDateTime($row['suspendedAt']),
                'ended_at'      => apiDateTime($row['endedAt']),
                'ended_reason'  => $row['endedReason'],
                'scan_total'    => $scans,
                'scan_total_at' => apiDateTime($row['scanTotalAt']),
            ];
        }
    } while (count($rows) === 200);
}

// ==============================================================================
// 🗑️ "Also stop the printed code working?" when a code is deleted
// ==============================================================================

/**
 * 🔎 Which of these stored codes hold a short link of this account that still
 *    works? Only for those is the question asked.
 *
 * @param array<int, string> $uuids
 * @param int                $userID
 * @return array<string, true> By the code's identifier; empty when it cannot be told
 */
function webLinkCodesWithWorkingLink(array $uuids, int $userID): array
{
    if ($uuids === []) {
        return [];
    }
    try {
        if (!linkAddressReady()) {
            return [];
        }
        $stmt = dbQuery(
            'SELECT `q`.`qrUUID` FROM `tblQRCodes` AS `q` INNER JOIN `tblQRRedirects` AS `r` ON `r`.`redirectID` = `q`.`webLinkID` '
            . 'WHERE `q`.`qrUUID` IN (' . implode(', ', array_fill(0, count($uuids), '?')) . ") AND `r`.`ownerUserID` = ? AND `r`.`endedAt` IS NULL AND `r`.`syncState` = 'active' AND " . linkKindSql('automatic', 'r'),
            str_repeat('s', count($uuids)) . 'i',
            array_merge(array_values($uuids), [$userID])
        );
        $found = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'qrUUID');
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The short links of stored codes could not be read', get_class($e));
        }
        return [];
    }

    return array_fill_keys(array_map('strval', $found), true);
}

/**
 * 🛑 Before a code is deleted: end its short link, if the person asked for
 *    that and the link is theirs. Done FIRST, so that "deleted and stopped" is
 *    never said about a link that still works. Throws on a database problem;
 *    the code must then not be deleted.
 *
 * @param int  $qrID   A code this person may delete (already checked)
 * @param int  $userID
 * @param bool $stop   What the person chose. Not chosen: the link goes on.
 * @return bool|null Whether it was stopped; null when there was no working link
 */
function webLinkStopForDeletedCode(int $qrID, int $userID, bool $stop): ?bool
{
    $link = webLinkOfCode($qrID);
    if ($link === null || $link['endedAt'] !== null || (string) $link['syncState'] !== 'active' || $link['ownerUserID'] === null || (int) $link['ownerUserID'] !== $userID) {
        return null;
    }
    if (!$stop) {
        return false;
    }

    return webLinkEnd((int) $link['redirectID'], 'code_deleted');
}

/**
 * 💬 What a person is told after deleting a code. PURE.
 *
 * @param bool|null $stopped From webLinkStopForDeletedCode()
 * @return string '' when the code had no working short link
 */
function webLinkDeletedNote(?bool $stopped): string
{
    if ($stopped === null) {
        return '';
    }
    if ($stopped) {
        return 'Printed copies stop working within a few minutes.';
    }

    return 'Printed copies keep working.';
}

// ==============================================================================
// 📋 "Short links" on the account page: see every link and stop any of them
//    (decision 0134), also when its code was deleted or its time was up
// ==============================================================================

/**
 * 📋 One page of an account's short links: those not ended first, then newest
 *    first. Links that never got into use are left out: nobody was ever given
 *    their code.
 *
 * An address that cannot be opened here (a test site does not hold live's key)
 * leaves its link in the list with 'addressUnreadable', because it can still be
 * stopped. Each row also has 'code': the stored code that holds the link
 * (qrLabel, userID), or null when it is not in this person's lists any more.
 *
 * @param int $userID Resolved from the sign-in, never from the request
 * @param int $page   From 1; past the end, the last page is given
 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, pages: int}|null
 *         Null when it cannot be read
 */
function webLinkMemberList(int $userID, int $page): ?array
{
    try {
        if (!linkAddressReady()) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }
        $which = "`ownerUserID` = ? AND `syncState` = 'active' AND COALESCE(`endedReason`, '') <> 'unused'";
        $stmt  = dbQuery('SELECT COUNT(*) AS `total` FROM `tblQRRedirects` WHERE ' . linkKindSql('automatic') . ' AND ' . $which, 'i', [$userID]);
        $total = (int) $stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
        $pages = max(1, (int) ceil($total / CUERCODE_WEB_LINK_LIST_PAGE_SIZE));
        $page  = min(max(1, $page), $pages);

        $stmt = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . ', `endAppliedAt` FROM `tblQRRedirects` WHERE ' . linkKindSql('automatic') . ' AND ' . $which
            . ' ORDER BY `endedAt` IS NOT NULL, `createdAt` DESC, `redirectID` DESC LIMIT ? OFFSET ?',
            'iii',
            [$userID, CUERCODE_WEB_LINK_LIST_PAGE_SIZE, ($page - 1) * CUERCODE_WEB_LINK_LIST_PAGE_SIZE]
        );
        $rows = linkAddressOpenRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC), ['destinationURL'], true);
        $stmt->close();

        // 🖼️ Which of these links' codes are still in this person's lists? One
        //    that somebody else saved is theirs, and so is its name.
        $codes = [];
        if ($rows !== []) {
            $linkIDs = array_map('intval', array_column($rows, 'redirectID'));
            $stmt    = dbQuery(
                'SELECT `webLinkID`, `qrLabel`, `userID` FROM `tblQRCodes` WHERE `deletedAt` IS NULL AND (`userID` IS NULL OR `userID` = ?) AND `webLinkID` IN (' . implode(', ', array_fill(0, count($linkIDs), '?')) . ')',
                'i' . str_repeat('i', count($linkIDs)),
                array_merge([$userID], $linkIDs)
            );
            $codes = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), null, 'webLinkID');
            $stmt->close();
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'The list of an account\'s short links could not be read', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        return null;
    }
    foreach ($rows as $index => $row) {
        $rows[$index]['code'] = null;
        if (isset($codes[(int) $row['redirectID']])) {
            $rows[$index]['code'] = $codes[(int) $row['redirectID']];
        }
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * 🗣️ One link of webLinkMemberList() in plain words. PURE apart from working
 *    out which copy of the site this is.
 *
 * @param array<string, mixed> $row
 * @param string               $mailbox The abuse mailbox ('' = none set)
 * @return array{state: string, label: string, badge: string, explanation: string, address: string, code: string, mayStop: bool, elsewhere: string}
 *         state: working, stopped_by_link_service, suspended, stopping (we are
 *         still telling Go2My.Link) or stopped. elsewhere: the copy of the
 *         site that made it, when it can only be stopped there
 */
function webLinkMemberFacts(array $row, string $mailbox): array
{
    $facts = [
        'state'       => 'working',
        'label'       => 'Working',
        'badge'       => 'text-bg-success',
        'explanation' => 'People who scan its code are sent to the web address below.',
        'address'     => (string) $row['destinationURL'],
        'code'        => 'Its code is not in your lists any more. Printed or downloaded copies still depend on this link.',
        'mayStop'     => true,
        'elsewhere'   => '',
    ];
    if (isset($row['addressUnreadable'])) {
        $facts['address'] = 'Cannot be shown at the moment.';
    }
    if (is_array($row['code'])) {
        $facts['code'] = 'Its code is in your list of codes you have not saved.';
        if ($row['code']['userID'] !== null) {
            $facts['code'] = 'Its code is one of your saved codes.';
            if (trim((string) $row['code']['qrLabel']) !== '') {
                $facts['code'] = 'Its code is your saved code "' . trim((string) $row['code']['qrLabel']) . '".';
            }
        }
    }

    if ($row['endedAt'] !== null) {
        // 🛑 For good. No address is shown: it has been removed, or is kept
        //    only for our team.
        $facts['state']       = 'stopped';
        $facts['label']       = 'Stopped';
        $facts['badge']       = 'text-bg-secondary';
        $facts['explanation'] = 'People who scan its code see a page saying that it is not in use. It cannot be started again.';
        $facts['address']     = '';
        $facts['code']        = '';
        $facts['mayStop']     = false;
        if ($row['endAppliedAt'] === null) {
            $facts['state']       = 'stopping';
            $facts['label']       = 'Being stopped';
            $facts['badge']       = 'text-bg-warning';
            $facts['explanation'] = 'The link service has not confirmed this yet, so its code may still lead to the old page. We keep asking until it does; that usually takes a few minutes, and longer when the link service cannot be reached.';
        }
    } elseif (dynamicQrRowIsSuspended($row)) {
        $contact = 'contact us';
        if ($mailbox !== '') {
            $contact = 'email ' . $mailbox;
        }
        $facts['state']       = 'suspended';
        $facts['label']       = 'Suspended';
        $facts['badge']       = 'text-bg-danger';
        $facts['explanation'] = 'Our team has switched this link off, after reports or a safety check. People who scan its code see a neutral page. If you think this is a mistake, ' . $contact . '. If you stop the link, it stays off for good, whatever our team decides.';
        $facts['address']     = '';
    } elseif (isset($row['monitorDifference']) && $row['monitorDifference'] === 'switched_off') {
        $facts['state']       = 'stopped_by_link_service';
        $facts['label']       = 'Not working just now';
        $facts['badge']       = 'text-bg-warning';
        $facts['explanation'] = 'The link service has switched this link off, so people who scan its code do not reach the web address below just now. Our team has been told.';
    }

    if ($facts['mayStop'] && siteCopyRowForeignRefusal($row) !== '') {
        // 🏷️ Another copy of the site made it: only listed here.
        $facts['mayStop']   = false;
        $facts['elsewhere'] = siteCopyRowMadeOnPlace(siteCopyRowCopyOf($row));
    }

    return $facts;
}

/**
 * 🛑 Stop one of an account's links for good, from its list. Works while short
 *    links are switched off and while Go2My.Link cannot be reached: it is
 *    recorded here at once, and the every-minute job tells Go2My.Link.
 *
 * @param int    $userID Resolved from the sign-in, never from the request
 * @param string $uuid   As sent by the form
 * @param bool   $sure   The box "printed copies stop working too" was ticked
 * @return array{success: bool, text: string}
 */
function webLinkStopForOwner(int $userID, string $uuid, bool $sure): array
{
    // 🔐 Unknown and somebody else's: the same words.
    $unknown = ['success' => false, 'text' => 'That short link could not be found.'];
    if (preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $uuid) !== 1 || !linkAddressReady()) {
        return $unknown;
    }

    try {
        $stmt = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . " FROM `tblQRRedirects` WHERE `redirectUUID` = ? AND `ownerUserID` = ? AND `syncState` = 'active' AND " . linkKindSql('automatic') . ' LIMIT 1',
            'si',
            [$uuid, $userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row)) {
            return $unknown;
        }
        $name = dynamicQrShortLinkBaseOf($row) . '/' . (string) $row['shortCode'];
        if ($row['endedAt'] !== null) {
            return ['success' => true, 'text' => $name . ' had already been stopped.'];
        }
        if (siteCopyRowForeignRefusal($row) !== '') {
            return ['success' => false, 'text' => $name . ' was made on ' . siteCopyRowMadeOnPlace(siteCopyRowCopyOf($row)) . ', so it can only be stopped there. Nothing was changed.'];
        }
        if (!$sure) {
            return ['success' => false, 'text' => 'Nothing was stopped. To stop ' . $name . ', tick the box to confirm that printed copies stop working too.'];
        }
        if (!webLinkEnd((int) $row['redirectID'], 'owner_stopped')) {
            return ['success' => true, 'text' => $name . ' had already been stopped.'];
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A short link could not be stopped from the account page', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        return ['success' => false, 'text' => 'That short link could not be stopped just now. Please try again in a moment.'];
    }
    if (function_exists('logActivity')) {
        logActivity('web_link_stopped', 'A short link was stopped by its owner', 'redirect', (int) $row['redirectID'], ['uuid' => (string) $row['redirectUUID']]);
    }

    return ['success' => true, 'text' => $name . ' has been stopped for good. Printed copies of its code stop working, usually within a few minutes.'];
}

// ==============================================================================
// 🛑 The stop code: how a visitor without an account ends their link
// ==============================================================================

/**
 * 🎟️ Give a visitor's new link its stop code. It is returned once, to be shown
 *    with the download; only its fingerprint is stored. A link that belongs to
 *    an account gets none: the account can end it.
 *
 * @param int $linkID
 * @return string '' when the link belongs to an account, or it could not be saved
 */
function webLinkGiveStopCode(int $linkID): string
{
    $code = '';
    $last = strlen(CUERCODE_WEB_LINK_STOP_ALPHABET) - 1;
    for ($place = 0; $place < CUERCODE_WEB_LINK_STOP_LENGTH; $place++) {
        $code .= CUERCODE_WEB_LINK_STOP_ALPHABET[random_int(0, $last)];
    }

    $given = false;
    webLinkQuietly('A stop code could not be saved', static function () use ($linkID, $code, &$given): void {
        $stmt = dbQuery(
            'UPDATE `tblQRRedirects` SET `stopCodeHash` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ? AND `ownerUserID` IS NULL AND `endedAt` IS NULL AND ' . linkKindSql('automatic'),
            'si',
            [webLinkStopCodeHash($code), $linkID]
        );
        $given = ((int) $stmt->affected_rows === 1);
        $stmt->close();
    });
    if (!$given) {
        return '';
    }

    return implode('-', str_split($code, 4));
}

/**
 * 🔐 The fingerprint a stop code is stored as, however it was typed (small
 *    letters, spaces, with or without dashes). It has about 98 random bits, so
 *    it cannot be guessed and needs no slow hash. PURE.
 *
 * @param string $typed
 * @return string '' when it does not have the shape of a stop code
 */
function webLinkStopCodeHash(#[\SensitiveParameter] string $typed): string
{
    $code = strtoupper((string) preg_replace('/[\s\-]+/', '', $typed));
    if (strlen($code) !== CUERCODE_WEB_LINK_STOP_LENGTH || strspn($code, CUERCODE_WEB_LINK_STOP_ALPHABET) !== CUERCODE_WEB_LINK_STOP_LENGTH) {
        return '';
    }

    return hash('sha256', 'cuercode-stop-code|' . $code);
}

/**
 * 🛑 End the link a stop code belongs to. It works once: ending the link
 *    empties the fingerprint. The every-minute job then tells Go2My.Link.
 *
 * @param string $typed
 * @return string stopped, unknown (never existed, or used already) or failed
 */
function webLinkStopByCode(#[\SensitiveParameter] string $typed): string
{
    $hash = webLinkStopCodeHash($typed);
    if ($hash === '' || !linkAddressReady()) {
        return 'unknown';
    }
    $own = siteCopyRowOwnSql();

    try {
        $stmt = dbQuery(
            'SELECT `redirectID`, `redirectUUID` FROM `tblQRRedirects` WHERE `stopCodeHash` = ? AND `endedAt` IS NULL AND ' . linkKindSql('automatic') . $own['sql'] . ' LIMIT 1',
            's' . $own['types'],
            array_merge([$hash], $own['params'])
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($row) || !webLinkEnd((int) $row['redirectID'], 'stop_code')) {
            return 'unknown';
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A link could not be ended with its stop code', get_class($e));
        }
        return 'failed';
    }
    if (function_exists('logActivity')) {
        logActivity('web_link_stopped', 'A short link was ended with its stop code', 'redirect', (int) $row['redirectID'], ['uuid' => (string) $row['redirectUUID']]);
    }

    return 'stopped';
}

/**
 * 👁️ Is there any use for the page where a stop code is typed? While short
 *    links are on, and for as long as any was ever made.
 *
 * @return bool True also when it cannot be read: a code may need stopping
 */
function webLinkStopPageAvailable(): bool
{
    if (!linkAddressReady()) {
        return false;
    }
    if (webLinksSwitchOn()) {
        return true;
    }
    try {
        $stmt  = dbQuery('SELECT EXISTS(SELECT 1 FROM `tblQRRedirects` WHERE ' . linkKindSql('automatic') . ') AS `any`');
        $row   = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    return (is_array($row) && (int) $row['any'] === 1);
}

/**
 * 🧹 Empty the fingerprints of visitors counted more than a day ago. Their
 *    rows stay (decision 0120).
 *
 * @return void
 */
function webLinkForgetVisitors(): void
{
    if (recordColumnReady('tblLinkCheckVisitorUsage', 'visitorHash') !== true) {
        return;
    }
    webLinkQuietly('Old visitor fingerprints could not be emptied', static function (): void {
        $stmt = dbQuery('UPDATE `tblLinkCheckVisitorUsage` SET `visitorHash` = NULL, `emptiedAt` = UTC_TIMESTAMP() WHERE `emptiedAt` IS NULL AND `usageDate` < DATE_SUB(UTC_DATE(), INTERVAL 1 DAY) LIMIT 5000');
        $stmt->close();
    });
}

/**
 * 🤫 Do something that must not break the request, and log it when it fails.
 *
 * @param string   $what
 * @param callable $do
 * @return bool True when it worked
 */
function webLinkQuietly(string $what, callable $do): bool
{
    try {
        $do();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', $what, get_class($e));
        }
        return false;
    }

    return true;
}

// ==============================================================================
// 🕐 Every minute: links never used, and links that have ended
// ==============================================================================

/**
 * 🕐 Part of the every-minute job. First, links that were started but never
 *    handed over count as never used. Then Go2My.Link is told about ended links:
 *    they lead to our "not in use" page, and one that was never used, or whose
 *    account was erased, is also erased there with its scan history.
 *
 * @param array<string, mixed> $options 'go2mylink' (tests), 'unusedAfterMinutes'
 * @return array{ended: int, applied: int, erased: int, waiting: int}
 */
function webLinkTidy(#[\SensitiveParameter] array $options = []): array
{
    $summary = ['ended' => 0, 'applied' => 0, 'erased' => 0, 'waiting' => 0];
    if (!linkAddressReady()) {
        return $summary;
    }
    webLinkForgetVisitors();
    $options = array_merge(webLinkTestOptions(), $options);
    $minutes = CUERCODE_WEB_LINK_UNUSED_AFTER_MINUTES;
    if (isset($options['unusedAfterMinutes']) && is_int($options['unusedAfterMinutes'])) {
        $minutes = $options['unusedAfterMinutes'];
    }
    $own = siteCopyRowOwnSql();

    try {
        $stmt = dbQuery(
            "SELECT `redirectID` FROM `tblQRRedirects` WHERE `syncState` = 'pending' AND `endedAt` IS NULL AND " . linkKindSql('automatic')
            . ' AND `updatedAt` <= DATE_SUB(NOW(), INTERVAL ? MINUTE)' . $own['sql'] . ' ORDER BY `redirectID` LIMIT 200',
            'i' . $own['types'],
            array_merge([$minutes], $own['params'])
        );
        $unused = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'redirectID');
        $stmt->close();
        foreach ($unused as $linkID) {
            if (webLinkEnd((int) $linkID, 'unused')) {
                $summary['ended']++;
            }
        }

        // 🧹 What our team needed until now, and codes suspended before upgrade 0067.
        webLinkForgetSettledAddress();
        if (recordColumnReady('tblQRRedirects', 'suspendedAddressHash') === true) {
            webLinkFingerprintSuspended();
        }

        // 📌 Two things to do on Go2My.Link: lead away, and (for some) erase.
        //    ⏳ Leading away is tried every 10 minutes until it succeeds: until
        //    then a printed code its owner has stopped may still work. #225 M2:
        //    only after a whole day of clear refusals do the waits grow (upgrade
        //    0068). Erasing
        //    can wait: it is tried after ever longer waits (as long as it has
        //    waited so far, at most a day).
        //    🥇 First the links a person has just stopped, then those of an
        //    erased account, then those never used; each group's untried first.
        $again = '?';
        if (recordColumnReady('tblQRRedirects', 'endRefusedSince') === true) {
            $again = 'COALESCE(LEAST(' . CUERCODE_WEB_LINK_REFUSED_WAIT_MOST . ', GREATEST(' . CUERCODE_WEB_LINK_TIDY_AGAIN_MINUTES . ', TIMESTAMPDIFF(MINUTE, `endRefusedSince`, `endTriedAt`) - ' . CUERCODE_WEB_LINK_REFUSED_AFTER_MINUTES . ')), ?)';
        }
        $toErase = "((`endedReason` IN ('unused', 'account_erased') OR `ownerErasedAt` IS NOT NULL) AND `remoteErasedAt` IS NULL)";
        $stmt    = dbQuery(
            'SELECT ' . dynamicQrRowColumns() . ', `endAppliedAt`, `endTriedAt`, `remoteEraseTriedAt` FROM `tblQRRedirects` WHERE ' . linkKindSql('automatic')
            . " AND `endedAt` IS NOT NULL AND `syncState` <> 'failed' AND ("
            . '(`endAppliedAt` IS NULL AND (`endTriedAt` IS NULL OR `endTriedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $again . ' MINUTE))) OR '
            . '(`endAppliedAt` IS NOT NULL AND ' . $toErase . ' AND (`remoteEraseTriedAt` IS NULL OR `remoteEraseTriedAt` < '
            . 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL LEAST(1440, GREATEST(?, TIMESTAMPDIFF(MINUTE, `endAppliedAt`, `remoteEraseTriedAt`))) MINUTE))))'
            . $own['sql'] . " ORDER BY `endAppliedAt` IS NOT NULL, CASE `endedReason` WHEN 'unused' THEN 2 WHEN 'account_erased' THEN 1 ELSE 0 END, "
            . 'IF(`endAppliedAt` IS NULL, `endTriedAt`, `remoteEraseTriedAt`) IS NOT NULL, IF(`endAppliedAt` IS NULL, COALESCE(`endTriedAt`, `endedAt`), COALESCE(`remoteEraseTriedAt`, `endAppliedAt`)), `redirectID` LIMIT ' . CUERCODE_WEB_LINK_TIDY_MOST,
            'ii' . $own['types'],
            array_merge([CUERCODE_WEB_LINK_TIDY_AGAIN_MINUTES, CUERCODE_WEB_LINK_TIDY_AGAIN_MINUTES], $own['params'])
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Ended short links could not be read', get_class($e));
        }
        return $summary;
    }
    if ($rows === []) {
        return $summary;
    }

    $go2Options = dynamicQrGo2Options($options);
    if (go2mylinkSettingsFromOptions($go2Options)['problem'] !== '') {
        $summary['waiting'] = count($rows);
        return $summary;
    }
    $seconds = CUERCODE_WEB_LINK_TIDY_SECONDS;
    if (isset($options['tidySeconds']) && is_int($options['tidySeconds'])) {
        $seconds = $options['tidySeconds'];
    }
    $until = microtime(true) + $seconds;
    foreach ($rows as $place => $row) {
        // ⏱️ The rest wait for the next run: the time is up, or Go2My.Link has
        //    just failed several times in a row.
        if (($place > 0 && microtime(true) >= $until) || go2mylinkIsFailing($go2Options)) {
            $summary['waiting'] += count($rows) - $place;
            break;
        }
        $problem = 'crashed';
        webLinkQuietly('An ended short link could not be settled', static function () use ($row, $go2Options, &$problem, &$summary): void {
            if ($row['endAppliedAt'] === null) {
                $problem = webLinkApplyEnd($row, $go2Options);
                if ($problem === '') {
                    $summary['applied']++;
                }
                return;
            }
            $problem = webLinkEraseRemote($row, $go2Options);
            if ($problem === '') {
                $summary['erased']++;
            }
        });
        if ($problem === 'paced') {
            // 🕒 CueRCode's own calls for this minute are used up: nobody was
            //    asked, so this was no try and it does not wait 10 minutes.
            webLinkQuietly('The last try of an ended short link could not be put back', static function () use ($row): void {
                $stmt = dbQuery(
                    'UPDATE `tblQRRedirects` /* an automatic link */ SET `endTriedAt` = ?, `remoteEraseTriedAt` = ?, `updatedAt` = `updatedAt` WHERE `redirectID` = ?',
                    'ssi',
                    [$row['endTriedAt'], $row['remoteEraseTriedAt'], (int) $row['redirectID']]
                );
                $stmt->close();
            });
        }
        if ($problem === 'paced' || $problem === 'rate_limited') {
            $summary['waiting'] += count($rows) - $place;
            break;
        }
        if ($problem !== '') {
            $summary['waiting']++;
        }
    }

    return $summary;
}

/**
 * 📝 #225 M2: note whether Go2My.Link is clearly refusing to switch an ended
 *    link off, and since when. Nothing before upgrade 0068.
 *
 * @param int    $linkID
 * @param string $reason Why the try failed
 * @return void
 */
function webLinkNoteEndRefusal(int $linkID, string $reason): void
{
    if (in_array($reason, CUERCODE_WEB_LINK_NOT_ASKED_REASONS, true) || recordColumnReady('tblQRRedirects', 'endRefusedSince') !== true) {
        return;
    }
    $since = 'COALESCE(`endRefusedSince`, UTC_TIMESTAMP())';
    if (in_array($reason, CUERCODE_WEB_LINK_OUTAGE_REASONS, true)) {
        $since = 'NULL';
    }
    $stmt = dbQuery('UPDATE `tblQRRedirects` /* an automatic link */ SET `endRefusedSince` = ' . $since . ', `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'i', [$linkID]);
    $stmt->close();
}

/**
 * 🌐 Point an ended link at our "not in use" page on Go2My.Link. It counts as
 *    done only when Go2My.Link's answer, or a look-up, shows that page (#225 L2).
 *
 * @param array<string, mixed> $row
 * @param array                $go2Options
 * @return string '' when that is settled (or there is no such link), otherwise the reason word
 */
function webLinkApplyEnd(array $row, #[\SensitiveParameter] array $go2Options): string
{
    $linkID = (int) $row['redirectID'];
    $stmt   = dbQuery('UPDATE `tblQRRedirects` /* an automatic link */ SET `endTriedAt` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'i', [$linkID]);
    $stmt->close();
    if (!isset($go2Options['paceKind']) && in_array($row['endedReason'], CUERCODE_WEB_LINK_STOPPED_BY_PERSON, true)) {
        // 🛑 #225 M2: a few calls are kept for links that a person has stopped.
        $go2Options['paceKind'] = 'stop';
    }

    $error = '';
    $gone  = false;
    if ((string) $row['syncState'] !== 'active') {
        // 🔎 Never confirmed: only a link that carries our QR id is touched.
        $found = go2mylinkLookupLink((string) $row['shortCode'], $go2Options);
        if ($found['ok'] !== true) {
            $error = (string) $found['reason'];
            $gone  = ($error === 'not_found');
        } elseif (strcasecmp((string) $found['data']['qrUuid'], (string) $row['redirectUUID']) !== 0) {
            $error = 'link_not_proven';
            // 🙅 It carries somebody else's id, so ours was never made.
            $gone  = ((string) $found['data']['qrUuid'] !== '');
        }
    }
    if ($error === '') {
        $page = dynamicQrUnavailablePageUrl((string) getConfig('site_url', ''), (string) $row['shortCode']);
        if ($page === '') {
            return 'no_site_url';
        }
        $changed = go2mylinkUpdateDestination((string) $row['shortCode'], $page, $go2Options);
        if ($changed['ok'] !== true) {
            $error = (string) $changed['reason'];
            $gone  = ($error === 'not_found');
        } elseif ((string) $changed['data']['destinationUrl'] !== go2mylinkEncodeDestination($page)) {
            // 👀 #225 L2: it answered "done" but shows another address: look again.
            $seen = go2mylinkLookupLink((string) $row['shortCode'], $go2Options);
            if ($seen['ok'] !== true) {
                $error = (string) $seen['reason'];
                $gone  = ($error === 'not_found');
            } elseif ((string) $seen['data']['destinationUrl'] !== go2mylinkEncodeDestination($page)) {
                $error = 'not_confirmed';
            }
        }
    }

    if ($error !== '' && !$gone) {
        dynamicQrNoteSyncError($linkID, $error);
        webLinkNoteEndRefusal($linkID, $error);
        return $error;
    }
    $erased = '';
    if ($gone) {
        // 🧹 Go2My.Link has nothing of ours, so nothing is left to erase.
        $erased = ', `remoteErasedAt` = UTC_TIMESTAMP()';
    }
    if (recordColumnReady('tblQRRedirects', 'endRefusedSince') === true) {
        $erased .= ', `endRefusedSince` = NULL';
    }
    // 🔁 #225 L1: an admin who lifted a suspension at this moment may have sent
    //    the old address after us, and has then emptied endTriedAt: not done.
    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` /* an automatic link */ SET `endAppliedAt` = UTC_TIMESTAMP(), '
        // 🚫 A suspension that was waiting to be sent asks for the same page.
        . '`suspensionAppliedAt` = IF(`suspendedAt` IS NULL, `suspensionAppliedAt`, COALESCE(`suspensionAppliedAt`, UTC_TIMESTAMP()))' . $erased . ', `lastSyncError` = NULL, `updatedAt` = NOW() WHERE `redirectID` = ? AND `endAppliedAt` IS NULL AND `endTriedAt` IS NOT NULL',
        'i',
        [$linkID]
    );
    $stmt->close();

    return '';
}

/**
 * 🧹 Have Go2My.Link erase an ended link with its scan history.
 *
 * @param array<string, mixed> $row
 * @param array                $go2Options
 * @return string '' when it is done, otherwise the reason word
 */
function webLinkEraseRemote(array $row, #[\SensitiveParameter] array $go2Options): string
{
    $linkID = (int) $row['redirectID'];
    $stmt   = dbQuery('UPDATE `tblQRRedirects` /* an automatic link */ SET `remoteEraseTriedAt` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` WHERE `redirectID` = ?', 'i', [$linkID]);
    $stmt->close();

    $erased = go2mylinkEraseLink((string) $row['shortCode'], (string) $row['redirectUUID'], $go2Options);
    if ($erased['ok'] !== true) {
        dynamicQrNoteSyncError($linkID, (string) $erased['reason']);
        return (string) $erased['reason'];
    }
    $stmt = dbQuery('UPDATE `tblQRRedirects` /* an automatic link */ SET `remoteErasedAt` = UTC_TIMESTAMP(), `lastSyncError` = NULL, `updatedAt` = NOW() WHERE `redirectID` = ?', 'i', [$linkID]);
    $stmt->close();

    return '';
}

/**
 * 🧾 What the every-minute job prints ('' = nothing happened).
 *
 * @param array{ended: int, applied: int, erased: int, waiting: int} $summary
 * @return string
 */
function webLinkTidyLine(array $summary): string
{
    if (array_sum($summary) === 0) {
        return '';
    }

    return 'Web links: ' . $summary['ended'] . ' never used, ' . $summary['applied'] . ' switched off on Go2My.Link, '
        . $summary['erased'] . ' erased there, ' . $summary['waiting'] . ' waiting for another try.';
}

// ==============================================================================
// 🔎 The link of a stored code
// ==============================================================================

/**
 * 🔗 Note on a stored code which link it holds, and bring the link into use.
 *    Called by saveQRCodeRecord() inside the transaction that makes the code,
 *    so there is never a stored code whose link counts as unused; throws when
 *    it cannot.
 *
 * @param int $qrID
 * @param int $linkID
 * @return void
 */
function webLinkAttachToCode(int $qrID, int $linkID): void
{
    $stmt    = dbQuery('UPDATE `tblQRCodes` SET `webLinkID` = ? WHERE `qrID` = ?', 'ii', [$linkID, $qrID]);
    $changed = (int) $stmt->affected_rows;
    $stmt->close();
    $row = fetchRedirectRowById($linkID);
    if ($changed !== 1 || $row === null || !webLinkHandOver(['row' => $row])) {
        throw new \RuntimeException('The code could not be given its short link.');
    }
}

/**
 * 🔎 The automatic link a stored code holds, or null (none, or not readable).
 *
 * @param int $qrID
 * @return array<string, mixed>|null From fetchRedirectRowById()
 */
function webLinkOfCode(int $qrID): ?array
{
    if (!linkAddressReady()) {
        return null;
    }
    try {
        $stmt = dbQuery('SELECT `webLinkID` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$qrID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row) || $row['webLinkID'] === null) {
        return null;
    }

    return fetchRedirectRowById((int) $row['webLinkID']);
}

/**
 * 🧾 "short_link" for an answer about a stored code to the person whose code it
 *    is. Null for a code without a link: nothing records why it has none.
 *
 * @param int $qrID
 * @return array<string, mixed>|null
 */
function webLinkAnswerForCode(int $qrID): ?array
{
    $row = webLinkOfCode($qrID);
    if ($row === null) {
        return null;
    }

    // 🛑 #225 L5: an ended link leads nowhere. Its address may still be held for
    //    our team; then it is only in "Download my data".
    $destination = '';
    if ($row['endedAt'] === null) {
        $destination = (string) $row['destinationURL'];
    }
    $answer          = webLinkAnswer(dynamicQrShortLinkBaseOf($row) . '/' . (string) $row['shortCode'], '', $destination);
    $answer['works'] = ($row['endedAt'] === null && $row['suspendedAt'] === null && (int) $row['isActive'] === 1);

    return $answer;
}

/**
 * 💾 A code made without an account was saved to one: its short link then
 *    belongs to that account as well. Called inside the transaction that saves
 *    the code; throws when it cannot.
 *
 * @param int $qrID
 * @param int $userID
 * @return void
 */
function webLinkClaimForSaver(int $qrID, int $userID): void
{
    if (!linkAddressReady()) {
        return;
    }
    $stmt = dbQuery(
        'UPDATE `tblQRRedirects` AS `r` INNER JOIN `tblQRCodes` AS `q` ON `q`.`webLinkID` = `r`.`redirectID` SET `r`.`ownerUserID` = ?, `r`.`updatedAt` = NOW() '
        . 'WHERE `q`.`qrID` = ? AND `q`.`userID` = ? AND `r`.`ownerUserID` IS NULL AND `r`.`endedAt` IS NULL AND ' . linkKindSql('automatic', 'r'),
        'iii',
        [$userID, $qrID, $userID]
    );
    $claimed = (int) $stmt->affected_rows;
    $stmt->close();
    if ($claimed === 1) {
        $stmt = dbQuery(
            'UPDATE `tblLinkAddresses` AS `a` INNER JOIN `tblQRCodes` AS `q` ON `q`.`webLinkID` = `a`.`redirectID` SET `a`.`userID` = ? WHERE `q`.`qrID` = ? AND `a`.`userID` IS NULL',
            'ii',
            [$userID, $qrID]
        );
        $stmt->close();
    }
}
