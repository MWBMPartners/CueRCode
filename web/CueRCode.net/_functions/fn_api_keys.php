<?php
/**
 * ==============================================================================
 * 🔑 CueRCode - Self-Service API Key Management (Epic E7 stage 1, #54)
 * ==============================================================================
 *
 * Path: _functions/fn_api_keys.php
 *
 * Lets an authenticated user manage their OWN `tblAPIKeys` rows: create a new
 * key (with a caller-chosen name and an allowlisted set of scopes), list their
 * own keys (metadata only - never the secret or its hash), rotate a key they
 * own (issuing a new secret; the old one works for a few more days or stops at
 * once, #236), and revoke (soft-delete) a key they own. This is the FIRST code in this codebase that can
 * actually CREATE a `tblAPIKeys` row - previously only `fn_api_auth.php`'s
 * `validateAPIKey()` (read-only lookup) existed, and no key could be minted
 * without a direct database INSERT.
 *
 * Endpoints handled (router: public_html/api/v1/index.php):
 *   - POST   /api/v1/keys              -> handleApiKeysCollection() -> handleCreateApiKey()
 *   - GET    /api/v1/keys              -> handleApiKeysCollection() -> handleListApiKeys()
 *   - POST   /api/v1/keys/{id}/rotate  -> handleRotateApiKey()
 *   - DELETE /api/v1/keys/{id}         -> handleDeleteApiKey()
 *
 * Split, like fn_auth.php / fn_api_account.php, into:
 *   1. "Engine" functions (createApiKeyForUser(), rotateApiKeyForUser(),
 *      revokeApiKeyForUser(), listApiKeysForUser()) - framework-agnostic, no
 *      jsonResponse()/errorResponse() calls, plain scalar/array args, plain
 *      result arrays. Reused by BOTH the JSON API handlers below AND
 *      public_html/account/index.php's own no-JS <form> POST fallback, so the
 *      two intake paths share one code path per concern rather than diverging
 *      (exactly the fn_api_account.php convention).
 *   2. HTTP handler functions (handleCreateApiKey(), etc.) - read the router's
 *      parsed JSON body / route params, validate shape, call the engine
 *      functions, and emit errorResponse()/successResponse().
 *
 * SECURITY POSTURE (see SECURITY.md for the audit recorded for this stage):
 *   - Own-scoped everywhere: every function resolves the caller's userID from
 *     the SERVER-SIDE session/API-key identity ONLY (resolveUserIdFromAuth(),
 *     fn_features.php) - there is no "user_id"/"owner"/"target" field anywhere
 *     in these request bodies that has any effect.
 *   - IDOR posture (mirrors fn_api_qrcodes.php exactly): every single-key route
 *     (rotate/revoke) re-fetches the row via fetchApiKeyRowById() and checks
 *     ownership via apiKeyIsOwnedBy() BEFORE any mutation - there is no code
 *     path that trusts a prior check. A key that is NOT owned by the caller is
 *     reported as 404 NOT_FOUND, never 403 (a 403 would confirm the id exists
 *     and belongs to someone else - the same non-disclosure convention
 *     fn_api_qrcodes.php/fn_api_account.php established).
 *   - The full raw key is returned ONLY in the create/rotate HTTP response
 *     body, exactly once, and is NEVER stored anywhere (only its HMAC-SHA256
 *     hash, hashAPIKey(), is persisted - fn_encryption.php, unchanged) and
 *     NEVER logged (logActivity() calls below only ever pass the key's NAME/id,
 *     never the raw key or its hash).
 *   - **Owner/design decision - API-key credentials cannot manage API keys**:
 *     every route in this file requires the caller to be authenticated via
 *     CSRF/session (the web account dashboard), NOT via X-API-Key
 *     (apiKeyManagementAllowedFor()). Rationale: if a key-authenticated caller
 *     could mint a NEW key, a compromised low-scope key (e.g. only
 *     "generate") could self-escalate by creating a brand-new key with EVERY
 *     scope - the allowlist validation has no way to cap a newly-requested
 *     key's scopes to the calling key's own scopes, so the safest default is
 *     to require an interactive session for all key-management actions
 *     (create/list/rotate/revoke) including read-only listing (which would
 *     otherwise hand a compromised key reconnaissance over the account's
 *     other keys). This is a deliberate, reversible launch-time choice - see
 *     DEV_NOTES.md.
 *   - Per-plan cap: `limitFor('api_keys', userID)` (already seeded per tier in
 *     seed_data.sql - anonymous=0, free=1, pro=5, business=20) is enforced on
 *     CREATE, and when a key that has ended is replaced (#236). A simple COUNT-then-INSERT is used (NOT a MySQL
 *     advisory lock like fn_api_qrcodes.php's F-023 fix) - see DEV_NOTES.md
 *     for the accepted-risk rationale (a human clicking "create key" does not
 *     realistically fire concurrent requests, and the worst case is a low-
 *     severity, same-user, off-by-a-few cap overshoot, not a cross-user
 *     boundary violation).
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (Epic E7 stage 1, #54)
 * @see         fn_api_auth.php      - validateAPIKey() (the read-only key lookup this
 *                                     stage's rows feed), apiKeyRequestHasScope() (scope enforcement)
 * @see         fn_encryption.php    - generateAPIKey()/hashAPIKey()/getAPIKeyPrefix()
 * @see         fn_features.php      - resolveUserIdFromAuth(), limitFor('api_keys', ...)
 * @see         fn_api_qrcodes.php   - the ownership/IDOR pattern this file replicates
 * @see         SECURITY.md          - the IDOR + scope-enforcement audit recorded for this stage
 * @see         https://owasp.org/www-project-top-ten/2017/A5_2017-Broken_Access_Control OWASP IDOR guidance
 * @see         https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 */

// ==============================================================================
// 🚫 Direct access protection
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

// 🧾 #208 M3: readers here note a failed database read (fn_read_failures.php),
//    so "Download my data" can tell a complete download from a partial one.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_read_failures.php';
// 🕰️ Dates in API answers (RFC 3339): apiDateTime(), apiDateFields().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_dates.php';
// ⏳ When a key ends (#236, decisions 0107 and 0119).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_key_expiry.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/**
 * @var array The COMPLETE allowlist of scope strings a self-service key may be
 * granted. This is the single source of truth - both request-time validation
 * (validateApiKeyScopesInput()) and the account-dashboard checkbox UI
 * (apiKeyScopeLabel() below) iterate this exact list. Adding a new scope is a
 * one-line change here (plus wiring the corresponding route's
 * 'requiredScope' in public_html/api/v1/index.php).
 */
/**
 * @var string The scope a key needs to make, change or switch off DYNAMIC
 * codes (decision 0047, #166). Its own permission, chosen deliberately: a
 * dynamic code uses up a place that never comes back and prints a QRmy.Link
 * address, and re-pointing one changes where every printed copy sends
 * people. "generate" and "qrcodes:write" never include it, and keys made
 * before it existed do not have it (a key keeps exactly the scopes it was
 * made with). A signed-in website session is never scope-limited.
 */
// 🕰️ The date fields of a key in an API answer (apiDateFields()).
if (!defined('CUERCODE_API_KEY_DATE_FIELDS')) {
    define('CUERCODE_API_KEY_DATE_FIELDS', ['last_used_at', 'created_at', 'updated_at', 'expires_at', 'expired_at', 'deactivated_at', 'works_until']);
}

if (!defined('CUERCODE_API_KEY_DYNAMIC_SCOPE')) {
    define('CUERCODE_API_KEY_DYNAMIC_SCOPE', 'dynamic');
}

if (!defined('CUERCODE_API_KEY_SCOPE_ALLOWLIST')) {
    define('CUERCODE_API_KEY_SCOPE_ALLOWLIST', [
        'generate',
        'preview',
        'download',
        'bulk',
        'qrcodes:read',
        'qrcodes:write',
        'save',
        CUERCODE_API_KEY_DYNAMIC_SCOPE,
    ]);
}

/** @var int Maximum length of a caller-chosen key name (matches tblAPIKeys.apiKeyName VARCHAR(100)). */
if (!defined('CUERCODE_API_KEY_NAME_MAX_LEN')) {
    define('CUERCODE_API_KEY_NAME_MAX_LEN', 100);
}

/** @var string Route-parameter shape for a tblAPIKeys.apiKeyID (a positive integer, no leading zero). */
if (!defined('CUERCODE_API_KEY_ID_REGEX')) {
    define('CUERCODE_API_KEY_ID_REGEX', '/^[1-9][0-9]*$/');
}

// ==============================================================================
// 🧮 Pure helpers (no DB, no I/O) - unit-testable in isolation
// ==============================================================================

// ------------------------------------------------------------------------
// 🎫 apiKeyManagementAllowedFor() - CSRF-only guard (owner/design decision)
// ------------------------------------------------------------------------

/**
 * 🎫 Is this authentication context allowed to manage API keys?
 *
 * Per this file's header docblock ("Owner/design decision"), ONLY a
 * CSRF/session-authenticated caller (the web account dashboard) may
 * create/list/rotate/revoke API keys - an X-API-Key-authenticated caller is
 * refused (403 API_KEY_MANAGEMENT_FORBIDDEN) regardless of what scopes that
 * key holds, closing the self-escalation path where a leaked low-scope key
 * could mint itself a brand-new, broader-scoped key. Delegates to
 * isInteractiveSessionAuth() (fn_api_auth.php) - the SAME shared primitive
 * fn_api_account.php's accountManagementAllowedFor() (F-026) now calls, so
 * this file's own comparison and the account-management one can never
 * silently drift apart.
 *
 * @param array $auth The router's authentication context (fn_api_auth.php).
 *
 * @return bool True only when $auth['method'] === 'csrf'.
 *
 * @see fn_api_auth.php - isInteractiveSessionAuth() (the shared primitive)
 */
function apiKeyManagementAllowedFor(array $auth): bool
{
    // 📌 fn_api_auth.php is always loaded before this file by the router
    // (public_html/api/v1/index.php's $apiFunctionFiles order) - defensive
    // function_exists() fallback keeps this file independently includable
    // (e.g. by tests/test_api_keys.php, which never loads fn_api_auth.php).
    if (function_exists('isInteractiveSessionAuth')) {
        return isInteractiveSessionAuth($auth);
    }

    return isset($auth['method']) && $auth['method'] === 'csrf';
}

// ------------------------------------------------------------------------
// 🆔 isValidApiKeyId() - route-parameter shape check
// ------------------------------------------------------------------------

/**
 * 🆔 Validate that a route parameter looks like a genuine tblAPIKeys.apiKeyID.
 *
 * @param string $id The candidate route-parameter string.
 *
 * @return bool True if it is a positive integer with no leading zero.
 */
function isValidApiKeyId(string $id): bool
{
    return preg_match(CUERCODE_API_KEY_ID_REGEX, $id) === 1;
}

// ------------------------------------------------------------------------
// 🔐 apiKeyIsOwnedBy() - the single source of truth for key ownership
// ------------------------------------------------------------------------

/**
 * 🔐 Is a tblAPIKeys row owned by the given caller? Mirrors
 * fn_api_qrcodes.php's qrCodeIsWritableBy() signature/contract exactly.
 *
 * @param int|null $ownerUserId  The row's userID (null = not user-owned, e.g. a
 *                                future org-owned key - tblAPIKeys.orgID is not
 *                                populated by anything in this codebase yet).
 * @param int|null $callerUserId The resolved caller identity (null = could not
 *                                be resolved - treated as "nobody").
 *
 * @return bool True if owned by the caller.
 */
function apiKeyIsOwnedBy(?int $ownerUserId, ?int $callerUserId): bool
{
    return $ownerUserId !== null && $callerUserId !== null && $ownerUserId === $callerUserId;
}

// ------------------------------------------------------------------------
// 🏷️ validateApiKeyNameInput() - "name" field validation
// ------------------------------------------------------------------------

/**
 * 🏷️ Validate a caller-supplied key name (required - unlike the saved-codes
 * "label" field, a key MUST be named so the owner can tell their keys apart
 * in the dashboard list).
 *
 * @param mixed $rawName The raw value from the request body / form field.
 *
 * @return array{valid: bool, value: string|null, error: string|null}
 */
function validateApiKeyNameInput(mixed $rawName): array
{
    if (!is_string($rawName)) {
        return ['valid' => false, 'value' => null, 'error' => 'Field "name" is required and must be a string.'];
    }

    $trimmed = trim($rawName);

    if ($trimmed === '') {
        return ['valid' => false, 'value' => null, 'error' => 'Field "name" is required and cannot be empty.'];
    }

    if (mb_strlen($trimmed) > CUERCODE_API_KEY_NAME_MAX_LEN) {
        return [
            'valid' => false,
            'value' => null,
            'error' => 'Field "name" is too long. Maximum ' . CUERCODE_API_KEY_NAME_MAX_LEN . ' characters.',
        ];
    }

    return ['valid' => true, 'value' => $trimmed, 'error' => null];
}

// ------------------------------------------------------------------------
// 🔒 validateApiKeyScopesInput() - "scopes" field validation (fail-closed)
// ------------------------------------------------------------------------

/**
 * 🔒 Validate a caller-supplied "scopes" array against the allowlist.
 *
 * An absent/null "scopes" field is valid and resolves to an EMPTY array - a
 * key with no scopes can do nothing scoped (fail-closed by omission, per this
 * stage's security posture). Every requested scope must appear in
 * CUERCODE_API_KEY_SCOPE_ALLOWLIST or the WHOLE request is rejected (never
 * silently drop an unrecognised scope - the caller must know it was refused).
 *
 * @param mixed $rawScopes The raw "scopes" value from the request body / form
 *                          field (expected: array of strings, or a single
 *                          string/array of strings from a checkbox POST).
 *
 * @return array{valid: bool, value: array, error: string|null} `value` is the
 *         de-duplicated, normalised (lower-cased, trimmed) scope list on success.
 */
function validateApiKeyScopesInput(mixed $rawScopes): array
{
    if ($rawScopes === null) {
        return ['valid' => true, 'value' => [], 'error' => null];
    }

    if (!is_array($rawScopes)) {
        return ['valid' => false, 'value' => [], 'error' => 'Field "scopes" must be an array of scope strings.'];
    }

    $normalized = [];
    $unknown    = [];

    foreach ($rawScopes as $rawScope) {
        if (!is_string($rawScope)) {
            return ['valid' => false, 'value' => [], 'error' => 'Field "scopes" must contain only strings.'];
        }

        $scope = strtolower(trim($rawScope));

        if ($scope === '') {
            // 📌 A blank entry (e.g. an empty checkbox value) is silently
            // skipped - it is not a caller error, just nothing to grant.
            continue;
        }

        if (!in_array($scope, CUERCODE_API_KEY_SCOPE_ALLOWLIST, true)) {
            $unknown[] = $scope;
            continue;
        }

        if (!in_array($scope, $normalized, true)) {
            $normalized[] = $scope;
        }
    }

    if (!empty($unknown)) {
        return [
            'valid' => false,
            'value' => [],
            'error' => 'Unknown scope(s): ' . implode(', ', $unknown) . '. Allowed scopes: '
                . implode(', ', CUERCODE_API_KEY_SCOPE_ALLOWLIST) . '.',
        ];
    }

    return ['valid' => true, 'value' => $normalized, 'error' => null];
}

// ------------------------------------------------------------------------
// 🏷️ apiKeyScopeLabel() - human-readable label for one scope (UI helper)
// ------------------------------------------------------------------------

/**
 * 🏷️ Resolve a short, human-readable label for a scope string, for the
 * account-dashboard checkbox list and existing-key scope badges.
 *
 * @param string $scope A scope string (ideally one from CUERCODE_API_KEY_SCOPE_ALLOWLIST).
 *
 * @return string The label, or the raw scope string itself if unrecognised
 *                (fail-safe - a future scope added to the allowlist but not
 *                yet given a label here still renders something sensible).
 */
function apiKeyScopeLabel(string $scope): string
{
    $labels = [
        'generate'      => 'Generate QR codes',
        'preview'       => 'Preview QR codes (no save)',
        'download'      => 'Download previously generated QR codes',
        'bulk'          => 'Bulk-generate QR codes',
        'qrcodes:read'  => 'View your saved QR code library',
        'qrcodes:write' => 'Edit or delete your saved QR codes',
        'save'          => 'Save a generated QR code to your library',
        'dynamic'       => 'Make, change and switch off dynamic QR codes (printed as QRmy.Link short addresses)',
    ];

    if (isset($labels[$scope])) {
        return $labels[$scope];
    }

    return $scope;
}

// ------------------------------------------------------------------------
// 🔗 apiKeyAllowsDynamicCodes() - decision 0047's separate permission
// ------------------------------------------------------------------------

/**
 * 🔗 May this request make, change or switch off a dynamic code? A signed-in
 *    website session (or any request not made with an API key): yes, as
 *    before. A request made with an API key: only when the key was given the
 *    separate "dynamic" scope (decision 0047). Fail-closed: a key whose scope
 *    list cannot be read has no scopes. PURE.
 *
 * @param array $auth The router's authentication context
 * @return bool
 */
function apiKeyAllowsDynamicCodes(array $auth): bool
{
    if (!isset($auth['method']) || $auth['method'] !== 'api_key') {
        return true;
    }

    if (!isset($auth['scopes']) || !is_array($auth['scopes'])) {
        return false;
    }

    return in_array(CUERCODE_API_KEY_DYNAMIC_SCOPE, $auth['scopes'], true);
}

// ------------------------------------------------------------------------
// ⏱️ resolveClampedApiKeyRateLimits() - plan-derived rate limits for a NEW key
// ------------------------------------------------------------------------

/**
 * ⏱️ Resolve the per-minute/per-day rate limits a brand-new key should be
 * created with, derived from the owning user's CURRENT plan.
 *
 * Mirrors fn_features.php's syncApiKeyLimitsForUser() clamp EXACTLY:
 * tblAPIKeys.rateLimitPerMin/PerDay are unsigned INT columns with no "-1 =
 * unlimited" sentinel (unlike limitsJSON's own convention), so an unlimited
 * plan's -1 is clamped to the SAME large-but-finite ceiling used there - a
 * key created today and a key re-synced tomorrow (e.g. after a plan change)
 * land on numerically identical values.
 *
 * @param int $userId The owning tblUsers.userID.
 *
 * @return array{0: int, 1: int} [perMin, perDay].
 *
 * @see fn_features.php - syncApiKeyLimitsForUser() (the mirrored clamp)
 */
function resolveClampedApiKeyRateLimits(int $userId): array
{
    if (function_exists('liveLimitFor')) {
        // 🔑 Round 27 L2: the key row is shared by every copy, so it gets
        //    LIVE's numbers even when the key is made on a test site (which
        //    applies its own stricter numbers when the key is used).
        $perMin = liveLimitFor('api_rate_limit_per_min', $userId);
        $perDay = liveLimitFor('api_rate_limit_per_day', $userId);
        // 🧯 A plan with no number here is a set-up fault: the new key gets
        //    the table's ordinary numbers, never 0 (which would block it).
        if (function_exists('apiKeyPlanLimitMissing') && apiKeyPlanLimitMissing(effectivePlanForGating($userId), $perMin, $perDay)) {
            apiKeyPlanLimitFaultNote(effectivePlanForGating($userId));
            $perMin = CUERCODE_API_KEY_DEFAULT_PER_MIN;
            $perDay = CUERCODE_API_KEY_DEFAULT_PER_DAY;
        }
    } else {
        // 📌 Defensive fallback only - fn_features.php is always loaded
        // alongside this file by the router in normal operation.
        $perMin = 10;
        $perDay = 100;
    }

    if ($perMin < 0) {
        $perMin = 1000000;
    }
    if ($perDay < 0) {
        $perDay = 100000000;
    }

    return [$perMin, $perDay];
}

// ==============================================================================
// 🗄️ DB-touching helpers
// ==============================================================================

// ------------------------------------------------------------------------
// 🔎 fetchApiKeyRowById() - The ONE lookup every single-key route uses
// ------------------------------------------------------------------------

/**
 * 🔎 Fetch a tblAPIKeys row by its apiKeyID. Deliberately never SELECTs
 * `apiKeyHash` - nothing in this file ever needs to READ the hash (only
 * overwrite it, on rotate), so it is never pulled into a PHP array where it
 * could be accidentally logged/serialised/returned.
 *
 * @param int $apiKeyId The tblAPIKeys.apiKeyID to look up.
 *
 * @return array|null The row (apiKeyID, apiKeyPrefix, apiKeyName, userID,
 *                     permissions, rateLimitPerMin, rateLimitPerDay, isActive,
 *                     lastUsedAt, createdAt, expiresAt), or null if not found /
 *                     DB unavailable.
 */
function fetchApiKeyRowById(int $apiKeyId): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        $stmt = dbQuery(
            'SELECT `apiKeyID`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, '
            . '`rateLimitPerMin`, `rateLimitPerDay`, `isActive`, `lastUsedAt`, `createdAt`, `expiresAt` '
            . 'FROM `tblAPIKeys` WHERE `apiKeyID` = ? LIMIT 1',
            'i',
            [$apiKeyId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'API key lookup by id failed', $e->getMessage());
        }
        return null;
    }
}

// ------------------------------------------------------------------------
// 🔢 countActiveApiKeysForUser() - live count backing the api_keys plan limit
// ------------------------------------------------------------------------

/**
 * 🔢 Count the API keys that take one of a user's places: those that work.
 * A key that has ended takes none, and neither does the old secret of a
 * replaced key in its last days (#236).
 *
 * @param int  $userId   The tblUsers.userID to count for.
 * @param bool $deciding True inside the transaction that makes a key, after the
 *                       account has been locked: the newest rows are read and
 *                       locked, and a failed count THROWS, so it can never
 *                       pass for "no keys yet".
 *
 * @return int The live count (0 if the DB is unavailable or the query fails,
 *             except when $deciding: this is then only an early answer, and
 *             the count is made again before a key is stored).
 */
function countActiveApiKeysForUser(int $userId, bool $deciding = false): int
{
    if (!function_exists('dbQuery')) {
        if ($deciding) {
            throw new \RuntimeException('The keys could not be counted.');
        }
        return 0;
    }

    try {
        $stillWorks = '';
        if (apiKeyExpiryReady() === true) {
            $stillWorks = ' AND `replacedByKeyID` IS NULL AND NOT ' . apiKeyHasEndedSql('', apiKeyUnusedMonths());
        }
        $lock = '';
        if ($deciding) {
            $lock = ' FOR UPDATE';
        }
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `activeCount` FROM `tblAPIKeys` WHERE `userID` = ? AND `isActive` = 1' . $stillWorks . $lock,
            'i',
            [$userId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row !== null && isset($row['activeCount'])) {
            return (int) $row['activeCount'];
        }

        return 0;
    } catch (\Throwable $e) {
        if ($deciding) {
            throw $e;
        }
        if (function_exists('logError')) {
            logError('error', 'Active API key count failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
        return 0;
    }
}

/**
 * ⏳ When one key ends, as stored (upgrade 0060 only). A database problem throws.
 *
 * @param int $apiKeyId
 * @return string|null A database time (UTC)
 */
function apiKeyEndDate(int $apiKeyId): ?string
{
    // 🔒 FOR UPDATE reads what is there now, inside a transaction too.
    $stmt = dbQuery('SELECT ' . apiKeyEndSql('', apiKeyUnusedMonths()) . ' AS `endsAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ? FOR UPDATE', 'i', [$apiKeyId]);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!is_array($row) || $row['endsAt'] === null) {
        return null;
    }

    return (string) $row['endsAt'];
}

/**
 * 📊 Calls made with each key in the last 24 hours, from the log the limits are
 *    counted from. Calls made with an old secret count with the key that took
 *    over. A database problem throws.
 *
 * @param array<int, int> $apiKeyIds
 * @return array<int, int> Every key asked about => its number of calls
 */
function apiKeyCallsLastDay(array $apiKeyIds): array
{
    $calls = [];
    foreach ($apiKeyIds as $apiKeyId) {
        $calls[(int) $apiKeyId] = 0;
    }
    if ($calls === []) {
        return [];
    }

    $ids  = array_keys($calls);
    $stmt = dbQuery(
        'SELECT `apiKeyID`, COUNT(*) AS `calls` FROM `tblAPIRateLog` WHERE `apiKeyID` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') '
        . 'AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY `apiKeyID`',
        str_repeat('i', count($ids)),
        $ids
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $row) {
        $calls[(int) $row['apiKeyID']] = (int) $row['calls'];
    }

    return $calls;
}

// ==============================================================================
// 🧩 Engine functions - framework-agnostic, DB-touching, no HTTP shaping
// ==============================================================================

// ------------------------------------------------------------------------
// 🆕 createApiKeyForUser() - the ONE code path that mints a new key
// ------------------------------------------------------------------------

/**
 * 🆕 Create a new self-service API key for a user.
 *
 * Validates the name/scopes, enforces the caller's plan `api_keys` cap
 * (`limitFor('api_keys', $userId)`, -1 = unlimited), generates the key
 * (generateAPIKey()), stores ONLY its HMAC-SHA256 hash + prefix
 * (fn_encryption.php - unchanged), and returns the FULL raw key in the
 * result's `data.api_key` - the ONLY time it is ever available anywhere.
 *
 * @param int    $userId    The caller's own tblUsers.userID (already resolved
 *                          server-side - never a client-supplied value).
 * @param mixed  $rawName   The raw "name" field (validated internally).
 * @param mixed  $rawScopes The raw "scopes" field (validated internally).
 *
 * @return array{success: bool, httpCode: int, errorCode: string|null, message: string, data: array}
 *
 * @see fn_encryption.php - generateAPIKey()/hashAPIKey()/getAPIKeyPrefix()
 * @see fn_features.php   - limitFor('api_keys', ...), resolveUpgradeUrl()
 */
function createApiKeyForUser(int $userId, mixed $rawName, mixed $rawScopes): array
{
    $nameValidation = validateApiKeyNameInput($rawName);

    if (!$nameValidation['valid']) {
        return [
            'success'   => false,
            'httpCode'  => 400,
            'errorCode' => 'INVALID_REQUEST',
            'message'   => (string) $nameValidation['error'],
            'data'      => [],
        ];
    }

    $scopesValidation = validateApiKeyScopesInput($rawScopes);

    if (!$scopesValidation['valid']) {
        return [
            'success'   => false,
            'httpCode'  => 400,
            'errorCode' => 'INVALID_SCOPE',
            'message'   => (string) $scopesValidation['error'],
            'data'      => [],
        ];
    }

    if (!function_exists('dbQuery')) {
        return [
            'success'   => false,
            'httpCode'  => 503,
            'errorCode' => 'SERVICE_UNAVAILABLE',
            'message'   => 'The API key service is temporarily unavailable. Please try again later.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 💳 Per-plan api_keys cap (Epic E4/#53 gating engine - seeded per tier:
    // anonymous=0, free=1, pro=5, business=20 - seed_data.sql).
    // ------------------------------------------------------------------
    $limit       = function_exists('limitFor') ? limitFor('api_keys', $userId) : 0;
    $activeCount = countActiveApiKeysForUser($userId);

    $upgradeUrl = '/pricing';
    if (function_exists('resolveUpgradeUrl')) {
        $upgradeUrl = resolveUpgradeUrl();
    }
    $limitReached = [
        'success'   => false,
        'httpCode'  => 402,
        'errorCode' => 'API_KEY_LIMIT_REACHED',
        'message'   => 'You have reached your plan\'s API key limit (' . $limit . '). '
            . 'Upgrade your plan to create more keys.',
        'data'      => ['plan_limit' => $limit, 'upgrade_url' => $upgradeUrl],
    ];

    if ($limit !== -1 && $activeCount >= $limit) {
        return $limitReached;
    }

    // ------------------------------------------------------------------
    // 🎲 Generate + hash the new key. The raw key is NEVER persisted -
    // only hashAPIKey()'s HMAC-SHA256 digest is stored.
    // ------------------------------------------------------------------
    $rawKey = generateAPIKey();
    $hash   = hashAPIKey($rawKey);
    $prefix = getAPIKeyPrefix($rawKey);

    [$perMin, $perDay] = resolveClampedApiKeyRateLimits($userId);

    $permissionsJson = json_encode(
        $scopesValidation['value'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    // 🔐 Review finding 2 (2026-11-25): the caller checked the session at the
    //    top of the request; a password reset could have ended it (and
    //    switched every key off) since. So, in ONE transaction: lock the
    //    account and this browser's session, check the session is STILL good
    //    (authLockLiveSessionForUser() in fn_auth.php), and only then write
    //    the key. A reset locks the same account row first, so it either
    //    waits for this key and then switches it off, or comes first and this
    //    refuses. Keys are only ever made from a signed-in browser (the
    //    dashboard or the CSRF-authenticated API call), never from an API key.
    $keyDb      = null;
    $keyStarted = false;
    $newKeyId   = 0;
    $newKeyEnds = null;

    // ⏳ #236: the date it ends if it is never used is stored from the start.
    //    Until upgrade 0060 there is nowhere to store it (asked before the
    //    transaction). "Cannot tell" is safe too: the every-minute job stores a
    //    missing date.
    $expiryReady = apiKeyExpiryReady();
    if ($expiryReady === true) {
        // 🕰️ No date from a clock that is wrong.
        $clockRefusal = apiKeyClockRefusal();
        if ($clockRefusal !== null) {
            return $clockRefusal;
        }
    }
    $endColumn   = '';
    $endValue    = '';
    $keyTypes    = 'sssisii';
    $keyValues   = [$hash, $prefix, $nameValidation['value'], $userId, $permissionsJson, $perMin, $perDay];
    if ($expiryReady === true) {
        $endColumn   = ', `unusedExpiresAt`';
        $endValue    = ', DATE_ADD(NOW(), INTERVAL ? MONTH)';
        $keyTypes   .= 'i';
        $keyValues[] = apiKeyUnusedMonths();
    }

    try {
        $keyDb = getDB();
        $keyDb->begin_transaction();
        $keyStarted = true;

        if (!function_exists('authLockLiveSessionForUser') || !authLockLiveSessionForUser($userId)) {
            $keyDb->rollback();
            return [
                'success'   => false,
                'httpCode'  => 401,
                'errorCode' => 'AUTH_REQUIRED',
                'message'   => 'Your session has ended (for example because the password was reset). Please sign in again; no API key was created.',
                'data'      => [],
            ];
        }

        // 📏 Counted again now that the account is locked: two requests at the
        //    same moment could both have found a free place above.
        if ($limit !== -1 && countActiveApiKeysForUser($userId, true) >= $limit) {
            $keyDb->rollback();
            return $limitReached;
        }

        $insertStmt = dbQuery(
            'INSERT INTO `tblAPIKeys` '
            . '(`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, `isActive`' . $endColumn . ') '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, 1' . $endValue . ')',
            $keyTypes,
            $keyValues
        );
        $newKeyId = (int) $insertStmt->insert_id;
        $insertStmt->close();
        if ($expiryReady === true) {
            $newKeyEnds = apiKeyEndDate($newKeyId);
        }

        $keyDb->commit();
    } catch (\Throwable $e) {
        if ($keyStarted && $keyDb instanceof \mysqli) {
            try {
                $keyDb->rollback();
            } catch (\Throwable $rollbackError) {
                // The original problem is the one reported below.
            }
        }
        if (function_exists('logError')) {
            logError('error', 'API key creation failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'CREATE_FAILED',
            'message'   => 'Your API key could not be created. Please try again.',
            'data'      => [],
        ];
    }

    // 📝 Activity log: NEVER the raw key or its hash - only the id/name.
    if (function_exists('logActivity')) {
        logActivity(
            'api_key_created',
            'Created API key: ' . $nameValidation['value'],
            'api_key',
            $newKeyId,
            ['scopes' => $scopesValidation['value']]
        );
    }

    // 🔑 Plan 1.4: tell the maker the limits that apply here (on a test copy
    //    the stricter ones), as the list does.
    if (function_exists('apiKeyRateLimitsNow')) {
        [$perMin, $perDay] = apiKeyRateLimitsNow($userId, $perMin, $perDay);
    }

    // ⚠️ #113 B9 (finding 9): a key with no scopes is allowed (fail-closed by
    //    design - the default is NOT widened) but every scoped call is refused,
    //    so say so plainly in the creation message rather than let it surprise
    //    the owner later.
    $createdMessage = 'API key created. Copy it now - it will not be shown again.';
    if ($scopesValidation['value'] === []) {
        $createdMessage .= ' Warning: this key has no scopes, so it cannot call any scoped endpoint (403 INSUFFICIENT_SCOPE); open endpoints such as /types, /formats, /health and /auth/* still work. Revoke it and create a new key with at least one scope ticked (for example generate).';
    }

    return [
        'success'   => true,
        'httpCode'  => 201,
        'errorCode' => null,
        'message'   => $createdMessage,
        'data'      => [
            'id'           => $newKeyId,
            'api_key'      => $rawKey,
            'prefix'       => $prefix,
            'name'         => $nameValidation['value'],
            'scopes'       => $scopesValidation['value'],
            'rate_limits'  => ['per_min' => $perMin, 'per_day' => $perDay],
            'is_active'    => true,
            'last_used_at' => null,
            'created_at'   => gmdate('Y-m-d H:i:s'),
            // ⏳ When it ends if it is not used (null before upgrade 0060).
            'expires_at'   => $newKeyEnds,
        ],
    ];
}

// ------------------------------------------------------------------------
// 📋 listApiKeysForUser() - own-scoped list (metadata only, never the secret)
// ------------------------------------------------------------------------

/**
 * 📋 List a user's own API keys (active AND revoked - `is_active` tells them
 * apart in the UI). Unconditionally scoped to `WHERE userID = ?` - there is
 * no parameter that widens this to another user's keys. NEVER includes the
 * full key or its hash.
 *
 * @param int $userId The caller's own tblUsers.userID.
 *
 * `status` says what a key is now (#236): 'active'; 'replaced' (the old secret
 * of a replaced key, still working until `expires_at`); 'expired' (it ended by
 * itself); or 'revoked' (somebody switched it off).
 *
 * @return array List of key rows: id, prefix, name, scopes, rate_limits,
 *               status, is_active, last_used_at, created_at, updated_at,
 *               expires_at, expired_at, deactivated_at, ended_reason,
 *               replaced_by, request_count, calls_last_24h, last_refused_at
 *               (what upgrade 0060 adds is null without it). Empty array on DB error (fail-closed - never
 *               fabricates a key).
 */
function listApiKeysForUser(int $userId): array
{
    if (!function_exists('dbQuery')) {
        return [];
    }

    try {
        $expiryReady = apiKeyExpiryReady();
        if ($expiryReady === null) {
            throw new \RuntimeException('It could not be told whether upgrade 0060 is in place.');
        }
        $endColumns = "`k`.`expiresAt` AS `endsAt`, (`k`.`expiresAt` IS NOT NULL AND `k`.`expiresAt` <= NOW()) AS `hasEnded`, 'end_date' AS `endCause`, "
            . 'NULL AS `survivorActive`, NULL AS `expiredAt`, NULL AS `deactivatedAt`, NULL AS `endedReason`, NULL AS `replacedByKeyID`, NULL AS `requestCount`, NULL AS `lastRefusedAt` ';
        $survivor   = '';
        $order      = '`k`.`createdAt` DESC, `k`.`apiKeyID` DESC';
        if ($expiryReady) {
            // 📋 A key first, then its old secrets, the newest of them first.
            $order      = '`k`.`createdAt` DESC, COALESCE(`k`.`replacedByKeyID`, `k`.`apiKeyID`) DESC, `k`.`replacedByKeyID` IS NOT NULL, `k`.`apiKeyID` DESC';
            $endColumns = apiKeyEndSql('k', apiKeyUnusedMonths()) . ' AS `endsAt`, ' . apiKeyHasEndedSql('k', apiKeyUnusedMonths()) . ' AS `hasEnded`, '
                . apiKeyEndCauseSql('k', apiKeyUnusedMonths()) . ' AS `endCause`, '
                . '`r`.`isActive` AS `survivorActive`, `k`.`expiredAt`, `k`.`deactivatedAt`, `k`.`endedReason`, `k`.`replacedByKeyID`, `k`.`requestCount`, `k`.`lastRefusedAt` ';
            $survivor   = 'LEFT JOIN `tblAPIKeys` AS `r` ON `r`.`apiKeyID` = `k`.`replacedByKeyID` ';
        }
        $stmt = dbQuery(
            'SELECT `k`.`apiKeyID`, `k`.`apiKeyPrefix`, `k`.`apiKeyName`, `k`.`permissions`, `k`.`rateLimitPerMin`, '
            . '`k`.`rateLimitPerDay`, `k`.`isActive`, `k`.`lastUsedAt`, `k`.`createdAt`, `k`.`updatedAt`, `k`.`expiresAt`, ' . $endColumns
            . 'FROM `tblAPIKeys` AS `k` ' . $survivor . 'WHERE `k`.`userID` = ? ORDER BY ' . $order,
            'i',
            [$userId]
        );
        $result = $stmt->get_result();
        $rows   = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        $callsLastDay = apiKeyCallsLastDay(array_map('intval', array_column($rows, 'apiKeyID')));
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'List API keys failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
        return [];
    }

    $items = [];

    foreach ($rows as $row) {
        $decodedScopes = json_decode((string) $row['permissions'], true);
        if (!is_array($decodedScopes)) {
            $decodedScopes = [];
        }

        // 🛡️ Defensive re-normalisation: a malformed/legacy permissions value
        // (e.g. a non-string element) can never leak an unexpected type out
        // of this function.
        $normalizedScopes = [];
        foreach ($decodedScopes as $scopeValue) {
            if (is_string($scopeValue)) {
                $normalizedScopes[] = $scopeValue;
            }
        }

        // 🔑 Plan 1.4: the limits the key has now (the same rule as when it is used).
        $itemPerMin = (int) $row['rateLimitPerMin'];
        $itemPerDay = (int) $row['rateLimitPerDay'];
        if (function_exists('apiKeyRateLimitsNow')) {
            [$itemPerMin, $itemPerDay] = apiKeyRateLimitsNow($userId, $itemPerMin, $itemPerDay);
        }

        // 🚦 The same rule as when the key is used (apiKeyRowState()). The
        //    account itself is not judged here: its owner is looking at it.
        $state  = apiKeyRowState(['userID' => null, 'isExpired' => $row['hasEnded']] + $row);
        $status = 'revoked';
        $endsAt = $row['expiresAt'];
        if ($state === 'expired') {
            $status = 'expired';
        } elseif ($state === 'ok') {
            $status = 'active';
            if ($row['replacedByKeyID'] !== null) {
                $status = 'replaced';
            }
        }
        if ($status !== 'revoked') {
            $endsAt = $row['endsAt'];
        }

        // ⌛ Ended but not marked yet (the job runs every minute): say the same
        //    as it will say then.
        $expiredAt     = $row['expiredAt'];
        $deactivatedAt = $row['deactivatedAt'];
        $endedReason   = $row['endedReason'];
        if ($status === 'expired' && $expiredAt === null) {
            $expiredAt     = $endsAt;
            $deactivatedAt = $endsAt;
            $endedReason   = $row['endCause'];
        }

        $replacedBy = null;
        if ($row['replacedByKeyID'] !== null) {
            $replacedBy = (int) $row['replacedByKeyID'];
        }
        $requestCount = null;
        if ($row['requestCount'] !== null) {
            $requestCount = (int) $row['requestCount'];
        }

        // 📊 The calls of an old secret count with the key that took over (they
        //    share one allowance), so its own row has no number.
        $lastDay = null;
        if ($replacedBy === null && isset($callsLastDay[(int) $row['apiKeyID']])) {
            $lastDay = $callsLastDay[(int) $row['apiKeyID']];
        }

        $items[] = [
            'id'           => (int) $row['apiKeyID'],
            'prefix'       => (string) $row['apiKeyPrefix'],
            'name'         => $row['apiKeyName'],
            'scopes'       => $normalizedScopes,
            'rate_limits'  => [
                'per_min' => $itemPerMin,
                'per_day' => $itemPerDay,
            ],
            'status'         => $status,
            'is_active'      => ($state === 'ok'),
            'last_used_at'   => $row['lastUsedAt'],
            'created_at'     => (string) $row['createdAt'],
            'updated_at'     => $row['updatedAt'],
            'expires_at'     => $endsAt,
            'expired_at'     => $expiredAt,
            'deactivated_at' => $deactivatedAt,
            'ended_reason'   => $endedReason,
            'replaced_by'    => $replacedBy,
            'request_count'  => $requestCount,
            'calls_last_24h' => $lastDay,
            'last_refused_at' => $row['lastRefusedAt'],
        ];
    }

    return $items;
}

// ------------------------------------------------------------------------
// 🔄 rotateApiKeyForUser() - replace a key's secret
// ------------------------------------------------------------------------

/**
 * 🔄 Replace the secret of an API key the caller OWNS. The new secret is
 * returned once. The key keeps its number, name, scopes and limits.
 *
 * The OLD secret moves to a row of its own, which names this key as the one
 * that took over (decision 0107, upgrade 0060). It goes on working for a few
 * days, so a program can be changed without a gap, or stops at once:
 *   - $stopOldNow, for when somebody else may have it. Old secrets left from
 *     earlier replacements stop as well;
 *   - when a Global Admin has set the overlap to 0 days;
 *   - when the key had already ended. The old secret never works again; only
 *     the new one does. The key takes a place in the plan again, so there must
 *     be one free;
 *   - before upgrade 0060, as it always did.
 *
 * Everything happens in one transaction, behind the same check as making a key:
 * the account is locked and this browser's sign-in must still be good. So a
 * password reset at the same moment either comes first (and this refuses) or
 * waits, and then switches off both secrets.
 *
 * @param int  $callerUserId The caller's own tblUsers.userID.
 * @param int  $apiKeyId     The tblAPIKeys.apiKeyID to replace.
 * @param bool $stopOldNow   True to stop the old secret at once.
 *
 * @return array{success: bool, httpCode: int, errorCode: string|null, message: string, data: array}
 *
 * @see apiKeyIsOwnedBy() - the IDOR guard applied before any mutation
 */
function rotateApiKeyForUser(int $callerUserId, int $apiKeyId, bool $stopOldNow = false): array
{
    // 🧱 Asked before the transaction. "Cannot tell" changes nothing: guessing
    //    could stop a secret the caller was told would go on working.
    $ready = null;
    if (function_exists('dbQuery')) {
        $ready = apiKeyExpiryReady();
    }
    if ($ready === null) {
        return [
            'success'   => false,
            'httpCode'  => 503,
            'errorCode' => 'SERVICE_UNAVAILABLE',
            'message'   => 'The API key service is temporarily unavailable. Please try again later.',
            'data'      => [],
        ];
    }

    $row     = fetchApiKeyRowById($apiKeyId);
    $ownerId = null;
    if ($row !== null && $row['userID'] !== null) {
        $ownerId = (int) $row['userID'];
    }

    // 🔐 IDOR guard: not owned (or does not exist) -> 404 (never 403 - see
    // this file's header docblock for the non-disclosure rationale).
    if ($row === null || !apiKeyIsOwnedBy($ownerId, $callerUserId)) {
        return [
            'success'   => false,
            'httpCode'  => 404,
            'errorCode' => 'NOT_FOUND',
            'message'   => 'API key not found.',
            'data'      => [],
        ];
    }

    // 🕰️ No date from a clock that is wrong. Before upgrade 0060 no date is
    //    stored, so replacing works as it did.
    if ($ready) {
        $clockRefusal = apiKeyClockRefusal();
        if ($clockRefusal !== null) {
            return $clockRefusal;
        }
    }

    $rawKey  = generateAPIKey();
    $hash    = hashAPIKey($rawKey);
    $prefix  = getAPIKeyPrefix($rawKey);
    $months  = apiKeyUnusedMonths();
    $overlap = apiKeyOverlapDays();
    // 📏 Looked up before the lock, so the account is held only briefly.
    $keyPlaces = 0;
    if (function_exists('limitFor')) {
        $keyPlaces = limitFor('api_keys', $callerUserId);
    }

    $keyDb      = null;
    $keyStarted = false;
    $endsAt     = null;
    $oldKeyId   = null;
    $worksUntil = null;
    $keyRevived = false;

    try {
        $keyDb = getDB();
        $keyDb->begin_transaction();
        $keyStarted = true;

        // 🔐 The account first, then this browser's sign-in, then the key: the
        //    same order as a password reset (review finding 2, 2026-11-25).
        if (!function_exists('authLockLiveSessionForUser') || !authLockLiveSessionForUser($callerUserId)) {
            $keyDb->rollback();
            return [
                'success'   => false,
                'httpCode'  => 401,
                'errorCode' => 'AUTH_REQUIRED',
                'message'   => 'Your session has ended (for example because the password was reset). Please sign in again; the API key was not replaced.',
                'data'      => [],
            ];
        }

        // 📖 The key as it is now, locked. The stored fingerprint is read here
        //    only to move it to the old secret's own row, and never leaves
        //    this function.
        $states = '0 AS `hasEnded`, NULL AS `endsAt`, NULL AS `endCause`, NULL AS `replacedByKeyID`';
        if ($ready) {
            $states = apiKeyHasEndedSql('', $months) . ' AS `hasEnded`, ' . apiKeyEndSql('', $months) . ' AS `endsAt`, '
                . apiKeyEndCauseSql('', $months) . ' AS `endCause`, `replacedByKeyID`, `expiredAt`, `unusedCountFrom`, `unusedExpiresAt`';
        }
        $keyStmt = dbQuery(
            'SELECT `apiKeyHash`, `apiKeyPrefix`, `isActive`, `lastUsedAt`, `createdAt`, `expiresAt`, ' . $states
            . ' FROM `tblAPIKeys` WHERE `apiKeyID` = ? AND `userID` = ? FOR UPDATE',
            'ii',
            [$apiKeyId, $callerUserId]
        );
        $old = $keyStmt->get_result()->fetch_assoc();
        $keyStmt->close();

        // 🚫 Switched off by somebody: reported like "not found", as before.
        //    Replacing never brings a revoked key back.
        if (!is_array($old) || ((int) $old['isActive'] !== 1 && !isset($old['expiredAt']))) {
            $keyDb->rollback();
            return [
                'success'   => false,
                'httpCode'  => 404,
                'errorCode' => 'NOT_FOUND',
                'message'   => 'API key not found.',
                'data'      => [],
            ];
        }
        if ($old['replacedByKeyID'] !== null) {
            $keyDb->rollback();
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'API_KEY_REPLACED',
                'message'   => 'This is the old secret of a key you have already replaced. Replace the current key instead.',
                'data'      => ['replaced_by' => (int) $old['replacedByKeyID']],
            ];
        }

        $hasEnded = ((int) $old['hasEnded'] !== 0);
        if ($hasEnded) {
            // 📏 An ended key takes no place in the plan, so there must be one free.
            if ($keyPlaces !== -1 && countActiveApiKeysForUser($callerUserId, true) >= $keyPlaces) {
                $keyDb->rollback();
                $upgradeUrl = '/pricing';
                if (function_exists('resolveUpgradeUrl')) {
                    $upgradeUrl = resolveUpgradeUrl();
                }
                return [
                    'success'   => false,
                    'httpCode'  => 402,
                    'errorCode' => 'API_KEY_LIMIT_REACHED',
                    'message'   => 'This key has ended, and you have reached your plan\'s API key limit (' . $keyPlaces . '). Revoke a key you no longer need, or upgrade your plan.',
                    'data'      => ['plan_limit' => $keyPlaces, 'upgrade_url' => $upgradeUrl],
                ];
            }
            $keyRevived = true;
        }

        $stopNow = ($stopOldNow || $overlap === 0 || $hasEnded || !$ready);

        if (!$ready) {
            // ⏮️ As it always was: the new fingerprint takes the old one's place.
            $updateStmt = dbQuery(
                'UPDATE `tblAPIKeys` SET `apiKeyHash` = ?, `apiKeyPrefix` = ? '
                . 'WHERE `apiKeyID` = ? AND `userID` = ? AND `isActive` = 1',
                'ssii',
                [$hash, $prefix, $apiKeyId, $callerUserId]
            );
        } else {
            // 🆕 The new secret, with its full time ahead of it. A fixed end date
            //    that has not passed yet still holds.
            $updateStmt = dbQuery(
                'UPDATE `tblAPIKeys` SET `apiKeyHash` = ?, `apiKeyPrefix` = ?, `isActive` = 1, `unusedCountFrom` = NOW(), '
                . '`unusedExpiresAt` = DATE_ADD(NOW(), INTERVAL ? MONTH), `expiresAt` = IF(`expiresAt` <= NOW(), NULL, `expiresAt`), '
                . '`expiredAt` = NULL, `deactivatedAt` = NULL, `endedReason` = NULL, `expiryReminderAt` = NULL, `lastRefusedAt` = NULL '
                . 'WHERE `apiKeyID` = ? AND `userID` = ?',
                'ssiii',
                [$hash, $prefix, $months, $apiKeyId, $callerUserId]
            );
        }
        $replaced = ($updateStmt->affected_rows === 1);
        $updateStmt->close();
        if (!$replaced) {
            throw new \RuntimeException('The key was not changed.');
        }

        if ($ready) {
            // 🛑 "Stop now" also stops old secrets left from earlier replacements,
            //    also when it is the setting (0 days) that says so.
            if ($stopNow) {
                $earlierStmt = dbQuery(
                    'UPDATE `tblAPIKeys` SET ' . recordKeyOffSql('replaced') . '`isActive` = 0 WHERE `replacedByKeyID` = ? AND `userID` = ? AND `isActive` = 1',
                    'ii',
                    [$apiKeyId, $callerUserId]
                );
                $earlierStmt->close();
            }

            // 🗄️ The old secret's own row. Three ways it can stand:
            //    working for a few days, stopped now, or already ended (with
            //    the date and reason it had).
            $oldActive = 1;
            $oldEnd    = 'LEAST(COALESCE(CAST(? AS DATETIME), DATE_ADD(NOW(), INTERVAL ? DAY)), DATE_ADD(NOW(), INTERVAL ? DAY))';
            $oldMarks  = 'NULL, NULL, NULL';
            $types     = 'sii';
            $values    = [$old['expiresAt'], $overlap, $overlap];
            if ($hasEnded) {
                $oldActive = 0;
                $oldEnd    = '?';
                $oldMarks  = '?, ?, ?';
                $types     = 'ssss';
                $values    = [$old['endsAt'], $old['endsAt'], $old['endsAt'], $old['endCause']];
            } elseif ($stopNow) {
                $oldActive = 0;
                $oldEnd    = 'NOW()';
                $oldMarks  = "NULL, NOW(), 'replaced'";
                $types     = '';
                $values    = [];
            }
            // 🔢 The number of calls stays with the key itself; the old row
            //    counts only its own from now on.
            $oldStmt = dbQuery(
                'INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `orgID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, '
                . '`replacedByKeyID`, `isActive`, `lastUsedAt`, `createdAt`, `unusedCountFrom`, `unusedExpiresAt`, `expiresAt`, `expiredAt`, `deactivatedAt`, `endedReason`) '
                . 'SELECT ?, ?, `apiKeyName`, `userID`, `orgID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, '
                . '`apiKeyID`, ?, ?, ?, ?, ?, ' . $oldEnd . ', ' . $oldMarks . ' FROM `tblAPIKeys` WHERE `apiKeyID` = ?',
                'ssissss' . $types . 'i',
                array_merge(
                    [$old['apiKeyHash'], $old['apiKeyPrefix'], $oldActive, $old['lastUsedAt'], $old['createdAt'], $old['unusedCountFrom'], $old['unusedExpiresAt']],
                    $values,
                    [$apiKeyId]
                )
            );
            $oldKeyId = (int) $oldStmt->insert_id;
            $oldStmt->close();

            apiKeyReplacedKeepEnd($apiKeyId);
            $endsAt = apiKeyEndDate($apiKeyId);
            if ($oldActive === 1) {
                $worksUntil = apiKeyEndDate($oldKeyId);
            }
        }

        $keyDb->commit();
    } catch (\Throwable $e) {
        if ($keyStarted && $keyDb instanceof \mysqli) {
            try {
                $keyDb->rollback();
            } catch (\Throwable $rollbackError) {
                // The original problem is the one reported below.
            }
        }
        if (function_exists('logError')) {
            logError('error', 'API key rotation failed', 'apiKeyID: ' . $apiKeyId . ' | ' . $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'ROTATE_FAILED',
            'message'   => 'Your API key could not be rotated. Please try again.',
            'data'      => [],
        ];
    }

    // 📝 Never the secret or its fingerprint: only numbers, the name and dates.
    if (function_exists('logActivity')) {
        logActivity(
            'api_key_rotated',
            'Rotated API key: ' . (string) $row['apiKeyName'],
            'api_key',
            $apiKeyId,
            ['previousKeyId' => $oldKeyId, 'previousWorksUntil' => $worksUntil, 'hadEnded' => $keyRevived]
        );
    }

    $message = 'API key rotated. Copy the new key now - it will not be shown again. ';
    if ($worksUntil !== null) {
        $until = $worksUntil . ' (UTC)';
        if (function_exists('siteFormatDatabaseTime')) {
            $until = siteFormatDatabaseTime($worksUntil, 'j M Y H:i');
        }
        $message .= 'The old key keeps working until ' . $until . '.';
    } elseif ($keyRevived) {
        $message .= 'The old key had already ended and will not work again.';
    } else {
        $message .= 'The old key has stopped working.';
    }

    return [
        'success'   => true,
        'httpCode'  => 200,
        'errorCode' => null,
        'message'   => $message,
        'data'      => [
            'id'           => $apiKeyId,
            'api_key'      => $rawKey,
            'prefix'       => $prefix,
            'name'         => $row['apiKeyName'],
            'expires_at'   => $endsAt,
            // 🗄️ The old secret: its own number in the list (null before
            //    upgrade 0060) and when it stops (null = it does not work).
            'previous_key' => ['id' => $oldKeyId, 'works_until' => $worksUntil],
        ],
    ];
}

// ------------------------------------------------------------------------
// 🚫 revokeApiKeyForUser() - own-scoped soft-revoke (isActive = 0)
// ------------------------------------------------------------------------

/**
 * 🚫 Revoke an API key the caller OWNS, together with any old secret of it that
 * still works (#236). The rows are kept, never deleted: they keep who made the
 * key, when it was last used, when it was switched off and why. `validateAPIKey()`
 * refuses `isActive = 0` rows, so the key stops working immediately. An old
 * secret can also be revoked on its own, by its own number.
 *
 * The account row is locked first, as when a key is replaced, so an old secret
 * made at the same moment cannot be missed.
 *
 * @param int $callerUserId The caller's own tblUsers.userID.
 * @param int $apiKeyId     The tblAPIKeys.apiKeyID to revoke.
 *
 * @return bool True if a key was actually revoked, false if not found/not
 *              owned/already revoked or ended, or on a database error.
 *
 * @see apiKeyIsOwnedBy() - the IDOR guard applied before any mutation
 */
function revokeApiKeyForUser(int $callerUserId, int $apiKeyId): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    $row     = fetchApiKeyRowById($apiKeyId);
    $ownerId = null;
    if ($row !== null && $row['userID'] !== null) {
        $ownerId = (int) $row['userID'];
    }

    if ($row === null || !apiKeyIsOwnedBy($ownerId, $callerUserId)) {
        return false;
    }

    // 🧱 Before upgrade 0060 there are no old secrets with rows of their own.
    $whichKeys = '`apiKeyID` = ?';
    $types     = 'ii';
    $values    = [$callerUserId, $apiKeyId];
    $ready     = apiKeyExpiryReady();
    if ($ready === null) {
        // 🛡️ An old secret could be left working without a word: say it failed.
        return false;
    }
    if ($ready) {
        $whichKeys = '(`apiKeyID` = ? OR `replacedByKeyID` = ?)';
        $types     = 'iii';
        $values[]  = $apiKeyId;
    }
    $offPieces = recordKeyOffSql('revoked');

    $keyDb      = null;
    $keyStarted = false;
    try {
        $keyDb = getDB();
        $keyDb->begin_transaction();
        $keyStarted = true;

        $lockStmt = dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$callerUserId]);
        $lockStmt->get_result();
        $lockStmt->close();

        $updateStmt = dbQuery(
            'UPDATE `tblAPIKeys` SET ' . $offPieces . '`isActive` = 0 WHERE `userID` = ? AND `isActive` = 1 AND ' . $whichKeys,
            $types,
            $values
        );
        $revoked = ($updateStmt->affected_rows >= 1);
        $updateStmt->close();
        $keyDb->commit();

        return $revoked;
    } catch (\Throwable $e) {
        if ($keyStarted && $keyDb instanceof \mysqli) {
            try {
                $keyDb->rollback();
            } catch (\Throwable $rollbackError) {
                // The original problem is the one reported below.
            }
        }
        if (function_exists('logError')) {
            logError('error', 'API key revoke failed', 'apiKeyID: ' . $apiKeyId . ' | ' . $e->getMessage());
        }
        return false;
    }
}

// ==============================================================================
// 🌐 HTTP handler functions - JSON API router-facing
// ==============================================================================

// ------------------------------------------------------------------------
// 🆕 handleCreateApiKey() - POST /api/v1/keys
// ------------------------------------------------------------------------

/**
 * 🆕 Handle POST /api/v1/keys
 *
 * @param array $requestBody The parsed JSON request body ("name", "scopes").
 * @param array $auth        The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleCreateApiKey(array $requestBody, array $auth): void
{
    if (!apiKeyManagementAllowedFor($auth)) {
        errorResponse(
            'API keys cannot be used to manage other API keys. Please sign in and use the account dashboard.',
            403,
            'API_KEY_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    $requestedName   = $requestBody['name'] ?? null;
    $requestedScopes = $requestBody['scopes'] ?? null;

    $result = createApiKeyForUser($currentUserId, $requestedName, $requestedScopes);

    if (!$result['success']) {
        errorResponse($result['message'], $result['httpCode'], (string) $result['errorCode'], $result['data']);
        return;
    }

    successResponse(apiDateFields($result['data'], CUERCODE_API_KEY_DATE_FIELDS), $result['message'], $result['httpCode']);
}

// ------------------------------------------------------------------------
// 📋 handleListApiKeys() - GET /api/v1/keys
// ------------------------------------------------------------------------

/**
 * 📋 Handle GET /api/v1/keys
 *
 * @param array $auth The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleListApiKeys(array $auth): void
{
    if (!apiKeyManagementAllowedFor($auth)) {
        errorResponse(
            'API keys cannot be used to manage other API keys. Please sign in and use the account dashboard.',
            403,
            'API_KEY_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The API key service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $keys = listApiKeysForUser($currentUserId);

    // 🕰️ Converted here, not in listApiKeysForUser(): the account page reads
    //    that function too, in the database's own shape.
    $apiKeys = [];
    foreach ($keys as $key) {
        $apiKeys[] = apiDateFields($key, CUERCODE_API_KEY_DATE_FIELDS);
    }

    successResponse(['keys' => $apiKeys], 'API keys retrieved successfully.');
}

// ------------------------------------------------------------------------
// 🔀 handleApiKeysCollection() - router-facing dispatcher for POST/GET /keys
// ------------------------------------------------------------------------

/**
 * 🔀 Dispatch a "/keys" collection request to the method-specific handler.
 *
 * Mirrors fn_api_qrcodes.php's handleQrCodeItem() convention exactly: the
 * router matches by PATTERN, not by pattern+method, so POST (create) and GET
 * (list) on "keys" share ONE route table entry and ONE handler.
 *
 * @param array $requestBody The parsed JSON request body (only meaningful for POST).
 * @param array $auth        The router's authentication context.
 *
 * @return void (delegates to a handler that sends the response and exits)
 */
function handleApiKeysCollection(array $requestBody, array $auth): void
{
    if (isset($_SERVER['REQUEST_METHOD'])) {
        $method = strtoupper($_SERVER['REQUEST_METHOD']);
    } else {
        $method = 'GET';
    }

    switch ($method) {
        case 'POST':
            handleCreateApiKey($requestBody, $auth);
            return;

        case 'GET':
        default:
            handleListApiKeys($auth);
            return;
    }
}

// ------------------------------------------------------------------------
// 🔄 handleRotateApiKey() - POST /api/v1/keys/{id}/rotate
// ------------------------------------------------------------------------

/**
 * 🔄 Handle POST /api/v1/keys/{id}/rotate
 *
 * @param string $id          The tblAPIKeys.apiKeyID route parameter (raw string).
 * @param array  $auth        The router's authentication context.
 * @param array  $requestBody The parsed JSON body: optional "stop_old_key" (#236).
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleRotateApiKey(string $id, array $auth, array $requestBody = []): void
{
    if (!apiKeyManagementAllowedFor($auth)) {
        errorResponse(
            'API keys cannot be used to manage other API keys. Please sign in and use the account dashboard.',
            403,
            'API_KEY_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (!isValidApiKeyId($id)) {
        errorResponse('Invalid API key identifier.', 400, 'INVALID_REQUEST');
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The API key service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    // 🛑 Only a real true or false: a mistyped "stop it now" must not quietly
    //    leave a secret working that somebody else may have.
    //    An empty value (null) is a mistake too, not the same as leaving it out.
    $stopOldNow = false;
    if (array_key_exists('stop_old_key', $requestBody)) {
        $stopOldNow = $requestBody['stop_old_key'];
    }
    if (!is_bool($stopOldNow)) {
        errorResponse('Field "stop_old_key" must be true or false.', 400, 'INVALID_REQUEST');
        return;
    }

    $result = rotateApiKeyForUser($currentUserId, (int) $id, $stopOldNow);

    if (!$result['success']) {
        errorResponse($result['message'], $result['httpCode'], (string) $result['errorCode'], $result['data']);
        return;
    }

    $result['data']['previous_key'] = apiDateFields($result['data']['previous_key'], CUERCODE_API_KEY_DATE_FIELDS);
    successResponse(apiDateFields($result['data'], CUERCODE_API_KEY_DATE_FIELDS), $result['message'], $result['httpCode']);
}

// ------------------------------------------------------------------------
// 🚫 handleDeleteApiKey() - DELETE /api/v1/keys/{id}
// ------------------------------------------------------------------------

/**
 * 🚫 Handle DELETE /api/v1/keys/{id}
 *
 * @param string $id   The tblAPIKeys.apiKeyID route parameter (raw string).
 * @param array  $auth The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleDeleteApiKey(string $id, array $auth): void
{
    if (!apiKeyManagementAllowedFor($auth)) {
        errorResponse(
            'API keys cannot be used to manage other API keys. Please sign in and use the account dashboard.',
            403,
            'API_KEY_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (!isValidApiKeyId($id)) {
        errorResponse('Invalid API key identifier.', 400, 'INVALID_REQUEST');
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The API key service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $apiKeyId = (int) $id;

    if (!revokeApiKeyForUser($currentUserId, $apiKeyId)) {
        // 🔐 Not found, not owned, or already revoked - all reported
        // identically as 404 (never 403 - see this file's header docblock).
        errorResponse('API key not found.', 404, 'NOT_FOUND');
        return;
    }

    if (function_exists('logActivity')) {
        logActivity('api_key_revoked', 'Revoked API key ID: ' . $apiKeyId, 'api_key', $apiKeyId, []);
    }

    successResponse([], 'API key revoked successfully.');
}
