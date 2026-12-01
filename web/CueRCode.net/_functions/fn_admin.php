<?php
/**
 * ==============================================================================
 * 🛡️ CueRCode - Global Admin access (task 7n Phase 1B)
 * ==============================================================================
 *
 * Path: _functions/fn_admin.php
 *
 * Everything that decides who may use the private admin area at /admin/, and
 * how a change made there is protected and recorded:
 *
 *   1. 🚪 The gate. requireGlobalAdminPage() is the FIRST call on every admin
 *      page. A visitor who is not signed in is sent to the sign-in page; a
 *      signed-in person who is not a Global Admin gets the ordinary "page not
 *      found" page (so the area does not advertise itself); a Global Admin
 *      gets through. The decision is read FRESH from the database on every
 *      request - nothing about admin status is kept in the PHP session - so
 *      removing someone's admin access takes effect on their very next click.
 *   2. 🔑 Password re-confirmation ("re-authentication"). Looking at admin
 *      pages needs only Global Admin status. Making ANY change also needs the
 *      password to have been typed again recently: within the idle limit
 *      (default 15 minutes since the last change) and the absolute limit
 *      (default 60 minutes since the password was typed). The confirmation is
 *      tied to the user AND to the database session it was made in, so a copy
 *      of the session cookie used with a different sign-in does not carry it.
 *   3. 🧾 The audit trail. Every admin change writes one row to
 *      tblAdminAuditLog (who, when, what it was, what it became). Secret
 *      values are NEVER written - only "secret set / replaced / cleared".
 *   4. 🕰️ Date helpers. Times are stored in UTC and shown/typed in UK time
 *      (the admin_display_timezone setting), with the clock-change edge cases
 *      (a time that does not exist, or happens twice) refused in plain words.
 *   5. 💻 The command-line helpers behind _includes/cli/admin_access.php
 *      (grant / list / revoke), which is how the FIRST Global Admin is made.
 *      Activating an account that has not proved its email address sets a
 *      NEW password typed hidden at the keyboard and removes every earlier
 *      way into the account, in the same transaction (decision 0010).
 *
 * WHO IS A GLOBAL ADMIN (plan §6.1) - all of these, checked fresh each time:
 *   - tblUsers.roleID = 1 (CUERCODE_ROLE_GLOBAL_ADMIN, install.sql "1=Global
 *     Admin, 2=Admin, 3=Regular User"). roleID 2 gets NO admin access yet;
 *   - tblUsers.status = 'active' and tblUsers.emailVerifiedAt is set;
 *   - the database session found by currentUser() is valid (not revoked, not
 *     expired).
 *
 * 📦 LOADING: this file is NOT loaded by bootstrap.php. Admin pages and the
 *    command-line tool load it themselves. header.php and eraseUserAccount()
 *    load it only for an account that has SOME role set (rare - staff only),
 *    to ask adminRoleIsGlobalAdmin(), so ordinary visitors never load it.
 *    Loading it defines constants and functions only: no database call, no
 *    output, no session change happens on load (the tests rely on that).
 *
 * 🧪 TESTABLE BY DESIGN: the decisions are pure functions with no database
 *    and no globals (adminAccessDecision(), adminReauthIsFresh(),
 *    adminSafeNextPath(), adminAuditChanges(), adminLocalToUtc(), the CLI
 *    parser and grant/revoke decisions...). The database functions are thin
 *    wrappers round them. See tests/test_admin_access.php and
 *    tests/integration/admin_access_real_mysql.php.
 *
 * House rules kept here: full multi-line PHP (no ??, ternaries, arrow
 * functions or match), MySQLi prepared statements for every query (through
 * dbQuery()), back-quoted identifiers in every SQL string, and secret values
 * and passwords never printed, logged or audited.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.1.0 (2026-11-25: decision 0010 - first admin activation sets a new password)
 * @since       2026-11-24 (task 7n Phase 1B, #31)
 * @see         docs/decisions/0010-first-admin-activation-sets-a-new-password.md
 * @see         .claude/plans/7n-admin-commerce-plan.md §6 (access model), §7.4, §8.4
 * @see         _includes/cli/admin_access.php - grant / list / revoke from the command line
 * @see         public_html/admin/ - the admin pages (each calls requireGlobalAdminPage() first)
 * @see         _functions/fn_auth.php - currentUser(), recordFailedLogin(), logoutCurrentUser()
 * @see         _functions/fn_migrations.php - the database upgrade engine used by /admin/upgrades/
 * @see         https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#reauthentication-after-risk-events
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $adminScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $adminScriptFilename = '';
}
if (basename($adminScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// 🏷️ #210 P4: siteCopyRowTag() - every admin change-log row says which copy of
//    the site the change was made on (upgrade 0042). Pure on loading.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/**
 * @var int tblUsers.roleID value of a Global Admin (install.sql, tblUsers:
 *          "1=Global Admin, 2=Admin, 3=Regular User"). The ONLY place this
 *          number is named; everything else asks adminRoleIsGlobalAdmin().
 */
if (!defined('CUERCODE_ROLE_GLOBAL_ADMIN')) {
    define('CUERCODE_ROLE_GLOBAL_ADMIN', 1);
}

/** @var string $_SESSION key holding the password re-confirmation state (plan §6.4). */
if (!defined('CUERCODE_ADMIN_REAUTH_SESSION_KEY')) {
    define('CUERCODE_ADMIN_REAUTH_SESSION_KEY', 'cuercode_admin_reauth');
}

/** @var string $_SESSION key counting wrong passwords on the confirm page in THIS session. */
if (!defined('CUERCODE_ADMIN_REAUTH_FAILURES_KEY')) {
    define('CUERCODE_ADMIN_REAUTH_FAILURES_KEY', 'cuercode_admin_reauth_failures');
}

/** @var int Wrong passwords in one session before the admin is signed out (plan §6.4). */
if (!defined('CUERCODE_ADMIN_REAUTH_MAX_FAILURES')) {
    define('CUERCODE_ADMIN_REAUTH_MAX_FAILURES', 5);
}

/** @var string $_SESSION key for one-time "flash" messages shown after a redirect. */
if (!defined('CUERCODE_ADMIN_FLASH_KEY')) {
    define('CUERCODE_ADMIN_FLASH_KEY', 'cuercode_admin_flash');
}

/** @var string $_SESSION key remembering that an admin_denied activity row was already written for this session (one per session, never one per request). */
if (!defined('CUERCODE_ADMIN_DENIED_KEY')) {
    define('CUERCODE_ADMIN_DENIED_KEY', 'cuercode_admin_denied_logged');
}

/** @var string $_SESSION key remembering that the "first seen" check already ran for a user. */
if (!defined('CUERCODE_ADMIN_FIRST_SEEN_KEY')) {
    define('CUERCODE_ADMIN_FIRST_SEEN_KEY', 'cuercode_admin_first_seen_checked');
}

/**
 * ⏱️ Re-confirmation limits, in minutes (plan §6.4). The settings
 *    admin_reauth_idle_minutes / admin_reauth_max_minutes (migration 0002)
 *    choose the values; these constants are the defaults and the allowed
 *    ranges, so a mistyped setting can never switch the protection off.
 */
if (!defined('CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT')) {
    define('CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT', 15);
}
if (!defined('CUERCODE_ADMIN_REAUTH_IDLE_MIN')) {
    define('CUERCODE_ADMIN_REAUTH_IDLE_MIN', 5);
}
if (!defined('CUERCODE_ADMIN_REAUTH_IDLE_MAX')) {
    define('CUERCODE_ADMIN_REAUTH_IDLE_MAX', 60);
}
if (!defined('CUERCODE_ADMIN_REAUTH_MAX_DEFAULT')) {
    define('CUERCODE_ADMIN_REAUTH_MAX_DEFAULT', 60);
}
if (!defined('CUERCODE_ADMIN_REAUTH_MAX_MIN')) {
    define('CUERCODE_ADMIN_REAUTH_MAX_MIN', 15);
}
if (!defined('CUERCODE_ADMIN_REAUTH_MAX_MAX')) {
    define('CUERCODE_ADMIN_REAUTH_MAX_MAX', 480);
}

/** @var int Largest changesJSON the audit log stores before truncating it (plan §6.7: 60 KB). */
if (!defined('CUERCODE_ADMIN_AUDIT_CHANGES_MAX_BYTES')) {
    define('CUERCODE_ADMIN_AUDIT_CHANGES_MAX_BYTES', 61440);
}

/** @var int Longest "next page" path accepted after a password confirmation (plan §6.4). */
if (!defined('CUERCODE_ADMIN_NEXT_PATH_MAX_LENGTH')) {
    define('CUERCODE_ADMIN_NEXT_PATH_MAX_LENGTH', 512);
}

/** @var string Default display time zone for the admin area (plan §8.4). */
if (!defined('CUERCODE_ADMIN_DEFAULT_TIMEZONE')) {
    define('CUERCODE_ADMIN_DEFAULT_TIMEZONE', 'Europe/London');
}

/** @var int Minutes after which waiting emails suggest the cron job is not running (overview page). */
if (!defined('CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES')) {
    define('CUERCODE_ADMIN_EMAIL_OVERDUE_MINUTES', 15);
}

/**
 * 🚦 Exit codes of _includes/cli/admin_access.php (plan §6.2):
 *    0 done (or nothing needed doing) | 1 failed (database problem - safe to
 *    run again) | 2 refused (bad option, unknown/ambiguous email, wrong
 *    account state, last Global Admin, confirmation not typed, not the
 *    command line, database not upgraded yet).
 */
if (!defined('CUERCODE_ADMIN_CLI_EXIT_OK')) {
    define('CUERCODE_ADMIN_CLI_EXIT_OK', 0);
}
if (!defined('CUERCODE_ADMIN_CLI_EXIT_FAILED')) {
    define('CUERCODE_ADMIN_CLI_EXIT_FAILED', 1);
}
if (!defined('CUERCODE_ADMIN_CLI_EXIT_REFUSED')) {
    define('CUERCODE_ADMIN_CLI_EXIT_REFUSED', 2);
}

/**
 * 🔒 #210: the name of the database "named lock" that lets only ONE
 *    `admin_access.php first-admin` run at a time against a database. The
 *    database's own name is folded in by migrationLockNameSqlExpression()
 *    (fn_migrations.php), so two databases on one shared server never share
 *    it. At most 23 characters (that function's limit).
 */
if (!defined('CUERCODE_ADMIN_FIRST_ADMIN_LOCK_NAME')) {
    define('CUERCODE_ADMIN_FIRST_ADMIN_LOCK_NAME', 'cuercode_first_admin');
}

/** @var int Longest a first-admin run waits (seconds) for another one to finish. */
if (!defined('CUERCODE_ADMIN_FIRST_ADMIN_LOCK_WAIT')) {
    define('CUERCODE_ADMIN_FIRST_ADMIN_LOCK_WAIT', 10);
}

/** @var int Most characters a display name may have (tblUsers.displayName is VARCHAR(100)). */
if (!defined('CUERCODE_ADMIN_DISPLAY_NAME_MAX')) {
    define('CUERCODE_ADMIN_DISPLAY_NAME_MAX', 100);
}

// ==============================================================================
// 🧠 PURE: who is a Global Admin
// ==============================================================================

/**
 * 🎭 Is this tblUsers.roleID value the Global Admin role?
 *
 * Accepts what MySQLi hands back (an int, a numeric string, or null) and
 * never treats anything odd as "admin": only the exact whole number 1 counts.
 *
 * @param mixed $roleID The roleID column value
 * @return bool True only for the Global Admin role
 */
function adminRoleIsGlobalAdmin(mixed $roleID): bool
{
    if (is_int($roleID)) {
        return $roleID === CUERCODE_ROLE_GLOBAL_ADMIN;
    }

    if (is_string($roleID) && preg_match('/^[0-9]+$/', $roleID) === 1) {
        return (int) $roleID === CUERCODE_ROLE_GLOBAL_ADMIN;
    }

    return false;
}

/**
 * 🚦 The access decision for one request (plan §6.1). PURE - no database.
 *
 * @param array|null $currentUser What currentUser() returned (null = not signed in)
 * @param array|null $accessRow   What adminLoadAccessRow() returned for that
 *                                user (null = could not be read, which is
 *                                treated as "not an admin" - fail closed)
 * @return string 'not_signed_in', 'not_admin' or 'admin'
 */
function adminAccessDecision(?array $currentUser, ?array $accessRow): string
{
    if ($currentUser === null || !isset($currentUser['userID'])) {
        return 'not_signed_in';
    }

    if ($accessRow === null) {
        return 'not_admin';
    }

    // 🔗 The row must be about the same person the session belongs to.
    if (!isset($accessRow['userID']) || (int) $accessRow['userID'] !== (int) $currentUser['userID']) {
        return 'not_admin';
    }

    if (!array_key_exists('roleID', $accessRow) || !adminRoleIsGlobalAdmin($accessRow['roleID'])) {
        return 'not_admin';
    }

    if (!isset($accessRow['status']) || (string) $accessRow['status'] !== 'active') {
        return 'not_admin';
    }

    if (!isset($accessRow['emailVerifiedAt']) || trim((string) $accessRow['emailVerifiedAt']) === '') {
        return 'not_admin';
    }

    return 'admin';
}

// ==============================================================================
// 🧠 PURE: password re-confirmation (plan §6.4)
// ==============================================================================

/**
 * 🔢 Turn a setting value into a whole number of minutes, or the default.
 *
 * @param mixed $value   The raw value (int, numeric string, anything else)
 * @param int   $default Used when the value is not a whole number
 * @return int
 */
function adminWholeMinutes(mixed $value, int $default): int
{
    if (is_int($value)) {
        return $value;
    }

    if (is_string($value) && preg_match('/^\s*[0-9]{1,6}\s*$/', $value) === 1) {
        return (int) trim($value);
    }

    if (is_float($value) && floor($value) === $value && $value >= 0 && $value < 1000000) {
        return (int) $value;
    }

    return $default;
}

/**
 * 🔒 Clamp the two re-confirmation limits to their allowed ranges (plan §6.4):
 *    idle 5-60 minutes (default 15), absolute 15-480 (default 60), and the
 *    absolute limit is never below the idle one.
 *
 * @param int $idleMinutes Requested idle limit
 * @param int $maxMinutes  Requested absolute limit
 * @return array{idle: int, max: int} Safe limits, in minutes
 */
function adminReauthLimits(int $idleMinutes, int $maxMinutes): array
{
    $idle = max(CUERCODE_ADMIN_REAUTH_IDLE_MIN, min(CUERCODE_ADMIN_REAUTH_IDLE_MAX, $idleMinutes));
    $max  = max(CUERCODE_ADMIN_REAUTH_MAX_MIN, min(CUERCODE_ADMIN_REAUTH_MAX_MAX, $maxMinutes));

    if ($max < $idle) {
        $max = $idle;
    }

    return ['idle' => $idle, 'max' => $max];
}

/**
 * 🧾 Is a stored re-confirmation still good? PURE - every input is passed in.
 *
 * Fresh ONLY when all of these hold:
 *   - the state belongs to this user and to this database session (compared
 *     with hash_equals(), so the comparison takes the same time either way);
 *   - neither stored time is in the future, and the last use is not before
 *     the confirmation (a tampered or clock-skewed state is not trusted);
 *   - now - lastUsedAt  <= idle limit  (inclusive: exactly on the limit is
 *     still fresh, one second over is not);
 *   - now - confirmedAt <= absolute limit (inclusive, the same way).
 *
 * @param array|null $state       $_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY], or null
 * @param int        $userID      The signed-in admin's userID
 * @param string     $sessionHash hash('sha256', <tblUserSessions token>) for this request
 * @param int        $now         Current Unix time
 * @param int        $idleMinutes Idle limit (clamped by adminReauthLimits())
 * @param int        $maxMinutes  Absolute limit (clamped by adminReauthLimits())
 * @return bool
 */
function adminReauthIsFresh(?array $state, int $userID, string $sessionHash, int $now, int $idleMinutes, int $maxMinutes): bool
{
    if ($state === null) {
        return false;
    }

    foreach (['userID', 'sessionHash', 'confirmedAt', 'lastUsedAt'] as $requiredKey) {
        if (!array_key_exists($requiredKey, $state)) {
            return false;
        }
    }

    if (!is_int($state['userID']) || !is_int($state['confirmedAt']) || !is_int($state['lastUsedAt']) || !is_string($state['sessionHash'])) {
        return false;
    }

    if ($userID <= 0 || $state['userID'] !== $userID) {
        return false;
    }

    // 🔗 Tied to the database session (plan §6.4): a new sign-in has a new
    //    tblUserSessions token, so its hash can never match.
    if ($sessionHash === '' || $state['sessionHash'] === '' || !hash_equals($state['sessionHash'], $sessionHash)) {
        return false;
    }

    $confirmedAt = $state['confirmedAt'];
    $lastUsedAt  = $state['lastUsedAt'];

    if ($confirmedAt > $now || $lastUsedAt > $now || $lastUsedAt < $confirmedAt) {
        return false;
    }

    $limits = adminReauthLimits($idleMinutes, $maxMinutes);

    if (($now - $lastUsedAt) > ($limits['idle'] * 60)) {
        return false;
    }

    if (($now - $confirmedAt) > ($limits['max'] * 60)) {
        return false;
    }

    return true;
}

/**
 * ⏳ How many seconds of editing are left before the next change asks for the
 *    password again. PURE. Returns 0 for a state that is not fresh.
 *
 * @param array|null $state       See adminReauthIsFresh()
 * @param int        $userID      See adminReauthIsFresh()
 * @param string     $sessionHash See adminReauthIsFresh()
 * @param int        $now         See adminReauthIsFresh()
 * @param int        $idleMinutes See adminReauthIsFresh()
 * @param int        $maxMinutes  See adminReauthIsFresh()
 * @return int Seconds left (0 when locked)
 */
function adminReauthSecondsLeft(?array $state, int $userID, string $sessionHash, int $now, int $idleMinutes, int $maxMinutes): int
{
    if (!adminReauthIsFresh($state, $userID, $sessionHash, $now, $idleMinutes, $maxMinutes)) {
        return 0;
    }

    $limits    = adminReauthLimits($idleMinutes, $maxMinutes);
    $idleLeft  = ($limits['idle'] * 60) - ($now - (int) $state['lastUsedAt']);
    $totalLeft = ($limits['max'] * 60) - ($now - (int) $state['confirmedAt']);

    return max(0, min($idleLeft, $totalLeft));
}

/**
 * 🧮 After one more wrong password on the confirm page, what happens? PURE.
 *
 * @param int $failuresIncludingThisOne Wrong passwords in this session, counting this one
 * @return string 'retry' (show the form again) or 'lockout' (sign the admin out)
 */
function adminReauthFailureOutcome(int $failuresIncludingThisOne): string
{
    if ($failuresIncludingThisOne >= CUERCODE_ADMIN_REAUTH_MAX_FAILURES) {
        return 'lockout';
    }

    return 'retry';
}

// ==============================================================================
// 🧠 PURE: safe places to go next, and same-site checks
// ==============================================================================

/**
 * 🔗 A safe admin path to redirect to after a password confirmation (plan
 *    §6.4, security checklist S10). PURE.
 *
 * Accepted only when ALL of these hold, both for the value as given and for
 * the value with %-escapes decoded once (so "%2F%2F", "%5C" and "%3A" cannot
 * sneak the same tricks past):
 *   - it is "/admin/" or starts with "/admin/";
 *   - no "//" anywhere (a browser reads "//host" as another site);
 *   - no "\" anywhere (some browsers read "/\host" as another site);
 *   - no ":" anywhere (no "https:", "javascript:" and the like);
 *   - no control characters (no line breaks that could add a header);
 *   - no "." or ".." path segments (cannot climb out of /admin/);
 *   - at most 512 characters.
 * Anything else gives $default.
 *
 * @param mixed  $raw     The untrusted value (usually from a form or query)
 * @param string $default The safe fallback
 * @return string
 */
function adminSafeNextPath(mixed $raw, string $default = '/admin/'): string
{
    if (!is_string($raw) || $raw === '') {
        return $default;
    }

    if (strlen($raw) > CUERCODE_ADMIN_NEXT_PATH_MAX_LENGTH) {
        return $default;
    }

    $decoded = rawurldecode($raw);

    foreach ([$raw, $decoded] as $candidate) {
        if ($candidate !== '/admin/' && !str_starts_with($candidate, '/admin/')) {
            return $default;
        }

        if (str_contains($candidate, '//') || str_contains($candidate, '\\') || str_contains($candidate, ':')) {
            return $default;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
            return $default;
        }

        // 🧗 Only the path part matters for dot segments ("?a=.." is harmless).
        $pathPart = $candidate;
        $queryPosition = strpos($pathPart, '?');
        if ($queryPosition !== false) {
            $pathPart = substr($pathPart, 0, $queryPosition);
        }

        if (preg_match('#(^|/)\.{1,2}(/|$)#', $pathPart) === 1) {
            return $default;
        }
    }

    return $raw;
}

/**
 * 🌐 Is a browser "Origin" header this site's own? PURE (plan §6.3: defence in
 *    depth on top of the CSRF token).
 *
 * - No Origin header at all is allowed (older browsers and some form posts
 *   do not send one; the CSRF token still protects them).
 * - The literal "null" origin (sandboxed frames, some redirects) is refused.
 * - Otherwise its host (and port, when not the default for its scheme) must
 *   equal this request's Host header.
 * - The scheme: when the SERVER itself knows this request arrived over HTTPS
 *   ($requestIsHttps), an http:// Origin is a different origin (a page
 *   served over plain http) and is refused (independent review, Codex C2
 *   finding 3, 2026-11-25). When the server cannot tell - a proxy such as
 *   Cloudflare can end HTTPS and pass the request on over plain http - the
 *   scheme is not compared, as before, so the admin area keeps working there.
 *
 * @param string|null $origin         The Origin header, or null when absent
 * @param string      $host           The request's Host header (HTTP_HOST)
 * @param bool        $requestIsHttps True when the server received this request over HTTPS
 * @return bool
 */
function adminOriginIsAllowed(?string $origin, string $host, bool $requestIsHttps = false): bool
{
    if ($origin === null || trim($origin) === '') {
        return true;
    }

    $origin = trim($origin);

    if (strtolower($origin) === 'null') {
        return false;
    }

    $parts = parse_url($origin);
    if (!is_array($parts) || !isset($parts['scheme']) || !isset($parts['host'])) {
        return false;
    }

    $scheme = strtolower((string) $parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return false;
    }

    // 🔒 Codex C2-3: an HTTPS request cannot come from an http:// page of ours.
    if ($requestIsHttps && $scheme !== 'https') {
        return false;
    }

    $originHost = strtolower((string) $parts['host']);
    if (isset($parts['port'])) {
        $originPort = (int) $parts['port'];
        $isDefaultPort = false;
        if ($scheme === 'http' && $originPort === 80) {
            $isDefaultPort = true;
        }
        if ($scheme === 'https' && $originPort === 443) {
            $isDefaultPort = true;
        }
        if (!$isDefaultPort) {
            $originHost .= ':' . $originPort;
        }
    }

    $requestHost = strtolower(trim($host));
    if ($requestHost === '') {
        return false;
    }

    // 🔌 A Host header can carry the default port too ("site:443").
    if (str_ends_with($requestHost, ':80') || str_ends_with($requestHost, ':443')) {
        $requestHost = substr($requestHost, 0, (int) strrpos($requestHost, ':'));
    }

    return hash_equals($requestHost, $originHost);
}

// ==============================================================================
// 🧠 PURE: the audit trail (plan §6.7)
// ==============================================================================

/**
 * 📜 Every action name the audit log accepts (plan §6.7 - use exactly these).
 *    adminAuditBuildRow() refuses any other name, so a typo can never create
 *    a new, unsearchable kind of row.
 *
 * @return array<int, string>
 */
function adminAuditActionNames(): array
{
    return [
        'reauth.success', 'reauth.failed', 'reauth.lockout',
        'admin.grant', 'admin.revoke', 'admin.first_seen',
        'schema.migrate',
        // 🧾 Independent review (Codex C2 finding 2): written BEFORE an upgrade runs.
        'schema.migrate.started',
        'setting.update', 'setting.secret_set', 'setting.secret_replace', 'setting.secret_clear',
        // 🧪 #210 P3: a test site drops its own value and follows live again.
        'setting.use_live',
        'setting.test_graph', 'setting.test_email',
        // 🧾 Final review N-2: the row written BEFORE a test runs.
        'setting.test_graph.started', 'setting.test_email.started',
        // 🔗 #165: the Go2My.Link "Test connection" button (before and after).
        'setting.test_go2mylink', 'setting.test_go2mylink.started',
        // 🚫 #168: a dynamic code taken down (by an admin, or by the system
        //    after a link-safety hit or reports).
        'dynamic_code.suspend',
        // ↩️ #169: an admin lifts a suspension (reason and fresh password),
        //    and changes an abuse report's status.
        'dynamic_code.restore', 'abuse.report_update',
        // 🧹 #183 Medium 6: every open report about an unknown code dismissed at once.
        'abuse.report_bulk_dismiss',
        // 🤝 #185, decision 0053: a Global Admin grants or removes a member's
        //    trust; the system pauses it after too many failed links.
        'link_trust.update', 'link_trust.pause',
        // 🚩 Decision 0056: the system flags a member for a manual review; a
        //    Global Admin marks the flag reviewed.
        'link_trust.flag', 'link_trust.flag_review',
        // 🧊 Decision 0059 (#193): a Global Admin ends a code's cooling-off early.
        'dynamic_code.cooling_off_end',
        // 🧑‍🔧 #209: a Global Admin looks a held code up again, confirms it
        //    (only when the look-up proves it CueRCode's) or marks it not made.
        'dynamic_code.held_check', 'dynamic_code.held_confirm', 'dynamic_code.held_not_made',
        'plan.create', 'plan.update', 'plan.update_reduction', 'plan.new_version', 'plan.retire', 'plan.restore', 'plan.delete', 'plan.use_live',
        'price.create', 'price.update', 'price.retire', 'price.delete',
        'entitlement.update', 'apikeys.resync',
        'discount.create', 'discount.update', 'discount.disable', 'discount.eligibility_grant', 'discount.eligibility_revoke',
        'customer.lookup',
        'deal.create', 'deal.start', 'deal.update', 'deal.end',
        'payg.pack_create', 'payg.pack_update', 'payg.cap_update',
        // 🧪 #210 P8: a Global Admin (on live) marks a test account and ticks testers.
        'user.test_marks',
    ];
}

/**
 * 🔤 A value turned into something comparable: null stays null, true/false
 *    become "1"/"0", arrays become JSON, everything else becomes a string.
 *    So 1 and "1" (what MySQLi often returns) count as "unchanged".
 *
 * @param mixed $value Any value
 * @return string|null
 */
function adminAuditComparable(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }

    if (is_bool($value)) {
        if ($value) {
            return '1';
        }
        return '0';
    }

    if (is_array($value)) {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return '';
        }
        return $encoded;
    }

    if (is_scalar($value)) {
        return (string) $value;
    }

    return get_debug_type($value);
}

/**
 * 🤫 What happened to a secret, described WITHOUT the secret. PURE.
 *
 * @param mixed $old The stored value before (only tested for "empty or not" / "same or not")
 * @param mixed $new The value after
 * @return string|null 'set', 'replaced', 'cleared', or null when nothing changed
 */
function adminAuditSecretMarker(mixed $old, mixed $new): ?string
{
    $oldText = adminAuditComparable($old);
    $newText = adminAuditComparable($new);

    $oldEmpty = ($oldText === null || $oldText === '');
    $newEmpty = ($newText === null || $newText === '');

    if ($oldEmpty && $newEmpty) {
        return null;
    }

    if ($oldEmpty) {
        return 'set';
    }

    if ($newEmpty) {
        return 'cleared';
    }

    if (hash_equals($oldText, $newText)) {
        return null;
    }

    return 'replaced';
}

/**
 * 🧾 The "what changed" record for one audit row (plan §6.7). PURE.
 *
 * Lists only the fields whose value changed, as
 *   {"field": {"old": x, "new": y}}
 * EXCEPT a field named in $secretFields, which is written as
 *   {"field": {"secret": "set" | "replaced" | "cleared"}}
 * so a secret value can never reach the audit log, whatever the caller passes.
 *
 * @param array<string, mixed> $before       Field => value before the change
 * @param array<string, mixed> $after        Field => value after the change
 * @param array<int, string>   $secretFields Names of fields that hold secrets
 * @return array<string, array<string, mixed>>
 */
function adminAuditChanges(array $before, array $after, array $secretFields): array
{
    $changes = [];

    // 📋 Every field mentioned on either side, in a stable order.
    $fieldNames = [];
    foreach (array_keys($before) as $fieldName) {
        $fieldNames[(string) $fieldName] = true;
    }
    foreach (array_keys($after) as $fieldName) {
        $fieldNames[(string) $fieldName] = true;
    }

    $secretLookup = [];
    foreach ($secretFields as $secretField) {
        $secretLookup[(string) $secretField] = true;
    }

    foreach (array_keys($fieldNames) as $fieldName) {
        $oldValue = null;
        if (array_key_exists($fieldName, $before)) {
            $oldValue = $before[$fieldName];
        }

        $newValue = null;
        if (array_key_exists($fieldName, $after)) {
            $newValue = $after[$fieldName];
        }

        if (isset($secretLookup[$fieldName])) {
            $marker = adminAuditSecretMarker($oldValue, $newValue);
            if ($marker !== null) {
                $changes[$fieldName] = ['secret' => $marker];
            }
            continue;
        }

        if (adminAuditComparable($oldValue) === adminAuditComparable($newValue)) {
            continue;
        }

        $changes[$fieldName] = ['old' => $oldValue, 'new' => $newValue];
    }

    return $changes;
}

/**
 * 📦 Encode a changes array for the changesJSON column. PURE.
 *
 * Over CUERCODE_ADMIN_AUDIT_CHANGES_MAX_BYTES (60 KB) the record is replaced
 * by a short marker that still names the changed fields (as many as fit), so
 * the row is never lost and never breaks the column.
 *
 * @param array $changes From adminAuditChanges() (or a hand-built equivalent)
 * @return string|null JSON text, or null when there is nothing to record
 */
function adminAuditEncodeChanges(array $changes): ?string
{
    if ($changes === []) {
        return null;
    }

    $flags   = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $encoded = json_encode($changes, $flags);

    if (is_string($encoded) && strlen($encoded) <= CUERCODE_ADMIN_AUDIT_CHANGES_MAX_BYTES) {
        return $encoded;
    }

    // ✂️ Too big (or not encodable): keep the field names only.
    $marker = ['_truncated' => true, 'fields' => []];
    $budget = CUERCODE_ADMIN_AUDIT_CHANGES_MAX_BYTES - 200;
    $used   = 0;

    foreach (array_keys($changes) as $fieldName) {
        $name = mb_substr((string) $fieldName, 0, 100);
        $used += strlen($name) + 4;
        if ($used > $budget) {
            break;
        }
        $marker['fields'][] = $name;
    }

    $markerJson = json_encode($marker, $flags);
    if ($markerJson === false) {
        return '{"_truncated":true,"fields":[]}';
    }

    return $markerJson;
}

/**
 * ✂️ Trim a text value to a column length (characters), or null when empty.
 *
 * @param mixed $value     Any value
 * @param int   $maxLength Column length in characters
 * @return string|null
 */
function adminAuditShortText(mixed $value, int $maxLength): ?string
{
    if ($value === null) {
        return null;
    }

    if (!is_scalar($value)) {
        return null;
    }

    $text = trim((string) $value);

    // 🧽 No control characters in the log (no forged line breaks).
    $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

    if ($text === '') {
        return null;
    }

    return mb_substr($text, 0, $maxLength);
}

/**
 * 🧱 Check and tidy one audit entry into the exact columns of
 *    tblAdminAuditLog. PURE. Returns null (nothing is written) when the entry
 *    is not acceptable: an unknown action or actor type, a missing label or
 *    entity type, or an unknown outcome.
 *
 * @param array $entry Keys: actorType ('admin'|'cli'|'system'), actorUserID (int|null),
 *                     actorLabel, action, entityType, entityKey (optional),
 *                     outcome ('success'|'refused'|'failed', default 'success'),
 *                     changes (array, optional), reason (optional),
 *                     requestIP (optional), userAgent (optional)
 * @return array|null Column => value, ready to bind
 */
function adminAuditBuildRow(array $entry): ?array
{
    $actorType = '';
    if (isset($entry['actorType']) && is_string($entry['actorType'])) {
        $actorType = $entry['actorType'];
    }
    if (!in_array($actorType, ['admin', 'cli', 'system'], true)) {
        return null;
    }

    $action = '';
    if (isset($entry['action']) && is_string($entry['action'])) {
        $action = $entry['action'];
    }
    if (!in_array($action, adminAuditActionNames(), true)) {
        return null;
    }

    $outcome = 'success';
    if (isset($entry['outcome'])) {
        $outcome = (string) $entry['outcome'];
    }
    if (!in_array($outcome, ['success', 'refused', 'failed'], true)) {
        return null;
    }

    $actorLabel = null;
    if (isset($entry['actorLabel'])) {
        $actorLabel = adminAuditShortText($entry['actorLabel'], 255);
    }
    if ($actorLabel === null) {
        return null;
    }

    $entityType = null;
    if (isset($entry['entityType'])) {
        $entityType = adminAuditShortText($entry['entityType'], 50);
    }
    if ($entityType === null) {
        return null;
    }

    $actorUserID = null;
    if (isset($entry['actorUserID']) && is_int($entry['actorUserID']) && $entry['actorUserID'] > 0) {
        $actorUserID = $entry['actorUserID'];
    }

    $entityKey = null;
    if (isset($entry['entityKey'])) {
        $entityKey = adminAuditShortText($entry['entityKey'], 100);
    }

    $changesJson = null;
    if (isset($entry['changes']) && is_array($entry['changes'])) {
        $changesJson = adminAuditEncodeChanges($entry['changes']);
    }

    $reason = null;
    if (isset($entry['reason'])) {
        $reason = adminAuditShortText($entry['reason'], 500);
    }

    $requestIP = null;
    if (isset($entry['requestIP'])) {
        $requestIP = adminAuditShortText($entry['requestIP'], 45);
    }

    $userAgent = null;
    if (isset($entry['userAgent'])) {
        $userAgent = adminAuditShortText($entry['userAgent'], 500);
    }

    return [
        'actorUserID' => $actorUserID,
        'actorType'   => $actorType,
        'actorLabel'  => $actorLabel,
        'action'      => $action,
        'entityType'  => $entityType,
        'entityKey'   => $entityKey,
        'outcome'     => $outcome,
        'changesJSON' => $changesJson,
        'reason'      => $reason,
        'requestIP'   => $requestIP,
        'userAgent'   => $userAgent,
    ];
}

// ==============================================================================
// 🧠 PURE: dates and time zones (plan §8.4)
// ==============================================================================
// Stored values are ALWAYS UTC (the database session runs in UTC). The admin
// area shows and accepts UK time (the admin_display_timezone setting). Every
// conversion names its time zone explicitly - never date()/strtotime() with
// PHP's global zone, which bootstrap.php sets from a different setting.
// ==============================================================================

/**
 * 🌍 Is this a time zone name PHP knows (for example "Europe/London", "UTC")?
 *
 * @param string $timezone Candidate name
 * @return bool
 */
function adminTimezoneIsValid(string $timezone): bool
{
    if ($timezone === '') {
        return false;
    }

    return in_array($timezone, \DateTimeZone::listIdentifiers(), true);
}

/**
 * 🏷️ The words shown after a time, for example "UK time". PURE.
 *
 * @param string $timezone Time zone name
 * @return string
 */
function adminTimezoneLabel(string $timezone): string
{
    if ($timezone === 'Europe/London') {
        return 'UK time';
    }

    if ($timezone === 'UTC') {
        return 'UTC';
    }

    return $timezone . ' time';
}

/**
 * 🔁 Is this local wall-clock time ambiguous (it happens twice, when the
 *    clocks go back)? Checks the instants up to two hours either side, in
 *    15-minute steps, which covers every real clock change (30, 60 and 120
 *    minutes). PURE.
 *
 * @param string        $localText "Y-m-d H:i:s" as typed
 * @param int           $timestamp The instant PHP chose for it
 * @param \DateTimeZone $zone      The zone it was typed in
 * @return int|null The OTHER instant with the same wall-clock time, or null if unique
 */
function adminLocalTimeOtherInstant(string $localText, int $timestamp, \DateTimeZone $zone): ?int
{
    for ($offset = -7200; $offset <= 7200; $offset += 900) {
        if ($offset === 0) {
            continue;
        }

        $candidate = (new \DateTimeImmutable('@' . ($timestamp + $offset)))->setTimezone($zone);
        if ($candidate->format('Y-m-d H:i:s') === $localText) {
            return $timestamp + $offset;
        }
    }

    return null;
}

/**
 * 🕰️ Check a typed local date (and optional time) and convert it to UTC.
 *    PURE (plan §8.4).
 *
 * Accepts "YYYY-MM-DD", "YYYY-MM-DD HH:MM", "YYYY-MM-DDTHH:MM" (what an
 * <input type="datetime-local"> sends) and the same with ":SS". A date with
 * no time means 00:00:00 for a start and 23:59:59 for an end.
 *
 * Problems, in plain words for the caller to show:
 *   - 'invalid'     not a real date/time in that shape;
 *   - 'timezone'    the time zone name is not one PHP knows;
 *   - 'nonexistent' the clocks went forward over it (for example 01:30 on the
 *                   last Sunday of March in the UK) - suggestion = the first
 *                   valid time after it;
 *   - 'ambiguous'   it happens twice because the clocks went back (for
 *                   example 01:30 on the last Sunday of October in the UK) -
 *                   suggestion = the first time after the repeated hour.
 *
 * @param string $local    The typed value
 * @param string $timezone The zone it was typed in (for example "Europe/London")
 * @param bool   $endOfDay True for an END date (a bare date means 23:59:59)
 * @return array{ok: bool, utc: string|null, problem: string, suggestion: string|null}
 *         utc is "Y-m-d H:i:s" in UTC; suggestion is "Y-m-d H:i:s" in the local zone
 */
function adminLocalTimeCheck(string $local, string $timezone, bool $endOfDay): array
{
    $result = ['ok' => false, 'utc' => null, 'problem' => 'invalid', 'suggestion' => null];

    if (!adminTimezoneIsValid($timezone)) {
        $result['problem'] = 'timezone';
        return $result;
    }

    $local = trim($local);
    $matches = [];

    if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $local, $matches) === 1) {
        if ($endOfDay) {
            $timePart = '23:59:59';
        } else {
            $timePart = '00:00:00';
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
    } elseif (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})[ T]([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?$/', $local, $matches) === 1) {
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = 0;
        if (isset($matches[6]) && $matches[6] !== '') {
            $second = (int) $matches[6];
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return $result;
        }
        $timePart = sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    } else {
        return $result;
    }

    if ($year < 1970 || $year > 9999 || !checkdate($month, $day, $year)) {
        return $result;
    }

    $localText = sprintf('%04d-%02d-%02d', $year, $month, $day) . ' ' . $timePart;
    $zone      = new \DateTimeZone($timezone);
    $dateTime  = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localText, $zone);

    if ($dateTime === false) {
        return $result;
    }

    // ⏩ Spring forward: PHP quietly moves a missing time on by the size of
    //    the jump (01:30 → 02:30); converting back shows it. The FIRST valid
    //    time after the gap is the moment the clocks changed (02:00), found
    //    from the zone's own list of clock changes.
    if ($dateTime->format('Y-m-d H:i:s') !== $localText) {
        $result['problem']    = 'nonexistent';
        $result['suggestion'] = $dateTime->format('Y-m-d H:i:s');

        $movedTimestamp = $dateTime->getTimestamp();
        $transitions    = $zone->getTransitions($movedTimestamp - 10800, $movedTimestamp);
        if (is_array($transitions) && count($transitions) > 1) {
            $lastChange = $transitions[count($transitions) - 1];
            if (isset($lastChange['ts']) && (int) $lastChange['ts'] > $movedTimestamp - 10800) {
                $result['suggestion'] = (new \DateTimeImmutable('@' . (int) $lastChange['ts']))->setTimezone($zone)->format('Y-m-d H:i:s');
            }
        }

        return $result;
    }

    // ⏪ Fall back: the same wall-clock time at two different instants.
    $timestamp = $dateTime->getTimestamp();
    $otherInstant = adminLocalTimeOtherInstant($localText, $timestamp, $zone);
    if ($otherInstant !== null) {
        $result['problem'] = 'ambiguous';

        // 🔎 Step forward a minute at a time from the LATER instant until the
        //    wall-clock time is no longer repeated (at most three hours).
        $probe = max($timestamp, $otherInstant);
        for ($step = 0; $step < 180; $step++) {
            $probe += 60;
            $probeLocal = (new \DateTimeImmutable('@' . $probe))->setTimezone($zone)->format('Y-m-d H:i:s');
            if (adminLocalTimeOtherInstant($probeLocal, $probe, $zone) === null) {
                $result['suggestion'] = $probeLocal;
                break;
            }
        }

        return $result;
    }

    $result['ok']      = true;
    $result['problem'] = '';
    $result['utc']     = $dateTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    return $result;
}

/**
 * 🕰️ Local (typed) date/time → UTC "Y-m-d H:i:s", or null when it cannot be
 *    used (see adminLocalTimeCheck() for why). PURE (plan §8.4).
 *
 * Examples (Europe/London): end 2026-12-31 → "2026-12-31 23:59:59" (GMT);
 * end 2027-06-30 → "2027-06-30 22:59:59" (British Summer Time).
 *
 * @param string $local    The typed value
 * @param string $timezone The zone it was typed in
 * @param bool   $endOfDay True for an END date
 * @return string|null
 */
function adminLocalToUtc(string $local, string $timezone, bool $endOfDay): ?string
{
    $check = adminLocalTimeCheck($local, $timezone, $endOfDay);

    if ($check['ok'] !== true) {
        return null;
    }

    return $check['utc'];
}

/**
 * 🕰️ UTC "Y-m-d H:i:s" (a database value) → the same instant as local
 *    "Y-m-d H:i:s". PURE. Returns '' for anything that is not a valid UTC
 *    date-time or an unknown zone (never a guess).
 *
 * @param string $utc      Stored value
 * @param string $timezone Zone to show it in
 * @return string
 */
function adminUtcToLocal(string $utc, string $timezone): string
{
    if (!adminTimezoneIsValid($timezone)) {
        return '';
    }

    $utc = trim($utc);
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $utc) !== 1) {
        return '';
    }

    $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
    if ($dateTime === false || $dateTime->format('Y-m-d H:i:s') !== $utc) {
        return '';
    }

    return $dateTime->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d H:i:s');
}

/**
 * 🗓️ A stored UTC value written for people, for example "5 Oct 2026, 14:02".
 *    PURE. '' when the value cannot be read.
 *
 * @param string|null $utc      Stored value (null = nothing to show)
 * @param string      $timezone Zone to show it in
 * @return string
 */
function adminFormatUtcForDisplay(?string $utc, string $timezone): string
{
    if ($utc === null) {
        return '';
    }

    $local = adminUtcToLocal($utc, $timezone);
    if ($local === '') {
        return '';
    }

    $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new \DateTimeZone($timezone));
    if ($dateTime === false) {
        return '';
    }

    return $dateTime->format('j M Y, H:i');
}

/**
 * ⏰ A Unix time written as a local clock time, for example "14:32". PURE.
 *
 * @param int    $timestamp Unix time
 * @param string $timezone  Zone to show it in (falls back to UTC if unknown)
 * @return string
 */
function adminFormatClockTime(int $timestamp, string $timezone): string
{
    if (!adminTimezoneIsValid($timezone)) {
        $timezone = 'UTC';
    }

    return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone($timezone))->format('H:i');
}

// ==============================================================================
// 🧠 PURE: the command-line tool's options and decisions (plan §6.2)
// ==============================================================================

/**
 * 🙈 An email address partly hidden, for example "o***r@example.com", for
 *    the `list` command (plan §6.2). PURE. The domain is kept so the operator
 *    can still tell accounts apart.
 *
 * @param string $email Address
 * @return string
 */
function adminMaskEmail(string $email): string
{
    $email = trim($email);
    $atPosition = strrpos($email, '@');

    if ($atPosition === false || $atPosition === 0) {
        return '***';
    }

    $localPart = substr($email, 0, $atPosition);
    $domain    = substr($email, $atPosition + 1);

    if (mb_strlen($localPart) <= 2) {
        $maskedLocal = mb_substr($localPart, 0, 1) . '***';
    } else {
        $maskedLocal = mb_substr($localPart, 0, 1) . '***' . mb_substr($localPart, -1);
    }

    return $maskedLocal . '@' . $domain;
}

/**
 * 📧 Tidy an email address the way registration stores it (trimmed, lower
 *    case), or '' when it is not a plausible address. PURE.
 *
 * @param string $email Typed address
 * @return string
 */
function adminNormaliseEmail(string $email): string
{
    $email = mb_strtolower(trim($email));

    if ($email === '' || mb_strlen($email) > 255) {
        return '';
    }

    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return '';
    }

    return $email;
}

/**
 * 🧾 Read the command line of admin_access.php. PURE.
 *
 *   grant  <email> [--activate] [--yes]
 *   revoke <email> [--yes]
 *   first-admin <email>   (#210: takes no options - everything else is typed)
 *   list
 *   --help | -h | help
 *
 * @param array<int, string> $argv Full argv (argv[0] is the script name)
 * @return array{ok: bool, command: string, email: string, activate: bool, yes: bool, error: string}
 */
function adminCliParseArgs(array $argv): array
{
    $result = ['ok' => false, 'command' => '', 'email' => '', 'activate' => false, 'yes' => false, 'error' => ''];

    $arguments  = array_values(array_slice($argv, 1));
    $positional = [];

    foreach ($arguments as $argument) {
        $argument = (string) $argument;

        if ($argument === '--help' || $argument === '-h') {
            $result['ok'] = true;
            $result['command'] = 'help';
            return $result;
        } elseif ($argument === '--activate') {
            $result['activate'] = true;
        } elseif ($argument === '--yes') {
            $result['yes'] = true;
        } elseif (str_starts_with($argument, '-')) {
            // 🤐 Repeat only the option's NAME, never a value after "=": a
            //    mistaken "--password=..." must not be printed back on screen
            //    (there is no such option - decision 0010).
            $optionName = $argument;
            $equalsAt = strpos($argument, '=');
            if ($equalsAt !== false) {
                $optionName = substr($argument, 0, $equalsAt) . '=...';
            }
            $result['error'] = 'Unknown option: ' . adminCliSafeEcho($optionName);
            return $result;
        } else {
            $positional[] = $argument;
        }
    }

    if ($positional === []) {
        $result['error'] = 'Say what to do: grant, list, revoke or first-admin.';
        return $result;
    }

    $command = strtolower($positional[0]);

    if ($command === 'help') {
        $result['ok'] = true;
        $result['command'] = 'help';
        return $result;
    }

    if ($command === 'list') {
        if (count($positional) !== 1) {
            $result['error'] = 'list takes no email address.';
            return $result;
        }
        if ($result['activate'] || $result['yes']) {
            $result['error'] = 'list takes no options.';
            return $result;
        }
        $result['ok'] = true;
        $result['command'] = 'list';
        return $result;
    }

    if ($command !== 'grant' && $command !== 'revoke' && $command !== 'first-admin') {
        $result['error'] = 'Unknown command: ' . adminCliSafeEcho($positional[0]) . ' (use grant, list, revoke or first-admin).';
        return $result;
    }

    if (count($positional) !== 2) {
        $result['error'] = $command . ' needs exactly one email address.';
        return $result;
    }

    // 🆕 #210: first-admin takes no options. The name, the email address
    //    again and the password are always typed at the keyboard, so there is
    //    nothing to switch on or skip.
    if ($command === 'first-admin' && ($result['activate'] || $result['yes'])) {
        $result['error'] = 'first-admin takes no options: you type your name, the email address again and the new password when asked.';
        return $result;
    }

    if ($command === 'revoke' && $result['activate']) {
        $result['error'] = '--activate only goes with grant.';
        return $result;
    }

    $email = adminNormaliseEmail($positional[1]);
    if ($email === '') {
        $result['error'] = 'That does not look like an email address.';
        return $result;
    }

    $result['ok'] = true;
    $result['command'] = $command;
    $result['email'] = $email;

    return $result;
}

/**
 * 🧽 Make an untrusted command-line word safe to print back (no control
 *    characters, at most 60 characters). PURE.
 *
 * @param string $text Untrusted text
 * @return string
 */
function adminCliSafeEcho(string $text): string
{
    $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/', '?', $text);

    return mb_substr($clean, 0, 60);
}

/**
 * 📖 The help text of admin_access.php.
 *
 * @return array<int, string> Lines
 */
function adminCliUsage(): array
{
    return [
        'CueRCode Global Admin access (command line only)',
        '',
        'Usage:',
        '  php admin_access.php grant <email> [--activate] [--yes]',
        '      Make an existing account a Global Admin.',
        '      --activate  REQUIRED for an account that is not yet active with a checked',
        '                  email address (the grant is refused without it). It marks the',
        '                  account active and its email as checked',
        '                  (for the very first admin, before email sending works).',
        '                  If the account is still waiting for its email check, you',
        '                  must type a NEW password for it (hidden, twice) and every',
        '                  earlier sign-in, API key and linked sign-in is removed.',
        '                  This needs a real terminal; there is no option to give',
        '                  the password any other way (decision 0010).',
        '                  Any verification or password-reset email still waiting to be',
        '                  sent to that account is cancelled (it would only point at an',
        '                  account that is already verified).',
        '      --yes       do not ask you to type the email address again',
        '  php admin_access.php list',
        '      List the Global Admins (email addresses partly hidden).',
        '  php admin_access.php revoke <email> [--yes]',
        '      Remove Global Admin access. The last Global Admin cannot be removed.',
        '  php admin_access.php first-admin <email>',
        '      Make a NEW account for that email address and make it the first Global',
        '      Admin. Works only while no account holds the Global Admin role, on any',
        '      copy of the site (live, alpha, beta or rc). You type your name, the',
        '      email address again and a new password (hidden, twice) in a real',
        '      terminal. No email is needed: the address is marked as checked.',
        '  php admin_access.php --help',
        '',
        'For grant and revoke the account must already exist (sign up at /register/',
        'first), must have a password, and must not be suspended or deleted.',
        '',
        'Exit codes:',
        '  0  done (or nothing needed doing)',
        '  1  failed - a database problem; nothing was half-done, so run it again',
        '  2  refused - see the message (nothing was changed)',
    ];
}

/**
 * ✅ Does the re-typed confirmation match the email? PURE. Case and the
 *    spaces at either end do not matter.
 *
 * @param string|false $typed What the operator typed (false = nothing could be read)
 * @param string       $email The normalised email from the command line
 * @return bool
 */
function adminCliConfirmationMatches(string|false $typed, string $email): bool
{
    if ($typed === false || $email === '') {
        return false;
    }

    return hash_equals($email, mb_strtolower(trim($typed)));
}

/**
 * 🚦 Decide what `grant` may do with the account(s) found for an email
 *    (plan §6.2). PURE.
 *
 * 🔐 Decision 0010 (docs/decisions/0010-first-admin-activation-sets-a-new-password.md):
 *    when --activate would mark an email address as checked that nobody has
 *    proved, 'resetsPassword' is true. A stranger can register with the
 *    owner's email before the owner does (the sign-up page answers the same
 *    either way), so that account's password, sessions and keys may belong to
 *    the stranger. The operator must then type a NEW password, and every
 *    earlier way into the account is removed, in the same transaction as the
 *    role change. 'resetsPassword' always equals 'activates': both are true
 *    exactly when the account is 'pending' or has no checked email, and
 *    --activate was given. An active account with a checked email is never
 *    reset.
 *
 * @param array<int, array> $rows     Accounts with that email (keys userID, roleID,
 *                                    status, emailVerifiedAt, hasPassword)
 * @param bool              $activate --activate was given
 * @return array{outcome: string, code: string, message: string, activates: bool, resetsPassword: bool, warnings: array<int, string>}
 *         outcome 'grant' (change something), 'nothing' (already done) or 'refuse'
 */
function adminGrantDecision(array $rows, bool $activate): array
{
    $decision = ['outcome' => 'refuse', 'code' => '', 'message' => '', 'activates' => false, 'resetsPassword' => false, 'warnings' => []];

    if (count($rows) === 0) {
        $decision['code']    = 'unknown_email';
        $decision['message'] = 'No account has that email address. Sign up at /register/ first, then run this again.';
        return $decision;
    }

    if (count($rows) > 1) {
        $decision['code']    = 'ambiguous_email';
        $decision['message'] = 'More than one account has that email address, so nothing was changed. Check tblUsers by hand.';
        return $decision;
    }

    $row    = $rows[0];
    $status = '';
    if (isset($row['status'])) {
        $status = (string) $row['status'];
    }

    if ($status !== 'pending' && $status !== 'active') {
        $decision['code']    = 'bad_status';
        $decision['message'] = 'That account is ' . adminCliSafeEcho($status) . ', so it cannot be made a Global Admin.';
        return $decision;
    }

    $hasPassword = false;
    if (isset($row['hasPassword']) && (int) $row['hasPassword'] === 1) {
        $hasPassword = true;
    }

    if (!$hasPassword) {
        $decision['code']    = 'no_password';
        $decision['message'] = 'That account has no password (it signs in with Microsoft or Google only). A Global Admin needs a password to confirm changes. Set one with "Forgot password" first.';
        return $decision;
    }

    $isVerified = (isset($row['emailVerifiedAt']) && trim((string) $row['emailVerifiedAt']) !== '');
    $needsActivation = ($status !== 'active' || !$isVerified);
    $alreadyAdmin = (array_key_exists('roleID', $row) && adminRoleIsGlobalAdmin($row['roleID']));

    if ($needsActivation && $activate) {
        $decision['activates'] = true;
        // 🔐 Decision 0010: vouching for an unproved email = a new password.
        $decision['resetsPassword'] = true;
    }

    // 🛑 Review fix I1: an account whose email address has not been proved
    //    must NEVER be given the Global Admin role without the new-password
    //    step of decision 0010. Without --activate that step cannot happen, so
    //    the grant is refused outright (it used to go ahead with a warning,
    //    leaving a pending account that a stranger's password could reach the
    //    moment it was activated by an ordinary email link).
    if ($needsActivation && !$activate) {
        $decision['code']    = 'needs_activation';
        $decision['message'] = 'Nothing was changed: this account is not active with a checked email address yet. Add --activate: you will then type a NEW password for it and every earlier way into it will be removed (decision 0010).';
        return $decision;
    }

    if ($alreadyAdmin && !$decision['activates']) {
        $decision['outcome'] = 'nothing';
        $decision['code']    = 'already_admin';
        $decision['message'] = 'That account is already a Global Admin. Nothing was changed.';
        return $decision;
    }

    $decision['outcome'] = 'grant';
    $decision['code']    = 'ok';
    if ($alreadyAdmin) {
        $decision['message'] = 'Already a Global Admin; the account will be activated.';
    } else {
        $decision['message'] = 'The account will be made a Global Admin.';
    }

    if ($decision['resetsPassword']) {
        $decision['message'] .= ' Its email address has not been checked yet, so you will set a NEW password for it and every earlier way into it will be removed (decision 0010).';
    }

    return $decision;
}

/**
 * 🧽 Make text from the DATABASE safe to print on a terminal. PURE.
 *
 * A display name is typed by whoever registered - possibly a stranger - so
 * it must not be able to move the cursor, clear the screen, recolour text or
 * reverse the direction of the line (all of which a terminal does for
 * control and formatting characters). Removes every control character
 * (including the "C1" ones some terminals obey), every invisible formatting
 * character (including right-to-left overrides) and line/paragraph
 * separators; text that is not valid UTF-8 keeps its plain ASCII letters
 * only. Each removed run becomes "?".
 *
 * @param mixed $value     Any value (non-text gives '')
 * @param int   $maxLength Most characters to keep ("..." is added when cut)
 * @return string
 */
function adminCliSafeDisplay(mixed $value, int $maxLength = 100): string
{
    if ($value === null || !is_scalar($value)) {
        return '';
    }

    $text = (string) $value;

    // 🔤 Not valid UTF-8: keep printable ASCII only.
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = (string) preg_replace('/[^\x20-\x7E]+/', '?', $text);
    }

    // @see https://www.php.net/manual/en/regexp.reference.unicode.php
    $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '?', $text);
    if (!is_string($clean)) {
        $clean = (string) preg_replace('/[^\x20-\x7E]+/', '?', $text);
    }

    $clean = trim($clean);

    if ($maxLength > 0 && mb_strlen($clean) > $maxLength) {
        $clean = mb_substr($clean, 0, $maxLength) . '...';
    }

    return $clean;
}

/**
 * 🪪 What `grant` shows about the account BEFORE asking for confirmation
 *    (decision 0010). PURE.
 *
 * The registration time is the operator's best clue that somebody else
 * registered with their email address first, so it is always shown, with
 * its time zone (the database runs in UTC). When the grant will reset the
 * password, the lines end with the warning and with what is about to happen.
 *
 * @param array $row      The one account row (email, displayName, createdAt, status, emailVerifiedAt)
 * @param array $decision From adminGrantDecision()
 * @return array<int, string> Lines to print, in order
 */
function adminGrantPreviewLines(array $row, array $decision): array
{
    $email = '';
    if (isset($row['email'])) {
        $email = adminCliSafeDisplay($row['email'], 255);
    }

    $displayName = '';
    if (isset($row['displayName'])) {
        $displayName = adminCliSafeDisplay($row['displayName'], 100);
    }
    if ($displayName === '') {
        $displayName = '(none given)';
    }

    $createdAt = '(unknown)';
    if (isset($row['createdAt']) && is_string($row['createdAt'])) {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['createdAt']) === 1) {
            $createdAt = $row['createdAt'] . ' UTC';
        } else {
            $createdAt = adminCliSafeDisplay($row['createdAt'], 40);
        }
    }

    $status = '';
    if (isset($row['status'])) {
        $status = adminCliSafeDisplay($row['status'], 20);
    }
    if (isset($row['emailVerifiedAt']) && trim((string) $row['emailVerifiedAt']) !== '') {
        $status .= ', email address checked';
    } else {
        $status .= ', email address NOT checked yet';
    }

    $lines = [
        '  Email address:  ' . $email,
        '  Display name:   ' . $displayName,
        '  Registered at:  ' . $createdAt,
        '  Status now:     ' . $status,
    ];

    if (isset($decision['resetsPassword']) && $decision['resetsPassword'] === true) {
        $lines[] = 'WARNING: if you did not register this account at that time, stop now (press Ctrl+C).'
            . ' Someone else may have signed up with your email address.';
        $lines[] = 'Because this account has not proved its email address, you will now type a NEW password for it.'
            . ' Its old password will stop working, and every earlier sign-in, API key, password-reset link,'
            . ' linked Microsoft/Google sign-in and passkey will be removed (decision 0010).';
    }

    return $lines;
}

/**
 * 📏 The password rules, in words, for the command line. PURE.
 *
 * @param int $minLength Fewest characters allowed
 * @return string
 */
function adminCliPasswordRulesText(int $minLength): string
{
    $maxLength = 256;
    if (defined('CUERCODE_PASSWORD_MAX_LENGTH')) {
        $maxLength = (int) CUERCODE_PASSWORD_MAX_LENGTH;
    }

    return 'The new password needs at least ' . $minLength . ' characters (at most ' . $maxLength . '),'
        . ' must not be a common password and must not be one character repeated. Your typing will not be shown.';
}

/**
 * ✂️ One typed line without its line ending (spaces are KEPT - the sign-up
 *    page does not trim passwords either). PURE.
 *
 * @param string|false $line What fgets() returned (false = the input ended)
 * @return string|null Null when nothing could be read
 */
function adminCliStripLineEnding(#[\SensitiveParameter] string|false $line): ?string
{
    if ($line === false) {
        return null;
    }

    if (str_ends_with($line, "\n")) {
        $line = substr($line, 0, -1);
    }

    if (str_ends_with($line, "\r")) {
        $line = substr($line, 0, -1);
    }

    return $line;
}

/**
 * ✅ Is the new password, typed twice, acceptable? PURE (uses the site's own
 *    rules, validatePasswordPolicy() in fn_password.php - the same check as
 *    sign-up and "Forgot password").
 *
 * The answer never contains the password.
 *
 * @param string|null $first     First typing (null = nothing could be read)
 * @param string|null $second    Second typing
 * @param int         $minLength Fewest characters allowed (password_min_length)
 * @return array{ok: bool, error: string}
 */
function adminCliNewPasswordCheck(
    #[\SensitiveParameter] ?string $first,
    #[\SensitiveParameter] ?string $second,
    int $minLength
): array {
    if ($first === null || $second === null) {
        return ['ok' => false, 'error' => 'Nothing could be read (the input ended).'];
    }

    if (!hash_equals($first, $second)) {
        return ['ok' => false, 'error' => 'The two passwords did not match.'];
    }

    // 🛑 Fail closed: without the site's rules, no password is accepted.
    if (!function_exists('validatePasswordPolicy')) {
        return ['ok' => false, 'error' => 'The password rules could not be loaded, so no password can be set.'];
    }

    $policy = validatePasswordPolicy($first, $minLength);

    if (!isset($policy['valid']) || $policy['valid'] !== true) {
        $error = 'That password is not allowed.';
        if (isset($policy['error']) && is_string($policy['error']) && $policy['error'] !== '') {
            $error = $policy['error'];
        }
        return ['ok' => false, 'error' => $error];
    }

    return ['ok' => true, 'error' => ''];
}

/**
 * 🧾 "What was removed" in plain words, for the operator. PURE.
 *
 * @param array<string, int> $removed From accountRemoveOtherWaysIn() (fn_auth.php)
 * @return string
 */
function adminCliRemovedSummary(array $removed): string
{
    $labels = [
        'sessions_ended'                 => 'sign-in session(s) ended',
        'api_keys_turned_off'            => 'API key(s) switched off',
        'password_reset_links_cancelled' => 'unused password-reset link(s) cancelled',
        'linked_sign_ins_removed'        => 'linked Microsoft/Google sign-in(s) removed',
        'passkeys_removed'               => 'passkey(s) removed',
    ];

    $parts = [];
    foreach ($labels as $key => $label) {
        $count = 0;
        if (isset($removed[$key])) {
            $count = (int) $removed[$key];
        }
        $parts[] = $count . ' ' . $label;
    }

    return implode(', ', $parts) . '.';
}

/**
 * 🚦 Decide what `revoke` may do (plan §6.2, §6.5: the last Global Admin can
 *    never be removed). PURE.
 *
 * @param array<int, array> $rows                Accounts with that email
 * @param int               $effectiveAdminCount How many accounts are working
 *                                               Global Admins right now (role 1,
 *                                               active, email checked)
 * @return array{outcome: string, code: string, message: string}
 *         outcome 'revoke', 'nothing' or 'refuse'
 */
function adminRevokeDecision(array $rows, int $effectiveAdminCount): array
{
    $decision = ['outcome' => 'refuse', 'code' => '', 'message' => ''];

    if (count($rows) === 0) {
        $decision['code']    = 'unknown_email';
        $decision['message'] = 'No account has that email address.';
        return $decision;
    }

    if (count($rows) > 1) {
        $decision['code']    = 'ambiguous_email';
        $decision['message'] = 'More than one account has that email address, so nothing was changed.';
        return $decision;
    }

    $row = $rows[0];

    if (!array_key_exists('roleID', $row) || !adminRoleIsGlobalAdmin($row['roleID'])) {
        $decision['outcome'] = 'nothing';
        $decision['code']    = 'not_admin';
        $decision['message'] = 'That account is not a Global Admin. Nothing was changed.';
        return $decision;
    }

    $isEffective = (
        isset($row['status']) && (string) $row['status'] === 'active'
        && isset($row['emailVerifiedAt']) && trim((string) $row['emailVerifiedAt']) !== ''
    );

    if ($isEffective && $effectiveAdminCount <= 1) {
        $decision['code']    = 'last_admin';
        $decision['message'] = 'That is the last working Global Admin. Make another account a Global Admin first.';
        return $decision;
    }

    $decision['outcome'] = 'revoke';
    $decision['code']    = 'ok';
    $decision['message'] = 'Global Admin access will be removed.';

    return $decision;
}

/**
 * 🚦 May `first-admin` make the first Global Admin? (#210) PURE.
 *
 * The gap it closes: on a brand-new shared database (set up once from alpha,
 * decision 0082) nobody could become the first Global Admin - `grant` needs
 * an account that already exists and works on the live copy only, a test
 * site's sign-up is closed to people not already let in, and the live copy
 * cannot be uploaded until `main` holds the new program.
 *
 * So `first-admin` makes a NEW account, and only while NO account at all
 * holds the Global Admin role - whatever that account's status (working,
 * waiting, suspended or deleted). Once anyone holds the role, `grant` on the
 * live copy is the only way to add more. It never takes over an account that
 * already exists: a stranger could have registered the owner's address first
 * (decision 0010), and that case is `grant --activate`'s job, which resets
 * the password.
 *
 * @param int               $roleHolderCount Accounts holding the role (-1 = could not be read)
 * @param array<int, array> $rowsWithEmail   Accounts that already have the typed email address
 * @return array{ok: bool, code: string, message: string}
 */
function adminFirstAdminDecision(int $roleHolderCount, array $rowsWithEmail): array
{
    // 🛑 Fail closed: without a trustworthy count, nothing is made.
    if ($roleHolderCount < 0) {
        return [
            'ok'      => false,
            'code'    => 'count_failed',
            'message' => 'Nothing was changed: the database could not say whether a Global Admin already exists. Run it again.',
        ];
    }

    if ($roleHolderCount > 0) {
        return [
            'ok'      => false,
            'code'    => 'admin_exists',
            'message' => 'Nothing was changed: an account already holds the Global Admin role, and first-admin only ever makes the very first one.'
                . ' Further Global Admins are made with "grant <email> --activate" on the live copy.',
        ];
    }

    if ($rowsWithEmail !== []) {
        return [
            'ok'      => false,
            'code'    => 'email_taken',
            'message' => 'Nothing was changed: that email address already has an account, and first-admin only makes a new one.'
                . ' Use another address, or make that account a Global Admin with "grant <email> --activate" on the live copy'
                . ' (it sets a new password first, decision 0010).',
        ];
    }

    return ['ok' => true, 'code' => 'ok', 'message' => ''];
}

/**
 * 🪪 Is the name typed for the first Global Admin acceptable? (#210) PURE.
 *
 * The name is shown on the site and in the admin area, so it must be real
 * text: after the line ending and outer spaces are removed it must not be
 * empty, must be at most CUERCODE_ADMIN_DISPLAY_NAME_MAX characters (the
 * column's size; refused, never cut, so what is stored is what was typed),
 * must be valid UTF-8, and must hold no control or invisible formatting
 * characters (which could disguise it on a screen or a terminal).
 *
 * @param string|false|null $typed What was typed (false or null = nothing could be read)
 * @return array{ok: bool, name: string, error: string}
 */
function adminCliDisplayNameCheck(string|false|null $typed): array
{
    if (!is_string($typed)) {
        return ['ok' => false, 'name' => '', 'error' => 'Nothing could be read (the input ended).'];
    }

    $name = trim($typed);

    if ($name === '') {
        return ['ok' => false, 'name' => '', 'error' => 'Please type a name (it is shown on the site and in the admin area).'];
    }

    if (!mb_check_encoding($name, 'UTF-8')) {
        return ['ok' => false, 'name' => '', 'error' => 'That name could not be read as text.'];
    }

    if (mb_strlen($name) > CUERCODE_ADMIN_DISPLAY_NAME_MAX) {
        return ['ok' => false, 'name' => '', 'error' => 'That name is too long (at most ' . CUERCODE_ADMIN_DISPLAY_NAME_MAX . ' characters).'];
    }

    // @see https://www.php.net/manual/en/regexp.reference.unicode.php
    if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name) !== 0) {
        return ['ok' => false, 'name' => '', 'error' => 'That name holds a control or invisible character. Type it again using ordinary letters.'];
    }

    return ['ok' => true, 'name' => $name, 'error' => ''];
}

// ==============================================================================
// 🗄️ DATABASE + REQUEST: the gate (plan §6.1, §7.4)
// ==============================================================================

/**
 * 🧱 Security headers for every admin response (plan §7.4). public_html/
 *    admin/.htaccess sends the same ones; these are the copy that still works
 *    when the host ignores .htaccess header lines.
 *
 * @return void
 */
function adminSendSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }

    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow');
    // 🖼️ Only the frame and script rules: the full admin policy comes from
    //    admin/.htaccess (which replaces this header), and where a host ignores
    //    that file two policies are both enforced, so this can only tighten.
    //    No inline scripts in the admin area (#154). Fourth-round review, Low 2:
    //    from jsDelivr only the two pinned folders (jQuery and Bootstrap) -
    //    jsDelivr serves ANY public package or GitHub file, so allowing the
    //    whole host would let an injected <script src> run anyone's code. A
    //    path ending in "/" allows only files inside that folder.
    //    #206 M1: plus the one inline "scripts run" mark the shared header
    //    writes, by its fingerprint (the same one admin/.htaccess names).
    if (!function_exists('cuercodeScriptMarkCspSource')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_assets.php';
    }
    header("Content-Security-Policy: frame-ancestors 'none'; script-src 'self' " . cuercodeScriptMarkCspSource() . " https://cdn.jsdelivr.net/npm/jquery@3.7.1/ https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/");
}

/**
 * 🔑 hash('sha256', <this request's tblUserSessions token>), or '' when there
 *    is no signed-in session. The raw token itself is never stored anywhere
 *    by the admin code.
 *
 * @return string
 */
function adminCurrentSessionHash(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }

    if (!defined('CUERCODE_SESSION_TOKEN_KEY') || !isset($_SESSION[CUERCODE_SESSION_TOKEN_KEY])) {
        return '';
    }

    $token = (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY];
    if ($token === '') {
        return '';
    }

    return hash('sha256', $token);
}

/**
 * 👤 The columns the access decision needs, read fresh (plan §6.1).
 *
 * @param int $userID tblUsers.userID
 * @return array|null userID, roleID, status, emailVerifiedAt, hasPassword (0/1),
 *                    email, displayName - or null when it cannot be read
 */
function adminLoadAccessRow(int $userID): ?array
{
    if ($userID <= 0 || !function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `userID`, `roleID`, `status`, `emailVerifiedAt`, '
            . "(`passwordHash` IS NOT NULL AND `passwordHash` <> '') AS `hasPassword`, "
            . '`email`, `displayName` '
            . 'FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin access check could not read the account', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return $row;
}

/**
 * 🚫 Show the ordinary "page not found" page and stop (plan §6.1: the admin
 *    area does not reveal itself to signed-in people who are not admins).
 *
 * @return never
 */
function adminRenderNotFoundAndExit(): never
{
    http_response_code(404);

    $notFoundPage = '';
    if (defined('CUERCODE_PUBLIC_ROOT')) {
        $notFoundPage = CUERCODE_PUBLIC_ROOT . 'error' . DIRECTORY_SEPARATOR . '404.php';
    }

    if ($notFoundPage !== '' && is_file($notFoundPage)) {
        require $notFoundPage;
    } else {
        echo 'Page not found.';
    }

    exit;
}

/**
 * 🔎 Does this account already hold the Global Admin role? (READ only.)
 *
 * Used by verifyEmailToken() as a second lock: an ordinary emailed link must
 * never activate an account that already holds the role (decision 0010
 * says the only way to activate such an account is `admin_access.php grant
 * --activate`, which sets a new password). Kept here so the role number
 * appears only in this file. Any database problem answers TRUE ("treat it as
 * an admin"), so a fault can only ever refuse an activation, never allow one.
 *
 * @param int $userID tblUsers.userID
 * @return bool True when the account is a Global Admin (or this could not be checked)
 */
function adminUserHoldsGlobalAdminRole(int $userID): bool
{
    if (!function_exists('dbQuery')) {
        return true;
    }

    try {
        $stmt = dbQuery(
            'SELECT `roleID` FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return true;
    }

    if ($row === null) {
        return false;
    }

    return adminRoleIsGlobalAdmin($row['roleID']);
}

/**
 * 🛡️ SQL text for "this account is NOT a Global Admin", to be ANDed into a
 *    WHERE clause (used by the account-erase UPDATE so that the check and the
 *    erase are one atomic statement). Kept here so the role number appears
 *    only in this file. No user input is involved.
 *
 * @return string A parenthesised SQL condition
 */
function adminSqlNotGlobalAdminCondition(): string
{
    return '(`roleID` IS NULL OR `roleID` <> ' . (int) CUERCODE_ROLE_GLOBAL_ADMIN . ')';
}

/**
 * 🔁 Has an admin_denied activity row already been written for this user in
 *    this browser session? (Pure: the caller passes the session array.)
 *
 * @param array $session The $_SESSION array (or [] when no session is active)
 * @param int   $userID  The signed-in user who was turned away
 * @return bool True = already logged once, so do not write another
 */
function adminDenialAlreadyLogged(array $session, int $userID): bool
{
    if ($userID <= 0 || !isset($session[CUERCODE_ADMIN_DENIED_KEY])) {
        return false;
    }

    return (int) $session[CUERCODE_ADMIN_DENIED_KEY] === $userID;
}

/**
 * 🚪 THE GATE - the first call on every admin page (plan §6.1, §7.1).
 *
 *   - not signed in      → 302 to /login/?next=<this admin page>;
 *   - signed in, not a Global Admin (any other role, pending, suspended,
 *     unverified, or the account could not be read) → the normal 404 page,
 *     plus one activity-log row "admin_denied" naming the user;
 *   - Global Admin       → returns who they are (and sends the §7.4 headers).
 *
 * Nothing is read from the request (no form fields, no query values) before
 * this decision, and nothing here trusts an API key: only the browser session.
 *
 * @param string $selfPath This page's own path, for example "/admin/upgrades/"
 * @return array{userID: int, email: string, displayName: string, sessionHash: string, hasPassword: bool}
 */
function requireGlobalAdminPage(string $selfPath): array
{
    // 🧱 The admin security headers are NOT sent here: they are sent only once
    //    the visitor is known to be a Global Admin (below). A signed-in person
    //    who is not an admin must get exactly the same response as for any
    //    page that does not exist, headers included.
    $safeSelfPath = adminSafeNextPath($selfPath, '/admin/');

    $currentUserRow = null;
    if (function_exists('currentUser')) {
        $currentUserRow = currentUser();
    }

    $accessRow = null;
    if ($currentUserRow !== null && isset($currentUserRow['userID'])) {
        $accessRow = adminLoadAccessRow((int) $currentUserRow['userID']);
    }

    $decision = adminAccessDecision($currentUserRow, $accessRow);

    if ($decision === 'not_signed_in') {
        header('Location: /login/?next=' . rawurlencode($safeSelfPath), true, 302);
        exit;
    }

    if ($decision !== 'admin') {
        // 📝 F1 (plan §3): logActivity() cannot see the signed-in user by
        //    itself, so the user is passed as the entity instead.
        //    At most ONE row per browser session (not one per request), so a
        //    signed-in non-admin cannot flood the activity log by reloading.
        $deniedUserID = 0;
        if (isset($currentUserRow['userID'])) {
            $deniedUserID = (int) $currentUserRow['userID'];
        }

        $deniedSession = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $deniedSession = $_SESSION;
        }

        if (function_exists('logActivity') && !adminDenialAlreadyLogged($deniedSession, $deniedUserID)) {
            logActivity(
                'admin_denied',
                'A signed-in account without Global Admin access asked for an admin page',
                'user',
                $deniedUserID,
                ['path' => $safeSelfPath]
            );

            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[CUERCODE_ADMIN_DENIED_KEY] = $deniedUserID;
            }
        }
        adminRenderNotFoundAndExit();
    }

    // 🧱 Admin branch only: now the §7.4 headers may be sent.
    adminSendSecurityHeaders();

    $displayName = '';
    if (isset($accessRow['displayName']) && $accessRow['displayName'] !== null) {
        $displayName = (string) $accessRow['displayName'];
    }

    $admin = [
        'userID'      => (int) $accessRow['userID'],
        'email'       => (string) $accessRow['email'],
        'displayName' => $displayName,
        'sessionHash' => adminCurrentSessionHash(),
        'hasPassword' => ((int) $accessRow['hasPassword'] === 1),
    ];

    adminRecordFirstSeen($admin);

    return $admin;
}

/**
 * 👥 How many WORKING Global Admins there are (role 1, active, email
 *    checked).
 *
 * @return int The count, or -1 when it could not be read
 */
function adminCountGlobalAdmins(): int
{
    if (!function_exists('dbQuery')) {
        return -1;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `adminCount` FROM `tblUsers` '
            . "WHERE `roleID` = ? AND `status` = 'active' AND `emailVerifiedAt` IS NOT NULL",
            'i',
            [CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return -1;
    }

    if (!is_array($row)) {
        return -1;
    }

    return (int) $row['adminCount'];
}

// ==============================================================================
// 🗄️ DATABASE + REQUEST: password re-confirmation (plan §6.4)
// ==============================================================================

/**
 * ⚙️ The two limits from the settings, made safe.
 *
 * @return array{idle: int, max: int} Minutes
 */
function adminReauthConfiguredLimits(): array
{
    $idle = CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT;
    $max  = CUERCODE_ADMIN_REAUTH_MAX_DEFAULT;

    if (function_exists('getConfig')) {
        $idle = adminWholeMinutes(getConfig('admin_reauth_idle_minutes', CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT), CUERCODE_ADMIN_REAUTH_IDLE_DEFAULT);
        $max  = adminWholeMinutes(getConfig('admin_reauth_max_minutes', CUERCODE_ADMIN_REAUTH_MAX_DEFAULT), CUERCODE_ADMIN_REAUTH_MAX_DEFAULT);
    }

    return adminReauthLimits($idle, $max);
}

/**
 * 🧾 The stored re-confirmation state, or null.
 *
 * @return array|null
 */
function adminReauthStoredState(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }

    if (!isset($_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY]) || !is_array($_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY])) {
        return null;
    }

    return $_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY];
}

/**
 * 🔓 Is editing unlocked for this admin right now?
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return bool
 */
function adminReauthIsCurrent(array $admin): bool
{
    $limits = adminReauthConfiguredLimits();

    return adminReauthIsFresh(
        adminReauthStoredState(),
        (int) $admin['userID'],
        (string) $admin['sessionHash'],
        time(),
        $limits['idle'],
        $limits['max']
    );
}

/**
 * ⏳ Seconds of editing left for this admin (0 = locked).
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return int
 */
function adminReauthSecondsLeftForAdmin(array $admin): int
{
    $limits = adminReauthConfiguredLimits();

    return adminReauthSecondsLeft(
        adminReauthStoredState(),
        (int) $admin['userID'],
        (string) $admin['sessionHash'],
        time(),
        $limits['idle'],
        $limits['max']
    );
}

/**
 * ✅ Remember a successful password confirmation for this user + session.
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return void
 */
function adminReauthStore(array $admin): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $now = time();
    $_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY] = [
        'userID'      => (int) $admin['userID'],
        'sessionHash' => (string) $admin['sessionHash'],
        'confirmedAt' => $now,
        'lastUsedAt'  => $now,
    ];
}

/**
 * 🔄 After each successful save: restart the idle clock (never the absolute
 *    one). Does nothing unless the state is still fresh.
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return void
 */
function adminReauthTouch(array $admin): void
{
    if (!adminReauthIsCurrent($admin)) {
        return;
    }

    $_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY]['lastUsedAt'] = time();
}

/**
 * 🔒 Forget the password confirmation (lock editing again).
 *
 * @return void
 */
function adminReauthClear(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    unset($_SESSION[CUERCODE_ADMIN_REAUTH_SESSION_KEY]);
}

/**
 * 🔢 Wrong passwords typed on the confirm page so far in THIS session, for
 *    this user. A count saved for a different user or session counts as 0.
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return int
 */
function adminReauthFailureCount(array $admin): int
{
    if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[CUERCODE_ADMIN_REAUTH_FAILURES_KEY])) {
        return 0;
    }

    $stored = $_SESSION[CUERCODE_ADMIN_REAUTH_FAILURES_KEY];

    if (!is_array($stored) || !isset($stored['userID'], $stored['sessionHash'], $stored['count'])) {
        return 0;
    }

    if ((int) $stored['userID'] !== (int) $admin['userID'] || !hash_equals((string) $stored['sessionHash'], (string) $admin['sessionHash'])) {
        return 0;
    }

    return max(0, (int) $stored['count']);
}

/**
 * 📝 Save the wrong-password count for this user + session.
 *
 * @param array $admin From requireGlobalAdminPage()
 * @param int   $count New count (0 clears it)
 * @return void
 */
function adminReauthSetFailureCount(array $admin, int $count): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    if ($count <= 0) {
        unset($_SESSION[CUERCODE_ADMIN_REAUTH_FAILURES_KEY]);
        return;
    }

    $_SESSION[CUERCODE_ADMIN_REAUTH_FAILURES_KEY] = [
        'userID'      => (int) $admin['userID'],
        'sessionHash' => (string) $admin['sessionHash'],
        'count'       => $count,
    ];
}

/**
 * ✅ Record a successful password re-confirmation, and only THEN unlock
 *    editing (independent review, Codex C2 finding 1, 2026-11-25).
 *
 * The page used to unlock first and ignore whether the "reauth.success"
 * change-log row was written, so editing could be unlocked with no record of
 * the confirmation. Now the row comes first, and if it cannot be written
 * nothing is unlocked (fail closed); the reason goes to the error log.
 * (Wrong-password and lock-out rows are different: if one of those cannot be
 * written the attempt is still counted and the lock-out still happens - the
 * safe direction - and adminAuditWrite() has already logged the failure.)
 *
 * @param array<string, mixed> $admin From requireGlobalAdminPage()
 * @return bool True when the confirmation was recorded and editing unlocked
 */
function adminReauthRecordSuccess(array $admin): bool
{
    $recorded = adminAuditOrFallback(adminAuditEntryForAdmin($admin, 'reauth.success', 'user', (string) $admin['userID'], 'success'));

    if (!$recorded) {
        if (function_exists('logError')) {
            logError('error', 'Admin password confirmation NOT unlocked: its change-log row could not be written', 'userID ' . (int) $admin['userID']);
        }
        return false;
    }

    adminReauthStore($admin);
    adminReauthSetFailureCount($admin, 0);

    return true;
}

/**
 * 🔑 Check a re-typed password against the account (plan §6.4).
 *
 * A wrong password also counts toward the ordinary account lock-out
 * (recordFailedLogin()), exactly like a wrong password at sign-in. While the
 * account is locked out, even the right password is refused. The password is
 * never stored, logged or returned - only "right" or "wrong".
 *
 * @param int    $userID   The admin's userID
 * @param string $password What was typed
 * @return array{ok: bool, locked: bool, unavailable: bool}
 */
function adminVerifyReauthPassword(int $userID, #[\SensitiveParameter] string $password): array
{
    $result = ['ok' => false, 'locked' => false, 'unavailable' => false];

    if ($userID <= 0 || !function_exists('dbQuery') || !function_exists('verifyPassword')) {
        $result['unavailable'] = true;
        return $result;
    }

    try {
        $stmt = dbQuery(
            'SELECT `passwordHash`, `failedLoginCount`, `lockedUntil`, '
            . '(`lockedUntil` IS NOT NULL AND `lockedUntil` > NOW()) AS `isLocked` '
            . "FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LIMIT 1",
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin password confirmation could not read the account', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        $result['unavailable'] = true;
        return $result;
    }

    if (!is_array($row)) {
        $result['unavailable'] = true;
        return $result;
    }

    $storedHash = '';
    if ($row['passwordHash'] !== null) {
        $storedHash = (string) $row['passwordHash'];
    }

    // 🕐 Always pay the hashing cost, even when locked, so timing says nothing.
    $passwordOk = verifyPassword($password, $storedHash);
    $isLocked   = ((int) $row['isLocked'] === 1);

    if ($isLocked) {
        $result['locked'] = true;
        return $result;
    }

    if (!$passwordOk) {
        if (function_exists('recordFailedLogin')) {
            // 🔢 The database adds the one itself (review finding 7).
            recordFailedLogin($userID);
        }
        return $result;
    }

    // ✅ Right password: reset the sign-in failure counter, as sign-in does.
    // 🔒 Final review I-1 (2026-11-25): the password was checked outside any
    //    lock (slow on purpose). Only clear the counter while the stored
    //    password is still the one checked, and then ask once more: if a
    //    reset or change landed in between, the old password confirms
    //    nothing. (The reset also ends this session, so this is belt and
    //    braces.)
    try {
        $resetStmt = dbQuery(
            'UPDATE `tblUsers` SET `failedLoginCount` = 0, `lockedUntil` = NULL WHERE `userID` = ? AND `passwordHash` = ?',
            'is',
            [$userID, $storedHash]
        );
        $resetStmt->close();

        $sameStmt = dbQuery(
            "SELECT (`passwordHash` <=> ?) AS `samePassword` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LIMIT 1",
            'si',
            [$storedHash, $userID]
        );
        $sameRow = $sameStmt->get_result()->fetch_assoc();
        $sameStmt->close();
    } catch (\Throwable $e) {
        $result['unavailable'] = true;
        return $result;
    }

    if (!is_array($sameRow) || (int) $sameRow['samePassword'] !== 1) {
        return $result;
    }

    $result['ok'] = true;

    return $result;
}

// ==============================================================================
// 🗄️ DATABASE + REQUEST: checking a POST (plan §6.3, §6.4)
// ==============================================================================

/**
 * 🛡️ Is this POST's CSRF token right? FAILS CLOSED when the CSRF functions
 *    are not loaded (copied from accountPagePostCsrfValid()).
 *
 * @return bool
 */
function adminPostCsrfValid(): bool
{
    $token = '';
    if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
        $token = $_POST['csrf_token'];
    }

    if (!function_exists('validateCSRFToken')) {
        return false;
    }

    return validateCSRFToken($token);
}

/**
 * 🛡️ Every admin POST goes through this, in this order (plan §6.3, §6.4):
 *    1. the CSRF token (fails closed);
 *    2. the Origin header, when the browser sent one, must be this site;
 *    3. when $needsFreshPassword: a fresh password confirmation.
 *
 * @param array $admin              From requireGlobalAdminPage()
 * @param bool  $needsFreshPassword True for every change (false only for the
 *                                  confirm-password form itself and "lock editing")
 * @return array{ok: bool, reason: string, message: string}
 */
function adminCheckPost(array $admin, bool $needsFreshPassword): array
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['ok' => false, 'reason' => 'method', 'message' => 'Changes can only be sent with the form on this page.'];
    }

    if (!adminPostCsrfValid()) {
        return ['ok' => false, 'reason' => 'csrf', 'message' => 'This form had expired. Please reload the page and try again.'];
    }

    $origin = null;
    if (isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN'])) {
        $origin = $_SERVER['HTTP_ORIGIN'];
    }

    $host = '';
    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
    }

    // 🔒 Codex C2-3: did the SERVER receive this over HTTPS? (Only the web
    //    server's own flag - never a header a visitor could write.)
    $requestIsHttps = false;
    if (isset($_SERVER['HTTPS']) && is_string($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower($_SERVER['HTTPS']) !== 'off') {
        $requestIsHttps = true;
    }

    if (!adminOriginIsAllowed($origin, $host, $requestIsHttps)) {
        return ['ok' => false, 'reason' => 'origin', 'message' => 'This form was sent from another website, so it was refused.'];
    }

    if ($needsFreshPassword && !adminReauthIsCurrent($admin)) {
        return ['ok' => false, 'reason' => 'reauth', 'message' => 'Please confirm your password again and re-enter your changes.'];
    }

    return ['ok' => true, 'reason' => '', 'message' => ''];
}

// ==============================================================================
// 🗄️ REQUEST: one-time messages after a redirect (Post/Redirect/Get)
// ==============================================================================

/**
 * 💬 Keep a message to show on the next page view.
 *
 * @param string             $type  'success', 'danger', 'warning' or 'info'
 * @param string             $text  Plain text (escaped when shown)
 * @param array<int, string> $lines Optional extra lines (escaped when shown)
 * @return void
 */
function adminFlashAdd(string $type, string $text, array $lines = []): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    if (!in_array($type, ['success', 'danger', 'warning', 'info'], true)) {
        $type = 'info';
    }

    if (!isset($_SESSION[CUERCODE_ADMIN_FLASH_KEY]) || !is_array($_SESSION[CUERCODE_ADMIN_FLASH_KEY])) {
        $_SESSION[CUERCODE_ADMIN_FLASH_KEY] = [];
    }

    $cleanLines = [];
    foreach ($lines as $line) {
        $cleanLines[] = (string) $line;
    }

    $_SESSION[CUERCODE_ADMIN_FLASH_KEY][] = ['type' => $type, 'text' => $text, 'lines' => $cleanLines];
}

/**
 * 💬 Take (and forget) every waiting message.
 *
 * @return array<int, array{type: string, text: string, lines: array<int, string>}>
 */
function adminFlashTake(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[CUERCODE_ADMIN_FLASH_KEY]) || !is_array($_SESSION[CUERCODE_ADMIN_FLASH_KEY])) {
        return [];
    }

    $messages = $_SESSION[CUERCODE_ADMIN_FLASH_KEY];
    unset($_SESSION[CUERCODE_ADMIN_FLASH_KEY]);

    return $messages;
}

/**
 * ↪️ Redirect (303 "see other", so a reload never re-sends a form) and stop.
 *
 * @param string $path A path already checked by adminSafeNextPath() (or "/login/...")
 * @return never
 */
function adminRedirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

// ==============================================================================
// 🗄️ DATABASE: the audit trail (plan §6.7)
// ==============================================================================

/**
 * 🔎 Does a table exist in this database? Remembered for the rest of the
 *    request (so a page asks the database at most once per table).
 *
 * A thin yes/no wrapper around adminTableExistsState(): "could not tell"
 * reads as false here, which is the SAFE answer for every caller that uses it
 * to decide whether a change may go ahead (they refuse when it is false).
 * adminAuditOrFallback() must NOT use it, because there "false" leads to the
 * activity-log stand-in - it uses adminTableExistsState() instead.
 *
 * @param string $table Plain table name
 * @param bool   $forget True to drop the remembered answer (after an upgrade)
 * @return bool False also when the question could not be answered
 */
function adminTableExists(string $table, bool $forget = false): bool
{
    return (adminTableExistsState($table, $forget) === 'yes');
}

/**
 * 🔎 Does a table exist? Three answers (independent review, Codex round 2
 *    finding R2-1, 2026-11-25; the way it asks was changed in Codex round 3
 *    finding 3, 2026-11-25):
 *   - "yes"     - a cheap prepared SELECT on the table itself worked;
 *   - "no"      - the database answered with error 1146 (ER_NO_SUCH_TABLE,
 *                 "table does not exist"): confirmed missing;
 *   - "unknown" - anything else: no database, a connection error or timeout,
 *                 no permission to read the table (errors 1142 / 1143), a
 *                 query error. Never remembered, so the next call asks again.
 *
 * ⚠️ WHY A REAL PROBE, NOT INFORMATION_SCHEMA (Codex round 3 finding 3):
 *    INFORMATION_SCHEMA.TABLES only LISTS tables the database account may
 *    see. A table that exists but that the account has no rights on gave a
 *    count of 0, so it read as "confirmed missing", and an admin action went
 *    to the activity-log stand-in instead of being refused. Reading the real
 *    error number tells "the table is not there" (1146) from "I may not look"
 *    (1142 and others), which must refuse. A PHP 8.1+ mysqli throws
 *    mysqli_sql_exception whose getCode() is that number, so the code is read
 *    from it; any other failure (for example the plain RuntimeException the
 *    older non-throwing mode gives, which carries no error number) is
 *    "unknown" and fails closed.
 *
 * The table name goes into the SQL text (a prepared statement cannot bind a
 * table name), so it must be a plain name made of letters, digits and
 * underscores; anything else is "unknown". Callers only ever pass fixed names.
 *
 * @param string $table  Plain table name
 * @param bool   $forget True to drop the remembered answer (after an upgrade)
 * @return string "yes", "no" or "unknown"
 */
function adminTableExistsState(string $table, bool $forget = false): string
{
    static $known = [];

    if ($forget) {
        unset($known[$table]);
    }

    if (array_key_exists($table, $known)) {
        return $known[$table];
    }

    if (!function_exists('dbQuery')) {
        return 'unknown';
    }

    // 🛡️ The name is placed in the SQL text, so only a plain name is allowed.
    if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
        return 'unknown';
    }

    try {
        $stmt = dbQuery('SELECT 1 FROM `' . $table . '` LIMIT 1');
        $stmt->close();
    } catch (\mysqli_sql_exception $e) {
        // 1146 = ER_NO_SUCH_TABLE: the database says the table is not there.
        // Any other number (1142 / 1143 no privilege, 2006 / 2013 connection
        // lost, 1205 timeout...) means "could not tell", never "missing".
        if ((int) $e->getCode() === 1146) {
            $known[$table] = 'no';
            return 'no';
        }

        return 'unknown';
    } catch (\Throwable $e) {
        return 'unknown';
    }

    $known[$table] = 'yes';

    return 'yes';
}

/**
 * 🌍 The requester's address and browser, for an audit row.
 *
 * @return array{requestIP: string|null, userAgent: string|null}
 */
function adminAuditRequestContext(): array
{
    $requestIP = null;
    if (function_exists('getClientIP')) {
        $requestIP = getClientIP();
    } elseif (isset($_SERVER['REMOTE_ADDR'])) {
        $requestIP = (string) $_SERVER['REMOTE_ADDR'];
    }

    $userAgent = null;
    if (isset($_SERVER['HTTP_USER_AGENT'])) {
        $userAgent = (string) $_SERVER['HTTP_USER_AGENT'];
    }

    return ['requestIP' => $requestIP, 'userAgent' => $userAgent];
}

/**
 * 🧾 An audit entry for something a signed-in admin did.
 *
 * @param array       $admin      From requireGlobalAdminPage()
 * @param string      $action     One of adminAuditActionNames()
 * @param string      $entityType For example 'user', 'schema', 'setting'
 * @param string|null $entityKey  For example the userID or a setting key
 * @param string      $outcome    'success', 'refused' or 'failed'
 * @param array       $changes    From adminAuditChanges() (never raw secrets)
 * @param string|null $reason     Admin-typed reason, when one is needed
 * @return array
 */
function adminAuditEntryForAdmin(array $admin, string $action, string $entityType, ?string $entityKey, string $outcome, array $changes = [], ?string $reason = null): array
{
    $context = adminAuditRequestContext();

    return [
        'actorType'   => 'admin',
        'actorUserID' => (int) $admin['userID'],
        'actorLabel'  => (string) $admin['email'],
        'action'      => $action,
        'entityType'  => $entityType,
        'entityKey'   => $entityKey,
        'outcome'     => $outcome,
        'changes'     => $changes,
        'reason'      => $reason,
        'requestIP'   => $context['requestIP'],
        'userAgent'   => $context['userAgent'],
    ];
}

/**
 * ✍️ Write one row to tblAdminAuditLog. Uses the SAME database connection as
 *    the rest of the request (dbQuery()), so when the caller has started a
 *    transaction the row is part of it (plan §6.7: a change never exists
 *    without its audit row). Append-only: nothing in the code updates or
 *    deletes these rows.
 *
 * @param array $entry See adminAuditBuildRow()
 * @return bool True when the row was written
 */
function adminAuditWrite(array $entry): bool
{
    $row = adminAuditBuildRow($entry);

    if ($row === null || !function_exists('dbQuery')) {
        if (function_exists('logError')) {
            logError('error', 'Admin audit entry refused (unknown action, actor or missing label)', '');
        }
        return false;
    }

    // 🏷️ #210 P4: which copy the change was made on (upgrade 0042; before
    //    it, every copy writes as before - a change-log row is never acted on,
    //    and a test site must still be able to apply 0042 itself).
    $copyTag = siteCopyRowTag('tblAdminAuditLog');

    try {
        $stmt = dbQuery(
            'INSERT INTO `tblAdminAuditLog` '
            . '(' . $copyTag['column'] . '`actorUserID`, `actorType`, `actorLabel`, `action`, `entityType`, `entityKey`, `outcome`, `changesJSON`, `reason`, `requestIP`, `userAgent`) '
            . 'VALUES (' . $copyTag['mark'] . '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $copyTag['types'] . 'issssssssss',
            [
                ...$copyTag['params'],
                $row['actorUserID'],
                $row['actorType'],
                $row['actorLabel'],
                $row['action'],
                $row['entityType'],
                $row['entityKey'],
                $row['outcome'],
                $row['changesJSON'],
                $row['reason'],
                $row['requestIP'],
                $row['userAgent'],
            ]
        );
        $written = ($stmt->affected_rows === 1);
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin audit row could not be written', 'action: ' . $row['action'] . ' | ' . get_class($e));
        }
        return false;
    }

    return $written;
}

/**
 * ✍️ Write an audit row, or - ONLY while tblAdminAuditLog is CONFIRMED not to
 *    exist yet (a database still waiting for its upgrades) - an activity-log
 *    row instead (plan §6.7: only /admin/reauth/ and /admin/upgrades/ may act
 *    then, and they use this).
 *
 * 🔒 Independent review, Codex round 2 finding R2-1 (2026-11-25; the table check
 *    itself was made a real probe in round 3 finding 3): both halves
 *    now fail closed. Before, the stand-in row was written with logActivity(),
 *    which cannot report failure, so this returned true even when nothing was
 *    written - and a failed "does the table exist?" question counted as
 *    "missing". On a database waiting for upgrade 0002, a lost row still
 *    unlocked admin editing and let an upgrade change the database with no
 *    record (reproduced on MySQL 8.0.36 with a trigger refusing rows). Now:
 *      - the table check has three answers, and "could not tell" refuses;
 *      - the stand-in uses logActivityChecked(), which is true only when one
 *        row was really written.
 *
 * @param array $entry See adminAuditBuildRow()
 * @return bool True only when the audit row, or the stand-in activity row, was written
 */
function adminAuditOrFallback(array $entry): bool
{
    $tableState = adminTableExistsState('tblAdminAuditLog');

    if ($tableState === 'yes') {
        return adminAuditWrite($entry);
    }

    if ($tableState !== 'no') {
        // ❓ Could not tell whether the change-log table exists: write nowhere
        //    and report failure, so the caller refuses the action.
        if (function_exists('logError')) {
            logError('error', 'Admin action refused: could not check whether the admin change log table exists', '');
        }
        return false;
    }

    $row = adminAuditBuildRow($entry);
    if ($row === null) {
        return false;
    }

    if (!function_exists('logActivityChecked')) {
        return false;
    }

    $entityID = null;
    if ($row['actorUserID'] !== null) {
        $entityID = (int) $row['actorUserID'];
    }

    return logActivityChecked(
        $row['action'],
        'Admin action recorded here because the admin change log table does not exist yet (database upgrade waiting)',
        'user',
        $entityID,
        ['auditFallback' => true, 'outcome' => $row['outcome'], 'entityType' => $row['entityType'], 'entityKey' => $row['entityKey']]
    );
}

/**
 * 👀 "How did this person become an admin?" (plan §6.2 step 4). A Global
 *    Admin made by hand in phpMyAdmin has no admin.grant row, so on their
 *    first admin page an admin.first_seen row (actor: system) is written -
 *    the log is never silent about it. One INSERT that looks at the MOST
 *    RECENT grant / revoke / first_seen row (a later revoke followed by a
 *    hand-made re-grant gets a new row), inside a row lock on the admin's own
 *    tblUsers row (a short transaction) so two pages opened at once cannot write two. Checked once per session; skipped while the audit table does not exist yet.
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return void
 */
function adminRecordFirstSeen(array $admin): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (isset($_SESSION[CUERCODE_ADMIN_FIRST_SEEN_KEY]) && (int) $_SESSION[CUERCODE_ADMIN_FIRST_SEEN_KEY] === (int) $admin['userID']) {
            return;
        }
    }

    if (!function_exists('dbQuery') || !adminTableExists('tblAdminAuditLog')) {
        return;
    }

    $userKey = (string) (int) $admin['userID'];
    $context = adminAuditRequestContext();
    $row     = adminAuditBuildRow([
        'actorType'  => 'system',
        'actorLabel' => 'system',
        'action'     => 'admin.first_seen',
        'entityType' => 'user',
        'entityKey'  => $userKey,
        'outcome'    => 'success',
        'reason'     => 'Global Admin with no recorded grant (for example made in phpMyAdmin) opened the admin area for the first time',
        'requestIP'  => $context['requestIP'],
        'userAgent'  => $context['userAgent'],
    ]);

    if ($row === null) {
        return;
    }

    // 🔒 Review fix M2: a ROW lock on this admin's own `tblUsers` row, inside
    //    a short transaction, so two admin pages opened at the same instant
    //    cannot both decide "nothing recorded yet" and both insert. The lock
    //    belongs to this database only. (A named server-wide lock is shared by the
    //    whole MySQL server, so another customer's database on the same
    //    shared server could hold up or block it.) It ends at commit or
    //    rollback.
    if (!function_exists('getDB')) {
        return;
    }

    $db                 = getDB();
    $transactionStarted = false;

    try {
        $db->begin_transaction();
        $transactionStarted = true;

        $lockStmt = dbQuery(
            'SELECT `userID` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE',
            'i',
            [(int) $admin['userID']]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if ($lockRow === null) {
            // The account is gone: nothing to record.
            adminRollbackQuietly($db);
            return;
        }
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            adminRollbackQuietly($db);
        }
        // Could not get the lock: write nothing now; the next admin page tries again.
        return;
    }

    $written = false;

    try {
        // 🕰️ Compare against the MOST RECENT grant / revoke / first_seen row
        //    for this user, not against any old one: a revoked admin who is
        //    later made an admin again by hand needs a NEW first_seen row.
        //    Insert only when there is no such row, or the latest is a revoke.
        // 🏷️ #210 P4: which copy saw the admin first (upgrade 0042).
        $copyTag = siteCopyRowTag('tblAdminAuditLog');
        $stmt = dbQuery(
            'INSERT INTO `tblAdminAuditLog` (' . $copyTag['column'] . '`actorUserID`, `actorType`, `actorLabel`, `action`, `entityType`, `entityKey`, `outcome`, `reason`, `requestIP`, `userAgent`) '
            . 'SELECT ' . $copyTag['mark'] . 'NULL, ?, ?, ?, ?, ?, ?, ?, ?, ? FROM DUAL '
            . 'WHERE COALESCE(('
            . 'SELECT `latest`.`action` FROM `tblAdminAuditLog` AS `latest` '
            . "WHERE `latest`.`entityType` = 'user' AND `latest`.`entityKey` = ? "
            . "AND `latest`.`action` IN ('admin.grant', 'admin.revoke', 'admin.first_seen') "
            . 'ORDER BY `latest`.`auditID` DESC LIMIT 1'
            . "), 'admin.revoke') = 'admin.revoke'",
            $copyTag['types'] . 'ssssssssss',
            [
                ...$copyTag['params'],
                $row['actorType'],
                $row['actorLabel'],
                $row['action'],
                $row['entityType'],
                $row['entityKey'],
                $row['outcome'],
                $row['reason'],
                $row['requestIP'],
                $row['userAgent'],
                $userKey,
            ]
        );
        $stmt->close();
        $db->commit();
        $written = true;
    } catch (\Throwable $e) {
        // 🔓 Rolling back also lets go of the row lock.
        adminRollbackQuietly($db);
        if (function_exists('logError')) {
            logError('warning', 'Admin first-seen audit row could not be written', get_class($e));
        }
    }

    if (!$written) {
        return;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION[CUERCODE_ADMIN_FIRST_SEEN_KEY] = (int) $admin['userID'];
    }
}

// ==============================================================================
// 🗄️ DATABASE: database upgrades from the admin area (plan §7.1 /admin/upgrades/)
// ==============================================================================

/**
 * 📦 Load the upgrade engine (not loaded by bootstrap.php).
 *
 * @return bool True when its functions are available
 */
function adminLoadMigrationEngine(): bool
{
    if (!function_exists('migrationStatus')) {
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'fn_migrations.php';
        if (is_file($path)) {
            require_once $path;
        }
    }

    return function_exists('migrationStatus') && function_exists('migrationApplyPending');
}

/**
 * 📋 What the database upgrades look like right now, in a page-friendly shape.
 *    Changes nothing.
 *
 * @return array{ok: bool, pending: array<int, array{key: string, description: string}>,
 *               missingTables: array<int, string>, applied: array<int, array>,
 *               warnings: array<int, string>, lines: array<int, string>}
 */
function adminUpgradeOverview(): array
{
    $overview = ['ok' => false, 'pending' => [], 'missingTables' => [], 'applied' => [], 'warnings' => [], 'lines' => [], 'waitsForLive' => 0];

    if (!adminLoadMigrationEngine() || !function_exists('getDB')) {
        $overview['lines'][] = 'The database upgrade tool could not be loaded.';
        return $overview;
    }

    try {
        $status = migrationStatus(getDB());
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin upgrades page could not read the upgrade status', get_class($e));
        }
        $overview['lines'][] = 'The upgrade status could not be read. Full detail was written to the server error log.';
        return $overview;
    }

    $overview['lines'] = migrationFormatReport('status', $status, false);

    if (!isset($status['status']) || $status['status'] !== 'ok') {
        return $overview;
    }

    // 📝 Plain-English descriptions come from each migration file.
    $descriptions = [];
    if (function_exists('migrationLoadAll') && function_exists('migrationDefaultDirectory')) {
        $loaded = migrationLoadAll(migrationDefaultDirectory());
        foreach ($loaded['migrations'] as $key => $migration) {
            if (is_array($migration['definition']) && isset($migration['definition']['description'])) {
                $descriptions[$key] = (string) $migration['definition']['description'];
            }
        }
    }

    // 🧪 #210 P7 (decision 0074): on a test copy, the upgrades that wait
    //    for the live site, and why.
    $waitsForLive = [];
    foreach ($status['migrations'] as $statusMigration) {
        if (isset($statusMigration['outcome']) && $statusMigration['outcome'] === 'waits_for_live') {
            $waitsForLive[(string) $statusMigration['key']] = implode('; ', (array) $statusMigration['problems']);
        }
    }
    $overview['waitsForLive'] = count($waitsForLive);

    foreach ($status['pending'] as $pendingKey) {
        $description = '';
        if (isset($descriptions[$pendingKey])) {
            $description = $descriptions[$pendingKey];
        }
        $waits = '';
        if (isset($waitsForLive[(string) $pendingKey])) {
            $waits = $waitsForLive[(string) $pendingKey];
        }
        $overview['pending'][] = ['key' => (string) $pendingKey, 'description' => $description, 'waitsForLive' => $waits];
    }

    if (isset($status['baseline']['missingTables']) && is_array($status['baseline']['missingTables'])) {
        $overview['missingTables'] = $status['baseline']['missingTables'];
    }

    $overview['applied']  = $status['applied'];
    $overview['warnings'] = $status['warnings'];
    $overview['ok']       = true;

    return $overview;
}

/**
 * 🧰 Is the database ready for admin CHANGES (plan §6.7)? Only when the
 *    audit table exists and no upgrade is waiting - otherwise a change could
 *    happen without its audit row. Used by every admin page except
 *    /admin/reauth/ and /admin/upgrades/ (Phase 1C onwards).
 *
 * @return bool
 */
function adminDatabaseReadyForChanges(): bool
{
    if (!adminTableExists('tblAdminAuditLog')) {
        return false;
    }

    $overview = adminUpgradeOverview();

    return $overview['ok'] && $overview['pending'] === [] && $overview['missingTables'] === [];
}

/**
 * 🚀 Apply every waiting upgrade for a signed-in Global Admin and record it
 *    (audit action schema.migrate). Works before tblAdminAuditLog exists:
 *    the upgrade itself is recorded in tblSchemaMigrations ("admin:<userID>"),
 *    and the audit row is written to the new table once the upgrade has
 *    created it (or to the activity log if it still does not exist).
 *
 * The caller must already have checked the POST (CSRF, origin, fresh
 * password) with adminCheckPost().
 *
 * @param array $admin From requireGlobalAdminPage()
 * @return array{ok: bool, status: string, lines: array<int, string>, applied: array<int, string>, auditWritten: ?bool}
 *         auditWritten: true = change-log entry saved; false = it could NOT be saved;
 *         null = no upgrade was attempted, so nothing was logged
 */
function adminRunUpgrades(array $admin): array
{
    $outcome = ['ok' => false, 'status' => 'failed', 'lines' => [], 'applied' => [], 'auditWritten' => null];

    if (!adminLoadMigrationEngine() || !function_exists('getDB')) {
        $outcome['lines'][] = 'The database upgrade tool could not be loaded.';
        return $outcome;
    }

    // 🧾 Independent review (Codex C2 finding 2, 2026-11-25): record that an
    //    upgrade is STARTING before anything is changed. Upgrades change the
    //    database structure, which MySQL cannot undo with a rollback, so the
    //    change log must hold the attempt first: if this row cannot be
    //    written, nothing is upgraded. The usual "schema.migrate" row after
    //    the run says how it ended; a "started" row with no ending row after
    //    it shows an upgrade that was interrupted. The outcome column cannot
    //    say "started" (it only has success, refused and failed), so the
    //    action name says it, as for the settings test buttons.
    $startedWritten = adminAuditOrFallback(adminAuditEntryForAdmin(
        $admin,
        'schema.migrate.started',
        'schema',
        'migrations',
        'failed',
        [],
        'Upgrade started; the next schema.migrate row says how it ended'
    ));

    if (!$startedWritten) {
        $outcome['status'] = 'audit_failed';
        $outcome['lines'][] = 'Nothing was upgraded: the admin change log could not record that an upgrade was starting. '
            . 'Check the server error log, then try again.';
        return $outcome;
    }

    try {
        // 🧪 #210 P7: the upgrades page sends no one here without the ticked
        //    "I have a recent backup" box, which a test copy needs (0074).
        $result = migrationApplyPending(getDB(), 'admin:' . (int) $admin['userID'], false, ['backupConfirmed' => true]);
    } catch (\Throwable $e) {
        $result = ['status' => 'failed', 'error' => get_class($e), 'migrations' => []];
    }

    $status = 'failed';
    if (isset($result['status']) && is_string($result['status'])) {
        $status = $result['status'];
    }

    // 🧾 The FULL technical detail goes to the error log only; the page shows
    //    the plain lines without raw database errors (as the installer does).
    if ($status !== 'ok' && function_exists('logError')) {
        logError('error', 'Database upgrade from the admin area did not finish', implode(' | ', migrationFormatReport('apply', $result, true)));
    }

    $appliedKeys = [];
    if (isset($result['migrations']) && is_array($result['migrations'])) {
        foreach ($result['migrations'] as $migration) {
            if (isset($migration['outcome']) && $migration['outcome'] === 'applied') {
                $appliedKeys[] = (string) $migration['key'];
            }
        }
    }

    // 🔄 The upgrade may just have created the audit table.
    adminTableExists('tblAdminAuditLog', true);

    // 🔄 ...or the "sessions valid from" columns (migration 0003, fn_auth.php).
    if (function_exists('authSessionsValidFromReady')) {
        authSessionsValidFromReady(true);
    }

    $auditOutcome = 'failed';
    if ($status === 'ok') {
        $auditOutcome = 'success';
    } elseif ($status === 'busy' || $status === 'invalid' || $status === 'baseline_refused') {
        $auditOutcome = 'refused';
    }

    // 📝 Keep the answer: if the change-log entry could not be saved, the
    //    page must say so rather than report plain success.
    $auditWritten = adminAuditOrFallback(adminAuditEntryForAdmin(
        $admin,
        'schema.migrate',
        'schema',
        'migrations',
        $auditOutcome,
        ['applied' => ['old' => null, 'new' => $appliedKeys]]
    ));

    $outcome['ok']      = ($status === 'ok');
    $outcome['status']  = $status;
    $outcome['lines']   = migrationFormatReport('apply', $result, false);
    $outcome['applied'] = $appliedKeys;
    $outcome['auditWritten'] = $auditWritten;

    return $outcome;
}

/**
 * ⚠️ The warning to show after an upgrade whose change-log entry could not be
 *    saved (finding C of the 1B review). Pure, so it can be tested.
 *
 * @param array $run The array returned by adminRunUpgrades()
 * @return string The warning text, or '' when the entry was saved or never attempted
 */
function adminUpgradeAuditWarning(array $run): string
{
    // Only an explicit false means "tried and failed" (null = never tried).
    if (!array_key_exists('auditWritten', $run) || $run['auditWritten'] !== false) {
        return '';
    }

    return 'The upgrade ran, but the admin change log entry for it could not be saved. '
        . 'Please make a note of what was applied (listed above) and check the server error log.';
}

/**
 * 🌍 The admin display time zone (setting admin_display_timezone), checked.
 *
 * @return string A zone PHP knows; Europe/London when the setting is unusable
 */
function adminDisplayTimezone(): string
{
    $timezone = CUERCODE_ADMIN_DEFAULT_TIMEZONE;

    if (function_exists('getConfig')) {
        $configured = getConfig('admin_display_timezone', CUERCODE_ADMIN_DEFAULT_TIMEZONE);
        if (is_string($configured) && adminTimezoneIsValid(trim($configured))) {
            $timezone = trim($configured);
        }
    }

    return $timezone;
}

/**
 * 🤫 Does a setting hold a non-empty value? Used by the overview to say
 *    "Set" / "Not set" for secrets WITHOUT ever showing them. The value is
 *    only held in this function for the length of the test.
 *
 * @param string $key Setting key
 * @return bool
 */
function adminSettingHasValue(string $key): bool
{
    if (!function_exists('getConfig')) {
        return false;
    }

    $value = getConfig($key, '');

    if ($value === null || $value === false) {
        return false;
    }

    if (is_string($value)) {
        return trim($value) !== '';
    }

    return true;
}

// ==============================================================================
// 🗄️ DATABASE: the command-line tool (plan §6.2)
// ==============================================================================

/**
 * 🧪 #210 P7: may the admin-access tool do this on this copy? '' = yes;
 *    otherwise the plain reason. PURE.
 *
 *    Every copy shares the live database, so granting or removing a Global
 *    Admin from a test site would change a real account's power on the live
 *    site with the test site's newest, least-tested code. Only the live copy
 *    grants and revokes; "list" only reads, so it works everywhere. A copy
 *    that cannot tell which copy it is changes nothing (decision 0085).
 *
 *    "first-admin" (#210) works on ANY copy that knows which copy it is: it
 *    exists for the brand-new shared database, which is set up from alpha
 *    before the live copy can be uploaded (decision 0082), and it refuses
 *    for itself once any account holds the role, so it can never change an
 *    existing Global Admin's power from a test site.
 *
 * @param string $command 'list', 'grant', 'revoke' or 'first-admin'
 * @param string $copy    From siteCopyCurrent()
 * @return string
 */
function adminCliCopyRefusal(string $command, string $copy): string
{
    if ($command === 'list' || $copy === 'live') {
        return '';
    }

    if ($command === 'first-admin' && siteCopyIsKnown($copy)) {
        return '';
    }

    if (siteCopyIsTest($copy)) {
        return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database, so Global Admins are granted and removed on the live site only '
            . '(run this command in the live copy\'s folder). Nothing was changed.';
    }

    return 'Nothing was changed, because ' . siteCopyUnknownAdvice();
}

/**
 * 👤 Who is running the command-line tool, as "cli:<name>" for the audit log.
 *    Same method as _includes/cli/migrate.php (the process owner first, then
 *    $USER, then the script file's owner).
 *
 * @return string
 */
function adminCliActorLabel(): string
{
    $osUser = '';

    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $userInfo = posix_getpwuid(posix_geteuid());
        if (is_array($userInfo) && isset($userInfo['name'])) {
            $osUser = (string) $userInfo['name'];
        }
    }

    if ($osUser === '') {
        $environmentUser = getenv('USER');
        if (is_string($environmentUser)) {
            $osUser = $environmentUser;
        }
    }

    if ($osUser === '') {
        $osUser = get_current_user();
    }

    $osUser = (string) preg_replace('/[^A-Za-z0-9._@-]/', '', $osUser);
    if ($osUser === '') {
        $osUser = 'unknown';
    }

    return 'cli:' . mb_substr($osUser, 0, 100);
}

/**
 * 🔎 Every account with this (normalised) email - normally 0 or 1.
 *
 * @param string $email Normalised email
 * @param bool   $forUpdate True inside a transaction: lock the row(s) until commit
 * @return array<int, array>|null Rows, or null on a database error
 */
function adminCliFindAccounts(string $email, bool $forUpdate = false): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    // 🪪 displayName and createdAt are shown to the operator before they
    //    confirm (decision 0010). The password hash itself is never read here.
    // 📧 Fourth-round review, Medium 1: the typed address must be EXACTLY the
    //    account's (fn_email_match.php; require_once does nothing twice).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email_match.php';

    $sql = 'SELECT `userID`, `email`, `displayName`, `createdAt`, `roleID`, `status`, `emailVerifiedAt`, '
        . "(`passwordHash` IS NOT NULL AND `passwordHash` <> '') AS `hasPassword` "
        . 'FROM `tblUsers` WHERE ' . emailExactMatchSql('email') . ' LIMIT 2';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    try {
        $stmt = dbQuery($sql, 'ss', emailExactMatchParams($email));
        $result = $stmt->get_result();
        $rows = [];
        while (($row = $result->fetch_assoc()) !== null) {
            $rows[] = $row;
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}

/**
 * 📋 Every account with the Global Admin role (working or not).
 *
 * @return array<int, array>|null Rows (userID, email, status, emailVerifiedAt), or null on error
 */
function adminCliListAdmins(): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `userID`, `email`, `status`, `emailVerifiedAt` FROM `tblUsers` WHERE `roleID` = ? ORDER BY `userID` ASC',
            'i',
            [CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $result = $stmt->get_result();
        $rows = [];
        while (($row = $result->fetch_assoc()) !== null) {
            $rows[] = $row;
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}

/**
 * ↩️ Roll back quietly (a failed rollback cannot make things worse).
 *
 * @param \mysqli $db Connection
 * @return void
 */
function adminRollbackQuietly(\mysqli $db): void
{
    try {
        $db->rollback();
    } catch (\Throwable $e) {
        // Nothing more can be done; the caller reports the original failure.
    }
}

// ==============================================================================
// ⌨️ COMMAND LINE: typing a new password without showing it (decision 0010)
// ==============================================================================
// The new password is ONLY ever read from a real terminal, with the
// terminal's echo switched off by the standard "stty" command. There is no
// command-line option, environment variable or pipe that can supply it: an
// option would land in the shell history and the process list, and a pipe or
// a file means a copy of the password exists somewhere else. If the input is
// not a terminal, or the typing cannot be hidden, the command refuses rather
// than read a password that might be shown or stored.
//
// "stty" is run with proc_open() and an ARGUMENT LIST (no shell is involved),
// with the process's own keyboard input handed to it, so it changes the
// operator's terminal. The only arguments ever passed are "-g", "-a",
// "-echo" or the saved settings that "stty -g" printed (checked against a
// strict pattern first).
// @see https://www.php.net/manual/en/function.proc-open.php
// @see https://www.php.net/manual/en/function.stream-isatty.php
// ==============================================================================

/** @var string The shape of the saved settings "stty -g" prints (BSD/macOS and GNU/Linux). */
if (!defined('CUERCODE_ADMIN_STTY_SETTINGS_PATTERN')) {
    define('CUERCODE_ADMIN_STTY_SETTINGS_PATTERN', '/^[A-Za-z0-9][A-Za-z0-9:=._-]{0,1023}$/');
}

/** @var int How many times the operator may try to type an acceptable new password. */
if (!defined('CUERCODE_ADMIN_CLI_PASSWORD_TRIES')) {
    define('CUERCODE_ADMIN_CLI_PASSWORD_TRIES', 3);
}

/**
 * 🖥️ Run "stty" on this process's own terminal, with no shell.
 *
 * @param array<int, string> $arguments '-g', '-a', '-echo' or saved settings ONLY
 * @return string|null What stty printed, or null when it could not run or failed
 */
function adminCliRunStty(array $arguments): ?string
{
    if (!defined('STDIN') || !function_exists('proc_open')) {
        return null;
    }

    // 🛡️ Allow-list every argument (no shell is used, but nothing unexpected
    //    reaches stty either).
    foreach ($arguments as $argument) {
        $argument = (string) $argument;
        $isFixed  = in_array($argument, ['-g', '-a', '-echo'], true);
        $isSaved  = (preg_match(CUERCODE_ADMIN_STTY_SETTINGS_PATTERN, $argument) === 1);
        if (!$isFixed && !$isSaved) {
            return null;
        }
    }

    // 0 = OUR keyboard input (so stty changes the operator's terminal);
    // 1 and 2 = pipes (stty's own output and error text are kept out of view).
    $descriptors = [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];

    try {
        $process = proc_open(array_merge(['stty'], array_values($arguments)), $descriptors, $pipes);
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_resource($process)) {
        return null;
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || !is_string($output)) {
        return null;
    }

    return $output;
}

/**
 * 🗃️ Remember (or recall, or forget) the terminal settings to put back.
 *
 * @param string $action   'remember', 'forget' or 'get'
 * @param string $settings With 'remember': the output of "stty -g"
 * @return string The remembered settings ('' when none)
 */
function adminCliTerminalState(string $action, string $settings = ''): string
{
    static $saved = '';

    if ($action === 'remember') {
        $saved = $settings;
    } elseif ($action === 'forget') {
        $saved = '';
    }

    return $saved;
}

/**
 * ↩️ Put the terminal back as it was (typing visible again). Safe to call
 *    any number of times; also registered as a shutdown function and called
 *    from the Ctrl+C handler, so the terminal is not left "blind".
 *
 * @return void
 */
function adminCliTerminalRestore(): void
{
    $saved = adminCliTerminalState('get');

    if ($saved !== '') {
        $restored = adminCliRunStty([$saved]);
        adminCliTerminalState('forget');

        // 🆘 Review fix: if putting the terminal back FAILED, the operator may
        //    be typing blind, so say how to fix it (on the error channel, so a
        //    redirect of the normal output does not hide it).
        if ($restored === null && defined('STDERR')) {
            fwrite(STDERR, PHP_EOL . 'The terminal could not be put back as it was. If your typing is invisible, type "stty sane" and press Enter.' . PHP_EOL);
        }
    }
}

/**
 * 🧹 Throw away anything already typed or pasted ahead on the keyboard input.
 *
 * Without this, text pasted after the answer to an earlier question (for
 * example "you@example.com" followed by a password on the next line) would be
 * taken as the answer to the NEXT hidden prompt. Reads and drops whatever is
 * waiting, without waiting for more. Best effort: a terminal that cannot be
 * read without waiting is left alone.
 *
 * @return int How many bytes were thrown away (0 when nothing was waiting)
 */
function adminCliDiscardPendingInput(): int
{
    if (!defined('STDIN') || !function_exists('stream_set_blocking')) {
        return 0;
    }

    $discarded = 0;

    if (!@stream_set_blocking(STDIN, false)) {
        return 0;
    }

    // A pasted-ahead block is short; the cap only guards against a never-ending stream.
    for ($rounds = 0; $rounds < 64; $rounds++) {
        $chunk = fread(STDIN, 8192);
        if (!is_string($chunk) || $chunk === '') {
            break;
        }
        $discarded += strlen($chunk);
    }

    stream_set_blocking(STDIN, true);

    return $discarded;
}

/**
 * 🚦 Why a hidden password cannot be typed here ('' when it can).
 *
 * Checked BEFORE anything is asked, so the operator is never asked to
 * confirm and then refused.
 *
 * @return string A plain-English reason, or '' when everything is in place
 */
function adminCliHiddenInputProblem(): string
{
    if (!defined('STDIN')) {
        return 'there is no keyboard input (this is not the command line)';
    }

    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        return 'its input is not a terminal (it is coming from a file, a pipe or a scheduled job)';
    }

    if (!function_exists('proc_open')) {
        return 'this server does not let PHP run the "stty" command, which hides what you type';
    }

    $settings = adminCliRunStty(['-g']);

    if ($settings === null || preg_match(CUERCODE_ADMIN_STTY_SETTINGS_PATTERN, trim($settings)) !== 1) {
        return 'the terminal settings could not be read, so your typing could not be hidden';
    }

    return '';
}

/**
 * ⌨️ Read ONE line from the terminal with the typing hidden.
 *
 * Refuses (reads nothing) when the terminal's echo cannot be switched off
 * AND confirmed off ("stty -a" must list "-echo").
 *
 * @param string $prompt What to print before reading
 * @return array{ok: bool, line: string|null, error: string}
 */
function adminCliReadHiddenLine(string $prompt): array
{
    $settings = adminCliRunStty(['-g']);

    if ($settings === null || preg_match(CUERCODE_ADMIN_STTY_SETTINGS_PATTERN, trim($settings)) !== 1) {
        return ['ok' => false, 'line' => null, 'error' => 'the terminal settings could not be read, so your typing could not be hidden'];
    }

    adminCliTerminalState('remember', trim($settings));

    $switchedOff = adminCliRunStty(['-echo']);
    $nowSettings = adminCliRunStty(['-a']);

    if ($switchedOff === null || $nowSettings === null || preg_match('/(^|\s)-echo(\s|$)/', $nowSettings) !== 1) {
        adminCliTerminalRestore();
        return ['ok' => false, 'line' => null, 'error' => 'your typing could not be hidden, so nothing was read'];
    }

    // 🧹 Review fix: drop anything pasted ahead BEFORE asking, so earlier
    //    pasted text is never taken as this password.
    adminCliDiscardPendingInput();

    fwrite(STDOUT, $prompt);
    $raw = fgets(STDIN);
    adminCliTerminalRestore();

    // ⏎ The Enter key was not shown either, so move to a new line ourselves.
    fwrite(STDOUT, PHP_EOL);

    $line = adminCliStripLineEnding($raw);
    unset($raw);

    if ($line === null) {
        return ['ok' => false, 'line' => null, 'error' => 'nothing could be read (the input ended)'];
    }

    return ['ok' => true, 'line' => $line, 'error' => ''];
}

/**
 * 🛑 While the password is being typed, make Ctrl+C (and a "terminate"
 *    signal) put the terminal back before stopping. Needs the pcntl
 *    extension, which many hosts leave out - the caller then prints how to
 *    get the typing back ("stty sane").
 *
 * @param bool $on True to install, false to put the normal behaviour back
 * @return bool True when the signals are being handled
 */
function adminCliGuardSignalsWhileTyping(bool $on): bool
{
    if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !defined('SIGINT') || !defined('SIGTERM') || !defined('SIG_DFL')) {
        return false;
    }

    if (!$on) {
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
        return true;
    }

    // @see https://www.php.net/manual/en/function.pcntl-async-signals.php
    pcntl_async_signals(true);

    $handler = static function (int $signal): void {
        adminCliTerminalRestore();
        fwrite(STDERR, PHP_EOL . 'Stopped. Nothing was changed.' . PHP_EOL);
        if (!defined('CUERCODE_ADMIN_CLI_FINISHED')) {
            define('CUERCODE_ADMIN_CLI_FINISHED', true);
        }
        exit(CUERCODE_ADMIN_CLI_EXIT_REFUSED);
    };

    pcntl_signal(SIGINT, $handler);
    pcntl_signal(SIGTERM, $handler);

    return true;
}

/**
 * 📏 The fewest characters a password may have: the password_min_length
 *    setting, as sign-up and "Forgot password" use it.
 *
 * @return int
 */
function adminCliPasswordMinLength(): int
{
    $minLength = 8;
    if (defined('CUERCODE_PASSWORD_MIN_LENGTH_DEFAULT')) {
        $minLength = (int) CUERCODE_PASSWORD_MIN_LENGTH_DEFAULT;
    }

    if (function_exists('getConfig')) {
        $minLength = (int) getConfig('password_min_length', $minLength);
    }

    if ($minLength < 1) {
        $minLength = 8;
    }

    return $minLength;
}

/**
 * 🔑 Ask the operator for the NEW password (hidden, twice, up to three
 *    tries), check it with the site's rules and hash it with the site's own
 *    hashPassword() (Argon2id). The plain password never leaves this function.
 *
 * Hashing happens here, BEFORE the database transaction starts, so the
 * account row is locked only for the few quick statements that change it.
 *
 * @return array{ok: bool, hash: string|null, exitCode: int, message: string}
 */
function adminCliAskNewPasswordHash(): array
{
    $result = ['ok' => false, 'hash' => null, 'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => ''];

    if (!function_exists('hashPassword') || !function_exists('validatePasswordPolicy')) {
        $result['exitCode'] = CUERCODE_ADMIN_CLI_EXIT_FAILED;
        $result['message']  = 'Nothing was changed: the password functions (fn_password.php) could not be loaded.';
        return $result;
    }

    $minLength = adminCliPasswordMinLength();

    // 🧯 Whatever happens next, the terminal gets its typing back.
    register_shutdown_function('adminCliTerminalRestore');
    $signalsGuarded = adminCliGuardSignalsWhileTyping(true);

    fwrite(STDOUT, adminCliPasswordRulesText($minLength) . PHP_EOL);
    // 🆘 Review fix: the hint is also useful when the terminal could not be
    //    restored; adminCliTerminalRestore() prints it in that case.
    if (!$signalsGuarded) {
        fwrite(STDOUT, '(If you stop with Ctrl+C and your typing stays invisible afterwards, type "stty sane" and press Enter.)' . PHP_EOL);
    }

    try {
        for ($attempt = 1; $attempt <= CUERCODE_ADMIN_CLI_PASSWORD_TRIES; $attempt++) {
            $first = adminCliReadHiddenLine('New password: ');
            if ($first['ok'] !== true) {
                $result['message'] = 'Nothing was changed: ' . $first['error'] . '.';
                return $result;
            }

            $second = adminCliReadHiddenLine('Type the new password again: ');
            if ($second['ok'] !== true) {
                unset($first);
                $result['message'] = 'Nothing was changed: ' . $second['error'] . '.';
                return $result;
            }

            $check = adminCliNewPasswordCheck($first['line'], $second['line'], $minLength);

            if ($check['ok'] === true) {
                try {
                    $hash = hashPassword((string) $first['line']);
                } catch (\Throwable $e) {
                    unset($first, $second);
                    $result['exitCode'] = CUERCODE_ADMIN_CLI_EXIT_FAILED;
                    $result['message']  = 'Nothing was changed: the new password could not be stored safely (hashing failed - see the error log).';
                    if (function_exists('logError')) {
                        logError('error', 'Command-line Global Admin grant: password hashing failed', get_class($e));
                    }
                    return $result;
                }

                unset($first, $second);
                $result['ok']       = true;
                $result['hash']     = $hash;
                $result['exitCode'] = CUERCODE_ADMIN_CLI_EXIT_OK;
                return $result;
            }

            unset($first, $second);

            $triesLeft = CUERCODE_ADMIN_CLI_PASSWORD_TRIES - $attempt;
            if ($triesLeft > 0) {
                $triesWord = 'tries';
                if ($triesLeft === 1) {
                    $triesWord = 'try';
                }
                fwrite(STDOUT, $check['error'] . ' Please try again (' . $triesLeft . ' more ' . $triesWord . ').' . PHP_EOL);
            } else {
                fwrite(STDOUT, $check['error'] . PHP_EOL);
            }
        }
    } finally {
        adminCliGuardSignalsWhileTyping(false);
        adminCliTerminalRestore();
    }

    $result['message'] = 'Nothing was changed: no acceptable new password was typed after ' . CUERCODE_ADMIN_CLI_PASSWORD_TRIES . ' tries.';

    return $result;
}

/**
 * 📭 Cancel the emails still waiting to be sent to an account that has just
 *    been activated at the command line (#113 B9, findings 4 and 6b).
 *
 * Why: the person registered, so a "please verify your address" email (and
 * possibly a "reset your password" one) was queued. `grant --activate` then
 * activates the account itself, so those emails would arrive later, when
 * email is switched on, pointing at an account that is already verified. This
 * marks them 'skipped' (the queue's own word for "deliberately not sent") and
 * clears their stored details, the same way the queue runner does for an
 * expired link.
 *
 * Only WAITING rows are touched, matching skipExpiredEmailQueueRows(): status
 * 'queued', or 'failed' with attempts left. A row being sent right now
 * ('sending'), one already sent, one given up and rows of any other template
 * are left alone. Matching is by the recipient address (the queue stores no
 * account number) and the template name. The address must be EXACTLY the
 * account's (emailExactMatchSql(); fourth-round review, Medium 1): the
 * column's own comparison would also cancel emails to an accented or
 * full-width look-alike address.
 *
 * It runs INSIDE the caller's transaction and throws on a database error, so
 * a failure rolls the whole grant back. The returned counts are the only
 * thing that is audited (never an address, link or subject).
 *
 * @param string $email Normalised email address of the account
 * @return array{verification: int, password_reset: int} Rows cancelled, by kind
 */
function adminCliCancelUnsentAccountEmails(string $email): array
{
    $cancelled = ['verification' => 0, 'password_reset' => 0];

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email_match.php';

    foreach (['verification', 'password_reset'] as $templateKey) {
        $stmt = dbQuery(
            'UPDATE `tblEmailQueue` '
            . "SET `status` = 'skipped', `lastError` = ?, `paramsJSON` = NULL, `updatedAt` = NOW() "
            . 'WHERE ' . emailExactMatchSql('toAddress') . ' AND `templateKey` = ? '
            . "AND `status` IN ('queued', 'failed') AND `attempts` < `maxAttempts`",
            'ssss',
            array_merge(
                ['Cancelled: the account was activated at the command line, so this email is no longer needed'],
                emailExactMatchParams($email),
                [$templateKey]
            )
        );
        $cancelled[$templateKey] = (int) $stmt->affected_rows;
        $stmt->close();
    }

    return $cancelled;
}

/**
 * ✅ `grant`: make the account a Global Admin (and, with --activate, active
 *    with a checked email), and write the admin.grant audit row - in ONE
 *    transaction, so neither can happen without the other (plan §6.2).
 *
 * The account is read again, locked, inside the transaction and the decision
 * is re-made on that fresh copy, so nothing that changed in the meantime can
 * slip through. It must also still be the account the operator was shown
 * ($expectedUserID).
 *
 * 🔐 Decision 0010: when the decision says 'resetsPassword' (a pending
 *    account, or one with no checked email, with --activate), the SAME
 *    transaction also stores the new password hash, clears any sign-in
 *    lock-out and removes every earlier way into the account
 *    (accountRemoveOtherWaysIn() in fn_auth.php). The audit row records
 *    password_reset: true and HOW MANY of each thing were removed - never
 *    the password or its hash. Without a new hash such an account is
 *    refused; a hash for an account that no longer needs one is refused too
 *    (it changed while the operator was typing).
 *
 * @param string      $email           Normalised email
 * @param bool        $activate        --activate was given
 * @param string      $actorLabel      From adminCliActorLabel()
 * @param int|null    $expectedUserID  The account number shown to the operator (null = not checked)
 * @param string|null $newPasswordHash From adminCliAskNewPasswordHash() (a hash, never the password)
 * @return array{exitCode: int, message: string, warnings: array<int, string>}
 */
function adminCliGrant(
    string $email,
    bool $activate,
    string $actorLabel,
    ?int $expectedUserID = null,
    #[\SensitiveParameter] ?string $newPasswordHash = null
): array {
    $hasNewHash = ($newPasswordHash !== null && $newPasswordHash !== '');

    // 🛡️ Only a real password hash is ever stored - never plain text by mistake.
    //    @see https://www.php.net/manual/en/function.password-get-info.php
    if ($hasNewHash) {
        $hashInfo = password_get_info((string) $newPasswordHash);
        if (!isset($hashInfo['algoName']) || $hashInfo['algoName'] === 'unknown') {
            return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: the new password was not in its stored (hashed) form.', 'warnings' => []];
        }
    }

    if (!function_exists('getDB') || !function_exists('dbQuery')) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'The database is not available.', 'warnings' => []];
    }

    $db = getDB();
    $transactionStarted = false;

    try {
        $db->begin_transaction();
        $transactionStarted = true;

        $rows = adminCliFindAccounts($email, true);
        if ($rows === null) {
            throw new \RuntimeException('account lookup failed');
        }

        $decision = adminGrantDecision($rows, $activate);
        if ($decision['outcome'] !== 'grant') {
            adminRollbackQuietly($db);
            $exitCode = CUERCODE_ADMIN_CLI_EXIT_REFUSED;
            if ($decision['outcome'] === 'nothing') {
                $exitCode = CUERCODE_ADMIN_CLI_EXIT_OK;
            }
            return ['exitCode' => $exitCode, 'message' => $decision['message'], 'warnings' => $decision['warnings']];
        }

        $row    = $rows[0];
        $userID = (int) $row['userID'];

        // 🪪 Still the account the operator was shown? (Email addresses are
        //    unique, so a different number means it was replaced meanwhile.)
        if ($expectedUserID !== null && $userID !== $expectedUserID) {
            adminRollbackQuietly($db);
            return [
                'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
                'message'  => 'Nothing was changed: the account with that email address is not the one you were shown a moment ago. Run the command again and check the details.',
                'warnings' => [],
            ];
        }

        // 🔐 Decision 0010: a new password exactly when one is needed.
        if ($decision['resetsPassword'] && !$hasNewHash) {
            adminRollbackQuietly($db);
            return [
                'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
                'message'  => 'Nothing was changed: this account has not proved its email address, so it can only be activated with a new password typed at the keyboard (decision 0010).',
                'warnings' => [],
            ];
        }

        if (!$decision['resetsPassword'] && $hasNewHash) {
            adminRollbackQuietly($db);
            return [
                'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
                'message'  => 'Nothing was changed: the account changed while you were typing (it no longer needs a new password). Run the command again.',
                'warnings' => [],
            ];
        }

        $before = ['roleID' => $row['roleID'], 'status' => (string) $row['status'], 'emailVerifiedAt' => $row['emailVerifiedAt']];
        $after  = ['roleID' => CUERCODE_ROLE_GLOBAL_ADMIN, 'status' => (string) $row['status'], 'emailVerifiedAt' => $row['emailVerifiedAt']];

        $removed = [];

        if ($decision['resetsPassword']) {
            // 🔐 Decision 0010: role, activation, the NEW password and a clean
            //    lock-out counter in one statement. The old password (which may
            //    be a stranger's) stops working at commit.
            $stmt = dbQuery(
                "UPDATE `tblUsers` SET `roleID` = ?, `status` = 'active', `emailVerifiedAt` = COALESCE(`emailVerifiedAt`, UTC_TIMESTAMP()), "
                . '`passwordHash` = ?, `failedLoginCount` = 0, `lockedUntil` = NULL '
                . "WHERE `userID` = ? AND `status` IN ('pending', 'active') AND `passwordHash` IS NOT NULL",
                'isi',
                [CUERCODE_ROLE_GLOBAL_ADMIN, (string) $newPasswordHash, $userID]
            );
            $after['status'] = 'active';
            if ($row['emailVerifiedAt'] === null) {
                $after['emailVerifiedAt'] = 'set to now (UTC)';
            }
        } elseif ($decision['activates']) {
            // ✳️ --activate: whoever can run commands on the server already
            //    controls the site, so marking this email as checked is safe.
            $stmt = dbQuery(
                "UPDATE `tblUsers` SET `roleID` = ?, `status` = 'active', `emailVerifiedAt` = COALESCE(`emailVerifiedAt`, UTC_TIMESTAMP()) "
                . "WHERE `userID` = ? AND `status` IN ('pending', 'active') AND `passwordHash` IS NOT NULL",
                'ii',
                [CUERCODE_ROLE_GLOBAL_ADMIN, $userID]
            );
            $after['status'] = 'active';
            if ($row['emailVerifiedAt'] === null) {
                $after['emailVerifiedAt'] = 'set to now (UTC)';
            }
        } else {
            $stmt = dbQuery(
                "UPDATE `tblUsers` SET `roleID` = ? WHERE `userID` = ? AND `status` IN ('pending', 'active') AND `passwordHash` IS NOT NULL",
                'ii',
                [CUERCODE_ROLE_GLOBAL_ADMIN, $userID]
            );
        }
        $changedRows = $stmt->affected_rows;
        $stmt->close();

        if ($changedRows !== 1) {
            throw new \RuntimeException('the account changed while it was being updated');
        }

        $changes = adminAuditChanges($before, $after, []);
        $reason  = null;

        // 📭 #113 B9 (findings 4 and 6b): an activated account no longer needs its
        //    waiting "verify" or "reset" emails. Same transaction; counts only.
        $emailsCancelled = ['verification' => 0, 'password_reset' => 0];
        if ($decision['activates']) {
            $emailsCancelled = adminCliCancelUnsentAccountEmails((string) $row['email']);
            $changes['emails_cancelled'] = [
                'old' => null,
                'new' => [
                    'verification_emails_cancelled' => $emailsCancelled['verification'],
                    'password_reset_emails_cancelled' => $emailsCancelled['password_reset'],
                ],
            ];
        }

        if ($decision['resetsPassword']) {
            // 🚪 Every earlier way in, removed in THIS transaction. The list
            //    of "doors" lives in ONE place, fn_auth.php
            //    accountRemoveOtherWaysIn(), shared with the password reset
            //    (decision 0013). Unused email-check links are left (false):
            //    they only work on a pending account, and this transaction
            //    activates it - decision 0010 records exactly five counts.
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_auth.php';
            $removed = accountRemoveOtherWaysIn($userID, false);

            // 🧾 What happened - counts only, never the password or its hash.
            $changes['password_reset'] = ['old' => false, 'new' => true];
            $changes['access_removed'] = ['old' => null, 'new' => $removed];

            $registeredAt = 'an unknown time';
            if (isset($row['createdAt'])) {
                $registeredAt = adminCliSafeDisplay($row['createdAt'], 40) . ' UTC';
            }
            $reason = 'Decision 0010: the account had not proved its email address, so a new password was typed at the keyboard'
                . ' and every earlier way in was removed. Registered at ' . $registeredAt . ' (shown to the operator before confirming).';
        }

        $audited = adminAuditWrite([
            'actorType'   => 'cli',
            'actorUserID' => null,
            'actorLabel'  => $actorLabel,
            'action'      => 'admin.grant',
            'entityType'  => 'user',
            'entityKey'   => (string) $userID,
            'outcome'     => 'success',
            'changes'     => $changes,
            'reason'      => $reason,
        ]);

        if (!$audited) {
            throw new \RuntimeException('the audit row could not be written');
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            adminRollbackQuietly($db);
        }
        if (function_exists('logError')) {
            logError('error', 'Command-line Global Admin grant failed', get_class($e) . ': ' . $e->getMessage());
        }
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: ' . $e->getMessage() . '. Run it again.', 'warnings' => []];
    }

    $message = 'Done: the account is now a Global Admin.';
    if ($decision['resetsPassword']) {
        $message = 'Done: the account is now an active Global Admin with a checked email address and the new password you typed.'
            . ' Removed: ' . adminCliRemovedSummary($removed);
    } elseif ($decision['activates']) {
        $message = 'Done: the account is now an active Global Admin with a checked email address.';
    }

    // 📭 Say what happened to the waiting emails (counts only).
    if ($decision['activates']) {
        $message .= ' Waiting emails cancelled: ' . $emailsCancelled['verification'] . ' verification, '
            . $emailsCancelled['password_reset'] . ' password-reset.';
    }

    return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK, 'message' => $message, 'warnings' => $decision['warnings']];
}

/**
 * ❎ `revoke`: remove Global Admin access and write the admin.revoke audit
 *    row in ONE transaction. Every working admin row is locked first (SELECT
 *    ... FOR UPDATE), so two revokes at the same moment cannot both pass the
 *    "not the last admin" check (plan §6.5).
 *
 * @param string $email      Normalised email
 * @param string $actorLabel From adminCliActorLabel()
 * @return array{exitCode: int, message: string, warnings: array<int, string>}
 */
function adminCliRevoke(string $email, string $actorLabel): array
{
    if (!function_exists('getDB') || !function_exists('dbQuery')) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'The database is not available.', 'warnings' => []];
    }

    $db = getDB();
    $transactionStarted = false;

    try {
        $db->begin_transaction();
        $transactionStarted = true;

        // 🔒 Lock every working admin row until commit.
        $countStmt = dbQuery(
            'SELECT `userID` FROM `tblUsers` '
            . "WHERE `roleID` = ? AND `status` = 'active' AND `emailVerifiedAt` IS NOT NULL FOR UPDATE",
            'i',
            [CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $countResult = $countStmt->get_result();
        $effectiveCount = 0;
        while ($countResult->fetch_assoc() !== null) {
            $effectiveCount++;
        }
        $countStmt->close();

        $rows = adminCliFindAccounts($email, true);
        if ($rows === null) {
            throw new \RuntimeException('account lookup failed');
        }

        $decision = adminRevokeDecision($rows, $effectiveCount);
        if ($decision['outcome'] !== 'revoke') {
            adminRollbackQuietly($db);
            $exitCode = CUERCODE_ADMIN_CLI_EXIT_REFUSED;
            if ($decision['outcome'] === 'nothing') {
                $exitCode = CUERCODE_ADMIN_CLI_EXIT_OK;
            }
            return ['exitCode' => $exitCode, 'message' => $decision['message'], 'warnings' => []];
        }

        $userID = (int) $rows[0]['userID'];

        $stmt = dbQuery(
            'UPDATE `tblUsers` SET `roleID` = NULL WHERE `userID` = ? AND `roleID` = ?',
            'ii',
            [$userID, CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $changedRows = $stmt->affected_rows;
        $stmt->close();

        if ($changedRows !== 1) {
            throw new \RuntimeException('the account changed while it was being updated');
        }

        $audited = adminAuditWrite([
            'actorType'   => 'cli',
            'actorUserID' => null,
            'actorLabel'  => $actorLabel,
            'action'      => 'admin.revoke',
            'entityType'  => 'user',
            'entityKey'   => (string) $userID,
            'outcome'     => 'success',
            'changes'     => adminAuditChanges(['roleID' => CUERCODE_ROLE_GLOBAL_ADMIN], ['roleID' => null], []),
        ]);

        if (!$audited) {
            throw new \RuntimeException('the audit row could not be written');
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            adminRollbackQuietly($db);
        }
        if (function_exists('logError')) {
            logError('error', 'Command-line Global Admin revoke failed', get_class($e) . ': ' . $e->getMessage());
        }
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: ' . $e->getMessage() . '. Run it again.', 'warnings' => []];
    }

    return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK, 'message' => 'Done: Global Admin access was removed. It stops working on their next click.', 'warnings' => []];
}

/**
 * 👥 How many accounts hold the Global Admin role, WHATEVER their status
 *    (#210). Unlike adminCountGlobalAdmins() (working admins only), a
 *    waiting, suspended or even deleted account with the role counts too:
 *    `first-admin` must never run once anybody has ever been given it.
 *
 * @param bool $forUpdate True inside a transaction: a locking read, so a
 *                        change made by another connection meanwhile is seen
 *                        (and, with InnoDB's usual "repeatable read", the rows
 *                        read stay locked until commit)
 * @return int The count, or -1 when it could not be read
 */
function adminCountGlobalAdminRoleHolders(bool $forUpdate = false): int
{
    if (!function_exists('dbQuery')) {
        return -1;
    }

    $sql = 'SELECT `userID` FROM `tblUsers` WHERE `roleID` = ?';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    try {
        $stmt = dbQuery($sql, 'i', [CUERCODE_ROLE_GLOBAL_ADMIN]);
        $result = $stmt->get_result();
        $count = 0;
        while ($result->fetch_assoc() !== null) {
            $count++;
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return -1;
    }

    return $count;
}

/**
 * 🆕 `first-admin` (#210): the command-line way in to
 *    adminCreateFirstGlobalAdmin(). It refuses anything but the command
 *    line here too, so no web page can reach it by mistake; the set-up
 *    wizard (#216, decision 0092) calls the shared core directly, only
 *    after its own proof of server access.
 *
 * @param string $email           Email address (normalised again in the core)
 * @param string $displayName     The name the owner typed
 * @param string $actorLabel      From adminCliActorLabel()
 * @param string $newPasswordHash From adminCliAskNewPasswordHash() (a hash, never the password)
 * @param string $copy            From siteCopyCurrent() - which copy it runs on
 * @param int    $lockWaitSeconds Longest to wait for another run to finish
 * @return array{exitCode: int, message: string, warnings: array<int, string>, userID: int}
 */
function adminCliCreateFirstAdmin(
    string $email,
    string $displayName,
    string $actorLabel,
    #[\SensitiveParameter] string $newPasswordHash,
    string $copy,
    int $lockWaitSeconds = CUERCODE_ADMIN_FIRST_ADMIN_LOCK_WAIT
): array {
    // 🚫 Command line only: no web page may reach this wrapper.
    //    @see https://www.php.net/manual/en/reserved.constants.php (PHP_SAPI)
    if (PHP_SAPI !== 'cli') {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed: the first Global Admin can only be made from the server command line.', 'warnings' => [], 'userID' => 0];
    }

    return adminCreateFirstGlobalAdmin($email, $displayName, ['actorType' => 'cli', 'actorLabel' => $actorLabel, 'via' => 'cli'], $newPasswordHash, $copy, $lockWaitSeconds);
}

/**
 * 🆕 Make a NEW account and make it the FIRST Global Admin - only while no
 *    account holds the role - with its audit row, in ONE transaction (#210).
 *    Shared by the command line (`first-admin`, decision 0094) and the web
 *    set-up wizard (#216, decision 0092).
 *
 * Why it is safe:
 *   - It works only while NO account holds the Global Admin role
 *     (adminFirstAdminDecision()), decided again INSIDE the transaction with
 *     locking reads, so it can never add a Global Admin next to an existing
 *     one, and never takes over an existing account.
 *   - One run at a time: a database "named lock" (GET_LOCK, named for this
 *     database) is held from before the transaction until after it ends, so
 *     two runs at the same moment (two terminals, two browsers, or one of
 *     each) cannot both see "no Global Admin": the second waits, then sees
 *     the first one's account and refuses.
 *   - Who may call it: the command line (PHP_SAPI 'cli', $actor['via']
 *     'cli'), or the set-up wizard ($actor['via'] 'setup-wizard') only once
 *     that request has proved access to the server with the one-time setup
 *     key (setupWizardMarkProven(), fn_setup_wizard.php). Anything else is
 *     refused before the database is touched.
 *   - Only a password HASH arrives here; plain text is refused.
 *   - The account is active with its email address marked as checked (the
 *     person with access to the server vouches for it: no email is needed),
 *     and nothing is ever written about the password except its hash in
 *     tblUsers. The audit row (action admin.grant, so the admin area's "first
 *     seen" check knows how this admin came to be) records what was done and
 *     on which copy - never the password, its hash or the email address.
 *
 * @param string                $email           Email address (normalised here again)
 * @param string                $displayName     The name the owner typed
 * @param array<string, string> $actor           actorType ('cli' or 'system'), actorLabel, via ('cli' or 'setup-wizard')
 * @param string                $newPasswordHash A password hash, never the password
 * @param string                $copy            From siteCopyCurrent() - which copy it runs on
 * @param int                   $lockWaitSeconds Longest to wait for another run to finish
 * @return array{exitCode: int, message: string, warnings: array<int, string>, userID: int}
 */
function adminCreateFirstGlobalAdmin(
    string $email,
    string $displayName,
    array $actor,
    #[\SensitiveParameter] string $newPasswordHash,
    string $copy,
    int $lockWaitSeconds = CUERCODE_ADMIN_FIRST_ADMIN_LOCK_WAIT
): array {
    $via = '';
    if (isset($actor['via']) && is_string($actor['via'])) {
        $via = $actor['via'];
    }

    // 🚪 Only the two known ways in, each with its own proof.
    $viaAllowed = ($via === 'cli' && PHP_SAPI === 'cli')
        || ($via === 'setup-wizard' && function_exists('setupWizardIsProven') && setupWizardIsProven());
    if (!$viaAllowed) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed: the first Global Admin can only be made from the server command line or the set-up wizard.', 'warnings' => [], 'userID' => 0];
    }

    // 🛡️ Only a real password hash is ever stored - never plain text by mistake.
    //    @see https://www.php.net/manual/en/function.password-get-info.php
    $hashInfo = password_get_info($newPasswordHash);
    if (!isset($hashInfo['algoName']) || $hashInfo['algoName'] === 'unknown') {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: the new password was not in its stored (hashed) form.', 'warnings' => [], 'userID' => 0];
    }

    // 📧 The same tidy form as sign-up stores (trimmed, lower case).
    $email = adminNormaliseEmail($email);
    if ($email === '') {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed: that does not look like an email address.', 'warnings' => [], 'userID' => 0];
    }

    $nameCheck = adminCliDisplayNameCheck($displayName);
    if ($nameCheck['ok'] !== true) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed: ' . $nameCheck['error'], 'warnings' => [], 'userID' => 0];
    }

    // 🏷️ Decision 0085: a copy that cannot tell which copy it is changes nothing.
    if (!function_exists('siteCopyIsKnown') || !siteCopyIsKnown($copy)) {
        $why = 'this copy of the site cannot tell which copy it is.';
        if (function_exists('siteCopyUnknownAdvice')) {
            $why = siteCopyUnknownAdvice();
        }
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed, because ' . $why, 'warnings' => [], 'userID' => 0];
    }

    if (!function_exists('getDB') || !function_exists('dbQuery') || !adminLoadMigrationEngine() || !function_exists('migrationLockNameSqlExpression')) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: the database is not available.', 'warnings' => [], 'userID' => 0];
    }

    $db = getDB();
    $lockNameSql = migrationLockNameSqlExpression();

    // ------------------------------------------------------------------
    // 🔒 One run at a time (released in the "finally" below; the database
    //    also frees it if this process dies, when the connection closes).
    // ------------------------------------------------------------------
    try {
        $lockStmt = dbQuery(
            'SELECT GET_LOCK(' . $lockNameSql . ', ?) AS `gotLock`',
            'si',
            [CUERCODE_ADMIN_FIRST_ADMIN_LOCK_NAME, max(0, $lockWaitSeconds)]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
    } catch (\Throwable $e) {
        $lockRow = null;
    }

    if (!is_array($lockRow) || $lockRow['gotLock'] === null) {
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: the database could not make sure this is the only first-admin run. Run it again.', 'warnings' => [], 'userID' => 0];
    }

    if ((int) $lockRow['gotLock'] !== 1) {
        return [
            'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
            'message'  => 'Nothing was changed: another first-admin run is in progress against this database. Wait for it to finish, then check with "list".',
            'warnings' => [],
            'userID'   => 0,
        ];
    }

    $transactionStarted = false;
    $userID = 0;

    try {
        $db->begin_transaction();
        $transactionStarted = true;

        // 🔁 Decided again here, with locking reads, on what the database
        //    holds NOW (the wrapper's earlier look was only to refuse early).
        $roleHolders = adminCountGlobalAdminRoleHolders(true);
        $rows = adminCliFindAccounts($email, true);
        if ($rows === null) {
            throw new \RuntimeException('the account lookup failed');
        }

        $decision = adminFirstAdminDecision($roleHolders, $rows);
        if ($decision['ok'] !== true) {
            adminRollbackQuietly($db);
            $exitCode = CUERCODE_ADMIN_CLI_EXIT_REFUSED;
            if ($decision['code'] === 'count_failed') {
                $exitCode = CUERCODE_ADMIN_CLI_EXIT_FAILED;
            }
            return ['exitCode' => $exitCode, 'message' => $decision['message'], 'warnings' => [], 'userID' => 0];
        }

        // ✍️ The account: active, email checked now (UTC), the typed
        //    password's hash, and the Global Admin role.
        $stmt = dbQuery(
            'INSERT INTO `tblUsers` (`email`, `passwordHash`, `displayName`, `status`, `emailVerifiedAt`, `roleID`) '
            . "VALUES (?, ?, ?, 'active', UTC_TIMESTAMP(), ?)",
            'sssi',
            [$email, $newPasswordHash, $nameCheck['name'], CUERCODE_ROLE_GLOBAL_ADMIN]
        );
        $insertedRows = $stmt->affected_rows;
        $userID = (int) $stmt->insert_id;
        $stmt->close();

        if ($insertedRows !== 1 || $userID < 1) {
            throw new \RuntimeException('the account could not be created');
        }

        // 🧾 What happened - never the password, its hash or the address.
        $changes = adminAuditChanges(
            ['account_created' => false, 'roleID' => null, 'status' => null, 'emailVerifiedAt' => null],
            ['account_created' => true, 'roleID' => CUERCODE_ROLE_GLOBAL_ADMIN, 'status' => 'active', 'emailVerifiedAt' => 'set to now (UTC)'],
            []
        );

        $copyLabel = $copy;
        if (function_exists('siteCopyLabel')) {
            $copyLabel = siteCopyLabel($copy);
        }

        $actorLabelText = 'unknown';
        if (isset($actor['actorLabel']) && is_string($actor['actorLabel'])) {
            $actorLabelText = $actor['actorLabel'];
        }

        // 🧾 Who acted: the command line, or the set-up wizard (#216), which
        //    is recorded as the system with its own label and the request's
        //    address and browser (adminAuditRequestContext()).
        $auditEntry = [
            'actorType'   => 'cli',
            'actorUserID' => null,
            'actorLabel'  => $actorLabelText,
            'action'      => 'admin.grant',
            'entityType'  => 'user',
            'entityKey'   => (string) $userID,
            'outcome'     => 'success',
            'changes'     => $changes,
            'reason'      => 'First Global Admin (#210): no account held the Global Admin role, so this new account was made at the command line on the '
                . $copyLabel . ' copy, with its email address marked as checked and a password typed at the keyboard (hidden). No email was sent.',
        ];
        if ($via === 'setup-wizard') {
            $auditEntry['actorType'] = 'system';
            $auditEntry['reason']    = 'First Global Admin (#216, decision 0092): no account held the Global Admin role, so this new account was made in the web set-up wizard on the '
                . $copyLabel . ' copy, after the one-time setup key proved access to the server; its email address is marked as checked. No email was sent.';
            $auditEntry = array_merge($auditEntry, adminAuditRequestContext());
        }

        $audited = adminAuditWrite($auditEntry);

        if (!$audited) {
            throw new \RuntimeException('the audit row could not be written');
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            adminRollbackQuietly($db);
        }

        // 📧 A "duplicate" from the database means an address it counts as
        //    the same (its comparison ignores case and accents) already has
        //    an account. Its error text names the address, so it is never
        //    logged or shown - the same care as registerUser().
        $isDuplicate = ($e instanceof \mysqli_sql_exception && $e->getCode() === 1062)
            || stripos($e->getMessage(), 'duplicate entry') !== false;

        if ($isDuplicate) {
            if (function_exists('logError')) {
                logError('warning', 'Command-line first Global Admin refused', 'An account with an address the database counts as the same already exists (no address logged).');
            }
            return [
                'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
                'message'  => 'Nothing was changed: the database already has an account with an address it counts as the same as this one (for example the same letters with different accents).'
                    . ' Use another address, or make that account a Global Admin with "grant <email> --activate" on the live copy.',
                'warnings' => [],
                'userID'   => 0,
            ];
        }

        if (function_exists('logError')) {
            logError('error', 'Command-line first Global Admin failed', get_class($e) . ': ' . $e->getMessage());
        }
        // 🔒 #216: a web page never shows the database's own words (they
        //    can name tables, columns or the address); the log has them.
        $failure = $e->getMessage();
        if ($via !== 'cli') {
            $failure = 'the database refused the change (the server error log has the detail)';
        }
        return ['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: ' . $failure . '. Try again.', 'warnings' => [], 'userID' => 0];
    } finally {
        // 🔓 Free the lock whatever happened.
        try {
            $releaseStmt = dbQuery('SELECT RELEASE_LOCK(' . $lockNameSql . ') AS `released`', 's', [CUERCODE_ADMIN_FIRST_ADMIN_LOCK_NAME]);
            $releaseStmt->get_result();
            $releaseStmt->close();
        } catch (\Throwable $e) {
            // The database frees it anyway when this connection closes.
        }
    }

    return [
        'exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK,
        'message'  => 'Done: account #' . $userID . ' (' . $email . ') was made and is now the first Global Admin: active, with its email address marked as checked'
            . ' and the password you typed. No email was sent. Sign in at /login/ on this copy (or any other once it is uploaded).',
        'warnings' => [],
        'userID'   => $userID,
    ];
}

// ==============================================================================
// 🎨 PURE: small shared pieces of page HTML (plan §7.5)
// ==============================================================================
// Every status is TEXT plus an icon - never colour alone - so it reads the
// same in dark mode, in each colourblind palette and with a screen reader.
// Everything printed is escaped with htmlspecialchars(..., ENT_QUOTES).
// ==============================================================================

/**
 * 🔤 Escape text for HTML (the one escaping rule every admin page uses).
 *
 * @param mixed $text Any value
 * @return string
 */
function adminEscape(mixed $text): string
{
    if ($text === null) {
        return '';
    }

    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

/**
 * 🚦 A status as text plus an icon, for example "✓ Set" or "✗ Not set". PURE.
 *
 * @param string $kind 'good', 'bad', 'warning', 'locked' or 'neutral'
 * @param string $text The words (escaped here)
 * @return string HTML
 */
function adminStatusHtml(string $kind, string $text): string
{
    $icon = 'fa-circle-info';
    $tone = 'text-body-secondary';

    if ($kind === 'good') {
        $icon = 'fa-circle-check';
        $tone = 'text-success-emphasis';
    } elseif ($kind === 'bad') {
        $icon = 'fa-circle-xmark';
        $tone = 'text-danger-emphasis';
    } elseif ($kind === 'warning') {
        $icon = 'fa-triangle-exclamation';
        $tone = 'text-warning-emphasis';
    } elseif ($kind === 'locked') {
        $icon = 'fa-lock';
        $tone = 'text-body-secondary';
    }

    return '<span class="' . $tone . '"><i class="fa-solid ' . $icon . ' me-1" aria-hidden="true"></i>' . adminEscape($text) . '</span>';
}

/**
 * 💬 The one-time messages (from adminFlashTake() or built on the page) as
 *    Bootstrap alerts. Errors use role="alert" and the first one is given
 *    focus by cuercode-admin.js (data-admin-focus); everything else uses
 *    role="status". PURE.
 *
 * @param array<int, array{type: string, text: string, lines?: array<int, string>}> $messages
 * @return string HTML ('' when there are none)
 */
function adminRenderMessages(array $messages): string
{
    $html = '';
    $focusGiven = false;

    foreach ($messages as $message) {
        $type = 'info';
        if (isset($message['type']) && in_array($message['type'], ['success', 'danger', 'warning', 'info'], true)) {
            $type = $message['type'];
        }

        $role = 'status';
        $icon = 'fa-circle-info';
        $focusAttribute = '';

        if ($type === 'success') {
            $icon = 'fa-circle-check';
        } elseif ($type === 'danger') {
            $role = 'alert';
            $icon = 'fa-triangle-exclamation';
            if (!$focusGiven) {
                $focusAttribute = ' tabindex="-1" data-admin-focus="1"';
                $focusGiven = true;
            }
        } elseif ($type === 'warning') {
            $icon = 'fa-triangle-exclamation';
        }

        $text = '';
        if (isset($message['text'])) {
            $text = (string) $message['text'];
        }

        $html .= '<div class="alert alert-' . $type . '" role="' . $role . '"' . $focusAttribute . '>';
        $html .= '<i class="fa-solid ' . $icon . ' me-1" aria-hidden="true"></i>' . adminEscape($text);

        if (isset($message['lines']) && is_array($message['lines']) && $message['lines'] !== []) {
            $html .= '<ul class="mb-0 mt-2 small">';
            foreach ($message['lines'] as $line) {
                $html .= '<li>' . adminEscape($line) . '</li>';
            }
            $html .= '</ul>';
        }

        $html .= '</div>';
    }

    return $html;
}
