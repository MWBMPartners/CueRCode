<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Test accounts, testers and who may open a test site (#210 P8)
 * ==============================================================================
 *
 * Path: _functions/fn_site_copy_accounts.php
 *
 * The live site and the test sites (alpha, beta, release-candidate "rc")
 * share ONE database (decisions 0071, 0072), so every account is a real
 * person's account on the live site. Upgrade 0043 adds two marks to an
 * account, set by a Global Admin ON THE LIVE SITE ONLY (/admin/testers/):
 *
 *   isTestAccount - a test account. On a test site the actions on members
 *                   (trust, suspending or lifting a code, abuse reports,
 *                   held codes, own limits) work only for test accounts
 *                   (decision 0078), and only a test account can be deleted
 *                   there (decision 0076).
 *   testerSites   - the test sites the person may open (decision 0077, one
 *                   tick per test site). Global Admins always get in.
 *
 * 🚪 THE TEST-SITE GATE (decisions 0073, 0077): on a test copy, every web
 *    request that runs the application (pages, the API with a session or an
 *    API key, downloads, the public report page, every redirect) passes
 *    through siteCopyTesterGate(), called by _includes/bootstrap.php. Only a
 *    Global Admin, or a person ticked for THIS test site, gets past it; a
 *    visitor who is not signed in may reach only the sign-in pages. It fails
 *    closed: anything that cannot be read or worked out means "no". The
 *    setup page does not load the start-up code; its own rule (decision
 *    0082: a completely empty database only) is in fn_install_checks.php.
 *    Live is not gated. A copy that cannot tell which copy it is is not
 *    gated either (decisions 0085 and 0086 decide what it may do), UNLESS
 *    it shows any sign of being a test copy (siteCopyTestHints(),
 *    fn_site_copy.php): then it is closed to everyone (#210 P8). A folder
 *    named live never shows such a sign (round 30 M1), so the live site is
 *    never closed or called a test site.
 *
 * 🔒 Before upgrade 0043 a test site treats nobody as a tester or a test
 *    account, so only Global Admins get in and no member action works there.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         _includes/sql/migrations/0043_test_accounts_and_testers.php
 * @see         public_html/admin/testers/index.php - where the marks are set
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

// 🏷️ Which copy this is (pure on loading).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy.php';

/** @var int The platform role of a Global Admin (install.sql: 1 = Global Admin; the same as fn_admin.php). */
if (!defined('CUERCODE_SITE_COPY_GLOBAL_ADMIN_ROLE')) {
    define('CUERCODE_SITE_COPY_GLOBAL_ADMIN_ROLE', 1);
}

// ==============================================================================
// 🧠 PURE: reading the marks
// ==============================================================================

/**
 * 📋 The test sites a person can be ticked for.
 *
 * @return array<int, string>
 */
function siteCopyTestSiteNames(): array
{
    return ['alpha', 'beta', 'rc'];
}

/**
 * 📋 The test sites in a stored testerSites value ("alpha,rc"). Anything
 *    that is not a test-site name is left out. PURE.
 *
 * @param mixed $value The stored value
 * @return array<int, string>
 */
function siteCopyTesterSitesFrom(mixed $value): array
{
    if (!is_string($value) || $value === '') {
        return [];
    }

    $sites = [];
    foreach (explode(',', $value) as $part) {
        $part = strtolower(trim($part));
        if (in_array($part, siteCopyTestSiteNames(), true) && !in_array($part, $sites, true)) {
            $sites[] = $part;
        }
    }

    return $sites;
}

/**
 * 🧾 The facts about one account the rules need, from its tblUsers row.
 *    PURE. Null when there is no row.
 *
 * @param array<string, mixed>|null $row userID, roleID, status, and (after upgrade 0043) isTestAccount, testerSites
 * @return array{userID: int, isGlobalAdmin: bool, isTestAccount: bool, testerSites: array<int, string>, status: string}|null
 */
function siteCopyAccountFactsFromRow(?array $row): ?array
{
    if (!is_array($row) || !isset($row['userID'])) {
        return null;
    }

    $status = '';
    if (isset($row['status']) && is_string($row['status'])) {
        $status = $row['status'];
    }
    $roleID = null;
    if (isset($row['roleID']) && is_numeric($row['roleID'])) {
        $roleID = (int) $row['roleID'];
    }

    $testerSites = '';
    if (isset($row['testerSites'])) {
        $testerSites = $row['testerSites'];
    }

    return [
        'userID'        => (int) $row['userID'],
        // 🔒 A suspended, deleted or not-yet-active ('pending') account counts
        //    as nothing, whatever its role. Round 30 Info (#210): 'pending'
        //    used to pass as a Global Admin; a tester has always needed
        //    'active', and signing in needs it too (currentUser()), so a
        //    waiting account's API key no longer opens a test site either.
        'isGlobalAdmin' => ($roleID === CUERCODE_SITE_COPY_GLOBAL_ADMIN_ROLE && $status === 'active'),
        'isTestAccount' => (isset($row['isTestAccount']) && (int) $row['isTestAccount'] === 1),
        'testerSites'   => siteCopyTesterSitesFrom($testerSites),
        'status'        => $status,
    ];
}

// ==============================================================================
// 🧠 PURE: the rules
// ==============================================================================

/**
 * 🚪 Decision 0077: may this account open this copy? '' = yes; otherwise
 *    the plain reason. PURE. Live (and an unknown copy) are not gated here.
 *    A test site: a Global Admin always; anyone else only when ticked for
 *    THIS test site and the account is active.
 *
 * @param string     $copy  The copy
 * @param array|null $facts From siteCopyAccountFacts() (null = nobody, or not readable)
 * @return string
 */
function siteCopyAccountMayEnterRefusal(string $copy, ?array $facts): string
{
    if (!siteCopyIsTest($copy)) {
        return '';
    }

    if (is_array($facts) && $facts['isGlobalAdmin'] === true) {
        return '';
    }

    if (is_array($facts) && $facts['status'] === 'active' && in_array($copy, $facts['testerSites'], true)) {
        return '';
    }

    if (!is_array($facts)) {
        return 'The ' . siteCopyLabel($copy) . ' test site is only for named testers. Sign in with an account that has been ticked for it.';
    }

    return 'Your account has not been ticked for the ' . siteCopyLabel($copy) . ' test site. A Global Admin can tick it on the live site (decision 0077).';
}

/**
 * 👥 Decision 0078: may this copy act on this member (trust, a code's
 *    suspension, an abuse report, a held code, an own limit)? '' = yes. PURE.
 *    Live and an unknown copy: '' (unchanged; an unknown copy's saves are
 *    refused elsewhere). A test site: only when the account is a test account.
 *
 * @param string     $copy   The copy
 * @param array|null $target The member's facts (null = no member, or not readable)
 * @return string
 */
function siteCopyMemberActionRefusalFor(string $copy, ?array $target): string
{
    if (!siteCopyIsTest($copy)) {
        return '';
    }

    if (is_array($target) && $target['isTestAccount'] === true) {
        return '';
    }

    return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database, so every code, report and account here is real. '
        . 'Actions on members\' codes, reports, trust and limits work on a test site only for accounts marked as test accounts (a Global Admin marks them on the live site, '
        . 'under Testers and test accounts), and this one is not: do this on the live site (decision 0078). Nothing was changed.';
}

/**
 * 🗑️ Decision 0076: may this account be deleted from this copy? '' = yes.
 *    PURE. Live: as before. A test site: only a test account. An unknown
 *    copy: never (it saves nothing, decision 0085).
 *
 * @param string     $copy  The copy
 * @param array|null $facts The account's facts (null = not readable)
 * @return string
 */
function siteCopyAccountDeletionRefusalFor(string $copy, ?array $facts): string
{
    if ($copy === 'live') {
        return '';
    }

    if (!siteCopyIsKnown($copy)) {
        return 'Nothing was deleted, because ' . siteCopyUnknownAdvice();
    }

    if (is_array($facts) && $facts['isTestAccount'] === true) {
        return '';
    }

    return 'This is the ' . siteCopyLabel($copy) . ' test site, which shares the live database, so deleting an account here deletes the real account. '
        . 'Only accounts marked as test accounts can be deleted from a test site: please delete this account on the live site (decision 0076). Nothing was deleted.';
}

/**
 * 🚪 The pages a visitor who is not (yet) let in may still reach on a test
 *    site: signing in (with a password, by email link, or with Google or
 *    Microsoft), signing out and the error pages. Registration is NOT one of
 *    them: a new account would be a real account on the live site.
 *
 * @return array<int, string> Path prefixes (each ends with "/" or is exact)
 */
function siteCopyTesterOpenPaths(): array
{
    return ['/login/', '/auth/', '/api/v1/auth/login', '/api/v1/auth/logout', '/error/', '/unavailable/'];
}

/**
 * 🧭 The request path, tidied: no query, no repeated slashes, no "." or ".."
 *    parts (they are refused: a path containing them is never "open"). PURE.
 *
 * @param string $requestUri $_SERVER['REQUEST_URI']
 * @return string|null Null when the path cannot be trusted
 */
function siteCopyTesterRequestPath(string $requestUri): ?string
{
    // 🧭 Round 31 L3 (#217): a request line's path is everything before the
    //    first "?" or "#". parse_url() is used ONLY for a full address
    //    ("http://host/path", which a client may send); for an ordinary path
    //    it read "//x/login/" as the server "x" and the path "/login/" (an
    //    open page), while Apache serves "/x/login/".
    if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $requestUri) === 1) {
        $path = parse_url($requestUri, PHP_URL_PATH);
    } else {
        $path = (string) preg_replace('/[?#].*$/s', '', $requestUri);
    }
    if (!is_string($path) || $path === '' || $path[0] !== '/') {
        return null;
    }

    $path = rawurldecode($path);
    if (str_contains($path, "\0") || str_contains($path, '\\') || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1) {
        return null;
    }

    return (string) preg_replace('#/{2,}#', '/', $path);
}

/**
 * 🔀 The API route of a request, from its PATH only (round 29 H1, #210):
 *    the ONE source of truth that the test-site gate and the API router
 *    (public_html/api/v1/index.php) both use. The rewrite rule's ?route=
 *    is never read: Apache adds the visitor's own query after it, and PHP
 *    keeps the LAST "route", so "/api/v1/auth/login?route=generate" was
 *    judged by the gate as the open sign-in route while the router ran
 *    "generate". PURE.
 *
 * @param string $requestUri $_SERVER['REQUEST_URI']
 * @return string|null The route ('' for the API's own address, e.g.
 *                     "auth/login", "download/<id>"), or null when the path
 *                     cannot be trusted (siteCopyTesterRequestPath())
 */
function apiRouteFromRequestUri(string $requestUri): ?string
{
    $path = siteCopyTesterRequestPath($requestUri);
    if ($path === null) {
        return null;
    }

    if ($path === '/api/v1' || $path === '/api/v1/' || $path === '/api/v1/index.php') {
        return '';
    }
    if (str_starts_with($path, '/api/v1/')) {
        return trim(substr($path, strlen('/api/v1/')), '/');
    }

    return '';
}

/**
 * 🚪 The gate's decision for one request on a copy. PURE.
 *
 * @param string     $copy   The copy
 * @param string     $uri    $_SERVER['REQUEST_URI']
 * @param array|null $facts  The signed-in person's (or the API key owner's) facts; null = nobody
 * @return array{allow: bool, reason: string, api: bool}
 */
function siteCopyTesterGateDecision(string $copy, string $uri, ?array $facts): array
{
    $path = siteCopyTesterRequestPath($uri);
    $api  = (is_string($path) && str_starts_with($path, '/api/'));

    $refusal = siteCopyAccountMayEnterRefusal($copy, $facts);
    if ($refusal === '') {
        return ['allow' => true, 'reason' => '', 'api' => $api];
    }

    // 🔑 Not let in: only the sign-in pages, and only with a clean path.
    if (is_string($path)) {
        foreach (siteCopyTesterOpenPaths() as $open) {
            $exact = !str_ends_with($open, '/');
            if (($exact && $path === $open) || (!$exact && ($path === rtrim($open, '/') || str_starts_with($path, $open)))) {
                return ['allow' => true, 'reason' => '', 'api' => $api];
            }
        }
    }

    return ['allow' => false, 'reason' => $refusal, 'api' => $api];
}

/**
 * 🚪 Round 30 L1 (#210): the gate's decision for EVERY person a request
 *    speaks for. PURE. A request may carry a signed-in session AND an
 *    X-API-Key header; the API acts for the key's owner, so judging only the
 *    signed-in person let a Global Admin's browser use a member's key on a
 *    test site. Now each one must be let in (the first refusal is given);
 *    with nobody at all, the request is judged as a visitor.
 *
 * @param string                     $copy       The copy
 * @param string                     $uri        $_SERVER['REQUEST_URI']
 * @param array<int, array|null>     $identities One entry per person the request speaks for:
 *                                               their facts, or null for one that could not
 *                                               be read (a key that is not a working key)
 * @return array{allow: bool, reason: string, api: bool}
 */
function siteCopyTesterGateDecisionForAll(string $copy, string $uri, array $identities): array
{
    if ($identities === []) {
        return siteCopyTesterGateDecision($copy, $uri, null);
    }

    $decision = ['allow' => true, 'reason' => '', 'api' => false];
    foreach ($identities as $facts) {
        if (!is_array($facts)) {
            $facts = null;
        }
        $decision = siteCopyTesterGateDecision($copy, $uri, $facts);
        if (!$decision['allow']) {
            return $decision;
        }
    }

    return $decision;
}

// ==============================================================================
// 🗄️ DATABASE
// ==============================================================================

/**
 * 🔎 Has upgrade 0043 been applied (tblUsers.isTestAccount and testerSites)?
 *    "Yes" is remembered for the run; a failed question means "no" (nobody
 *    is a tester or a test account then: closed).
 *
 * @param bool $forget True to ask again (tests, after an upgrade)
 * @return bool
 */
function siteCopyAccountsReady(bool $forget = false): bool
{
    static $known = null;

    if ($forget) {
        $known = null;
        return false;
    }
    if ($known === true) {
        return true;
    }
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            "SELECT COUNT(*) AS `found` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers' AND `COLUMN_NAME` IN (?, ?)",
            'ss',
            ['isTestAccount', 'testerSites']
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return false;
    }

    if (is_array($row) && (int) $row['found'] === 2) {
        $known = true;
        return true;
    }

    return false;
}

/**
 * 🧾 One account's facts, read fresh (null = no such account, or it could
 *    not be read: the rules then answer "no").
 *
 * @param int $userID
 * @return array{userID: int, isGlobalAdmin: bool, isTestAccount: bool, testerSites: array<int, string>, status: string}|null
 */
function siteCopyAccountFacts(int $userID): ?array
{
    if ($userID < 1 || !function_exists('dbQuery')) {
        return null;
    }

    $columns = '`userID`, `roleID`, `status`';
    if (siteCopyAccountsReady()) {
        $columns .= ', `isTestAccount`, `testerSites`';
    }

    try {
        $stmt = dbQuery('SELECT ' . $columns . ' FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'A test site could not read an account\'s test marks', get_class($e));
        }
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return siteCopyAccountFactsFromRow($row);
}

/**
 * 🏷️ The copy this request acts for: siteCopyValuesCopy() (which a
 *    command-line test can pretend), or siteCopyCurrent() when the settings
 *    layer is not loaded.
 *
 * @return string
 */
function siteCopyAccountsCopy(): string
{
    if (function_exists('siteCopyValuesCopy')) {
        return siteCopyValuesCopy();
    }

    return siteCopyCurrent();
}

/**
 * 🧾 The owner of one number found by a fixed query (a code, a report, a
 *    review flag). Null when there is none or it cannot be read.
 *
 * @param string $sql One "?" for the number; returns the column `owner`
 * @param int    $id
 * @return int|null
 */
function siteCopyOwnerFrom(string $sql, int $id): ?int
{
    if ($id < 1 || !function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery($sql, 'i', [$id]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row) || $row['owner'] === null) {
        return null;
    }

    return (int) $row['owner'];
}

/**
 * 👤 Who owns a dynamic code.
 *
 * @param int $redirectId
 * @return int|null
 */
function siteCopyOwnerOfRedirect(int $redirectId): ?int
{
    return siteCopyOwnerFrom('SELECT `ownerUserID` AS `owner` FROM `tblQRRedirects` WHERE `redirectID` = ? LIMIT 1', $redirectId);
}

/**
 * 👤 Who owns the code an abuse report is about (null for a report about a
 *    code that does not exist here).
 *
 * @param int $reportId
 * @return int|null
 */
function siteCopyOwnerOfReport(int $reportId): ?int
{
    return siteCopyOwnerFrom(
        'SELECT `r`.`ownerUserID` AS `owner` FROM `tblAbuseReports` AS `a` JOIN `tblQRRedirects` AS `r` ON `r`.`redirectID` = `a`.`redirectID` WHERE `a`.`reportID` = ? LIMIT 1',
        $reportId
    );
}

/**
 * 👤 Who a link-review flag is about.
 *
 * @param int $flagId
 * @return int|null
 */
function siteCopyOwnerOfFlag(int $flagId): ?int
{
    return siteCopyOwnerFrom('SELECT `userID` AS `owner` FROM `tblLinkReviewFlags` WHERE `flagID` = ? LIMIT 1', $flagId);
}

/**
 * 🔗 Round 28 L2 (decision 0078): may this copy act on this dynamic code
 *    (suspend or lift it, settle a held code or a report about it, end its
 *    cooling-off)? '' = yes. PURE.
 *
 *    Live and an unknown copy: '' (unchanged). A test site: yes for a code
 *    made ON THAT TEST SITE (it exists only there: its link is on the test
 *    site's own Go2My.Link account, and live cannot settle it, decision
 *    0087 item 5, so refusing would leave it stuck for ever), and for a
 *    test account's code; a code live or another copy made is refused.
 *
 * @param string     $copy    The copy acting
 * @param string     $rowCopy The copy that made the code (siteCopyRowCopyOf()), '' when not known
 * @param array|null $owner   The code owner's facts (null = none, or not readable)
 * @return string
 */
function siteCopyCodeActionRefusalFor(string $copy, string $rowCopy, ?array $owner): string
{
    if (!siteCopyIsTest($copy) || $rowCopy === $copy) {
        return '';
    }

    return siteCopyMemberActionRefusalFor($copy, $owner);
}

/**
 * 🔗 siteCopyCodeActionRefusalFor() for this copy and one code (read fresh).
 *    A code that cannot be read counts as not this test site's.
 *
 * @param int|null    $redirectId The code (null = none known)
 * @param string|null $copy       null = this copy
 * @return string
 */
function siteCopyCodeActionRefusal(?int $redirectId, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyAccountsCopy();
    }
    if (!siteCopyIsTest($copy)) {
        return '';
    }

    $rowCopy = '';
    $owner   = null;
    if ($redirectId !== null && $redirectId > 0 && function_exists('dbQuery')) {
        $columns = '\'live\' AS `siteCopy`';
        if (function_exists('siteCopyRowsReady') && siteCopyRowsReady()) {
            $columns = '`siteCopy`';
        }
        try {
            $stmt = dbQuery('SELECT ' . $columns . ', `ownerUserID` FROM `tblQRRedirects` WHERE `redirectID` = ? LIMIT 1', 'i', [$redirectId]);
            $row  = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            $row = null;
        }
        if (is_array($row)) {
            $rowCopy = (string) $row['siteCopy'];
            if ($row['ownerUserID'] !== null) {
                $owner = siteCopyAccountFacts((int) $row['ownerUserID']);
            }
        }
    }

    return siteCopyCodeActionRefusalFor($copy, $rowCopy, $owner);
}

/**
 * 👤 The code an abuse report is about (null for a report about a code that
 *    does not exist here).
 *
 * @param int $reportId
 * @return int|null
 */
function siteCopyRedirectOfReport(int $reportId): ?int
{
    return siteCopyOwnerFrom('SELECT `redirectID` AS `owner` FROM `tblAbuseReports` WHERE `reportID` = ? LIMIT 1', $reportId);
}

/**
 * 🗑️ siteCopyAccountDeletionRefusalFor() for this copy and one account.
 *
 * @param int         $userID
 * @param string|null $copy null = this copy
 * @return string
 */
function siteCopyAccountDeletionRefusal(int $userID, ?string $copy = null): string
{
    if ($copy === null) {
        $copy = siteCopyAccountsCopy();
    }
    if ($copy === 'live') {
        return '';
    }

    $facts = null;
    if (siteCopyIsTest($copy)) {
        $facts = siteCopyAccountFacts($userID);
    }

    return siteCopyAccountDeletionRefusalFor($copy, $facts);
}

/**
 * 🔑 The owner of the API key in this request's X-API-Key header (read
 *    only: nothing is counted or noted). Null when there is no key, it is
 *    not active, it has expired, or it cannot be read.
 *
 * @param string $apiKey The header's value
 * @return int|null
 */
function siteCopyApiKeyOwner(#[\SensitiveParameter] string $apiKey): ?int
{
    if (preg_match('/^cuercode_[0-9a-f]{40}$/D', $apiKey) !== 1 || !function_exists('hashAPIKey') || !function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `userID` FROM `tblAPIKeys` WHERE `apiKeyHash` = ? AND `isActive` = 1 AND (`expiresAt` IS NULL OR `expiresAt` > NOW()) LIMIT 1',
            's',
            [hashAPIKey($apiKey)]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row) || $row['userID'] === null) {
        return null;
    }

    return (int) $row['userID'];
}

/**
 * 🚪 The test-site gate, run by _includes/bootstrap.php for every web
 *    request once the session is open (see the file header). Does nothing on
 *    live, nor on an unknown copy with no sign of being a test copy; an
 *    unknown copy WITH such a sign is closed to everyone (#210 P8). On a
 *    test copy it lets the request carry on,
 *    or answers 403 (JSON under /api/, a plain page otherwise) and stops.
 *    Anything unexpected stops the request too (fails closed).
 *
 * @return void
 */
function siteCopyTesterGate(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $uri = '';
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
        $uri = $_SERVER['REQUEST_URI'];
    }

    // 🧪 #210 P8: a copy that cannot tell which copy it is, but shows any
    //    sign of being a test copy (siteCopyUnknownTestHints()), is closed
    //    to EVERYONE, sign-in pages and Global Admins included: it shares the
    //    live database and cannot tell whose ticks apply. The upload opens a
    //    test site's web folder only because this holds (sftp-deploy.sh).
    $copy = siteCopyCurrent();
    if (!siteCopyIsKnown($copy)) {
        if (siteCopyUnknownTestHints() !== []) {
            siteCopyTesterGateRefuse(siteCopyUnknownTestRefusal(), str_starts_with($uri, '/api/'), false);
        }
        return;
    }
    if (!siteCopyIsTest($copy)) {
        return;
    }

    try {
        // 👥 Round 30 L1: everyone this request speaks for - the person
        //    signed in AND the owner of an X-API-Key header (the API acts
        //    for the key, fn_api_auth.php). Each must be let in. A key that
        //    is not a working key counts as somebody who is not let in.
        $identities = [];
        $user       = null;
        if (function_exists('currentUser')) {
            $user = currentUser();
        }
        if (is_array($user) && isset($user['userID'])) {
            $identities[] = siteCopyAccountFacts((int) $user['userID']);
        }
        if (isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY']) && $_SERVER['HTTP_X_API_KEY'] !== '') {
            $keyFacts = null;
            $owner    = siteCopyApiKeyOwner($_SERVER['HTTP_X_API_KEY']);
            if ($owner !== null) {
                $keyFacts = siteCopyAccountFacts($owner);
            }
            $identities[] = $keyFacts;
        }
        $decision = siteCopyTesterGateDecisionForAll($copy, $uri, $identities);
    } catch (\Throwable $e) {
        $decision = ['allow' => false, 'reason' => 'This test site could not check who you are just now, so it is closed. Please try again later.', 'api' => str_starts_with($uri, '/api/')];
    }

    if ($decision['allow']) {
        return;
    }

    siteCopyTesterGateRefuse($decision['reason'], $decision['api']);
}

/**
 * 🧪 Why a test copy that cannot tell which test copy it is is closed, in
 *    plain words (no detail of what is wrong is shown to visitors: that is
 *    in the cron output and the owner's checklist, docs/INSTALL.md).
 *
 * @return string
 */
function siteCopyUnknownTestRefusal(): string
{
    return 'This test site is closed to everyone just now, because it cannot tell which test site it is. '
        . 'It opens again once its set-up on the server is put right.';
}

/**
 * 🛑 Answer 403 for the gate and stop. Never says more than the reason.
 *
 * @param string $reason      Plain words
 * @param bool   $api         True for a JSON answer
 * @param bool   $offerSignIn False when nobody can get in (no sign-in link)
 * @return never
 */
function siteCopyTesterGateRefuse(string $reason, bool $api, bool $offerSignIn = true): never
{
    if (!headers_sent()) {
        http_response_code(403);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }

    // 📖 Low 14 (#219): /api/docs/ is a page a person opens, so it is refused
    //    with the plain page and its sign-in link, not with raw JSON.
    if ($api && isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])
        && preg_match('#^/api/docs(/(index(\.php)?)?)?(\?|$)#', $_SERVER['REQUEST_URI']) === 1
    ) {
        $api = false;
    }

    if ($api) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        // 📦 Round 29 L3: the API's usual reply shape (errorResponse(),
        //    fn_response.php), written here so a refused visitor is not
        //    logged as an API error. TEST_SITE_CLOSED when nobody can get in.
        //    (Written 'errorCode' => '...' so tests/test_error_catalogue.php finds them.)
        $codes = ['open' => ['errorCode' => 'TEST_SITE_TESTERS_ONLY'], 'closed' => ['errorCode' => 'TEST_SITE_CLOSED']];
        $errorCode = $codes['open']['errorCode'];
        if (!$offerSignIn) {
            $errorCode = $codes['closed']['errorCode'];
        }
        echo json_encode(['success' => false, 'message' => $reason, 'data' => new \stdClass(), 'error_code' => $errorCode], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!function_exists('cuercodeFallbackPageHtml')) {
        $fallback = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'fallback_page.php';
        if (is_file($fallback)) {
            require_once $fallback;
        }
    }
    $signIn     = '';
    $signInLink = '';
    if ($offerSignIn) {
        $signIn     = ' Testers can sign in at /login/.';
        $signInLink = '<p><a href="/login/">Sign in</a></p>';
    }
    if (function_exists('cuercodeFallbackPageHtml')) {
        echo cuercodeFallbackPageHtml('Testers only', 'This test site is for testers only', $reason . $signIn);
    } else {
        echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="UTF-8"><title>Testers only | CueRCode</title></head><body><h1>This test site is for testers only</h1><p>'
            . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '</p>' . $signInLink . '</body></html>';
    }
    exit;
}

// ==============================================================================
// 🛠️ Setting the marks (live only, /admin/testers/)
// ==============================================================================

/**
 * 🛠️ Mark an account as a test account (or not) and tick the test sites its
 *    owner may open. Live only: a test site could otherwise mark a real
 *    member as a test account and then delete it (decisions 0076-0078).
 *    One transaction with its admin change-log row ('user.test_marks').
 *
 * @param array<string, mixed> $admin  From requireGlobalAdminPage()
 * @param int                  $userID The account
 * @param bool                 $isTest Test account
 * @param array<int, string>   $sites  Ticked test sites
 * @param string               $reason Why (required, up to 500 characters)
 * @return array{ok: bool, message: string}
 */
function siteCopyAccountSetTestMarks(array $admin, int $userID, bool $isTest, array $sites, string $reason): array
{
    $copy = siteCopyAccountsCopy();
    if ($copy !== 'live') {
        if (!siteCopyIsKnown($copy)) {
            return ['ok' => false, 'message' => 'Nothing was changed, because ' . siteCopyUnknownAdvice()];
        }
        return ['ok' => false, 'message' => 'Test accounts and testers are marked on the live site only, so a test site can never mark a real member as a test account. Nothing was changed.'];
    }

    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500) {
        return ['ok' => false, 'message' => 'Give a reason (up to 500 characters). Nothing was changed.'];
    }
    if (!siteCopyAccountsReady() || !function_exists('adminAuditWrite') || !function_exists('getDB')) {
        return ['ok' => false, 'message' => 'Database upgrade 0043 is waiting (see Database upgrades), so nothing was changed.'];
    }

    $isTestValue = 0;
    if ($isTest) {
        $isTestValue = 1;
    }
    $clean = [];
    foreach (siteCopyTestSiteNames() as $site) {
        if (in_array($site, $sites, true)) {
            $clean[] = $site;
        }
    }

    $db = getDB();
    try {
        $db->begin_transaction();
        $stmt = dbQuery('SELECT `userID`, `status`, `isTestAccount`, `testerSites` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$userID]);
        $before = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($before) || (string) $before['status'] === 'deleted') {
            $db->rollback();
            return ['ok' => false, 'message' => 'That account was not found (or has been deleted). Nothing was changed.'];
        }

        $stmt = dbQuery('UPDATE `tblUsers` SET `isTestAccount` = ?, `testerSites` = ? WHERE `userID` = ?', 'isi', [$isTestValue, implode(',', $clean), $userID]);
        $stmt->close();

        $audited = adminAuditWrite(adminAuditEntryForAdmin(
            $admin,
            'user.test_marks',
            'user',
            (string) $userID,
            'success',
            adminAuditChanges(
                ['isTestAccount' => (int) $before['isTestAccount'], 'testerSites' => (string) $before['testerSites']],
                ['isTestAccount' => $isTestValue, 'testerSites' => implode(',', $clean)],
                []
            ),
            $reason
        ));
        if (!$audited) {
            $db->rollback();
            return ['ok' => false, 'message' => 'The change could not be recorded in the admin change log, so nothing was changed.'];
        }
        $db->commit();
    } catch (\Throwable $e) {
        try {
            $db->rollback();
        } catch (\Throwable $ignored) {
            // The connection may already be gone; nothing was committed.
        }
        if (function_exists('logError')) {
            logError('error', 'Test marks could not be saved', get_class($e));
        }
        return ['ok' => false, 'message' => 'The change could not be saved just now. Nothing was changed.'];
    }

    return ['ok' => true, 'message' => 'Saved, and recorded in the admin change log.'];
}

/**
 * 📋 Every test account and every ticked tester (for /admin/testers/).
 *    Null when it cannot be read (or upgrade 0043 is waiting).
 *
 * @return array<int, array{userID: int, email: string, status: string, isTestAccount: bool, testerSites: array<int, string>}>|null
 */
function siteCopyAccountsMarked(): ?array
{
    if (!siteCopyAccountsReady()) {
        return null;
    }

    try {
        $stmt = dbQuery(
            "SELECT `userID`, `email`, `status`, `isTestAccount`, `testerSites` FROM `tblUsers` WHERE (`isTestAccount` = 1 OR `testerSites` <> '') AND `status` <> ? ORDER BY `email` LIMIT 500",
            's',
            ['deleted']
        );
        $result = $stmt->get_result();
        $rows   = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = [
                'userID'        => (int) $row['userID'],
                'email'         => (string) $row['email'],
                'status'        => (string) $row['status'],
                'isTestAccount' => ((int) $row['isTestAccount'] === 1),
                'testerSites'   => siteCopyTesterSitesFrom($row['testerSites']),
            ];
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    return $rows;
}
