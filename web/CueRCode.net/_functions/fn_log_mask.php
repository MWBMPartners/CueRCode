<?php
/**
 * ==============================================================================
 * 🙈 CueRCode - Log masking helpers (keep email addresses out of plain-text logs)
 * ==============================================================================
 *
 * Path: _functions/fn_log_mask.php
 *
 * Small helpers with NO dependencies that hide anything shaped like an email
 * address before text is written somewhere less protected than the database -
 * PHP's error log above all. On a web request that log is a server file; on
 * the command line (the email queue runner, run by cron) it is the terminal,
 * which cron emails to the owner (#126).
 *
 * Used by fn_activity_log.php (its error_log() fallbacks), fn_error_handler.php
 * (maskSensitiveForLog()) and fn_email.php (emailQueueSafeDetail() and
 * logEmailAttempt()'s fallback).
 *
 * 📌 WHY a separate file: fn_activity_log.php loads BEFORE fn_email.php and
 * must not depend on it, and fn_email.php is loaded ON ITS OWN by the cron
 * runner (before the site start-up code) and by the tests. A file with no
 * dependencies that each of them require_once's gives ONE copy of the rule
 * and no load-order trap.
 *   Rejected: copying the regular expression into each logger (copies drift
 *   apart); calling emailQueueSafeDetail() from the activity logger (it would
 *   silently not mask whenever fn_email.php had not been loaded yet).
 *
 * 📌 This is the first _functions file that other _functions files load
 * THEMSELVES (fn_activity_log.php, fn_error_handler.php and fn_email.php each
 * require_once it, as well as bootstrap.php). That is deliberate: each of them
 * can be loaded without bootstrap.php, and require_once works from the file's
 * real path, so the repeat loads do nothing.
 *
 * ⚠️ What it CANNOT do: it does not recognise other personal data or secrets -
 * callers must still never log bodies, links, tokens or passwords. Addresses
 * with non-English letters ARE masked: the pattern also accepts any byte from
 * 0x80 to 0xFF (the building blocks of every non-English letter in UTF-8), so
 * "jösé@example.com" and "alice@münchen.de" become "[address]" whole. (The
 * first version accepted plain ASCII only and left such addresses fully or
 * partly visible - found by the #122/#123/#126 independent verification,
 * 2026-09-25.) A true Unicode pattern (the /u flag) is still NOT used, because
 * preg_replace() fails on any invalid UTF-8 byte, which would blank whole log
 * lines; working on raw bytes can never fail that way.
 *
 * @package     CueRCode
 * @subpackage  Logging
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-09-25 (#126)
 * @see         fn_activity_log.php, fn_error_handler.php, fn_email.php
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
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

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/**
 * @var string The address pattern - emailQueueSafeDetail()'s (#112) rule, widened
 * to bytes 0x80-0xFF so non-English addresses are masked too (the ASCII cases,
 * and their tests, are unchanged). No /u flag on purpose: with /u,
 * preg_replace() returns null for any invalid UTF-8 byte, which would blank a
 * whole log line; on raw bytes the pattern can never fail. Because it only
 * ever consumes whole runs of 0x80-0xFF bytes, it never cuts a character in
 * half.
 *
 * It deliberately matches "something@something" loosely rather than following
 * the full address rules: in a log line, hiding a little too much is harmless,
 * while missing a real address is the fault this file exists to prevent.
 *
 * 🔒 Fourth-round review, Low 3 (2026-11-28): the @ may also be written out as
 * %40 (how a browser sends a form field in a page address: ?email=alice%40...)
 * or %2540 (written out twice), and the domain may hold written-out letters
 * (%C3%BC), so "%" is allowed after the @ too. Before, a page address or a
 * Referer header with such an address was stored in clear.
 */
if (!defined('CUERCODE_LOG_MASK_EMAIL_PATTERN')) {
    define('CUERCODE_LOG_MASK_EMAIL_PATTERN', '/[A-Za-z0-9._%+\-\x80-\xFF]+(?:@|%(?:25)*40)[A-Za-z0-9.%\-\x80-\xFF]+/');
}

/**
 * @var string Fourth-round review, Low 3: a query value that can be a live
 * one-time link or sign-in secret - token (password reset, email check, email
 * sign-in), code and state (Google/Microsoft sign-in) - and email. The name
 * must follow ?, & or ; (or their written-out forms %3F, %26 and %3B, for an
 * address carried inside another one, such as ?next=...), so "barcode=" is
 * not touched. The value runs to the next &, #, space or quote mark.
 *
 * external_ref is an app's own reference for a code (GET /qrcodes). It is
 * emptied when the code is deleted, and a log line lives longer than that.
 *
 * 🔒 Fifth-round review, L6 (2026-12-24): the NAME is now decoded the way PHP
 * itself decodes a query-string key (queryKeyNameAsPhpWouldRead(), below)
 * before it is compared with this list, rather than this file listing every
 * written-out form of the name's OWN separator by hand. That one change
 * covers every encoding there is, including the first letter written out
 * (?%65xternal_ref), a leading "+" (read as a space, then dropped, exactly as
 * PHP drops it: ?+external_ref) and a name spelled entirely in escapes
 * (?%74oken) - none of which the hand-written list of separators caught.
 */
if (!defined('CUERCODE_LOG_MASK_QUERY_NAMES')) {
    define('CUERCODE_LOG_MASK_QUERY_NAMES', ['token', 'code', 'state', 'email', 'external_ref']);
}

/**
 * @var string Finds ONE query-string boundary - ?, & or ; themselves, or one
 * written out as %3F, %26 or %3B - wherever it appears, including inside the
 * value of another name entirely (an address carried inside another one).
 * maskSecretQueryValues() walks every boundary this finds in turn; it is
 * never used to capture a whole "key=value" pair by itself; that is a job for
 * CUERCODE_LOG_MASK_QUERY_PAIR_PATTERN, tried fresh at each boundary found
 * here, because a value that runs on past an unrelated name (such as "next=")
 * must never stop this file looking for a further boundary inside it.
 */
if (!defined('CUERCODE_LOG_MASK_QUERY_BOUNDARY_PATTERN')) {
    define('CUERCODE_LOG_MASK_QUERY_BOUNDARY_PATTERN', '/[?&;]|%3F|%26|%3B/');
}

/**
 * @var string Tried at the START of the text right after one boundary found
 * by CUERCODE_LOG_MASK_QUERY_BOUNDARY_PATTERN (the '^' anchor only works
 * because of that - this pattern is never run over the whole text at once).
 * Group 1: the name, in whatever form it was written - kept as is in the
 * output. Group 2: "=" or "%3D"/"%3d". Group 3: the value, which this file
 * replaces when group 1 decodes (queryKeyNameAsPhpWouldRead()) to one of
 * CUERCODE_LOG_MASK_QUERY_NAMES. The name stops at the first "=" or "%3D" it
 * finds (never inside one - a lookahead checks before each character is
 * taken), and never crosses a further boundary, a "#", white space or a
 * quote mark either; nor does the value.
 */
if (!defined('CUERCODE_LOG_MASK_QUERY_PAIR_PATTERN')) {
    define('CUERCODE_LOG_MASK_QUERY_PAIR_PATTERN', '/^((?:(?!=|%3[Dd])[^?&;#\s"\'<>])*)(=|%3[Dd])([^&#\s"\'<>]*)/');
}

/**
 * @var string What such a value is replaced with.
 */
if (!defined('CUERCODE_LOG_MASK_QUERY_REPLACEMENT')) {
    define('CUERCODE_LOG_MASK_QUERY_REPLACEMENT', '[removed]');
}

/**
 * @var string What an address is replaced with. Short, fixed and obviously a
 * placeholder, so somebody reading a log knows an address was there.
 */
if (!defined('CUERCODE_LOG_MASK_EMAIL_REPLACEMENT')) {
    define('CUERCODE_LOG_MASK_EMAIL_REPLACEMENT', '[address]');
}

/**
 * @var array<int, string> HTTP request headers whose VALUE is never written to
 * a log, by name, lower case. Used by sanitiseRequestHeaders()
 * (fn_error_handler.php) the moment a request is logged, and by
 * redactSensitiveHeadersJson() below (scrubbedLogValue(), fn_email.php) to
 * clean up rows written before a header was added to this list, or by an
 * older copy of the site still running older code. ONE shared list, so the
 * two never drift apart (#236 review).
 *
 * `idempotency-key` (#236) is a caller-chosen label, not a credential, but it
 * is kept just as private: decision 0106 says the label itself is never
 * kept, and logging it defeats that the moment anything goes wrong on a
 * request that carries one.
 */
if (!defined('CUERCODE_LOG_MASK_SENSITIVE_HEADERS')) {
    define('CUERCODE_LOG_MASK_SENSITIVE_HEADERS', [
        'authorization',
        'cookie',
        'x-api-key',
        'x-csrf-token',
        'proxy-authorization',
        'idempotency-key',
    ]);
}

/**
 * @var string What a sensitive header's value is replaced with. Matches
 * sanitiseRequestHeaders()'s long-standing text, so an old row cleaned up
 * later looks the same as one redacted when it was first logged.
 */
if (!defined('CUERCODE_LOG_MASK_HEADER_REPLACEMENT')) {
    define('CUERCODE_LOG_MASK_HEADER_REPLACEMENT', '[REDACTED]');
}

// ==============================================================================
// 🙈 maskEmailAddresses() - hide every address-shaped piece of text
// ==============================================================================

/**
 * 🙈 Replace every piece of text shaped like an email address with "[address]".
 *
 * Nothing else is changed - not the length, the spacing or any other text - so
 * callers that need more cleaning (control characters, length) use
 * cleanLogText() instead. maskSensitiveForLog() in fn_error_handler.php uses
 * this one directly, because it has its own rules for everything else.
 *
 * 🛡️ Fails CLOSED: if the regular expression engine ever fails (for example it
 * hits its backtracking limit on an enormous input), this returns an empty
 * string rather than the raw text. A blank log line is better than a leaked
 * address.
 *
 * ⚠️ What it CANNOT do: see the file header (other personal data and secrets).
 * Note also that "user@host" pairs such as a database login quoted with
 * separate quote marks ('cuercode'@'localhost') are NOT address-shaped (the
 * quote marks break the pattern) and are left alone; those carry a database
 * user name and host, never a password, and are documented in DEV_NOTES.md.
 *
 * @param string $text The text to mask.
 *
 * @return string The text with every address-shaped piece replaced by
 *                "[address]", or '' if the replace failed.
 *
 * @see https://www.php.net/manual/en/function.preg-replace.php
 */
function maskEmailAddresses(string $text): string
{
    // ⚡ Nothing to do for an empty string.
    if ($text === '') {
        return '';
    }

    $masked = preg_replace(CUERCODE_LOG_MASK_EMAIL_PATTERN, CUERCODE_LOG_MASK_EMAIL_REPLACEMENT, $text);

    if (!is_string($masked)) {
        // 🛡️ A failed replace must NEVER let the raw text through - return nothing instead.
        return '';
    }

    return $masked;
}

// ==============================================================================
// 🧽 cleanLogText() - make one piece of text safe for a single log line
// ==============================================================================

/**
 * 🧽 Make a piece of text safe to write as (part of) one plain-text log line.
 *
 * This is exactly the algorithm emailQueueSafeDetail() (fn_email.php) has used
 * since #112; that function is now a thin wrapper round this one, so the email
 * queue runner, the activity logger and the error logger share ONE copy of the
 * rule (#126). The steps, in order, and why:
 *
 *   1. Control characters (including newlines and tabs) become spaces, so a
 *      crafted value cannot forge extra lines in a log or a cron email.
 *   2. Anything shaped like an email address becomes "[address]"
 *      (maskEmailAddresses()), because the log is less protected than the
 *      database and, on the command line, is emailed by cron.
 *   3. Runs of whitespace collapse to one space, and the ends are trimmed, so
 *      the result is one tidy line.
 *   4. Long text is cut to $maxLength characters, with "..." marking the cut,
 *      so one runaway value cannot flood the log. The limit is never below 20,
 *      so the "..." always leaves something readable.
 *
 * 🛡️ Any failed regular expression gives '' (never the raw text).
 *
 * ⚠️ What it CANNOT do: it does not recognise secrets such as tokens, links
 * or passwords - callers must never pass those in the first place. Address
 * masking is ASCII-only (see the file header).
 *
 * @param string $text      The text to clean.
 * @param int    $maxLength Maximum length in characters (raised to at least 20).
 *
 * @return string The cleaned text ('' if a regular expression failed).
 *
 * @see maskEmailAddresses()
 * @see https://www.php.net/manual/en/function.mb-substr.php
 */
function cleanLogText(string $text, int $maxLength = 1000): string
{
    // 🧹 1. Control characters (including newlines and tabs) become spaces, so a
    //       crafted value cannot forge extra lines in a log or a cron email.
    $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

    if (!is_string($clean)) {
        return '';
    }

    // 🙈 2. Hide anything shaped like an email address. maskEmailAddresses()
    //       already returns '' on failure, so there is nothing more to check.
    $clean = maskEmailAddresses($clean);

    // 📏 3. Collapse runs of whitespace to one space, then trim the ends.
    $clean = preg_replace('/\s+/', ' ', $clean);

    if (!is_string($clean)) {
        return '';
    }

    $clean = trim($clean);

    // ✂️ 4. Cut to length, marking the cut with "..." (never below 20 characters).
    $maxLength = max(20, $maxLength);

    if (mb_strlen($clean) > $maxLength) {
        $clean = mb_substr($clean, 0, $maxLength - 3) . '...';
    }

    return $clean;
}

// ==============================================================================
// 🙈 #129: taking an erased account's address out of an activity-log entry
// ==============================================================================
// The database side is activityLogEraseEmailAddress() in fn_activity_log.php.

/** @var string What replaces an erased email address in an activity-log entry. */
if (!defined('CUERCODE_ACTIVITY_REMOVED_ADDRESS')) {
    define('CUERCODE_ACTIVITY_REMOVED_ADDRESS', '[address removed]');
}

/**
 * 🧽 The new text of ONE email entry once $address is taken out. PURE.
 *
 * logEmailAttempt() (fn_email.php) writes the recipient twice: at the start
 * of the detail ("To: <address> | Subject: ...") and as {"to": ...} in
 * additionalData; an error message later in the detail may repeat it.
 *
 * Only an entry whose RECIPIENT is exactly this address (capitals ignored,
 * accents NOT ignored) is changed. So a longer address that merely contains
 * it, or one differing by an accent (the database's text comparison would
 * call those equal), belongs to someone else and is left alone.
 *
 * @param string      $detail         The activityDetail column
 * @param string|null $additionalData The additionalData column (JSON text) or null
 * @param string      $address        The address to remove
 *
 * @return array{detail: string, additionalData: string|null}|null
 *         The replacement values, or null when the entry is not about $address
 */
function activityLogEntryWithoutAddress(string $detail, ?string $additionalData, string $address): ?array
{
    if ($address === '') {
        return null;
    }

    // 📌 "To: <address> |" - the recipient as logEmailAttempt() wrote it.
    $recipientPattern = '/^To: ' . preg_quote($address, '/') . ' \|/iu';

    if (preg_match($recipientPattern, $detail) !== 1) {
        return null;
    }

    // 🔁 Every copy in the text, whatever its capitals.
    $newDetail = preg_replace('/' . preg_quote($address, '/') . '/iu', CUERCODE_ACTIVITY_REMOVED_ADDRESS, $detail);

    if (!is_string($newDetail)) {
        // 🛡️ Cannot happen after the match above; keep nothing rather than the address.
        $newDetail = CUERCODE_ACTIVITY_REMOVED_ADDRESS;
    }

    $newData = null;

    if ($additionalData !== null) {
        $decoded = json_decode($additionalData, true);

        if (!is_array($decoded)) {
            $decoded = [];
        }

        $decoded['to'] = CUERCODE_ACTIVITY_REMOVED_ADDRESS;
        $encoded       = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (is_string($encoded)) {
            $newData = $encoded;
        }
    }

    return ['detail' => $newDetail, 'additionalData' => $newData];
}

// ==============================================================================
// 🎫 maskSecretQueryValues() - remove one-time links from page addresses
// ==============================================================================

/**
 * 🔡 Decode a query-string NAME exactly the way PHP itself would, before it
 *    becomes a key in $_GET or an array parse_str() builds (fifth-round
 *    review, L6, 2026-12-24).
 *
 * PHP's own rule, replicated here in three steps: "+" and every "%XX" escape
 * are decoded (urldecode() does both - PHP's own query-string reader uses
 * exactly this function for a name, not a stricter one); then any SPACE at
 * the very start is dropped entirely (not turned into anything); then any
 * space, dot or unmatched "[" left in what remains becomes "_" (PHP's own
 * mangling of a name that cannot otherwise be a variable or array key).
 *
 * So "%65xternal_ref", "+external_ref" and "external%2Eref" all decode to
 * the very same "external_ref" that writing it plainly would. There is no
 * longer a separate pattern for each way of writing the SAME name: whatever
 * is sent, this is what PHP itself would call it.
 *
 * ⚠️ Not a full copy of PHP's query-string reader: a MATCHED "name[key]"
 * (a true array parameter) is not unpicked into its parts, and invalid bytes
 * are left as they are rather than rejected - exactly like urldecode()
 * itself. Good enough here: the only question this file asks of the result
 * is "does it read as one of CUERCODE_LOG_MASK_QUERY_NAMES?".
 *
 * @param string $rawName The name as it was written in the text
 * @return string The name PHP would read, in its OWN case (callers compare
 *                case-insensitively, as PHP's names do not have to match
 *                the name sent in by capitals to be the field a page expects)
 *
 * @see https://www.php.net/manual/en/function.urldecode.php
 */
function queryKeyNameAsPhpWouldRead(string $rawName): string
{
    // 1️⃣ Decode "+" (a space, in a query string) and every "%XX" escape - one
    //    call does both, the same as PHP's own reader.
    $decoded = urldecode($rawName);

    // 2️⃣ A leading space is dropped outright, not turned into "_" - PHP does
    //    this before it even reaches its "turn this into '_'" step.
    $decoded = ltrim($decoded, ' ');

    // 3️⃣ Whatever space, dot or unmatched "[" is left becomes "_".
    return strtr($decoded, [' ' => '_', '.' => '_', '[' => '_']);
}

/**
 * 🎫 Replace the value of every token, code, state, email and external_ref
 *    query parameter with "[removed]" (fourth-round review, Low 3; names
 *    decoded PHP's own way since the fifth-round review, L6).
 *
 * A fault on the reset-password, verify-email or email sign-in page used to
 * store its whole address, with a one-time link that might still work, in the
 * error log. The rest of the address is kept, so the log still says which
 * page it was.
 *
 * HOW: every boundary (?, & or ; - or one of those written out) is found
 * first, on its own, wherever it falls - including one written out INSIDE
 * the value of an unrelated name, such as ?next=/page%3Ftoken%3D... (an
 * address carried inside another one). Only THEN, at each boundary in turn,
 * is the name right after it read and decoded: a name that is not one of
 * CUERCODE_LOG_MASK_QUERY_NAMES changes nothing and is simply skipped, so
 * its value is never swallowed whole - leaving any boundary written out
 * inside THAT value free to be found and judged on its own, as above.
 * Once a name IS masked, every boundary that fell inside the value just
 * replaced is skipped in turn (it is gone now, replaced whole).
 *
 * 🛡️ Fails CLOSED, like maskEmailAddresses(): '' if a regular expression
 * fails outright (never the raw text). A boundary whose name cannot be read
 * as a name=value pair at all (no "=" follows before the next boundary, "#",
 * space or quote mark) is left exactly as it was - there is nothing there to
 * replace, not a fault.
 *
 * @param string $text Text that may hold page addresses
 * @return string
 */
function maskSecretQueryValues(string $text): string
{
    if ($text === '') {
        return '';
    }

    // 🔎 Every boundary character, in the order it appears, wherever that is.
    $found = preg_match_all(CUERCODE_LOG_MASK_QUERY_BOUNDARY_PATTERN, $text, $boundaries, PREG_OFFSET_CAPTURE);

    if ($found === false) {
        // 🛡️ The regular expression engine itself failed: never the raw text.
        return '';
    }
    if ($found === 0) {
        // ⚡ Nothing that could even be the start of a query parameter.
        return $text;
    }

    $result = '';
    $cursor = 0;

    foreach ($boundaries[0] as [$boundaryText, $boundaryStart]) {
        if ($boundaryStart < $cursor) {
            // 📌 Inside a value already replaced whole: settled already.
            continue;
        }

        $boundaryEnd = $boundaryStart + strlen($boundaryText);
        $rest        = substr($text, $boundaryEnd);

        if (preg_match(CUERCODE_LOG_MASK_QUERY_PAIR_PATTERN, $rest, $pair) !== 1) {
            // 📌 Not a "name=value" straight after all: nothing to do here.
            continue;
        }

        $name = strtolower(queryKeyNameAsPhpWouldRead($pair[1]));
        if (!in_array($name, CUERCODE_LOG_MASK_QUERY_NAMES, true)) {
            // 📌 Some other name entirely (such as "next"): left whole, so any
            //    boundary written out INSIDE this value is still found above.
            continue;
        }

        // ✂️ Everything since the last change, up to and including "name=",
        //    kept exactly as written; the value itself is what is replaced.
        $keyAndEqualsLength = strlen($pair[1]) + strlen($pair[2]);
        $result            .= substr($text, $cursor, $boundaryEnd + $keyAndEqualsLength - $cursor) . CUERCODE_LOG_MASK_QUERY_REPLACEMENT;
        $cursor              = $boundaryEnd + $keyAndEqualsLength + strlen($pair[3]);
    }

    $result .= substr($text, $cursor);

    return $result;
}

// ==============================================================================
// 🎫 maskSessionTokensInPaths() - no sign-in token in a logged address (#227)
// ==============================================================================

/**
 * 🎫 Replace the sign-in token in ".../account/sessions/{token}" with the first
 *    16 characters of its SHA-256 hash.
 *
 * DELETE /api/v1/account/sessions/{token} carries tblUserSessions.sessionID,
 * the token that keeps someone signed in, in its address. The hash still tells
 * one session's lines from another's. Also matches the address written with
 * "%2F" or JSON's "\/" for the slash. The result is shorter than a token, so
 * running it again changes nothing.
 *
 * 🛡️ Fails CLOSED, like maskEmailAddresses(): '' if the replace fails.
 *
 * @param string $text Text that may hold page addresses or API routes
 * @return string
 */
function maskSessionTokensInPaths(string $text): string
{
    if ($text === '') {
        return '';
    }

    $masked = preg_replace_callback(
        '#(sessions(?:\\\\?/|%2F))([0-9a-f]{64})(?![0-9a-f])#i',
        static function (array $match): string {
            return $match[1] . substr(hash('sha256', $match[2]), 0, 16);
        },
        $text
    );

    if (!is_string($masked)) {
        return '';
    }

    return $masked;
}

// ==============================================================================
// 🙈 maskLogSecrets() - both, for the error log
// ==============================================================================

/**
 * 🙈 maskSessionTokensInPaths(), maskSecretQueryValues() then
 *    maskEmailAddresses(): no sign-in token, one-time link or email address. Used for every free-text field of the error log
 *    (logError()) and its error_log() fallback (maskSensitiveForLog()).
 *
 * @param string $text
 * @return string '' if either replace failed (never the raw text)
 */
function maskLogSecrets(string $text): string
{
    return maskEmailAddresses(maskSecretQueryValues(maskSessionTokensInPaths($text)));
}

// ==============================================================================
// 🙈 redactSensitiveHeadersJson() - clean up an ALREADY-LOGGED headers column (#236)
// ==============================================================================

/**
 * 🙈 Redact the value of every sensitive HTTP header (CUERCODE_LOG_MASK_SENSITIVE_HEADERS)
 * BY NAME, case-insensitively, in a headers JSON object already written to a
 * log row.
 *
 * sanitiseRequestHeaders() (fn_error_handler.php) redacts these the moment a
 * request is logged. This is the SAME rule, used by scrubbedLogValue()
 * (fn_email.php, part of the daily clean-up job) to go back over rows written
 * before a header was added to that list, or by an older copy of the site
 * still running older code.
 *
 * Only a genuine headers OBJECT is touched: text that will not decode as one
 * (not valid JSON, or a JSON value that is not an object - a list, a number,
 * a plain string) is left for the caller's other masking to deal with, never
 * blanked here just for not matching the expected shape.
 *
 * Idempotent on purpose: a value with nothing left to redact (already clean,
 * or never held a sensitive header) comes back as null, so running this again
 * on an already-cleaned row changes nothing and the clean-up job's own
 * "did this row change?" check stays correct.
 *
 * @param string $json Headers, as sanitiseRequestHeaders() writes them
 *
 * @return string|null The redacted JSON, or null when nothing needed it (not
 *                      a headers object, or no sensitive header present)
 */
function redactSensitiveHeadersJson(string $json): ?string
{
    if ($json === '') {
        return null;
    }

    $decoded = json_decode($json, true);

    if (!is_array($decoded)) {
        // 📌 Not a headers object: nothing to redact BY NAME here. The
        //    caller's other (free-text) masking still runs on the original.
        return null;
    }

    $changed = false;

    foreach ($decoded as $name => $value) {
        if (!is_string($name) || !in_array(strtolower($name), CUERCODE_LOG_MASK_SENSITIVE_HEADERS, true)) {
            continue;
        }
        if ($value === CUERCODE_LOG_MASK_HEADER_REPLACEMENT) {
            // ♻️ Already redacted (sanitiseRequestHeaders() did it, or an
            //    earlier run of this clean-up step did): nothing to change.
            continue;
        }
        $decoded[$name] = CUERCODE_LOG_MASK_HEADER_REPLACEMENT;
        $changed        = true;
    }

    if (!$changed) {
        return null;
    }

    // 📦 Same flags as sanitiseRequestHeaders(), so a redacted row looks the
    //    same whether it was cleaned at the time or by this clean-up step.
    $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

    if (!is_string($encoded)) {
        // 🛡️ Fail CLOSED: a value that cannot be written back out safely is
        //    not passed on as if nothing needed changing.
        return '';
    }

    return $encoded;
}

// ==============================================================================
// 🧾 maskLogJson() - mask JSON by its values, so it stays JSON (#227)
// ==============================================================================

/**
 * 🧾 Run $mask over every piece of text INSIDE a JSON value (names included).
 *
 * Masking the JSON text itself can break it: a one-time value that ends just
 * before a written-out quote mark takes the backslash with it, and an address
 * straight after "\n" takes the "n". The database then refuses the row, both
 * when it is new and when the clean-up changes it.
 *
 * Text that is not JSON is masked as plain text. When nothing needed masking
 * the original comes back untouched.
 *
 * @param string                   $json JSON text
 * @param callable(string): string $mask One of the mask functions above
 *
 * @return string '' when the result cannot be written out (never the raw text)
 */
function maskLogJson(string $json, callable $mask): string
{
    // 📌 Objects stay objects, so {} is not rewritten as [].
    $decoded = json_decode($json, false, 512, JSON_BIGINT_AS_STRING);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return $mask($json);
    }

    $changed = false;
    $masked  = maskLogJsonValue($decoded, $mask, $changed);

    if (!$changed) {
        return $json;
    }

    $encoded = json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

    if (!is_string($encoded)) {
        return '';
    }

    return $encoded;
}

/**
 * 🔁 One decoded JSON value, masked. Only maskLogJson() calls this.
 *
 * @param mixed                    $value   Decoded value
 * @param callable(string): string $mask    Mask function
 * @param bool                     $changed Set to true when anything changed
 *
 * @return mixed
 */
function maskLogJsonValue(mixed $value, callable $mask, bool &$changed): mixed
{
    if (is_string($value)) {
        $masked = $mask($value);
        if ($masked !== $value) {
            $changed = true;
        }
        return $masked;
    }

    if (!is_array($value) && !is_object($value)) {
        return $value;
    }

    $result = [];

    foreach ((array) $value as $name => $item) {
        if (is_string($name)) {
            $name = maskLogJsonValue($name, $mask, $changed);
            // 📌 Two names can mask to the same text: keep both values.
            while (array_key_exists($name, $result)) {
                $name .= '+';
            }
        }
        $result[$name] = maskLogJsonValue($item, $mask, $changed);
    }

    if (is_object($value)) {
        return (object) $result;
    }

    return $result;
}

// ==============================================================================
// ✂️ cutToLogColumn() - never longer than the log column holds (#227)
// ==============================================================================

/**
 * ✂️ Cut a value to the size of its column in tblActivityLog / tblErrorLog.
 *
 * Always call this AFTER masking: "[removed]" and "[address]" can be longer
 * than what they replace, and the database (strict mode) refuses a row with a
 * value too long for its column.
 *
 * VARCHAR columns count characters; TEXT columns count bytes (65,535), cut on
 * a character boundary. JSON columns are never cut (that would break them).
 *
 * @param string $column Column name
 * @param string $value  Masked value
 *
 * @return string
 */
function cutToLogColumn(string $column, string $value): string
{
    $characters = ['sessionID' => 128, 'errorTitle' => 500, 'userAgent' => 500, 'requestURL' => 2048];
    $textColumns = ['activityDetail', 'errorDetail', 'errorBacktrace', 'requestHeaders'];

    if (isset($characters[$column])) {
        return mb_substr($value, 0, $characters[$column], 'UTF-8');
    }

    if (in_array($column, $textColumns, true)) {
        return mb_strcut($value, 0, 65535, 'UTF-8');
    }

    return $value;
}

// ==============================================================================
// 🏷️ logErrorKind() / logKnownTypeName() - log a failure without its contents
// ==============================================================================

/**
 * 🏷️ The KIND of a failure, safe to store: its class and the line of OUR code
 *    (or a library's) that raised it. Never its message - a generation error
 *    often quotes what the person sent (an address, a password, frame text),
 *    and the error log is kept long after an unkept code is gone.
 *
 * @param \Throwable $error The failure
 *
 * @return string For example "InvalidArgumentException (fn_qr_payloads.php:1163)"
 */
function logErrorKind(\Throwable $error): string
{
    return get_class($error) . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')';
}

/**
 * 🏷️ A QR type name for the log: only one CueRCode itself knows (it has a
 *    payload builder), otherwise "unknown" - the "type" sent is free text.
 *
 * @param string $typeName The type as sent
 *
 * @return string The known type in lower case, or "unknown"
 */
function logKnownTypeName(string $typeName): string
{
    $typeName = strtolower(trim($typeName));
    if (preg_match('/^[a-z0-9_]{1,40}$/', $typeName) === 1 && function_exists('buildPayload_' . $typeName)) {
        return $typeName;
    }
    return 'unknown';
}
