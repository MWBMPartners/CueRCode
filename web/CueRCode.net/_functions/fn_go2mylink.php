<?php
/**
 * ==============================================================================
 * 🔗 CueRCode - The connection to Go2My.Link (dynamic QR, WP4b, #165)
 * ==============================================================================
 *
 * Path: _functions/fn_go2mylink.php
 *
 * WHAT THIS IS (plain English):
 *   A dynamic QR code prints a short address such as https://QRmy.Link/Ab3dE9x.
 *   Go2My.Link, the owner's sister link service, answers that address and
 *   sends the person on to the code's destination (decision 0027, plan
 *   .claude/plans/first-launch-plan.md section 0). This file is the ONLY
 *   place CueRCode talks to Go2My.Link's API. It can:
 *     - make a new link for a dynamic code (go2mylinkCreateLink(), and the
 *       safe version go2mylinkCreateLinkSafely());
 *     - change where a link goes (go2mylinkUpdateDestination());
 *     - look a link up (go2mylinkLookupLink()) and read its total number of
 *       scans (go2mylinkScanTotal(), decision 0033: totals only);
 *     - check the connection without changing anything
 *       (go2mylinkTestConnection(), the admin "Test connection" button).
 *   Its callers are the create, change and tidy flows of WP4c (#166,
 *   fn_api_redirects.php) and the admin "Test connection" button; the
 *   feature is off by default (dynamic_qr_enabled).
 *
 * WHAT GO2MY.LINK EXPECTS (read from its code, not only its documents, on
 * 2026-11-28: branch feat/2026-09-21-linkspage-and-sweep, files
 * web/Go2My.Link/public_html/api/v1/index.php, handlers/urls.php,
 * web/_functions/api_response.php, api_auth.php, shorturl_create.php):
 *   - the key in "Authorization: Bearer g2ml_<8>_<43>";
 *   - "Accept: application/json" (it answers XML to some other Accept values);
 *   - replies {"status":"success","data":...} or
 *     {"status":"error","error":{"code","message","field"}};
 *   - POST /urls with qr_external_id + qr_external_uuid needs the scope
 *     qr:link and its setting cuercode.integration_enabled (403 otherwise);
 *     answers 201 {short_code, short_url, qr_code_external_uuid};
 *     409 field qr_external_uuid = this QR is already linked; 409 field
 *     custom_code = the code is taken; 403 also when its link limit is reached;
 *   - custom_code is honoured only when its setting
 *     cuercode.allow_external_shortcode is on; otherwise it is SILENTLY
 *     ignored and Go2My.Link picks the code (so the reply's code is the one
 *     that counts, and codeKept says whether ours was kept);
 *   - GET /urls/{code} answers the link with click_count (every redirect
 *     adds one, whether or not ?src=qr is on the address); PUT /urls/{code}
 *     changes destination_url, title or tags only (it cannot switch a link
 *     back on);
 *   - 429 with Retry-After (seconds) when the key's limit is reached.
 *
 * SAFE RETRY (lead choice L1): CueRCode chooses each short code itself and
 * stores it BEFORE asking, so a create whose answer was lost (time limit,
 * dropped connection, a 500) can be looked up by that code before it is ever
 * tried again. Go2My.Link's 409 does not say which code an already-linked QR
 * id has, and its look-up does not return the QR id, so without our own code
 * a lost answer could never be found.
 *
 * A LINK COUNTS ONLY ON A CONFIRMED SHORT DOMAIN (review H1, 2026-11-28):
 * Go2My.Link may make a link on another short domain (its fallback g2my.link
 * when the organisation's own domain is not verified), and then the printed
 * QRmy.Link/<code> would not work. Only a reply that carries the short
 * address can show the domain: the create reply does; Go2My.Link's look-up
 * (GET /urls/{code}) does NOT today (asked for on Go2My.Link issue #276). So
 * a link found by a look-up is never "working" until the look-up gives its
 * short address. Until then it is "domain_unconfirmed": the link exists on
 * Go2My.Link (remoteExists), it is never printed, never tried again, and an
 * admin must look. go2mylinkSyncStateFor() turns every result into the one
 * tblQRRedirects.syncState word to store.
 *
 * SAFETY RULES KEPT HERE:
 *   - The API key goes only in the Authorization header. It is never logged,
 *     never put in a message, an address or a body, and never returned.
 *   - Certificates are checked, redirects are never followed and only https
 *     is spoken (oauthApplyCurlSafety(), shared with the sign-in and human
 *     check code). Compressed replies are never asked for (#150).
 *   - Short time limits (2 to 15 seconds, 5 by default; an admin setting).
 *   - A reply is never read past 64 KB.
 *   - Every Go2My.Link answer becomes one of a fixed list of plain CueRCode
 *     reasons (go2mylinkReasonFacts()). Go2My.Link's own wording is never
 *     shown to a member and never logged.
 *
 * House rules: full multi-line PHP (no ??, ternaries, arrow functions or
 * match), #[\SensitiveParameter] on everything that can hold the key. Loading
 * this file defines constants and functions only (the tests rely on that).
 *
 * @package     CueRCode
 * @subpackage  DynamicQR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4b, #165; part of #27)
 * @see         .claude/plans/first-launch-plan.md - sections 0.1, 0.6, WP4b, lead choices L1-L5
 * @see         docs/decisions/0030 (alpha uses alpha.QRmy.Link), 0033 (scan totals only)
 * @see         _functions/fn_oauth.php - oauthApplyCurlSafety()
 * @see         tests/test_go2mylink.php - the tests, with a stand-in HTTPS server
 * @see         https://curl.se/libcurl/c/libcurl-errors.html
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $go2mylinkScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $go2mylinkScriptFilename = '';
}
if (basename($go2mylinkScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($go2mylinkScriptFilename);

// ==============================================================================
// 📦 What this file builds on (each is pure on loading)
// ==============================================================================

// 🔒 oauthApplyCurlSafety(): certificates checked, no redirects, https only.
if (!function_exists('oauthApplyCurlSafety')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_oauth.php';
}

// 🔑 humanCheckReadKey() and friends: read a stored secret and tell "never
//    entered" apart from "entered but cannot be decrypted" (review M2 of #163).
if (!function_exists('humanCheckReadKey')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_human_check.php';
}

// 🏷️ #210 P1: siteCopyCurrent() - which copy of the site this is.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var string Go2My.Link's production API address (decision 0030: alpha sets its own). */
if (!defined('CUERCODE_GO2MYLINK_DEFAULT_API_URL')) {
    define('CUERCODE_GO2MYLINK_DEFAULT_API_URL', 'https://go2my.link/api/v1');
}

/** @var string The short-link address printed in codes when none is set (dynamic_redirect_base_url). */
if (!defined('CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE')) {
    define('CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE', 'https://QRmy.Link');
}

/** @var string The live short-link host. Decision 0030: an alpha or beta copy never prints on it (review L11). */
if (!defined('CUERCODE_GO2MYLINK_LIVE_SHORT_HOST')) {
    define('CUERCODE_GO2MYLINK_LIVE_SHORT_HOST', 'qrmy.link');
}

/** @var int Seconds to wait for Go2My.Link by default, and the bounds an admin may set. */
if (!defined('CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT')) {
    define('CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT', 5);
}
if (!defined('CUERCODE_GO2MYLINK_MIN_TIMEOUT')) {
    define('CUERCODE_GO2MYLINK_MIN_TIMEOUT', 2);
}
if (!defined('CUERCODE_GO2MYLINK_MAX_TIMEOUT')) {
    define('CUERCODE_GO2MYLINK_MAX_TIMEOUT', 15);
}

/** @var int A reply is never read past this many bytes (the largest real one is well under 2 KB). */
if (!defined('CUERCODE_GO2MYLINK_MAX_REPLY_BYTES')) {
    define('CUERCODE_GO2MYLINK_MAX_REPLY_BYTES', 65536);
}

/** @var int Reply headers are never read past this many bytes. */
if (!defined('CUERCODE_GO2MYLINK_MAX_HEADER_BYTES')) {
    define('CUERCODE_GO2MYLINK_MAX_HEADER_BYTES', 16384);
}

/** @var int Characters in a short code CueRCode chooses (lead choice L1). */
if (!defined('CUERCODE_GO2MYLINK_CODE_LENGTH')) {
    define('CUERCODE_GO2MYLINK_CODE_LENGTH', 7);
}

/** @var string The letters and digits a chosen code is drawn from. */
if (!defined('CUERCODE_GO2MYLINK_CODE_ALPHABET')) {
    define('CUERCODE_GO2MYLINK_CODE_ALPHABET', 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789');
}

/** @var string Go2My.Link's own rule for a chosen code (G2ML_CUSTOM_CODE_PATTERN). */
if (!defined('CUERCODE_GO2MYLINK_CODE_PATTERN')) {
    define('CUERCODE_GO2MYLINK_CODE_PATTERN', '/^[A-Za-z0-9_-]{3,50}$/D');
}

/**
 * @var string The code "Test connection" tries to change: one Go2My.Link
 *             reserves (g2ml_isReservedShortCode()), so no link with it can
 *             ever exist, and its change handler looks the link up (404)
 *             before reading anything it was sent.
 */
if (!defined('CUERCODE_GO2MYLINK_PROBE_CODE')) {
    define('CUERCODE_GO2MYLINK_PROBE_CODE', 'bulk');
}

/** @var string Go2My.Link's change handler's own 404 wording (handlers/urls.php), review L8. */
if (!defined('CUERCODE_GO2MYLINK_NO_SUCH_LINK')) {
    define('CUERCODE_GO2MYLINK_NO_SUCH_LINK', 'No such short URL in this account.');
}

/**
 * @var string Go2My.Link's own "API switched off" wording (its api/v1/index.php
 *             step 6, api.public_enabled, read 2026-11-28). It is sent BEFORE
 *             any request is handled, so ONLY a 503 carrying exactly this, in
 *             Go2My.Link's error envelope, proves nothing was done (third
 *             Codex review). Any other 503 - for example one from a gateway
 *             in front of it, after it may have done the work - is not.
 */
if (!defined('CUERCODE_GO2MYLINK_API_OFF_MESSAGE')) {
    define('CUERCODE_GO2MYLINK_API_OFF_MESSAGE', 'The public API is temporarily unavailable.');
}

/**
 * @var int Pacing (#209 Medium): the most calls CueRCode makes to Go2My.Link
 *          in any 60 seconds, by default, and the bounds a Global Admin may
 *          set ("go2mylink_calls_per_minute"). Go2My.Link allows 60 a minute
 *          per key by default (its api.default_per_minute), so 50 stays safely
 *          under it.
 */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_MINUTE')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_MINUTE', 50);
}
if (!defined('CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE')) {
    define('CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE', 1000);
}

/**
 * @var int Of those, how many in any 60 seconds are kept for members and
 *          admins (web requests), by default ("go2mylink_member_reserve_per_minute"):
 *          the scheduled jobs may only call while fewer than (calls a minute
 *          minus this) were made in the last 60 seconds, so they can never
 *          use up the minute a member is waiting in.
 */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_MEMBER_RESERVE')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_MEMBER_RESERVE', 20);
}

/**
 * @var int #212 H1: of the calls a minute, how many are kept for takedowns
 *          and safety switch-offs ONLY, by default ("go2mylink_priority_reserve_per_minute").
 *          Members, admins and the scheduled jobs may only call while at
 *          least this many calls of the minute are still free, so a takedown
 *          always finds room, however busy the minute is.
 */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_RESERVE')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_RESERVE', 5);
}

/**
 * @var int #225 M2: of the calls a minute, and of the calls in any 24 hours, how
 *          many are kept by default for links that a PERSON has stopped
 *          ("go2mylink_stop_reserve_per_minute", "go2mylink_stop_reserve_per_day"):
 *          until Go2My.Link is told, their printed code may still work. They
 *          come out of the members' and the jobs' part, never out of the
 *          takedowns'.
 */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_RESERVE')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_RESERVE', 2);
}
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_PER_DAY')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_PER_DAY', 50);
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_STOP_RESERVE')) {
    define('CUERCODE_SETTING_GO2MYLINK_STOP_RESERVE', 'go2mylink_stop_reserve_per_minute');
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_STOP_PER_DAY')) {
    define('CUERCODE_SETTING_GO2MYLINK_STOP_PER_DAY', 'go2mylink_stop_reserve_per_day');
}

/** @var string tblSettings keys of the pacing settings (no seeded rows: the defaults apply until saved). */
if (!defined('CUERCODE_SETTING_GO2MYLINK_PER_MINUTE')) {
    define('CUERCODE_SETTING_GO2MYLINK_PER_MINUTE', 'go2mylink_calls_per_minute');
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_MEMBER_RESERVE')) {
    define('CUERCODE_SETTING_GO2MYLINK_MEMBER_RESERVE', 'go2mylink_member_reserve_per_minute');
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE')) {
    define('CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE', 'go2mylink_priority_reserve_per_minute');
}

/**
 * @var int #212 M1: the longest a takedown waits after Go2My.Link said "too
 *          many, wait", in minutes, by default ("go2mylink_takedown_max_wait_minutes").
 *          Go2My.Link's own daily limit answers with a wait of a whole day;
 *          members and the jobs honour it, but a takedown is tried again after
 *          this long - at most "calls kept for takedowns" a minute, and every
 *          new "wait" answer starts this time again - so it never hammers.
 */
if (!defined('CUERCODE_GO2MYLINK_TAKEDOWN_MAX_WAIT_DEFAULT')) {
    define('CUERCODE_GO2MYLINK_TAKEDOWN_MAX_WAIT_DEFAULT', 5);
}

/**
 * @var int #212 M1: the most calls CueRCode makes to Go2My.Link in any 24
 *          hours, everyone together, by default ("go2mylink_calls_per_day"),
 *          and the bounds. Go2My.Link counts each organisation's calls over
 *          the last 24 hours (5,000 by default, its api.default_daily_limit);
 *          staying under it means its day-long "wait" is never reached.
 */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_DAY')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_DAY', 4500);
}
if (!defined('CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY')) {
    define('CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY', 10000000);
}

/** @var int #212 M1: of those, how many in any 24 hours are kept for takedowns only, by default ("go2mylink_priority_reserve_per_day"). */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_PER_DAY')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_PER_DAY', 250);
}

/** @var string tblSettings keys of the #212 M1 numbers (no seeded rows: the defaults apply until saved). */
if (!defined('CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT')) {
    define('CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT', 'go2mylink_takedown_max_wait_minutes');
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_PER_DAY')) {
    define('CUERCODE_SETTING_GO2MYLINK_PER_DAY', 'go2mylink_calls_per_day');
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY')) {
    define('CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY', 'go2mylink_priority_reserve_per_day');
}

/**
 * @var int #212 M1: every Global Admin is emailed when Go2My.Link asks for a
 *          wait at least this many minutes long, or the day's calls for
 *          members and the jobs are used up ("go2mylink_pause_alert_minutes"),
 *          at most once every CUERCODE_GO2MYLINK_PAUSE_ALERT_GAP_SECONDS.
 */
if (!defined('CUERCODE_GO2MYLINK_PAUSE_ALERT_DEFAULT')) {
    define('CUERCODE_GO2MYLINK_PAUSE_ALERT_DEFAULT', 15);
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT')) {
    define('CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT', 'go2mylink_pause_alert_minutes');
}
if (!defined('CUERCODE_GO2MYLINK_PAUSE_ALERT_GAP_SECONDS')) {
    define('CUERCODE_GO2MYLINK_PAUSE_ALERT_GAP_SECONDS', 21600);
}

/**
 * 🚨 #212 round 23 M2: a takedown Go2My.Link has not confirmed this many
 *    minutes after the code was suspended emails every Global Admin
 *    ("takedown_stuck_alert_minutes", 5 to 1440, 60 by default; at most once
 *    every CUERCODE_TAKEDOWN_STUCK_ALERT_GAP_SECONDS), because until it is
 *    confirmed the printed code may still send people to the harmful address.
 */
if (!defined('CUERCODE_TAKEDOWN_STUCK_ALERT_DEFAULT')) {
    define('CUERCODE_TAKEDOWN_STUCK_ALERT_DEFAULT', 60);
}
if (!defined('CUERCODE_SETTING_TAKEDOWN_STUCK_ALERT')) {
    define('CUERCODE_SETTING_TAKEDOWN_STUCK_ALERT', 'takedown_stuck_alert_minutes');
}
if (!defined('CUERCODE_TAKEDOWN_STUCK_ALERT_GAP_SECONDS')) {
    define('CUERCODE_TAKEDOWN_STUCK_ALERT_GAP_SECONDS', 21600);
}

/**
 * ⏸️ Web-link plan: after this many failed calls in a row
 *    ("go2mylink_failures_before_pause", 0 to 20, 3 by default; 0 = never),
 *    no new short link is asked for during this many seconds
 *    ("go2mylink_failure_pause_seconds", 10 to 600, 120 by default), so that
 *    while Go2My.Link is down, people do not each wait for it. Takedowns,
 *    dynamic codes and the scheduled jobs carry on trying. Not above 600
 *    seconds: the calls are remembered for ten minutes.
 */
if (!defined('CUERCODE_SETTING_GO2MYLINK_FAILURES')) {
    define('CUERCODE_SETTING_GO2MYLINK_FAILURES', 'go2mylink_failures_before_pause');
}
if (!defined('CUERCODE_GO2MYLINK_FAILURES_DEFAULT')) {
    define('CUERCODE_GO2MYLINK_FAILURES_DEFAULT', 3);
}
if (!defined('CUERCODE_SETTING_GO2MYLINK_FAILURE_PAUSE')) {
    define('CUERCODE_SETTING_GO2MYLINK_FAILURE_PAUSE', 'go2mylink_failure_pause_seconds');
}
if (!defined('CUERCODE_GO2MYLINK_FAILURE_PAUSE_DEFAULT')) {
    define('CUERCODE_GO2MYLINK_FAILURE_PAUSE_DEFAULT', 120);
}

/** @var array<int, string> The kinds of call the pacing tells apart (#212 H1; 'stop': a link a person has stopped, #225 M2). */
if (!defined('CUERCODE_GO2MYLINK_PACE_KINDS')) {
    define('CUERCODE_GO2MYLINK_PACE_KINDS', ['priority', 'stop', 'member', 'background']);
}

/** @var int Seconds to wait when Go2My.Link answers 429 without a usable Retry-After, and the longest wait honoured (one day). */
if (!defined('CUERCODE_GO2MYLINK_PACE_DEFAULT_PAUSE')) {
    define('CUERCODE_GO2MYLINK_PACE_DEFAULT_PAUSE', 60);
}
if (!defined('CUERCODE_GO2MYLINK_PACE_MAX_PAUSE')) {
    define('CUERCODE_GO2MYLINK_PACE_MAX_PAUSE', 86400);
}

/** @var int Most codes compared with Go2My.Link a day, by default (#209: the Global Admin setting dynamic_compare_per_day; fn_dynamic_qr_monitor.php). */
if (!defined('CUERCODE_MONITOR_COMPARE_CAP')) {
    define('CUERCODE_MONITOR_COMPARE_CAP', 500);
}

/** @var int Most codes compared in one run (each minute), by default (#209: the setting dynamic_compare_per_run). */
if (!defined('CUERCODE_MONITOR_COMPARE_PER_RUN')) {
    define('CUERCODE_MONITOR_COMPARE_PER_RUN', 10);
}

/** @var string tblSettings keys of those two numbers (no seeded rows: the defaults apply until saved). */
if (!defined('CUERCODE_SETTING_COMPARE_PER_DAY')) {
    define('CUERCODE_SETTING_COMPARE_PER_DAY', 'dynamic_compare_per_day');
}
if (!defined('CUERCODE_SETTING_COMPARE_PER_RUN')) {
    define('CUERCODE_SETTING_COMPARE_PER_RUN', 'dynamic_compare_per_run');
}

/** @var string The MySQL lock that makes "count, then note the call" one step across every PHP process. */
if (!defined('CUERCODE_GO2MYLINK_PACE_LOCK')) {
    define('CUERCODE_GO2MYLINK_PACE_LOCK', 'cuercode_go2mylink_pace');
}

/** @var string Shown to a member whenever the cause is on our side or Go2My.Link's set-up. */
if (!defined('CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE')) {
    define('CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE', 'Dynamic codes are not available just now. Please try again later.');
}

/** @var string Shown to a member when Go2My.Link cannot be reached. */
if (!defined('CUERCODE_GO2MYLINK_MEMBER_UNREACHABLE')) {
    define('CUERCODE_GO2MYLINK_MEMBER_UNREACHABLE', 'The link service could not be reached just now. Please try again in a few minutes.');
}

// ==============================================================================
// 🎲 PURE: short codes (lead choice L1)
// ==============================================================================

/**
 * 🚫 The codes Go2My.Link refuses because they would hide one of its own
 *    pages. A COPY of g2ml_isReservedShortCode() in Go2My.Link's
 *    shorturl_create.php (read 2026-11-28); keep it in step when that list
 *    grows. Lower case; compared without regard to capitals. PURE.
 *
 * @return array<int, string>
 */
function go2mylinkReservedCodes(): array
{
    return [
        'robots', 'robots.txt', 'favicon', 'favicon.ico', 'index', 'sitemap', 'sitemap.xml',
        'validating', 'expired', '404', 'api', 'admin', 'install', 'vendor', 'www', 'bulk',
    ];
}

/**
 * ✅ Would Go2My.Link accept this as a chosen code? Its pattern
 *    ^[A-Za-z0-9_-]{3,50}$ and not a reserved word. PURE.
 *
 * @param string $code
 * @return bool
 */
function go2mylinkCodeIsAllowed(string $code): bool
{
    if (preg_match(CUERCODE_GO2MYLINK_CODE_PATTERN, $code) !== 1) {
        return false;
    }

    return !in_array(strtolower($code), go2mylinkReservedCodes(), true);
}

/**
 * 🎲 Choose a new short code: 7 letters and digits, drawn again if it spells a
 *    reserved word (for example "install" or "sitemap").
 *
 * Go2My.Link compares codes without regard to capitals (its column uses a
 * case-insensitive collation), so "Ab3dE9x" and "AB3DE9X" are the same code
 * there; the 36 ^ 7 (about 78 thousand million) different codes that leaves
 * are plenty, and a clash is answered "code taken" and a new code is drawn.
 *
 * @param callable|null $randomIndex Stand-in for tests: function (int $max): int, 0 to $max; null = random_int()
 * @return string
 * @throws \RuntimeException When no allowed code came out of 20 draws (only possible with a broken random source)
 */
function go2mylinkGenerateShortCode(?callable $randomIndex = null): string
{
    $alphabet = CUERCODE_GO2MYLINK_CODE_ALPHABET;
    $highest  = strlen($alphabet) - 1;

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = '';
        for ($position = 0; $position < CUERCODE_GO2MYLINK_CODE_LENGTH; $position++) {
            if ($randomIndex === null) {
                $index = random_int(0, $highest);
            } else {
                $index = (int) $randomIndex($highest);
            }
            if ($index < 0 || $index > $highest) {
                $index = 0;
            }
            $code .= $alphabet[$index];
        }
        if (go2mylinkCodeIsAllowed($code)) {
            return $code;
        }
    }

    throw new \RuntimeException('No usable short code could be drawn.');
}

// ==============================================================================
// ⚙️ Settings
// ==============================================================================

/**
 * 🌐 The API address in its one usable form, or '' when it cannot be used.
 *    https only; a name (and port); no user name or password; no "?" or "#"
 *    part; one trailing slash removed. PURE.
 *
 *    (The admin screen is stricter - a public website name, port 443 only.
 *    This is the last check before a call, and the tests point it at
 *    127.0.0.1 on another port.)
 *
 * @param string $text
 * @return string
 */
function go2mylinkNormaliseApiBaseUrl(string $text): string
{
    $text = trim($text);

    if ($text === '' || preg_match('/[\s\\\\]/', $text) === 1 || stripos($text, 'https://') !== 0) {
        return '';
    }

    $parts = parse_url($text);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || strtolower($parts['scheme']) !== 'https' || $parts['host'] === '') {
        return '';
    }
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return '';
    }
    if (str_contains($text, '?') || str_contains($text, '#') || str_contains($text, '@')) {
        return '';
    }

    return rtrim($text, '/');
}

/**
 * 🏷️ The lower-case host name of an address, or '' when it has none. One
 *    trailing dot is removed (round-seven review, Low 1, #182): "qrmy.link."
 *    is the same website as "qrmy.link" to every browser, so it must compare
 *    equal (for example in decision 0030's "never the live short domain on
 *    alpha" check). PURE.
 *
 * @param string $url
 * @return string
 */
function go2mylinkHostOf(string $url): string
{
    $host = parse_url(trim($url), PHP_URL_HOST);

    if (!is_string($host)) {
        return '';
    }

    $host = strtolower($host);
    if (str_ends_with($host, '.')) {
        $host = substr($host, 0, -1);
    }

    return $host;
}

/**
 * 🔤 A destination in the form Go2My.Link stores it (round-six review, Low 3,
 *    #181). Go2My.Link's g2ml_sanitiseURL() (web/_functions/security.php and
 *    url_ascii.php g2ml_urlToAscii(), read 2026-11-28) turns every run of
 *    non-English bytes after the host into %XX codes (capital hex) and every
 *    space into %20, then applies FILTER_SANITIZE_URL. CueRCode does the same
 *    BEFORE it stores or sends a destination, so the two sides hold the same
 *    text and a look-up or a confirmed change can be compared exactly.
 *    Doing it twice changes nothing. PURE.
 *
 * 🔒 Round-seven review, Medium 1 (#182): ONLY the part after the website
 *    name is touched. The scheme and the website name (with any user name or
 *    port) are passed on exactly as they came: FILTER_SANITIZE_URL deletes
 *    every non-English letter and every space, so running it over the name
 *    turned "bücher.de" into "bcher.de" - somebody else's website. A
 *    non-English website name is left for validateRedirectDestination(),
 *    which turns it into its xn-- form (idn_to_ascii()) or refuses it, and a
 *    space in the name is refused there too. Nothing is ever deleted: if the
 *    filter would still remove anything after the encoding (only a control
 *    character can be removed then), the text is handed back UNCHANGED, so
 *    the validator refuses it rather than a "repaired" address being used.
 *
 * @param string $url A destination as typed, or one that passed validateRedirectDestination()
 * @return string
 */
function go2mylinkEncodeDestination(string $url): string
{
    $url = trim($url);

    $parts = [];
    if (preg_match('~^([A-Za-z][A-Za-z0-9+.\-]*://)([^/?#\\\\]*)(.*)$~s', $url, $parts) !== 1) {
        return $url;
    }

    // 🔤 After the website name only: non-English bytes become %XX codes
    //    (capital hex) and spaces %20, as Go2My.Link stores them.
    $rest = preg_replace_callback(
        '/[\x80-\xFF]+/',
        static function (array $match): string {
            return '%' . rtrim(chunk_split(strtoupper(bin2hex($match[0])), 2, '%'), '%');
        },
        $parts[3]
    );
    if (!is_string($rest)) {
        return $url;
    }
    $rest = str_replace(' ', '%20', $rest);

    // 🧹 Go2My.Link's last step, on the same part only. Anything it would
    //    still remove means the text is not a usable address: hand it back
    //    as it came (never silently shortened).
    $sanitisedRest = filter_var($rest, FILTER_SANITIZE_URL);
    if (!is_string($sanitisedRest) || $sanitisedRest !== $rest) {
        return $url;
    }

    return $parts[1] . $parts[2] . $rest;
}

// 🏷️ #210 P1: the old guesses at which copy of the site this is
//    (go2mylinkSiteCopyMarker() and go2mylinkTestCopyName(): a cron-line
//    variable, "public_html_dev_alpha" in the web folder, or an "alpha." site
//    address) are replaced by siteCopyCurrent() in fn_site_copy.php, which
//    reads the copy's own folder name or marker file and never the request.

/**
 * ⚙️ Read the Go2My.Link settings (Global Admin settings, /admin/settings/).
 *
 *   go2mylink_api_base_url    - the API address (production by default; an
 *                               alpha database sets its own, decision 0030)
 *   go2mylink_api_key         - the key (stored encrypted)
 *   go2mylink_timeout_seconds - 2 to 15, anything else means 5
 *   dynamic_redirect_base_url - the short-link address printed in codes
 *                               (https://QRmy.Link; alpha: https://alpha.QRmy.Link)
 *
 * A test copy (alpha, beta or rc, siteCopyIsTest()) whose short-link address
 * is the live QRmy.Link is refused with 'test_copy_live_domain', so nothing
 * is sent (review L11, decision 0030). A copy that cannot tell which copy it
 * is (#210 P1) is refused with 'copy_unknown': it sends nothing at all.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests); null = the site's
 * @param callable|null $storedState  Stand-in for configStoredValueState() (tests); null = the site's
 * @param string|null   $siteCopy     Which copy this is (tests); null = siteCopyCurrent()
 * @return array{apiBaseUrl: string, apiKey: string, keyUnreadable: bool, timeout: int, shortLinkBase: string, problem: string}
 *         problem: '' (ready), 'not_configured', 'key_unreadable', 'copy_unknown' or 'test_copy_live_domain'
 */
function go2mylinkReadSettings(?callable $configGetter = null, ?callable $storedState = null, ?string $siteCopy = null): array
{
    if ($siteCopy === null) {
        $siteCopy = siteCopyCurrent();
    }
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }
    if ($storedState === null) {
        $storedState = 'humanCheckSiteStoredState';
    }

    $apiBaseUrl = go2mylinkNormaliseApiBaseUrl(humanCheckText($configGetter('go2mylink_api_base_url', CUERCODE_GO2MYLINK_DEFAULT_API_URL)));
    $key        = humanCheckReadKey($configGetter, $storedState, 'go2mylink_api_key');

    // ⏱️ A whole number of seconds within the bounds, otherwise the default.
    $timeout    = CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT;
    $timeoutRaw = trim(humanCheckText($configGetter('go2mylink_timeout_seconds', (string) CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT)));
    if (preg_match('/^[0-9]{1,3}$/D', $timeoutRaw) === 1) {
        $timeoutNumber = (int) $timeoutRaw;
        if ($timeoutNumber >= CUERCODE_GO2MYLINK_MIN_TIMEOUT && $timeoutNumber <= CUERCODE_GO2MYLINK_MAX_TIMEOUT) {
            $timeout = $timeoutNumber;
        }
    }

    $shortLinkBase = rtrim(trim(humanCheckText($configGetter('dynamic_redirect_base_url', CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE))), '/');

    $problem = '';
    if (!siteCopyIsKnown($siteCopy)) {
        // 🏷️ #210 P1: a copy that cannot tell which copy it is sends nothing.
        //    Checked FIRST (decision 0085): such a copy has none of its own
        //    address or key, and the admin should be told the real reason,
        //    not "not set up".
        $problem = 'copy_unknown';
    } elseif ($key['unreadable']) {
        $problem = 'key_unreadable';
    } elseif ($key['value'] === '' || $apiBaseUrl === '' || go2mylinkHostOf($shortLinkBase) === '') {
        $problem = 'not_configured';
    } elseif (
        go2mylinkHostOf($shortLinkBase) === CUERCODE_GO2MYLINK_LIVE_SHORT_HOST
        && siteCopyIsTest($siteCopy)
    ) {
        // 🧪 Decision 0030: test codes are never printed on the live address.
        $problem = 'test_copy_live_domain';
    }

    return [
        'apiBaseUrl'    => $apiBaseUrl,
        'apiKey'        => $key['value'],
        'keyUnreadable' => $key['unreadable'],
        'timeout'       => $timeout,
        'shortLinkBase' => $shortLinkBase,
        'problem'       => $problem,
    ];
}

/**
 * ⚙️ The settings a call uses: the ones a test handed in, or the site's own.
 *
 * @param array<string, mixed> $options
 * @return array{apiBaseUrl: string, apiKey: string, keyUnreadable: bool, timeout: int, shortLinkBase: string, problem: string}
 */
function go2mylinkSettingsFromOptions(#[\SensitiveParameter] array $options): array
{
    if (isset($options['settings']) && is_array($options['settings'])) {
        $settings = array_merge(
            ['apiBaseUrl' => '', 'apiKey' => '', 'keyUnreadable' => false, 'timeout' => CUERCODE_GO2MYLINK_DEFAULT_TIMEOUT, 'shortLinkBase' => '', 'problem' => 'not_configured'],
            $options['settings']
        );
    } else {
        $settings = go2mylinkReadSettings();
    }

    // 🛡️ The key goes into a header: only visible ASCII characters, at most
    //    128 (Go2My.Link's own limit), so it can never add a header line.
    if ($settings['problem'] === '' && preg_match('/^[\x21-\x7E]{1,128}$/D', (string) $settings['apiKey']) !== 1) {
        $settings['problem'] = 'not_configured';
    }

    return $settings;
}

// ==============================================================================
// 🧾 PURE: what each reason means
// ==============================================================================

/**
 * 🧾 Every reason a call can fail, with the member's words, an admin's words
 *    and the HTTP status CueRCode should answer with. PURE.
 *
 * @param string $reason
 * @return array{message: string, adminMessage: string, httpCode: int}
 */
function go2mylinkReasonFacts(string $reason): array
{
    $facts = [
        'not_configured'     => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'The Go2My.Link connection is not set up: enter the API address and the API key in the "Dynamic QR codes" section of the settings page.', 503],
        'key_unreadable'     => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'The saved Go2My.Link API key cannot be read (the site\'s encryption key may have changed). Enter the key again.', 503],
        'bad_request'        => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'CueRCode could not make a request Go2My.Link would accept. This is a fault in CueRCode; the error log has the details.', 500],
        'auth_failed'        => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link did not accept the API key (it is wrong, has expired or was switched off). Make a new key on the Go2My.Link dashboard and enter it here.', 503],
        'integration_off'    => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link has its CueRCode connection switched off (its setting cuercode.integration_enabled).', 503],
        'missing_permission' => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'The Go2My.Link API key is missing a permission CueRCode needs (qr:link, urls:read and urls:write; and urls:erase, to erase a link that has ended).', 503],
        'link_limit'         => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link\'s link limit for the CueRCode organisation has been reached. Raise the organisation\'s limit on Go2My.Link.', 503],
        'forbidden'          => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link refused the request for a reason CueRCode does not recognise (status 403).', 503],
        // 🆕 #209 M1: refusals Go2My.Link added after the first connection was built.
        'plan_no_api'        => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'The Go2My.Link plan of the CueRCode organisation does not include API access (Go2My.Link #328). Move the organisation to a plan with API access on Go2My.Link.', 503],
        'key_paused'         => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link has paused the API key until the Go2My.Link account that owns it sets a new password or confirms its email address. Do that on Go2My.Link; the key then works again.', 503],
        'too_many_bad_keys'  => ['The link service is busy just now. Please try again in a few minutes.', 'Go2My.Link is refusing this server for a while after too many calls with a wrong or expired API key from its address. Check the key on the settings page.', 429],
        'not_found'          => ['That dynamic code could not be found on the link service.', 'Go2My.Link has no link with this code in the CueRCode organisation.', 404],
        'code_taken'         => ['That did not work just now. Please try again.', 'Go2My.Link already has a link with this short code, so a new code has to be chosen.', 409],
        'already_linked'     => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link already has a link for this QR code, under a short code CueRCode does not know. An admin needs to look at it before it is tried again.', 409],
        'rejected'           => ['The link service could not accept this code just now. Please check the web address, or try again later.', 'Go2My.Link refused the request (status 422). Its 422 means one of several things it does not tell apart: the destination address failed its check, the code is one it reserves, it could not make a code, or its own database refused the row.', 422],
        // 🆕 Web-link plan: the address is itself a short link of Go2My.Link's.
        'own_domain'       => ['That address is already a short link, so it cannot be shortened again. Please use the address it leads to.', 'Go2My.Link refused the address because it is on one of its own short domains, or a customer\'s.', 422],
        // 🆕 Web-link plan: erasing a link its staff have blocked.
        'erase_refused'    => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link would not erase this link just now, usually because its staff have blocked it. It is asked again later.', 409],
        'rate_limited'       => ['The link service is busy just now. Please try again in a few minutes.', 'Go2My.Link\'s request limit for this API key has been reached.', 429],
        // ⏳ #209 Medium: CueRCode held the call back itself; nothing was sent.
        'paced'              => ['The link service is busy just now. Please try again in a few minutes.', 'CueRCode held this call back, so nothing was sent: the calls to Go2My.Link allowed a minute ("Most calls to Go2My.Link a minute" on the settings page) were used up, or Go2My.Link had asked CueRCode to wait.', 429],
        'unavailable'        => [CUERCODE_GO2MYLINK_MEMBER_UNREACHABLE, 'Go2My.Link answered that it is not working just now.', 503],
        'unreachable'        => [CUERCODE_GO2MYLINK_MEMBER_UNREACHABLE, 'Go2My.Link could not be reached: its address was not found, or it did not accept the connection. Nothing was sent.', 503],
        'timeout'            => [CUERCODE_GO2MYLINK_MEMBER_UNREACHABLE, 'Go2My.Link did not answer in time, or the connection dropped part-way.', 503],
        'tls_failed'         => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link\'s security certificate could not be checked, so nothing was sent. Check the certificate on the API address.', 503],
        'bad_reply'          => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link gave an answer CueRCode did not expect or could not read (not the usual shape, broken, too large, or a redirect).', 502],
        'test_copy_live_domain' => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'This is a test copy of the site (alpha, beta or release-candidate), but its short-link address is the live https://QRmy.Link. Test codes are never printed there (decision 0030), so nothing was sent to Go2My.Link. Set "Short-link address printed in dynamic codes" to https://alpha.QRmy.Link (or the beta address) on the settings page.', 503],
        // 🏷️ #210 P1: siteCopyCurrent() answered 'unknown'.
        'copy_unknown'       => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Nothing was sent to Go2My.Link because this copy of the site cannot tell which copy it is (live, alpha, beta or rc). Its folder on the server must be named after the copy, or hold a .cuercode-copy file naming it; see docs/INSTALL.md, section 1.', 503],
        'wrong_short_domain' => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link made the link on a different short domain from the one this site prints in codes. The link exists on Go2My.Link, but it is not printed and is not tried again. Make the short-link address on the settings page the CueRCode organisation\'s default short domain on Go2My.Link (and verify that domain there), then deal with this code by hand.', 503],
        'domain_unconfirmed' => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link has a link with this code, but its look-up does not say which short domain the link is on, so CueRCode cannot confirm that the printed address would work. The code is held: it is not printed and is not tried again. Check the link on the Go2My.Link dashboard. (Go2My.Link has been asked to include the short address in its look-up: Go2My.Link issue #276.)', 503],
        'link_not_proven'    => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link has a link with this short code, but its look-up does not say which QR code it belongs to, so CueRCode cannot prove it made that link (it may be another link that happens to use the code). Nothing was claimed or changed on it; the code is held, not printed and not tried again. Check the link on the Go2My.Link dashboard. (Go2My.Link has been asked to include the QR id in its look-up: Go2My.Link issue #276.)', 503],
        'code_mismatch'      => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link answered the look-up of this short code with a link whose code differs in capital letters, so it may be another link that CueRCode did not make. It was not changed, the code is not printed and is not tried again; check both links on the Go2My.Link dashboard.', 409],
        'code_not_kept'      => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link made the link under a short code of its own (its "CueRCode chooses the code" setting is off), and that code already belongs to another dynamic code here, so this one could not be saved as working. The link exists on Go2My.Link; the code is held, not printed and not tried again. Switch the setting on at Go2My.Link and deal with this code by hand.', 409],
        'link_switched_off'  => [CUERCODE_GO2MYLINK_MEMBER_UNAVAILABLE, 'Go2My.Link has a link with this code, but it is switched off there, so it is not printed. CueRCode cannot switch a link back on; look at it on the Go2My.Link dashboard.', 409],
    ];

    if (!isset($facts[$reason])) {
        $reason = 'bad_reply';
    }

    return [
        'message'      => $facts[$reason][0],
        'adminMessage' => $facts[$reason][1],
        'httpCode'     => $facts[$reason][2],
    ];
}

/**
 * ❌ A failed result in the one shape every call returns. PURE.
 *
 * @param string               $reason         One of go2mylinkReasonFacts()'s keys
 * @param bool                 $outcomeUnknown True when Go2My.Link may have done what was asked
 * @param array<string, mixed> $extra          httpStatus, retryAfter, field, data, remoteExists
 *                                             (true = Go2My.Link is KNOWN to hold a link for this code or QR id)
 * @return array{ok: bool, reason: string, message: string, adminMessage: string, httpCode: int, httpStatus: int, retryAfter: int, field: string, outcomeUnknown: bool, remoteExists: bool, data: array}
 */
function go2mylinkFailure(string $reason, bool $outcomeUnknown, array $extra = []): array
{
    $facts = go2mylinkReasonFacts($reason);

    $result = [
        'ok'             => false,
        'reason'         => $reason,
        'message'        => $facts['message'],
        'adminMessage'   => $facts['adminMessage'],
        'httpCode'       => $facts['httpCode'],
        'httpStatus'     => 0,
        'retryAfter'     => 0,
        'field'          => '',
        'outcomeUnknown' => $outcomeUnknown,
        'remoteExists'   => false,
        'data'           => [],
    ];

    foreach (['httpStatus', 'retryAfter'] as $number) {
        if (isset($extra[$number]) && is_int($extra[$number])) {
            $result[$number] = $extra[$number];
        }
    }
    if (isset($extra['field']) && is_string($extra['field']) && preg_match('/^[a-z_]{1,40}$/D', $extra['field']) === 1) {
        $result['field'] = $extra['field'];
    }
    if (isset($extra['data']) && is_array($extra['data'])) {
        $result['data'] = $extra['data'];
    }
    if (isset($extra['remoteExists']) && $extra['remoteExists'] === true) {
        $result['remoteExists'] = true;
    }
    if (($reason === 'rate_limited' || $reason === 'paced') && $result['retryAfter'] > 0) {
        $result['adminMessage'] .= ' It asks for a wait of ' . $result['retryAfter'] . ' seconds.';
    }
    if ($result['httpStatus'] > 0) {
        $result['adminMessage'] .= ' (Go2My.Link status ' . $result['httpStatus'] . '.)';
    }
    if ($outcomeUnknown) {
        $result['adminMessage'] .= ' It is not known whether Go2My.Link carried out the request.';
    }

    return $result;
}

/**
 * ✅ A successful result in the same shape. PURE.
 *
 * @param array<string, mixed> $data
 * @param int                  $httpStatus
 * @return array{ok: bool, reason: string, message: string, adminMessage: string, httpCode: int, httpStatus: int, retryAfter: int, field: string, outcomeUnknown: bool, remoteExists: bool, data: array}
 */
function go2mylinkSuccess(array $data, int $httpStatus): array
{
    return [
        'ok'             => true,
        'reason'         => '',
        'message'        => '',
        'adminMessage'   => '',
        'httpCode'       => 200,
        'httpStatus'     => $httpStatus,
        'retryAfter'     => 0,
        'field'          => '',
        'outcomeUnknown' => false,
        'remoteExists'   => true,
        'data'           => $data,
    ];
}

/**
 * ⏳ Did this call make NOTHING on Go2My.Link, for a reason that may pass if
 *    it is tried later (#209)? CueRCode's own pacing, Go2My.Link's 429, no
 *    connection, a failed certificate check, or a "not working just now"
 *    that Go2My.Link sends before doing anything. A job that was not asked
 *    by a waiting member (the link-check queue) then keeps its code waiting
 *    instead of marking it "not made". PURE.
 *
 * @param array $result A result from any call
 * @return bool
 */
function go2mylinkResultMeansTryLater(array $result): bool
{
    if (!isset($result['ok'], $result['reason']) || $result['ok'] === true) {
        return false;
    }
    if ((isset($result['outcomeUnknown']) && $result['outcomeUnknown'] === true) || (isset($result['remoteExists']) && $result['remoteExists'] === true)) {
        return false;
    }

    return in_array($result['reason'], ['paced', 'rate_limited', 'unreachable', 'tls_failed', 'unavailable'], true);
}

/**
 * 🔄 The tblQRRedirects.syncState word for a create result (review H1, L6).
 *    PURE. WP4c stores this, with the reason word in lastSyncError:
 *
 *   active      - Go2My.Link has the link AND its short domain is confirmed:
 *                 the only state whose code may be printed;
 *   unconfirmed - Go2My.Link holds a link that must NOT be printed (another
 *                 short domain, a domain the look-up could not confirm, a
 *                 link switched off there, or this QR id linked under a code
 *                 CueRCode does not know). Never retried automatically; an
 *                 admin must look;
 *   pending     - not known whether Go2My.Link made it (the tidy step looks
 *                 it up later);
 *   failed      - nothing was made (a new try, perhaps with a new code, may
 *                 follow).
 *
 *   (A fifth word, unlinked, is the column's starting value: Go2My.Link not
 *   asked yet, including every code from before upgrade 0007.)
 *
 * @param array $result A result from go2mylinkCreateLink() or go2mylinkCreateLinkSafely()
 * @return string
 */
function go2mylinkSyncStateFor(array $result): string
{
    if (isset($result['ok']) && $result['ok'] === true) {
        return 'active';
    }
    if (isset($result['remoteExists']) && $result['remoteExists'] === true) {
        return 'unconfirmed';
    }
    if (isset($result['outcomeUnknown']) && $result['outcomeUnknown'] === true) {
        return 'pending';
    }

    return 'failed';
}

// ==============================================================================
// 🌐 The request and the transport
// ==============================================================================

/**
 * 🧱 One request: method, full address, headers and JSON body. PURE.
 *
 * @param array                     $settings From go2mylinkReadSettings()
 * @param string                    $method   GET, POST or PUT
 * @param string                    $route    After /api/v1/, for example "urls/Ab3dE9x"
 * @param array<string, mixed>|null $body     Sent as JSON; null = no body
 * @return array{method: string, url: string, headers: array<int, string>, body: string|null}
 */
function go2mylinkBuildRequest(#[\SensitiveParameter] array $settings, string $method, string $route, ?array $body): array
{
    $headers = [
        'Authorization: Bearer ' . (string) $settings['apiKey'],
        'Accept: application/json',
        'User-Agent: CueRCode-Go2MyLink-client/1.0',
    ];

    $encodedBody = null;
    if ($body !== null) {
        $encodedBody = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[]   = 'Content-Type: application/json';
    }

    return [
        'method'  => $method,
        'url'     => (string) $settings['apiBaseUrl'] . '/' . $route,
        'headers' => $headers,
        'body'    => $encodedBody,
    ];
}

/**
 * 🌐 Send one request with curl and return what came back. TLS checked, no
 *    redirects, https only (oauthApplyCurlSafety()), never unpacks compressed
 *    replies (#150), a time limit, a reply cut off past 64 KB. Nothing sent
 *    is ever logged.
 *
 * @param array  $request From go2mylinkBuildRequest()
 * @param int    $timeout Seconds
 * @param string $caFile  The tests' own authority, used INSTEAD of the system bundle; '' = the system's (the site)
 * @return array{ok: bool, status: int, body: string, retryAfter: int, errno: int, error: string, tooLarge: bool, sent: bool}
 */
function go2mylinkHttpTransport(#[\SensitiveParameter] array $request, int $timeout, string $caFile = ''): array
{
    $failed = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 2, 'error' => '', 'tooLarge' => false, 'sent' => false];

    // ❓ Decision 0085: a copy that cannot tell which copy it is sends
    //    nothing - to Go2My.Link, or to Google's Web Risk (which uses this
    //    transport too). Nothing was sent, as for a failed start.
    if (siteCopyOutsideCallRefusal('Go2My.Link or Google') !== '') {
        return $failed;
    }

    if (!function_exists('curl_init')) {
        return $failed;
    }

    $curlHandle = curl_init();
    if ($curlHandle === false) {
        return $failed;
    }

    $body        = '';
    $tooLarge    = false;
    $retryAfter  = 0;
    $headerBytes = 0;

    $options = [
        CURLOPT_URL            => (string) $request['url'],
        CURLOPT_CUSTOMREQUEST  => (string) $request['method'],
        CURLOPT_HTTPHEADER     => $request['headers'],
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_RETURNTRANSFER => false,
        // 📏 The reply is kept only up to the limit; past it the transfer is stopped.
        CURLOPT_WRITEFUNCTION  => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
            if (strlen($body) + strlen($chunk) > CUERCODE_GO2MYLINK_MAX_REPLY_BYTES) {
                $tooLarge = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
        // ⏳ Only Retry-After is read from the headers, and only so much of
        //    them. Too many headers counts as a reply too large (review M1),
        //    so a create is treated as "may have been made".
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter, &$headerBytes, &$tooLarge): int {
            $headerBytes += strlen($line);
            if ($headerBytes > CUERCODE_GO2MYLINK_MAX_HEADER_BYTES) {
                $tooLarge = true;
                return 0;
            }
            $match = [];
            if (preg_match('/^Retry-After:\s*([0-9]{1,6})\s*$/i', $line, $match) === 1) {
                $retryAfter = (int) $match[1];
            }
            return strlen($line);
        },
    ];
    if ($request['body'] !== null) {
        $options[CURLOPT_POSTFIELDS] = (string) $request['body'];
    } elseif ($request['method'] === 'PUT' || $request['method'] === 'POST') {
        // An empty body is still sent with "Content-Length: 0".
        $options[CURLOPT_POSTFIELDS] = '';
    }

    if (curl_setopt_array($curlHandle, $options) !== true) {
        return $failed;
    }

    // 🔒 No redirects, https only, certificates checked.
    if (!oauthApplyCurlSafety($curlHandle)) {
        return $failed;
    }

    // 🧪 Only the tests pass $caFile: their own throwaway authority. It
    //    REPLACES the default certificate bundle for this one request (curl's
    //    CURLOPT_CAINFO names the bundle used to check the server); checking
    //    stays on. The site never passes it, so real calls use the system's
    //    bundle.
    if ($caFile !== '' && curl_setopt($curlHandle, CURLOPT_CAINFO, $caFile) !== true) {
        return $failed;
    }

    $finished    = curl_exec($curlHandle);
    $errno       = curl_errno($curlHandle);
    $status      = (int) curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
    $requestSize = (int) curl_getinfo($curlHandle, CURLINFO_REQUEST_SIZE);

    // 🧹 No curl_close(): a no-op since PHP 8.0, and PHP 8.5 warns (#117).

    return [
        'ok'         => ($errno === 0 && $finished !== false),
        'status'     => $status,
        'body'       => $body,
        'retryAfter' => $retryAfter,
        'errno'      => $errno,
        'error'      => '',
        'tooLarge'   => $tooLarge,
        // 📨 Did any of the request leave? (0 bytes = it never got that far.)
        'sent'       => ($requestSize > 0),
    ];
}

/**
 * 📦 Any transport's answer in one shape (a stand-in may leave keys out). A
 *    reply that does not say whether the request was sent counts as sent
 *    (the safe direction). PURE.
 *
 * @param mixed $reply
 * @return array{ok: bool, status: int, body: string, retryAfter: int, errno: int, tooLarge: bool, sent: bool}
 */
function go2mylinkNormaliseReply(mixed $reply): array
{
    $normal = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true, 'paced' => false];

    if (!is_array($reply)) {
        return $normal;
    }
    // ⏳ #209: held back by CueRCode's own pacing - nothing was sent.
    if (isset($reply['paced']) && $reply['paced'] === true) {
        $normal['paced'] = true;
        $normal['sent']  = false;
    }
    if (isset($reply['ok']) && $reply['ok'] === true) {
        $normal['ok'] = true;
    }
    foreach (['status', 'retryAfter', 'errno'] as $number) {
        if (isset($reply[$number]) && is_int($reply[$number])) {
            $normal[$number] = $reply[$number];
        }
    }
    if (isset($reply['body']) && is_string($reply['body'])) {
        $normal['body'] = substr($reply['body'], 0, CUERCODE_GO2MYLINK_MAX_REPLY_BYTES);
    }
    if (isset($reply['tooLarge']) && $reply['tooLarge'] === true) {
        $normal['tooLarge'] = true;
    }
    if (isset($reply['sent']) && $reply['sent'] === false) {
        $normal['sent'] = false;
    }

    return $normal;
}

/**
 * 📨 Send one request through the transport (the real one, or a test's) and
 *    return the normalised reply. Never throws.
 *
 * @param array                     $settings
 * @param string                    $method
 * @param string                    $route
 * @param array<string, mixed>|null $body
 * @param array<string, mixed>      $options 'transport' (callable), 'caFile' (string)
 * @return array{ok: bool, status: int, body: string, retryAfter: int, errno: int, tooLarge: bool, sent: bool}
 */
function go2mylinkSend(#[\SensitiveParameter] array $settings, string $method, string $route, ?array $body, #[\SensitiveParameter] array $options): array
{
    // ⏳ #209 Medium: every call is paced, across every PHP process, before
    //    anything is sent (go2mylinkPaceTake()). Held back = nothing sent.
    $paced  = go2mylinkPaceApplies($options);
    $callId = 0;
    if ($paced) {
        // 🔑 #210 P3 (round 21 L7): whose count - live's, or a test copy's
        //    own key's (go2mylinkPaceTag()). A test may hand in its own.
        if (!isset($options['paceTag']) || !is_string($options['paceTag'])) {
            $options['paceTag'] = go2mylinkPaceTag($settings);
        }
        $pace = go2mylinkPaceTake(go2mylinkPaceKind($options), $options);
        if ($pace['ok'] !== true) {
            return go2mylinkNormaliseReply(['ok' => false, 'paced' => true, 'retryAfter' => $pace['waitSeconds'], 'sent' => false]);
        }
        if (isset($pace['callID'])) {
            $callId = (int) $pace['callID'];
        }
    }

    $request = go2mylinkBuildRequest($settings, $method, $route, $body);

    $caFile = '';
    if (isset($options['caFile']) && is_string($options['caFile'])) {
        $caFile = $options['caFile'];
    }

    try {
        if (isset($options['transport']) && is_callable($options['transport'])) {
            $reply = $options['transport']($request, (int) $settings['timeout']);
        } else {
            $reply = go2mylinkHttpTransport($request, (int) $settings['timeout'], $caFile);
        }
    } catch (\Throwable $e) {
        $reply = ['ok' => false, 'errno' => 2, 'sent' => false];
    }

    // 🧹 The request (with the key in it) is not kept.
    $request = [];

    $normal = go2mylinkNormaliseReply($reply);

    // ⏳ #209: Go2My.Link said "too many" - every process waits as long as it asks.
    //    (Erasing has a daily number of its own, so its 429 says nothing
    //    about the other calls.)
    $ownAllowance = (isset($options['ownAllowance']) && $options['ownAllowance'] === true);
    if ($paced && !$ownAllowance && $normal['ok'] === true && $normal['status'] === 429) {
        go2mylinkPaceNoteRetryAfter($normal['retryAfter'], $options);
    }
    if ($callId > 0) {
        // ⏸️ Web-link plan: did it answer at all (see go2mylinkIsFailing())?
        go2mylinkNoteOutcome($callId, $normal['ok'] !== true || $normal['status'] >= 500);
    }

    return $normal;
}

// ==============================================================================
// ⏳ Pacing the calls (#209 Medium)
// ==============================================================================
// Go2My.Link allows each API key 60 calls a minute by default (and a daily
// number per organisation). Before #209 nothing paced CueRCode's calls, so
// the daily comparison used up the minute and starved members while it ran.
// Now every call goes through go2mylinkSend(), which first takes a place in
// a shared count kept in the database (tblGo2MyLinkCalls, upgrade 0024):
//   - in any 60 seconds at most "go2mylink_calls_per_minute" calls (50 by
//     default), whoever makes them (every cron job and every web request,
//     on every copy of the site that shares the database);
//   - #212 H1: the last "go2mylink_priority_reserve_per_minute" of them (5
//     by default) are kept for takedowns and safety switch-offs ONLY
//     (kind "priority", dynamicQrApplySuspensionLocked()): members, admins
//     and the jobs can never use them, so a takedown always gets through;
//   - the scheduled jobs (command line) only while a further
//     "go2mylink_member_reserve_per_minute" (20 by default) are free, so a
//     member or admin always finds room;
//   - after a 429 from Go2My.Link nobody calls until its Retry-After is over.
// A call held back sends nothing and fails with the reason "paced".
//
// 🔑 #210 P3 (round-twenty-one check, L7): Go2My.Link counts calls PER KEY,
// and a test copy has its own key (decision 0083). So each row says whose
// count it is (tblGo2MyLinkCalls.paceKey, upgrade 0040): '' for the live
// copy (as every row was before), otherwise a short one-way code of the test
// copy's Go2My.Link address and key (go2mylinkPaceTag()). A test copy's calls
// and its "wait" answers then never use up, or pause, live's. Only live counts
// the day (tblGo2MyLinkCallHours): a test copy's few calls stay under
// Go2My.Link's own daily limit, which still answers 429 for that key alone.
// Before upgrade 0040 the live copy counts exactly as before, and a test copy
// (which cannot have its own key then) is held back.
// ==============================================================================

/**
 * 🔑 Whose pacing count a call belongs to: '' for the live copy (and a copy
 *    that cannot tell which it is, which sends nothing anyway), and for a
 *    test copy using live's own address and key (round 25 L3); otherwise
 *    the first 16 characters of a SHA-256 of the test copy's Go2My.Link
 *    address and key, so two copies with the same key share one count, as
 *    Go2My.Link does, and the key cannot be read back from it. Pure when
 *    $liveSettings is handed in.
 *
 * @param array<string, mixed> $settings     From go2mylinkReadSettings() (apiBaseUrl, apiKey)
 * @param string|null          $copy         null = this copy
 * @param array<string, mixed>|null $liveSettings Live's address and key (tests); null = read them
 * @return string
 */
function go2mylinkPaceTag(#[\SensitiveParameter] array $settings, ?string $copy = null, #[\SensitiveParameter] ?array $liveSettings = null): string
{
    if ($copy === null) {
        $copy = 'live';
        if (function_exists('siteCopyValuesCopy')) {
            $copy = siteCopyValuesCopy();
        } elseif (function_exists('siteCopyCurrent')) {
            $copy = siteCopyCurrent();
        }
    }

    if (!siteCopyIsTest($copy)) {
        return '';
    }

    $address = '';
    if (isset($settings['apiBaseUrl']) && is_string($settings['apiBaseUrl'])) {
        $address = $settings['apiBaseUrl'];
    }
    $key = '';
    if (isset($settings['apiKey']) && is_string($settings['apiKey'])) {
        $key = $settings['apiKey'];
    }

    // 🔑 #210 round 25 L3: a test copy using LIVE's Go2My.Link address and
    //    key is the same key to Go2My.Link, so it shares live's count ('')
    //    - it honours live's minute, day and "wait" (429) - instead of a
    //    count of its own that Go2My.Link does not keep.
    if ($liveSettings === null) {
        $liveSettings = go2mylinkLivePaceSettings();
    }
    if (
        $key !== ''
        && isset($liveSettings['apiBaseUrl'], $liveSettings['apiKey'])
        && $liveSettings['apiKey'] !== ''
        && hash_equals((string) $liveSettings['apiKey'], $key)
        && (string) $liveSettings['apiBaseUrl'] === $address
    ) {
        return '';
    }

    return substr(hash('sha256', 'cuercode-go2mylink-pace' . "\n" . $address . "\n" . $key), 0, 16);
}

/**
 * 🔑 #210 round 25 L3: LIVE's Go2My.Link address and key, read straight from
 *    live's settings rows (every copy shares the database and the encryption
 *    key), worked out the way go2mylinkReadSettings() does on live. Only a
 *    test copy asks, once per request. Empty values when they cannot be read.
 *
 * @param bool $forget True to read again (tests, after live's settings change)
 * @return array{apiBaseUrl: string, apiKey: string}
 */
function go2mylinkLivePaceSettings(bool $forget = false): array
{
    static $found = null;

    if (is_array($found) && !$forget) {
        return $found;
    }

    $found = ['apiBaseUrl' => '', 'apiKey' => ''];
    if (!function_exists('dbQuery')) {
        return $found;
    }

    $address = CUERCODE_GO2MYLINK_DEFAULT_API_URL;
    $key     = '';
    try {
        $stmt = dbQuery(
            'SELECT `settingKey`, `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingKey` IN (?, ?)',
            'ss',
            ['go2mylink_api_base_url', 'go2mylink_api_key']
        );
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $value = (string) $row['settingValue'];
            if ((int) $row['isSensitive'] === 1 && $value !== '') {
                if (!function_exists('decryptValue')) {
                    continue;
                }
                $value = (string) decryptValue($value);
            }
            if ($row['settingKey'] === 'go2mylink_api_base_url') {
                $address = $value;
            } else {
                $key = trim($value);
            }
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return $found;
    }

    $found = ['apiBaseUrl' => go2mylinkNormaliseApiBaseUrl($address), 'apiKey' => $key];

    return $found;
}

/**
 * 🔎 Has upgrade 0040 given tblGo2MyLinkCalls its paceKey column? A "yes" is
 *    remembered for the rest of the request; "no" and "could not tell" are
 *    asked again next time (the upgrade may be applied in the meantime).
 *
 * @return bool|null true yes, false no (or no table), null could not tell
 */
function go2mylinkPaceTagReady(): ?bool
{
    static $ready = false;

    if ($ready) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `paceKey` FROM `tblGo2MyLinkCalls` LIMIT 0', '', []);
        $stmt->close();
    } catch (\mysqli_sql_exception $e) {
        // 1054 = no such column, 1146 = no such table: upgrade not applied.
        if (in_array((int) $e->getCode(), [1054, 1146], true)) {
            return false;
        }
        return null;
    } catch (\Throwable $e) {
        return null;
    }

    $ready = true;

    return true;
}

/**
 * 🧩 The piece of SQL that keeps a pacing question to one count, with its
 *    bound value: nothing before upgrade 0040 (live then counts as it always
 *    did), otherwise "AND `paceKey` = ?". Null = this count cannot be kept
 *    apart (a test copy before the upgrade, or the column could not be
 *    checked): the caller holds the call back.
 *
 * @param string $tag From go2mylinkPaceTag()
 * @return array{sql: string, types: string, params: array<int, string>, column: bool}|null
 */
function go2mylinkPaceTagClause(string $tag): ?array
{
    if (go2mylinkPaceTagReady() === true) {
        return ['sql' => ' AND `paceKey` = ?', 'types' => 's', 'params' => [$tag], 'column' => true];
    }

    // 🚪 Live, before upgrade 0040 (or the column could not be checked):
    //    count exactly as before (the questions fail open on a real fault).
    if ($tag === '') {
        return ['sql' => '', 'types' => '', 'params' => [], 'column' => false];
    }

    return null;
}

/**
 * 🔑 The pacing tag a call's options carry (set by go2mylinkSend()), or ''
 *    (live's) when none. PURE.
 *
 * @param array<string, mixed> $options
 * @return string
 */
function go2mylinkPaceTagOf(#[\SensitiveParameter] array $options): string
{
    if (isset($options['paceTag']) && is_string($options['paceTag']) && preg_match('/^(?:|[0-9a-f]{16})$/D', $options['paceTag']) === 1) {
        return $options['paceTag'];
    }

    return '';
}

/**
 * 🧮 The numbers of the minute for each kind of call, from the three
 *    settings, kept within bounds (#212 H1). PURE.
 *      - priority (takedowns) may use the whole minute;
 *      - members and admins all of it except the priority reserve and the
 *        few calls kept for links a person has stopped (#225 M2);
 *      - the scheduled jobs all of that except the member reserve.
 *    Links a person has stopped may use the jobs' part, and past that only
 *    their own few calls (go2mylinkPaceTake()).
 *    Each reserve is clamped so the kind below it keeps at least one call
 *    a minute (when the minute has room for that).
 *
 * @param int $perMinute       Calls a minute, everyone together (1 or more)
 * @param int $priorityReserve Calls a minute kept for takedowns only
 * @param int $memberReserve   Calls a minute the jobs leave for members
 * @param int $stopReserve     Calls a minute kept for links a person has stopped
 * @return array{perMinute: int, priorityReserve: int, stopReserve: int, memberReserve: int, member: int, background: int}
 */
function go2mylinkPaceLimits(int $perMinute, int $priorityReserve, int $memberReserve, int $stopReserve = 0): array
{
    $perMinute       = max(1, $perMinute);
    $priorityReserve = min(max(0, $priorityReserve), max(0, $perMinute - 1));
    $member          = $perMinute - $priorityReserve;
    $stopReserve     = min(max(0, $stopReserve), max(0, $member - 1));
    $member         -= $stopReserve;
    $memberReserve   = min(max(0, $memberReserve), max(0, $member - 1));

    return [
        'perMinute'       => $perMinute,
        'priorityReserve' => $priorityReserve,
        'stopReserve'     => $stopReserve,
        'memberReserve'   => $memberReserve,
        'member'          => $member,
        'background'      => $member - $memberReserve,
    ];
}

/**
 * 🔢 One whole-number pacing setting, or its default when it is missing or
 *    not a usable number. PURE apart from reading the setting.
 *
 * @param callable $configGetter
 * @param string   $key
 * @param int      $default
 * @param int      $min
 * @param int      $max
 * @return int
 */
function go2mylinkPaceNumber(callable $configGetter, string $key, int $default, int $min, int $max): int
{
    $raw = trim(humanCheckText($configGetter($key, (string) $default)));
    if (preg_match('/^[0-9]{1,9}$/D', $raw) === 1 && (int) $raw >= $min && (int) $raw <= $max) {
        return (int) $raw;
    }

    return $default;
}

/**
 * ⚙️ The pacing numbers, read from the settings and kept within bounds
 *    (go2mylinkPaceLimits()). PURE apart from reading the settings.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests); null = the site's
 * @return array{perMinute: int, priorityReserve: int, stopReserve: int, memberReserve: int, member: int, background: int}
 */
function go2mylinkPaceSettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    return go2mylinkPaceLimits(
        go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_PER_MINUTE, CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_MINUTE, 1, CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE),
        go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE, CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_RESERVE, 0, CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE),
        go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_MEMBER_RESERVE, CUERCODE_GO2MYLINK_PACE_DEFAULT_MEMBER_RESERVE, 0, CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE),
        go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_STOP_RESERVE, CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_RESERVE, 0, CUERCODE_GO2MYLINK_PACE_MAX_PER_MINUTE)
    );
}

/**
 * ⚙️ #212 M1: the day's numbers and the takedowns' longest wait, read from
 *    the settings and kept within bounds. PURE apart from reading them.
 *      - perDay:          calls in any 24 hours, everyone together;
 *      - priorityPerDay:  of those, kept for takedowns (members and the
 *                         jobs stop while only this many are left);
 *      - stopPerDay:      kept besides those for links a person has stopped
 *                         (#225 M2);
 *      - takedownMaxWait: seconds a takedown waits at most after a "wait"
 *                         answer from Go2My.Link.
 *
 * @param callable|null $configGetter Stand-in for getConfig() (tests); null = the site's
 * @return array{perDay: int, priorityPerDay: int, stopPerDay: int, takedownMaxWait: int}
 */
function go2mylinkPaceDaySettings(?callable $configGetter = null): array
{
    if ($configGetter === null) {
        $configGetter = 'humanCheckSiteConfig';
    }

    $perDay   = go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_PER_DAY, CUERCODE_GO2MYLINK_PACE_DEFAULT_PER_DAY, 100, CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY);
    $priority = go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY, CUERCODE_GO2MYLINK_PACE_DEFAULT_PRIORITY_PER_DAY, 0, CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY);
    $priority = min($priority, $perDay - 1);
    $stop     = go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_STOP_PER_DAY, CUERCODE_GO2MYLINK_PACE_DEFAULT_STOP_PER_DAY, 0, CUERCODE_GO2MYLINK_PACE_MAX_PER_DAY);
    $minutes  = go2mylinkPaceNumber($configGetter, CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT, CUERCODE_GO2MYLINK_TAKEDOWN_MAX_WAIT_DEFAULT, 1, 60);

    return [
        'perDay'          => $perDay,
        'priorityPerDay'  => $priority,
        'stopPerDay'      => min($stop, $perDay - $priority - 1),
        'takedownMaxWait' => $minutes * 60,
    ];
}

/**
 * 🧭 Whether a call is paced: always for the site's real calls; a test's
 *    stand-in transport only when the test asks ('pace' => true), so the
 *    other tests' many calls are not held back. PURE.
 *
 * @param array<string, mixed> $options
 * @return bool
 */
function go2mylinkPaceApplies(#[\SensitiveParameter] array $options): bool
{
    if (isset($options['pace']) && is_bool($options['pace'])) {
        return $options['pace'];
    }

    return !(isset($options['transport']) && is_callable($options['transport']));
}

/**
 * 🧭 Whose call it is: 'background' for a scheduled job (the command line),
 *    'member' for a web request (a member, or an admin). A takedown says
 *    'priority' itself (#212 H1, dynamicQrApplySuspensionLocked()), the job
 *    that switches off a link a person has stopped says 'stop' (#225 M2,
 *    webLinkApplyEnd()), and a test may say any of them. PURE.
 *
 * @param array<string, mixed> $options 'paceKind' (a takedown, or a test)
 * @return string
 */
function go2mylinkPaceKind(#[\SensitiveParameter] array $options): string
{
    if (isset($options['paceKind']) && in_array($options['paceKind'], CUERCODE_GO2MYLINK_PACE_KINDS, true)) {
        return $options['paceKind'];
    }
    if (PHP_SAPI === 'cli') {
        return 'background';
    }

    return 'member';
}

/**
 * 🎫 Take a place for one call. Fails OPEN (the call goes ahead) only when
 *    there is no database or upgrade 0024 is not applied yet: Go2My.Link's
 *    own 429 still protects it then. Never throws. In order, under one lock:
 *      1. a "wait" from Go2My.Link (429 Retry-After): members and the jobs
 *         wait all of it. #212 M1: a takedown ("priority") waits at most
 *         "go2mylink_takedown_max_wait_minutes" after the latest "wait"
 *         answer, then at most the takedowns' calls a minute - so a
 *         day-long wait never holds a takedown, and Go2My.Link is not
 *         hammered (each new "wait" starts the time again);
 *      2. the minute (#209; #212 H1: each kind its own share; #225 M2: a
 *         link a person has stopped may use the jobs' part, and past it at
 *         most the few calls a minute kept for such links);
 *      3. #212 M1: the day - members and the jobs stop while only the
 *         daily reserves are left, stopped links while only the takedowns' is (upgrade 0027; not counted
 *         before it), so Go2My.Link's own daily limit is not reached.
 *
 * @param string               $kind    'priority', 'stop', 'member' or 'background'
 * @param array<string, mixed> $options 'paceSettings' (tests: any of perMinute, priorityReserve,
 *                                      memberReserve, stopReserve, perDay, priorityPerDay, stopPerDay, takedownMaxWait;
 *                                      the minute's shares are worked out by go2mylinkPaceLimits())
 * @return array{ok: bool, waitSeconds: int, reason: string} reason: '' | paused | full | day | busy
 */
function go2mylinkPaceTake(string $kind, #[\SensitiveParameter] array $options = []): array
{
    if (!function_exists('dbQuery')) {
        return ['ok' => true, 'waitSeconds' => 0, 'reason' => ''];
    }

    $limits = go2mylinkPaceSettings();
    $day    = go2mylinkPaceDaySettings();
    if (isset($options['paceSettings']) && is_array($options['paceSettings'])) {
        $given  = array_merge($limits, $day, $options['paceSettings']);
        $limits = go2mylinkPaceLimits((int) $given['perMinute'], (int) $given['priorityReserve'], (int) $given['memberReserve'], (int) $given['stopReserve']);
        $day    = ['perDay' => (int) $given['perDay'], 'priorityPerDay' => (int) $given['priorityPerDay'], 'stopPerDay' => min((int) $given['stopPerDay'], max(0, (int) $given['perDay'] - (int) $given['priorityPerDay'] - 1)), 'takedownMaxWait' => (int) $given['takedownMaxWait']];
    }
    // 🚦 #212 H1: a takedown may use the whole minute; a member all but the
    //    takedowns' reserve; a scheduled job all but both reserves.
    $allowed = (int) $limits['background'];
    if ($kind === 'priority') {
        $allowed = (int) $limits['perMinute'];
    } elseif ($kind === 'member') {
        $allowed = (int) $limits['member'];
    }

    // 🔑 #210 P3: whose count (live's, or a test copy's own key's).
    $tag    = go2mylinkPaceTagOf($options);
    $clause = go2mylinkPaceTagClause($tag);
    if ($clause === null) {
        return ['ok' => false, 'waitSeconds' => 60, 'reason' => 'busy'];
    }

    $callId = 0;
    try {
        $lockStmt = dbQuery('SELECT GET_LOCK(?, 2) AS `got`', 's', [CUERCODE_GO2MYLINK_PACE_LOCK]);
        $lockRow  = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
    } catch (\Throwable $e) {
        return go2mylinkPaceFailOpen($e);
    }
    if (!is_array($lockRow) || (int) $lockRow['got'] !== 1) {
        return ['ok' => false, 'waitSeconds' => 2, 'reason' => 'busy'];
    }

    try {
        // ⏸️ 1. Go2My.Link asked everyone to wait. sinceAsked = seconds since
        //    its LATEST "wait" answer that is still in force.
        $pauseStmt = dbQuery(
            'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MAX(`pausedUntil`)) AS `left`, TIMESTAMPDIFF(SECOND, MAX(`calledAt`), UTC_TIMESTAMP()) AS `sinceAsked` '
            . 'FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` > UTC_TIMESTAMP()' . $clause['sql'],
            $clause['types'],
            $clause['params']
        );
        $pauseRow = $pauseStmt->get_result()->fetch_assoc();
        $pauseStmt->close();
        if (is_array($pauseRow) && $pauseRow['left'] !== null) {
            $left = max(1, (int) $pauseRow['left']);
            if ($kind !== 'priority') {
                return ['ok' => false, 'waitSeconds' => $left, 'reason' => 'paused'];
            }
            // 🚨 #212 M1: a takedown waits only so long after the latest "wait".
            $takedownLeft = (int) $day['takedownMaxWait'] - (int) $pauseRow['sinceAsked'];
            if ($takedownLeft > 0) {
                return ['ok' => false, 'waitSeconds' => min($left, $takedownLeft), 'reason' => 'paused'];
            }
            // 🐢 ...and then tries gently: the takedowns' share of a minute (at least one).
            $allowed = max(1, (int) $limits['priorityReserve']);
        }

        // 🔢 2. The calls in the last 60 seconds.
        $countStmt = dbQuery(
            'SELECT COUNT(*) AS `made`, COALESCE(SUM(`forMember` = 2), 0) AS `forStops`, TIMESTAMPDIFF(SECOND, MIN(`calledAt`), UTC_TIMESTAMP()) AS `oldestAge` FROM `tblGo2MyLinkCalls` '
            . 'WHERE `pausedUntil` IS NULL AND `calledAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)' . $clause['sql'],
            $clause['types'],
            $clause['params']
        );
        $countRow = $countStmt->get_result()->fetch_assoc();
        $countStmt->close();
        $made = 0;
        $oldestAge = 0;
        if (is_array($countRow)) {
            $made = (int) $countRow['made'];
            $oldestAge = (int) $countRow['oldestAge'];
            if ($kind === 'stop' && $made >= $allowed && (int) $countRow['forStops'] < (int) $limits['stopReserve']) {
                // 🛑 #225 M2: one of the few calls kept for stopped links.
                $allowed = (int) $limits['member'] + (int) $limits['stopReserve'];
            }
        }
        if ($made >= $allowed) {
            return ['ok' => false, 'waitSeconds' => max(1, 61 - $oldestAge), 'reason' => 'full'];
        }

        // 📅 3. #212 M1: the day. Only members, the jobs and (later) stopped links stop here.
        //    #210 P3: only live counts the day (see the section note above).
        if ($kind !== 'priority' && $tag === '') {
            $used    = go2mylinkPaceDayUsed();
            $dayStop = (int) $day['perDay'] - (int) $day['priorityPerDay'];
            if ($kind !== 'stop') {
                $dayStop -= (int) $day['stopPerDay'];
            }
            if ($used !== null && $used['used'] >= $dayStop) {
                return ['ok' => false, 'waitSeconds' => $used['waitSeconds'], 'reason' => 'day'];
            }
        }

        $forMember = 0;
        if ($kind === 'member') {
            $forMember = 1;
        } elseif ($kind === 'stop') {
            $forMember = 2;
        }
        if ($clause['column']) {
            $insert = dbQuery('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `paceKey`) VALUES (UTC_TIMESTAMP(), ?, ?)', 'is', [$forMember, $tag]);
        } else {
            $insert = dbQuery('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`) VALUES (UTC_TIMESTAMP(), ?)', 'i', [$forMember]);
        }
        $callId = (int) $insert->insert_id;
        $insert->close();
        if ($tag === '') {
            go2mylinkPaceNoteHour($kind === 'priority');
        }

        // 🧹 Old places and finished pauses are not needed (a few at a time).
        $purge = dbQuery(
            'DELETE FROM `tblGo2MyLinkCalls` WHERE `calledAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) AND (`pausedUntil` IS NULL OR `pausedUntil` < UTC_TIMESTAMP()) LIMIT 200',
            '',
            []
        );
        $purge->close();
    } catch (\Throwable $e) {
        return go2mylinkPaceFailOpen($e);
    } finally {
        try {
            $release = dbQuery('SELECT RELEASE_LOCK(?) AS `released`', 's', [CUERCODE_GO2MYLINK_PACE_LOCK]);
            $release->close();
        } catch (\Throwable $e) {
            // 🔓 A session lock also ends with the connection.
        }
    }

    return ['ok' => true, 'waitSeconds' => 0, 'reason' => '', 'callID' => $callId];
}

/**
 * ⏸️ Web-link plan: note whether a call got a proper answer.
 *
 * An answer that refuses something (4xx) is still an answer; no answer, or a
 * 5xx, is a failure. Before upgrade 0065 nothing is noted.
 *
 * @param int  $callId From go2mylinkPaceTake()
 * @param bool $failed
 * @return void
 */
function go2mylinkNoteOutcome(int $callId, bool $failed): void
{
    if (!function_exists('linkAddressReady') || !linkAddressReady()) {
        return;
    }
    $value = 0;
    if ($failed) {
        $value = 1;
    }

    try {
        $stmt = dbQuery('UPDATE `tblGo2MyLinkCalls` SET `failed` = ? WHERE `callID` = ?', 'ii', [$value, $callId]);
        $stmt->close();
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
    }
}

/**
 * ⏸️ Web-link plan: is Go2My.Link failing, so that it is not worth asking now?
 *
 * True while the last few calls (3 by default) all failed and the newest was
 * made less than the pause (2 minutes by default) ago. After the pause one
 * more call is tried: if it fails too, the pause starts again at once; any
 * proper answer ends it. A database fault never pauses anything.
 *
 * @param array $options As for go2mylinkSend()
 * @return bool
 */
function go2mylinkIsFailing(#[\SensitiveParameter] array $options = []): bool
{
    if (!function_exists('dbQuery') || !function_exists('linkAddressReady') || !linkAddressReady() || !go2mylinkPaceApplies($options)) {
        return false;
    }
    $most   = go2mylinkPaceNumber('humanCheckSiteConfig', CUERCODE_SETTING_GO2MYLINK_FAILURES, CUERCODE_GO2MYLINK_FAILURES_DEFAULT, 0, 20);
    $pause  = go2mylinkPaceNumber('humanCheckSiteConfig', CUERCODE_SETTING_GO2MYLINK_FAILURE_PAUSE, CUERCODE_GO2MYLINK_FAILURE_PAUSE_DEFAULT, 10, 600);
    $clause = go2mylinkPaceTagClause(go2mylinkPaceTagOf($options));
    if ($most === 0 || $clause === null) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'SELECT `failed`, TIMESTAMPDIFF(SECOND, `calledAt`, UTC_TIMESTAMP()) AS `age` FROM `tblGo2MyLinkCalls` '
            . 'WHERE `failed` IS NOT NULL' . $clause['sql'] . ' ORDER BY `callID` DESC LIMIT ' . $most,
            $clause['types'],
            $clause['params']
        );
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
        return false;
    }
    if (count($rows) < $most || (int) $rows[0]['age'] >= $pause) {
        return false;
    }
    foreach ($rows as $row) {
        if ((int) $row['failed'] !== 1) {
            return false;
        }
    }

    return true;
}

/**
 * 📅 #212 M1: the calls made in the last 24 hours (counted by the hour in
 *    tblGo2MyLinkCallHours, upgrade 0027: every hour that overlaps the last
 *    24 is counted whole, so the number is never too low), and the seconds
 *    until the oldest of those hours stops counting. Null when it cannot be
 *    counted - upgrade 0027 not applied (quiet) or a database fault (logged):
 *    then only the minute applies, and Go2My.Link's own limit still holds.
 *
 * @return array{used: int, waitSeconds: int}|null
 */
function go2mylinkPaceDayUsed(): ?array
{
    try {
        $stmt = dbQuery(
            'SELECT COALESCE(SUM(`calls`), 0) AS `used`, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), DATE_ADD(MIN(`callHour`), INTERVAL 25 HOUR)) AS `untilOldestGoes` '
            . 'FROM `tblGo2MyLinkCallHours` WHERE `callHour` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR)',
            '',
            []
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return ['used' => (int) $row['used'], 'waitSeconds' => max(60, (int) $row['untilOldestGoes'])];
}

/**
 * 📝 #212 M1: count one call in this hour's row (and whether it was a
 *    takedown's). Earlier hours are kept (decision 0120): one small row an
 *    hour. Best effort: before upgrade 0027 there is nowhere to count it.
 *
 * @param bool $priority A takedown's call
 * @return void
 */
function go2mylinkPaceNoteHour(bool $priority): void
{
    $priorityCalls = 0;
    if ($priority) {
        $priorityCalls = 1;
    }

    try {
        $stmt = dbQuery(
            'INSERT INTO `tblGo2MyLinkCallHours` (`callHour`, `calls`, `priorityCalls`) VALUES (DATE_FORMAT(UTC_TIMESTAMP(), \'%Y-%m-%d %H:00:00\'), 1, ?) '
            . 'ON DUPLICATE KEY UPDATE `calls` = `calls` + 1, `priorityCalls` = `priorityCalls` + ?',
            'ii',
            [$priorityCalls, $priorityCalls]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
    }
}

/**
 * 🩺 #212 M1: where the pacing stands now, for the admins' alert
 *    (dynamicQrGo2MyLinkPauseAlert()). Never throws; anything unreadable is
 *    reported as nothing to say.
 *
 * @return array{pauseLeft: int, pauseLength: int, pauseUntil: string, dayUsed: int|null, dayStop: int, perDay: int}
 *         pauseLeft/pauseLength: seconds (0 = no "wait" in force); pauseUntil: 'Y-m-d H:i:s' UTC;
 *         dayStop: where members and the jobs stop in any 24 hours
 */
function go2mylinkPaceState(): array
{
    $day   = go2mylinkPaceDaySettings();
    $state = ['pauseLeft' => 0, 'pauseLength' => 0, 'pauseUntil' => '', 'dayUsed' => null, 'dayStop' => $day['perDay'] - $day['priorityPerDay'] - $day['stopPerDay'], 'perDay' => $day['perDay']];
    if (!function_exists('dbQuery')) {
        return $state;
    }

    // 🔑 #210 P3: the alert is about live's count only (a test copy's "wait"
    //    never alarms live's admins).
    $clause = go2mylinkPaceTagClause('');
    if ($clause === null) {
        return $state;
    }

    try {
        $stmt = dbQuery(
            'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), `pausedUntil`) AS `pauseLeft`, TIMESTAMPDIFF(SECOND, `calledAt`, `pausedUntil`) AS `pauseLength`, `pausedUntil` '
            . 'FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` > UTC_TIMESTAMP()' . $clause['sql'] . ' ORDER BY `pausedUntil` DESC LIMIT 1',
            $clause['types'],
            $clause['params']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            $state['pauseLeft']   = (int) $row['pauseLeft'];
            $state['pauseLength'] = (int) $row['pauseLength'];
            $state['pauseUntil']  = (string) $row['pausedUntil'];
        }
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
    }

    $used = go2mylinkPaceDayUsed();
    if ($used !== null) {
        $state['dayUsed'] = $used['used'];
    }

    return $state;
}

/**
 * 🚪 The pacing count could not be used: the call goes ahead (Go2My.Link's
 *    own 429 still protects it). A missing table (upgrade 0024 not applied)
 *    is quiet; anything else is logged. PURE apart from the log.
 *
 * @param \Throwable $error
 * @return array{ok: bool, waitSeconds: int, reason: string}
 */
function go2mylinkPaceFailOpen(\Throwable $error): array
{
    $missingTable = ($error instanceof \mysqli_sql_exception && $error->getCode() === 1146);
    if (!$missingTable && function_exists('logError')) {
        logError('warning', 'The pacing count for Go2My.Link could not be used; the call went ahead', get_class($error));
    }

    return ['ok' => true, 'waitSeconds' => 0, 'reason' => ''];
}

/**
 * ⏸️ Go2My.Link answered 429: nobody calls it until its Retry-After is over
 *    (60 seconds when it gives none; at most a day). Best effort.
 *
 * @param int                  $retryAfter Seconds from the Retry-After header (0 = none)
 * @param array<string, mixed> $options
 * @return void
 */
function go2mylinkPaceNoteRetryAfter(int $retryAfter, #[\SensitiveParameter] array $options = []): void
{
    if (!function_exists('dbQuery')) {
        return;
    }
    if ($retryAfter <= 0) {
        $retryAfter = CUERCODE_GO2MYLINK_PACE_DEFAULT_PAUSE;
    }
    $retryAfter = min($retryAfter, CUERCODE_GO2MYLINK_PACE_MAX_PAUSE);

    // 🔑 #210 P3: the "wait" is for this key's count only.
    $tag    = go2mylinkPaceTagOf($options);
    $clause = go2mylinkPaceTagClause($tag);
    if ($clause === null) {
        return;
    }

    try {
        if ($clause['column']) {
            $stmt = dbQuery(
                'INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`, `paceKey`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), ?)',
                'is',
                [$retryAfter, $tag]
            );
        } else {
            $stmt = dbQuery(
                'INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))',
                'i',
                [$retryAfter]
            );
        }
        $stmt->close();
    } catch (\Throwable $e) {
        go2mylinkPaceFailOpen($e);
    }
}

// ==============================================================================
// 🧠 PURE: reading an answer
// ==============================================================================

/**
 * 🔌 The reason for a curl failure, and whether the request may have been
 *    carried out. PURE.
 *
 * @param int  $errno A curl error number
 * @param bool $sent  Whether any of the request left
 * @return array{reason: string, mayHaveRun: bool}
 */
function go2mylinkTransportReason(int $errno, bool $sent): array
{
    // 🌍 Never got a connection: nothing was sent.
    if (in_array($errno, [5, 6, 7], true)) {
        return ['reason' => 'unreachable', 'mayHaveRun' => false];
    }

    // 🔐 The certificate or the secure connection failed: nothing was sent.
    if (in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true)) {
        return ['reason' => 'tls_failed', 'mayHaveRun' => false];
    }

    // ⏱️ Ran out of time, or the connection dropped. If none of the request
    //    had left yet (a time limit while connecting), nothing ran.
    if (in_array($errno, [16, 18, 28, 52, 55, 56, 92], true)) {
        if (!$sent) {
            return ['reason' => 'unreachable', 'mayHaveRun' => false];
        }
        return ['reason' => 'timeout', 'mayHaveRun' => true];
    }

    // 🧾 Review M1: anything else AFTER the request left (a garbled or
    //    missing status line, a broken length header, ...) is an answer that
    //    could not be read: Go2My.Link may have done what was asked.
    if ($sent) {
        return ['reason' => 'bad_reply', 'mayHaveRun' => true];
    }

    // 🔧 Anything else before sending is our own set-up (no curl, a bad option, ...).
    return ['reason' => 'bad_request', 'mayHaveRun' => false];
}

/**
 * 💬 Go2My.Link's own error wording from a reply body, or '' when there is
 *    none. Only ever compared with fixed text; never shown or logged. PURE.
 *
 * @param string $body
 * @return string
 */
function go2mylinkErrorMessageOf(string $body): string
{
    $decoded = json_decode($body, true, 16);
    if (is_array($decoded) && isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
        return $decoded['error']['message'];
    }

    return '';
}

/**
 * 🚫 Which kind of 403, from Go2My.Link's fixed wording (urls.php, index.php,
 *    shorturl_create.php). Only used to choose a reason; the wording itself is
 *    never shown or logged. PURE.
 *
 * @param string $remoteMessage
 * @param string $remoteField   The error's field ('' when none)
 * @return string
 */
function go2mylinkForbiddenReason(string $remoteMessage, string $remoteField = ''): string
{
    $lower = strtolower($remoteMessage);

    // 🆕 #209 M1: a create refused for the link limit carries the field
    //    destination_url (shorturl_create.php limitReached), whatever its
    //    wording - the organisation's or one person's limit.
    if ($remoteField === 'destination_url') {
        return 'link_limit';
    }
    // 🆕 #209 M1: the plan does not include API access (Go2My.Link #328).
    if (str_contains($lower, 'does not include api access')) {
        return 'plan_no_api';
    }

    if (str_contains($lower, 'integration is currently disabled')) {
        return 'integration_off';
    }
    if (str_contains($lower, 'required qr:link scope') || str_contains($lower, 'required scope')) {
        return 'missing_permission';
    }
    if (str_contains($lower, 'link limit')) {
        return 'link_limit';
    }

    return 'forbidden';
}

/**
 * 🏷️ Web-link plan: the stable name Go2My.Link gives an error, if any.
 *
 * Wording can change; a name such as "own_domain" or "link_limit_reached"
 * does not. The name is looked for in the few places an API usually puts it,
 * and only in the shape of a name, so nothing else can be mistaken for one.
 *
 * @param array $decoded The error answer
 * @return string '' when it has none
 */
function go2mylinkStableReason(array $decoded): string
{
    $places = [$decoded];
    if (isset($decoded['error']) && is_array($decoded['error'])) {
        array_unshift($places, $decoded['error']);
    }
    foreach ($places as $place) {
        foreach (['reason', 'error_code', 'errorCode', 'name', 'type', 'code'] as $key) {
            if (isset($place[$key]) && is_string($place[$key]) && preg_match('/^[a-z][a-z_]{2,60}$/D', $place[$key]) === 1) {
                return $place[$key];
            }
        }
    }

    return '';
}

/**
 * 🧠 Turn a normalised reply into a result. On success, data is Go2My.Link's
 *    "data" object (still to be checked by the caller). PURE.
 *
 * @param array            $reply      From go2mylinkNormaliseReply()
 * @param array<int, int>  $expected   The success statuses (200 or 201)
 * @param bool             $mayChange  True for a call that changes something (POST, PUT)
 * @return array Result shape (go2mylinkFailure() / go2mylinkSuccess())
 */
function go2mylinkResultFromReply(array $reply, array $expected, bool $mayChange): array
{
    // ⏳ 0. Held back by CueRCode's own pacing (#209): nothing was sent.
    if (isset($reply['paced']) && $reply['paced'] === true) {
        return go2mylinkFailure('paced', false, ['retryAfter' => (int) $reply['retryAfter']]);
    }

    // 🔌 1. No answer at all.
    if (!$reply['ok']) {
        if ($reply['tooLarge']) {
            return go2mylinkFailure('bad_reply', $mayChange, ['httpStatus' => $reply['status']]);
        }
        $transport = go2mylinkTransportReason($reply['errno'], $reply['sent']);
        return go2mylinkFailure($transport['reason'], ($mayChange && $transport['mayHaveRun']));
    }

    $status  = $reply['status'];
    $decoded = json_decode($reply['body'], true, 16);
    if (!is_array($decoded)) {
        $decoded = [];
    }

    // ✅ 2. One of the expected success statuses, with the success envelope.
    if (in_array($status, $expected, true)) {
        if (!isset($decoded['status'], $decoded['data']) || $decoded['status'] !== 'success' || !is_array($decoded['data'])) {
            return go2mylinkFailure('bad_reply', $mayChange, ['httpStatus' => $status]);
        }
        return go2mylinkSuccess($decoded['data'], $status);
    }

    // ❌ 3. An error answer.
    $remoteMessage = '';
    $remoteField   = '';
    if (isset($decoded['error']) && is_array($decoded['error'])) {
        if (isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
            $remoteMessage = $decoded['error']['message'];
        }
        if (isset($decoded['error']['field']) && is_string($decoded['error']['field'])) {
            $remoteField = $decoded['error']['field'];
        }
    }
    $extra = ['httpStatus' => $status, 'field' => $remoteField];

    // 🏷️ Web-link plan: a stable name wins over the wording.
    if ($status >= 400 && $status < 500) {
        $stable = go2mylinkStableReason($decoded);
        if ($stable === 'own_domain') {
            return go2mylinkFailure('own_domain', false, $extra);
        }
        if ($stable === 'link_limit_reached') {
            return go2mylinkFailure('link_limit', false, $extra);
        }
    }

    if ($status === 400) {
        return go2mylinkFailure('bad_request', false, $extra);
    }
    if ($status === 401) {
        // 🆕 #209 M1: a key paused by Go2My.Link says so (its #344, #350).
        if (str_contains(strtolower($remoteMessage), 'api key is paused')) {
            return go2mylinkFailure('key_paused', false, $extra);
        }
        return go2mylinkFailure('auth_failed', false, $extra);
    }
    if ($status === 403) {
        return go2mylinkFailure(go2mylinkForbiddenReason($remoteMessage, $remoteField), false, $extra);
    }
    if ($status === 404) {
        return go2mylinkFailure('not_found', false, $extra);
    }
    if ($status === 409) {
        if ($remoteField === 'qr_external_uuid') {
            // 🔗 Go2My.Link holds a link for this QR id (under some code).
            $extra['remoteExists'] = true;
            return go2mylinkFailure('already_linked', false, $extra);
        }
        return go2mylinkFailure('code_taken', false, $extra);
    }
    if ($status === 422) {
        return go2mylinkFailure('rejected', false, $extra);
    }
    if ($status === 429) {
        $extra['retryAfter'] = $reply['retryAfter'];
        // 🆕 #209 M1: Go2My.Link's guard against wrong keys from one address.
        if (str_contains(strtolower($remoteMessage), 'failed authentication attempts')) {
            return go2mylinkFailure('too_many_bad_keys', false, $extra);
        }
        return go2mylinkFailure('rate_limited', false, $extra);
    }
    if ($status === 503) {
        // 🚦 Third Codex review: only Go2My.Link's OWN "API switched off"
        //    answer (exactly its envelope and wording) comes before any work.
        //    Any other 503 - a gateway or proxy in front of it may answer 503
        //    after passing the request on - may hide a change that was made.
        return go2mylinkFailure('unavailable', ($mayChange && !go2mylinkIsApiOffReply($decoded)), $extra);
    }
    if ($status >= 500) {
        // 500 is its handler failing part-way; 502, 504 and 52x come from a
        // gateway in front of it. Either way the work may have been done.
        return go2mylinkFailure('unavailable', $mayChange, $extra);
    }
    if ($status >= 300 && $status < 400) {
        // ↪️ A redirect is never followed, and never a success.
        return go2mylinkFailure('bad_reply', false, $extra);
    }
    if ($status >= 200 && $status < 300) {
        // A success status we did not ask for: something may have been done.
        return go2mylinkFailure('bad_reply', $mayChange, $extra);
    }

    return go2mylinkFailure('bad_reply', false, $extra);
}

/**
 * 🚦 Is this decoded reply body exactly Go2My.Link's "API switched off"
 *    answer, which it sends before handling the request (so nothing was
 *    done)? Its error envelope with code 503, no field, and its exact
 *    wording (CUERCODE_GO2MYLINK_API_OFF_MESSAGE). PURE.
 *
 * @param array<string, mixed> $decoded The reply body, JSON-decoded
 * @return bool
 */
function go2mylinkIsApiOffReply(array $decoded): bool
{
    if (!isset($decoded['status'], $decoded['error']) || $decoded['status'] !== 'error' || !is_array($decoded['error'])) {
        return false;
    }
    $error = $decoded['error'];
    // 🆕 #209 M1: Go2My.Link now sends two more 503s before doing anything:
    //    its plan check could not be read (api/v1/index.php step 8b), and a
    //    create whose link-limit lock was busy (shorturl_create.php limitBusy).
    if (!isset($error['code'], $error['message']) || $error['code'] !== 503 || !in_array($error['message'], go2mylinkNothingDoneMessages(), true)) {
        return false;
    }

    return !isset($error['field']);
}

/**
 * 🚦 Go2My.Link's exact 503 wordings that it sends BEFORE doing anything
 *    (read from its branch work/2026-11-27 on 2026-11-30; #209 M1). Only
 *    these, in its own error envelope, prove nothing was done. PURE.
 *
 * @return array<int, string>
 */
function go2mylinkNothingDoneMessages(): array
{
    return [
        CUERCODE_GO2MYLINK_API_OFF_MESSAGE,
        'We could not check whether the plan includes API access. Please try again shortly.',
        'The link was not created: other links were being saved at the same moment. Please try again.',
    ];
}

/**
 * 🔗 One link from Go2My.Link's link shape (_g2ml_apiUrlsFormatRow()), or
 *    null when it is not that shape. PURE.
 *
 *    shortUrl is the link's full short address when the reply carries one
 *    (short_url), otherwise ''. Go2My.Link's look-up does not send it today
 *    (asked for on Go2My.Link issue #276); without it the short domain
 *    cannot be confirmed (review H1).
 *
 * @param array<string, mixed> $data
 * @return array{shortCode: string, destinationUrl: string, isActive: bool, clickCount: int, clickCountSince: string, shortUrl: string, qrUuid: string}|null
 *         clickCountSince: '' = the count is all-time; otherwise the start (UTC) of the window it counts (#209 M2)
 */
function go2mylinkLinkFromData(array $data): ?array
{
    if (!isset($data['short_code'], $data['destination_url'], $data['is_active'], $data['click_count'])) {
        return null;
    }
    if (!is_string($data['short_code']) || preg_match(CUERCODE_GO2MYLINK_CODE_PATTERN, $data['short_code']) !== 1) {
        return null;
    }
    if (!is_string($data['destination_url']) || $data['destination_url'] === '' || !is_bool($data['is_active'])) {
        return null;
    }
    if (!is_int($data['click_count']) || $data['click_count'] < 0) {
        return null;
    }

    // 📊 #209 M2: since Go2My.Link's #259 a plan may count clicks only within
    //    a window: click_count_since is then the start of it ('Y-m-d H:i:s',
    //    UTC) and click_count counts only from there (it can FALL as days
    //    leave the window). null or absent = all-time. Anything else is not
    //    this shape: never read as all-time.
    $clickCountSince = '';
    if (array_key_exists('click_count_since', $data) && $data['click_count_since'] !== null) {
        if (!is_string($data['click_count_since'])) {
            return null;
        }
        $parsedSince = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $data['click_count_since'], new \DateTimeZone('UTC'));
        if ($parsedSince === false || $parsedSince->format('Y-m-d H:i:s') !== $data['click_count_since']) {
            return null;
        }
        $clickCountSince = $data['click_count_since'];
    }

    $shortUrl = '';
    if (isset($data['short_url']) && is_string($data['short_url'])) {
        $shortUrl = $data['short_url'];
    }

    // 🆔 Third Codex review: the QR id the link was made for, when the reply
    //    carries it (the create reply's name, qr_code_external_uuid). The
    //    look-up does not send it today (asked for on Go2My.Link issue
    //    #276); without it a found link cannot be proved to be ours.
    $qrUuid = '';
    if (isset($data['qr_code_external_uuid']) && is_string($data['qr_code_external_uuid'])) {
        $qrUuid = $data['qr_code_external_uuid'];
    }

    return [
        'shortCode'      => $data['short_code'],
        'destinationUrl' => $data['destination_url'],
        'isActive'       => $data['is_active'],
        'clickCount'     => $data['click_count'],
        'clickCountSince' => $clickCountSince,
        'shortUrl'       => $shortUrl,
        'qrUuid'         => $qrUuid,
    ];
}

/**
 * 🌐 Is this short address exactly the short-link address this site prints
 *    plus the code? https, the same host (without regard to capitals), and
 *    the path "/<code>". PURE.
 *
 * @param string $shortUrl      From Go2My.Link
 * @param string $shortCode     The code it should end in
 * @param string $shortLinkBase dynamic_redirect_base_url
 * @return bool
 */
function go2mylinkShortUrlIsOurs(string $shortUrl, string $shortCode, string $shortLinkBase): bool
{
    // 🔒 Round-six review, Low 2 (#181): the address must be EXACTLY
    //    https://<our host>/<code> - no port, no user name or password, no
    //    "?" or "#" part, no hidden characters - so a faulty or hostile reply
    //    can never decide anything else about a printed address. Only the
    //    host is compared without regard to capitals; the code is compared
    //    exactly.
    if (stripos($shortUrl, 'https://') !== 0 || preg_match('/[\s\\\\@?#]/', $shortUrl) === 1) {
        return false;
    }

    $parts = parse_url($shortUrl);
    if (!is_array($parts) || !isset($parts['host'], $parts['path'])) {
        return false;
    }
    foreach (['port', 'user', 'pass', 'query', 'fragment'] as $notAllowed) {
        if (isset($parts[$notAllowed])) {
            return false;
        }
    }
    if ($parts['path'] !== '/' . $shortCode) {
        return false;
    }

    $host = strtolower($parts['host']);

    return ($host !== '' && $host === go2mylinkHostOf($shortLinkBase) && $shortUrl === substr($shortUrl, 0, 8) . $parts['host'] . $parts['path']);
}

/**
 * 🧾 Write one plain log line for a failed call: the operation, the reason,
 *    Go2My.Link's status and curl's number. Never the key, the address's
 *    query, Go2My.Link's wording or anything that was sent.
 *
 * @param array<string, mixed> $options   'logger' (callable) for tests; otherwise logError()
 * @param string               $operation create, update, lookup, test
 * @param array                $result    A failed result
 * @return void
 */
function go2mylinkLogFailure(#[\SensitiveParameter] array $options, string $operation, array $result): void
{
    $line = 'Go2My.Link ' . $operation . ' failed: reason=' . (string) $result['reason']
        . ' status=' . (int) $result['httpStatus'];
    if ($result['outcomeUnknown'] === true) {
        $line .= ' (it may have been carried out)';
    }

    if (isset($options['logger']) && is_callable($options['logger'])) {
        $options['logger']($line);
        return;
    }

    if (function_exists('logError')) {
        logError('warning', 'Go2My.Link call failed', $line);
    }
}

// ==============================================================================
// 🔗 The calls
// ==============================================================================

/**
 * ✨ Make the Go2My.Link link for one dynamic code (POST /api/v1/urls).
 *
 * @param array{redirectID: int, redirectUUID: string, destinationUrl: string, shortCode: string} $link
 *        From tblQRRedirects: redirectID becomes qr_external_id, redirectUUID
 *        qr_external_uuid, shortCode custom_code (L1). The destination must
 *        already have passed validateRedirectDestination().
 * @param array<string, mixed> $options 'settings', 'transport', 'caFile', 'logger' (tests and tools)
 * @return array Result; data on success: shortCode, shortUrl, codeKept, recovered
 */
function go2mylinkCreateLink(array $link, #[\SensitiveParameter] array $options = []): array
{
    $settings = go2mylinkSettingsFromOptions($options);
    if ($settings['problem'] !== '') {
        return go2mylinkFailure((string) $settings['problem'], false);
    }

    // 🧾 Refused here, before anything is sent: a request Go2My.Link would refuse anyway.
    $valid = isset($link['redirectID'], $link['redirectUUID'], $link['destinationUrl'], $link['shortCode'])
        && is_int($link['redirectID']) && $link['redirectID'] > 0
        && is_string($link['redirectUUID']) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $link['redirectUUID']) === 1
        && is_string($link['destinationUrl']) && $link['destinationUrl'] !== '' && strlen($link['destinationUrl']) <= 2048
        && is_string($link['shortCode']) && go2mylinkCodeIsAllowed($link['shortCode']);
    if (!$valid) {
        $refused = go2mylinkFailure('bad_request', false);
        go2mylinkLogFailure($options, 'create', $refused);
        return $refused;
    }

    // 🔤 #181 Low 3: sent in the form Go2My.Link stores.
    $link['destinationUrl'] = go2mylinkEncodeDestination($link['destinationUrl']);

    $reply  = go2mylinkSend($settings, 'POST', 'urls', [
        'destination_url'  => $link['destinationUrl'],
        'qr_external_id'   => $link['redirectID'],
        'qr_external_uuid' => $link['redirectUUID'],
        'custom_code'      => $link['shortCode'],
    ], $options);
    $result = go2mylinkResultFromReply($reply, [201], true);
    if (!$result['ok']) {
        go2mylinkLogFailure($options, 'create', $result);
        return $result;
    }

    // 🔎 The reply must be the create shape, for OUR QR id, and its address
    //    must be the short-link address plus its code.
    $data = $result['data'];
    $shapeOk = isset($data['short_code'], $data['short_url'], $data['qr_code_external_uuid'])
        && is_string($data['short_code']) && preg_match(CUERCODE_GO2MYLINK_CODE_PATTERN, $data['short_code']) === 1
        && is_string($data['short_url']) && is_string($data['qr_code_external_uuid'])
        && strcasecmp($data['qr_code_external_uuid'], $link['redirectUUID']) === 0
        && stripos($data['short_url'], 'https://') === 0
        && parse_url($data['short_url'], PHP_URL_PATH) === '/' . $data['short_code'];
    if (!$shapeOk) {
        $odd = go2mylinkFailure('bad_reply', true, ['httpStatus' => $result['httpStatus']]);
        go2mylinkLogFailure($options, 'create', $odd);
        return $odd;
    }

    $made = [
        'shortCode' => $data['short_code'],
        'shortUrl'  => $data['short_url'],
        'codeKept'  => ($data['short_code'] === $link['shortCode']),
        'recovered' => false,
    ];

    // 🌐 Decision 0030: a code is only ever printed on the address this site
    //    prints (QRmy.Link, or alpha.QRmy.Link on alpha). A link made on any
    //    other short domain is reported, never used. Round-six review, Low 2
    //    (#181): the whole address must match exactly (go2mylinkShortUrlIsOurs()),
    //    not only its host - a port, user name or "?" part is refused too.
    if (!go2mylinkShortUrlIsOurs($data['short_url'], $data['short_code'], (string) $settings['shortLinkBase'])) {
        $elsewhere = go2mylinkFailure('wrong_short_domain', false, ['httpStatus' => $result['httpStatus'], 'data' => $made, 'remoteExists' => true]);
        go2mylinkLogFailure($options, 'create', $elsewhere);
        return $elsewhere;
    }

    return go2mylinkSuccess($made, $result['httpStatus']);
}

/**
 * 🔍 Look one link up (GET /api/v1/urls/{code}).
 *
 * @param string               $shortCode
 * @param array<string, mixed> $options
 * @return array Result; data on success: shortCode, destinationUrl, isActive, clickCount
 */
function go2mylinkLookupLink(string $shortCode, #[\SensitiveParameter] array $options = []): array
{
    $settings = go2mylinkSettingsFromOptions($options);
    if ($settings['problem'] !== '') {
        return go2mylinkFailure((string) $settings['problem'], false);
    }
    if (!go2mylinkCodeIsAllowed($shortCode)) {
        $refused = go2mylinkFailure('bad_request', false);
        go2mylinkLogFailure($options, 'lookup', $refused);
        return $refused;
    }

    $result = go2mylinkResultFromReply(go2mylinkSend($settings, 'GET', 'urls/' . rawurlencode($shortCode), null, $options), [200], false);
    if (!$result['ok']) {
        if ($result['reason'] !== 'not_found') {
            go2mylinkLogFailure($options, 'lookup', $result);
        }
        return $result;
    }

    $found = go2mylinkLinkFromData($result['data']);
    if ($found === null) {
        $odd = go2mylinkFailure('bad_reply', false, ['httpStatus' => $result['httpStatus']]);
        go2mylinkLogFailure($options, 'lookup', $odd);
        return $odd;
    }

    return go2mylinkSuccess($found, $result['httpStatus']);
}

/**
 * 📊 The total number of scans of one code (decision 0033: totals only).
 *    Go2My.Link adds one to click_count on every redirect.
 *
 * @param string               $shortCode
 * @param array<string, mixed> $options
 * @return array Result; data on success: total, since ('' = all-time; otherwise the start of the window counted, #209 M2)
 */
function go2mylinkScanTotal(string $shortCode, #[\SensitiveParameter] array $options = []): array
{
    $found = go2mylinkLookupLink($shortCode, $options);
    if (!$found['ok']) {
        return $found;
    }

    // 📊 #209 M2: with the window it counts ('' = all-time).
    return go2mylinkSuccess(['total' => $found['data']['clickCount'], 'since' => $found['data']['clickCountSince']], $found['httpStatus']);
}

/**
 * ✏️ Change where a link goes (PUT /api/v1/urls/{code}, destination_url only).
 *
 * @param string               $shortCode
 * @param string               $destinationUrl Already passed validateRedirectDestination()
 * @param array<string, mixed> $options
 * @return array Result; data on success: shortCode, destinationUrl, isActive, clickCount
 */
function go2mylinkUpdateDestination(string $shortCode, string $destinationUrl, #[\SensitiveParameter] array $options = []): array
{
    $settings = go2mylinkSettingsFromOptions($options);
    if ($settings['problem'] !== '') {
        return go2mylinkFailure((string) $settings['problem'], false);
    }
    if (!go2mylinkCodeIsAllowed($shortCode) || $destinationUrl === '' || strlen($destinationUrl) > 2048) {
        $refused = go2mylinkFailure('bad_request', false);
        go2mylinkLogFailure($options, 'update', $refused);
        return $refused;
    }

    // 🔤 #181 Low 3: sent in the form Go2My.Link stores.
    $destinationUrl = go2mylinkEncodeDestination($destinationUrl);
    if (strlen($destinationUrl) > 2048) {
        $refused = go2mylinkFailure('bad_request', false);
        go2mylinkLogFailure($options, 'update', $refused);
        return $refused;
    }

    $result = go2mylinkResultFromReply(go2mylinkSend($settings, 'PUT', 'urls/' . rawurlencode($shortCode), ['destination_url' => $destinationUrl], $options), [200], true);
    if (!$result['ok']) {
        go2mylinkLogFailure($options, 'update', $result);
        return $result;
    }

    $changed = go2mylinkLinkFromData($result['data']);
    if ($changed === null) {
        $odd = go2mylinkFailure('bad_reply', true, ['httpStatus' => $result['httpStatus']]);
        go2mylinkLogFailure($options, 'update', $odd);
        return $odd;
    }

    return go2mylinkSuccess($changed, $result['httpStatus']);
}

/**
 * 🧹 Web-link plan: erase a link on Go2My.Link for good, with its scan history
 *    (POST /api/v1/erasures/{code}; the key needs the permission urls:erase).
 *
 * This cannot be undone, so the link is looked up first: it is erased only
 * when Go2My.Link says it belongs to OUR QR id. The id is sent with the
 * request as well. "Erased" is reported only when Go2My.Link confirms
 * history_erased. A link it no longer has counts as erased.
 *
 * @param string $shortCode
 * @param string $redirectUuid tblQRRedirects.redirectUUID
 * @param array  $options      As for the other calls
 * @return array data on success: alreadyGone (bool). Reasons of its own:
 *               link_not_proven (another QR id, or none) and erase_refused.
 */
function go2mylinkEraseLink(string $shortCode, string $redirectUuid, #[\SensitiveParameter] array $options = []): array
{
    // 🔢 Erasing has a daily number of its own at Go2My.Link.
    $options['ownAllowance'] = true;

    $found = go2mylinkLookupLink($shortCode, $options);
    if (!$found['ok']) {
        if ($found['reason'] === 'not_found') {
            return go2mylinkSuccess(['alreadyGone' => true], $found['httpStatus']);
        }
        return $found;
    }
    $remoteUuid = '';
    if (isset($found['data']['qrUuid']) && is_string($found['data']['qrUuid'])) {
        $remoteUuid = $found['data']['qrUuid'];
    }
    if ($redirectUuid === '' || $remoteUuid === '' || strcasecmp($remoteUuid, $redirectUuid) !== 0) {
        $notOurs = go2mylinkFailure('link_not_proven', false, ['httpStatus' => $found['httpStatus'], 'remoteExists' => true]);
        go2mylinkLogFailure($options, 'erase', $notOurs);
        return $notOurs;
    }

    $settings = go2mylinkSettingsFromOptions($options);
    $reply    = go2mylinkSend($settings, 'POST', 'erasures/' . rawurlencode($shortCode), ['qr_external_uuid' => $redirectUuid], $options);
    $result   = go2mylinkResultFromReply($reply, [200], true);
    if (!$result['ok']) {
        if ($result['reason'] === 'not_found') {
            return go2mylinkSuccess(['alreadyGone' => true], $result['httpStatus']);
        }
        if (in_array($result['httpStatus'], [409, 422, 423], true)) {
            $result = go2mylinkFailure('erase_refused', false, ['httpStatus' => $result['httpStatus'], 'remoteExists' => true]);
        }
        go2mylinkLogFailure($options, 'erase', $result);
        return $result;
    }
    if (!isset($result['data']['history_erased']) || $result['data']['history_erased'] !== true) {
        $odd = go2mylinkFailure('bad_reply', true, ['httpStatus' => $result['httpStatus']]);
        go2mylinkLogFailure($options, 'erase', $odd);
        return $odd;
    }

    return go2mylinkSuccess(['alreadyGone' => false], $result['httpStatus']);
}

/**
 * 🔁 Make the link, safely (lead choice L1). The caller has already stored
 *    the chosen code on its tblQRRedirects row, so:
 *
 *   - created                         -> success;
 *   - created on another short domain -> wrong_short_domain (remoteExists):
 *                                        never printed, never tried again;
 *   - the answer was lost (time limit, dropped connection, a 500, an odd
 *     success reply)                  -> look the code up: found = see
 *                                        below; not found = try ONCE more
 *                                        with the same code and QR id
 *                                        (made = success; refused for any
 *                                        reason = still "not known yet", as
 *                                        the first request may still land);
 *                                        look-up lost too = "not known yet"
 *                                        (outcomeUnknown), for the tidy step;
 *   - "this QR is already linked"     -> look the code up: found = see
 *                                        below; not found = already_linked
 *                                        (remoteExists; an admin must look);
 *   - "code taken"                    -> handed straight back: the caller
 *                                        stores a NEW code, then calls again;
 *   - anything else                   -> handed back as it is.
 *
 * A FOUND link (recovery) is a success only when ALL of these hold (review
 * H1 and L1); otherwise the result says why and remoteExists is true:
 *   - its code is exactly ours (else code_mismatch);
 *   - the look-up gives the QR id it was made for, and it is ours (else
 *     link_not_proven: true of every look-up today, Go2My.Link issue #276;
 *     third Codex review) - checked BEFORE anything below, so a link that
 *     is not proved ours is never changed;
 *   - it is switched on (else link_switched_off);
 *   - the look-up gave its short address (else domain_unconfirmed: true of
 *     every look-up today, Go2My.Link issue #276) and that address is this
 *     site's short-link address plus the code (else wrong_short_domain);
 *   - it goes to our destination; if not, our destination is sent again
 *     (PUT) and only a confirmed change counts (destinationResent).
 * A code being unique in tblQRRedirects does NOT prove a found link is ours
 * (third Codex review): the same code can exist on Go2My.Link for a link
 * CueRCode never made. Only the QR id proves it.
 *
 * @param array{redirectID: int, redirectUUID: string, destinationUrl: string, shortCode: string} $link
 * @param array<string, mixed> $options
 * @return array Result; data on success: shortCode, shortUrl, codeKept, recovered (and, when recovered, remoteDestination, destinationMatches, destinationResent)
 */
function go2mylinkCreateLinkSafely(array $link, #[\SensitiveParameter] array $options = []): array
{
    // 🔤 #181 Low 3: every comparison below uses the form Go2My.Link stores.
    if (isset($link['destinationUrl']) && is_string($link['destinationUrl'])) {
        $link['destinationUrl'] = go2mylinkEncodeDestination($link['destinationUrl']);
    }

    $first = go2mylinkCreateLink($link, $options);
    if ($first['ok']) {
        return $first;
    }

    if ($first['reason'] !== 'already_linked' && $first['outcomeUnknown'] !== true) {
        return $first;
    }

    $shortCode = (string) $link['shortCode'];

    $lookup = go2mylinkLookupLink($shortCode, $options);
    if ($lookup['ok']) {
        return go2mylinkSettleFoundLink($lookup, $link, $options);
    }

    if ($lookup['reason'] !== 'not_found') {
        // 🤷 Cannot tell: leave it "not known yet" for the tidy step.
        if ($first['reason'] === 'already_linked') {
            return go2mylinkFailure($lookup['reason'], true, ['httpStatus' => $lookup['httpStatus'], 'remoteExists' => true]);
        }
        return $first;
    }

    if ($first['reason'] === 'already_linked') {
        // The QR id is linked under a code we do not know.
        return $first;
    }

    // 🔁 Not there (yet): one more try, exactly the same - same code, same
    //    QR id, so Go2My.Link can never hold two links for this code.
    $second = go2mylinkCreateLink($link, $options);
    if ($second['ok']) {
        return $second;
    }

    if ($second['reason'] !== 'already_linked') {
        // ⏳ Third Codex review: the look-up's "not found" does NOT prove the
        //    first request did nothing - it may still be running on Go2My.Link
        //    and make the link after this answer. So whatever the second try
        //    says (code taken, busy, refused, ...), the first is still not
        //    known: the result stays "not known yet" (pending) under the
        //    FIRST request's reason, for the tidy step to look up later. It
        //    is never handed back as a final answer (a "code taken" here
        //    would make the caller store a new code while the old one may
        //    become live; anything else would mark it "failed").
        if ($second['outcomeUnknown'] === true) {
            return $second;
        }
        $stillUnknown = go2mylinkFailure((string) $first['reason'], true, ['httpStatus' => $second['httpStatus']]);
        go2mylinkLogFailure($options, 'create', $stillUnknown);
        return $stillUnknown;
    }

    // ⏳ The first try landed after our look-up: look once more.
    $again = go2mylinkLookupLink($shortCode, $options);
    if ($again['ok']) {
        return go2mylinkSettleFoundLink($again, $link, $options);
    }

    return $second;
}

/**
 * 🧩 Why a link Go2My.Link's look-up found under our short code may NOT be
 *    treated as CueRCode's working link, or '' when it may (review H1 and
 *    L1; shared by the safe create, the tidy step and the held-codes screen,
 *    #209). PURE. In this order:
 *
 *   code_mismatch      - its code differs from ours in capitals (Go2My.Link
 *                        compares codes without regard to capitals, so it may
 *                        be another link CueRCode did not make);
 *   link_not_proven    - the look-up does not give the QR id it was made for,
 *                        or gives another one (true of every look-up today,
 *                        Go2My.Link issue #276). $provedBefore skips this one
 *                        test only: the code is EXACTLY ours and an earlier
 *                        answer already proved the link ours by its QR id
 *                        (a held reason in CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS);
 *   link_switched_off  - it is switched off on Go2My.Link;
 *   domain_unconfirmed - the look-up does not give its short address;
 *   wrong_short_domain - its short address is not this site's short-link
 *                        address plus the code.
 *
 * @param array<string, mixed> $foundLink     go2mylinkLookupLink()'s data
 * @param string               $shortCode     The code CueRCode stored
 * @param string               $redirectUuid  The QR id CueRCode sent (tblQRRedirects.redirectUUID)
 * @param string               $shortLinkBase dynamic_redirect_base_url
 * @param bool                 $provedBefore  True when an earlier answer proved it ours by its QR id
 * @return string
 */
function go2mylinkFoundLinkProblem(array $foundLink, string $shortCode, string $redirectUuid, string $shortLinkBase, bool $provedBefore = false): string
{
    if (!isset($foundLink['shortCode']) || $foundLink['shortCode'] !== $shortCode) {
        // 🔒 Round-six review, Low 1 (#181): only an exact match may be
        //    treated as ours; nothing is changed on any other link.
        return 'code_mismatch';
    }

    // 🆔 Third Codex review (lead triage): a code that is unique HERE can
    //    still exist on Go2My.Link for another link (made outside CueRCode,
    //    or for a row this database no longer has). Only the QR id proves
    //    the link is ours. Until it is proved, a found link is HELD for
    //    review: never claimed, never changed (no PUT), never printed.
    $qrUuid = '';
    if (isset($foundLink['qrUuid']) && is_string($foundLink['qrUuid'])) {
        $qrUuid = $foundLink['qrUuid'];
    }
    $provedNow = ($qrUuid !== '' && $redirectUuid !== '' && strcasecmp($qrUuid, $redirectUuid) === 0);
    if (!$provedNow && !$provedBefore) {
        return 'link_not_proven';
    }
    if ($qrUuid !== '' && !$provedNow) {
        // 🆔 The look-up names ANOTHER QR id: never ours, whatever was
        //    believed before.
        return 'link_not_proven';
    }

    if (!isset($foundLink['isActive']) || $foundLink['isActive'] !== true) {
        return 'link_switched_off';
    }

    $shortUrl = '';
    if (isset($foundLink['shortUrl']) && is_string($foundLink['shortUrl'])) {
        $shortUrl = $foundLink['shortUrl'];
    }
    if ($shortUrl === '') {
        // 🚧 Go2My.Link's look-up does not give the short address today
        //    (Go2My.Link issue #276), so the domain cannot be confirmed.
        return 'domain_unconfirmed';
    }
    if (!go2mylinkShortUrlIsOurs($shortUrl, $shortCode, $shortLinkBase)) {
        return 'wrong_short_domain';
    }

    return '';
}

/**
 * 🧩 Settle a link the look-up found under our short code (the safe
 *    create's recovery, and an admin's "Confirm it exists", #209): a success
 *    only when go2mylinkFoundLinkProblem() has nothing against it; then, if
 *    it points somewhere other than $link['destinationUrl'], that address is
 *    sent again (PUT: allowed only because the link is now proved ours) and
 *    only a confirmed change counts. Otherwise a failure saying why, with
 *    remoteExists = true (Go2My.Link holds a link under that code).
 *
 * @param array                $found   A successful go2mylinkLookupLink() result
 * @param array<string, mixed> $link    redirectUUID, destinationUrl, shortCode
 * @param array<string, mixed> $options 'settings', 'transport', ... and 'provedBefore' (bool, see go2mylinkFoundLinkProblem())
 * @return array Result; data on success: shortCode, shortUrl, codeKept, recovered, remoteDestination, destinationMatches, destinationResent
 */
function go2mylinkSettleFoundLink(array $found, array $link, #[\SensitiveParameter] array $options): array
{
    $shortCode = (string) $link['shortCode'];
    $settings  = go2mylinkSettingsFromOptions($options);
    $foundLink = $found['data'];
    $held      = ['httpStatus' => $found['httpStatus'], 'remoteExists' => true, 'data' => ['shortCode' => $shortCode, 'remoteDestination' => $foundLink['destinationUrl']]];

    $provedBefore = (isset($options['provedBefore']) && $options['provedBefore'] === true);
    $reason = go2mylinkFoundLinkProblem($foundLink, $shortCode, (string) $link['redirectUUID'], (string) $settings['shortLinkBase'], $provedBefore);
    if ($reason !== '') {
        $notUsed = go2mylinkFailure($reason, false, $held);
        go2mylinkLogFailure($options, 'create', $notUsed);
        return $notUsed;
    }

    // ✏️ Pointing somewhere else: send our destination again; only a
    //    confirmed change counts.
    $destination = go2mylinkEncodeDestination((string) $link['destinationUrl']);
    $resent = false;
    if ($foundLink['destinationUrl'] !== $destination) {
        $change = go2mylinkUpdateDestination($foundLink['shortCode'], $destination, $options);
        if (!$change['ok'] || $change['data']['destinationUrl'] !== $destination) {
            if ($change['ok']) {
                $change = go2mylinkFailure('bad_reply', true, ['httpStatus' => $change['httpStatus']]);
            }
            $change['remoteExists'] = true;
            return $change;
        }
        $resent = true;
    }

    return go2mylinkSuccess([
        'shortCode'          => $foundLink['shortCode'],
        'shortUrl'           => $foundLink['shortUrl'],
        'codeKept'           => true,
        'recovered'          => true,
        'remoteDestination'  => $foundLink['destinationUrl'],
        'destinationMatches' => true,
        'destinationResent'  => $resent,
    ], $found['httpStatus']);
}

/**
 * 🔌 "Test connection" (the admin settings page). Creates and changes no
 *    link on Go2My.Link. (Go2My.Link still records each call in its request
 *    log, counts it towards the key's request limit and notes when the key
 *    was last used - review L7.) In order:
 *
 *   1. GET /ping            - the address answers, the certificate is good,
 *                             the key is accepted;
 *   2. GET /urls?limit=1    - the key may read links (urls:read);
 *   3. PUT /urls/bulk       - the key may change links (urls:write): Go2My.Link
 *                             checks the permission (403) BEFORE it looks for
 *                             the link, and "bulk" is a code it reserves, so
 *                             the answer is "no such link" (404) and nothing
 *                             changes; no body is sent either. Only that
 *                             handler's own wording counts (review L8);
 *   4. GET /account         - the key's permissions, to see qr:link. Only
 *                             possible when the key also has the optional
 *                             account:read; otherwise this is said plainly.
 *
 * It cannot check, without making a real code: Go2My.Link's CueRCode switch,
 * its "CueRCode chooses the code" setting, or which short domain new links
 * get. The result says so.
 *
 * @param array<string, mixed> $options
 * @return array{ok: bool, reason: string, lines: array<int, string>}
 */
function go2mylinkTestConnection(#[\SensitiveParameter] array $options = []): array
{
    $settings = go2mylinkSettingsFromOptions($options);
    if ($settings['problem'] !== '') {
        $facts = go2mylinkReasonFacts((string) $settings['problem']);
        return ['ok' => false, 'reason' => (string) $settings['problem'], 'lines' => [$facts['adminMessage']]];
    }

    $host  = go2mylinkHostOf((string) $settings['apiBaseUrl']);
    $lines = [];

    $stop = static function (array $result, string $prefix) use ($options, &$lines): array {
        go2mylinkLogFailure($options, 'test', $result);
        $lines[] = $prefix . ' ' . $result['adminMessage'];
        return ['ok' => false, 'reason' => (string) $result['reason'], 'lines' => $lines];
    };

    // 1️⃣ Reachable, certificate good, key accepted.
    $ping = go2mylinkResultFromReply(go2mylinkSend($settings, 'GET', 'ping', null, $options), [200], false);
    if ($ping['ok'] && (!isset($ping['data']['pong']) || $ping['data']['pong'] !== true)) {
        $ping = go2mylinkFailure('bad_reply', false, ['httpStatus' => $ping['httpStatus']]);
    }
    if (!$ping['ok']) {
        return $stop($ping, 'Could not connect to ' . $host . '.');
    }
    $lines[] = 'Connected to ' . $host . ': the certificate was checked and the API key was accepted.';

    // 2️⃣ May read links.
    $list = go2mylinkResultFromReply(go2mylinkSend($settings, 'GET', 'urls?limit=1', null, $options), [200], false);
    if ($list['ok'] && (!isset($list['data']['items']) || !is_array($list['data']['items']))) {
        $list = go2mylinkFailure('bad_reply', false, ['httpStatus' => $list['httpStatus']]);
    }
    if (!$list['ok']) {
        return $stop($list, 'Reading links did not work (permission urls:read).');
    }
    $lines[] = 'The key may read links (urls:read).';

    // 3️⃣ May change links: a change to a code that can never exist. Only
    //    the change handler's own "no such link" 404 counts (review L8):
    //    Go2My.Link's "no such endpoint" 404 comes BEFORE its permission
    //    check, so it would prove nothing.
    $probeReply = go2mylinkSend($settings, 'PUT', 'urls/' . CUERCODE_GO2MYLINK_PROBE_CODE, null, $options);
    if ($probeReply['ok'] && $probeReply['status'] === 404 && go2mylinkErrorMessageOf($probeReply['body']) !== CUERCODE_GO2MYLINK_NO_SUCH_LINK) {
        return $stop(go2mylinkFailure('bad_reply', false, ['httpStatus' => 404]), 'Changing links could not be checked (permission urls:write): Go2My.Link did not answer as its change handler does.');
    }
    if (!($probeReply['ok'] && $probeReply['status'] === 404)) {
        $probe = go2mylinkResultFromReply($probeReply, [], false);
        return $stop($probe, 'Changing links did not work (permission urls:write).');
    }
    $lines[] = 'The key may change links (urls:write).';

    // 4️⃣ The key's permissions, for qr:link (needs the optional account:read).
    $account = go2mylinkResultFromReply(go2mylinkSend($settings, 'GET', 'account', null, $options), [200], false);
    $ok      = true;
    $reason  = '';
    if ($account['ok'] && isset($account['data']['scopes']) && is_array($account['data']['scopes'])) {
        $missing = array_values(array_diff(['qr:link', 'urls:read', 'urls:write'], $account['data']['scopes']));
        $later   = array_values(array_diff(['urls:delete', 'analytics:read'], $account['data']['scopes']));
        if ($missing !== []) {
            $ok      = false;
            $reason  = 'missing_permission';
            $lines[] = 'The key is missing a permission CueRCode needs: ' . implode(', ', $missing) . '. Make a key with it on the Go2My.Link dashboard.';
        } else {
            $lines[] = 'The key has every permission CueRCode needs (qr:link, urls:read, urls:write).';
        }
        if (!in_array('urls:erase', $account['data']['scopes'], true)) {
            $lines[] = 'The key may not erase links (urls:erase). That is needed once the short links of ordinary web-link codes are switched on, so that a deleted account\'s links can be erased.';
        }
        if ($later !== []) {
            $lines[] = 'Not needed yet, but planned: ' . implode(', ', $later) . '.';
        }
    } else {
        $lines[] = 'The key\'s permissions could not be listed (that needs the optional permission account:read), so qr:link was not checked.';
    }

    $lines[] = 'These are not checked here, because only a real code can show them: that Go2My.Link has its CueRCode switch and its "CueRCode chooses the code" setting on, and that new links are made on '
        . go2mylinkHostOf((string) $settings['shortLinkBase']) . '. No link was created or changed on Go2My.Link (it still records these calls in its request log, and they count towards the key\'s request limit).';

    return ['ok' => $ok, 'reason' => $reason, 'lines' => $lines];
}
