<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - API Authentication & Rate Limiting
 * ==============================================================================
 *
 * Path: _functions/fn_api_auth.php
 *
 * Provides functions for authenticating REST API requests and enforcing
 * rate limits. Supports two authentication methods:
 *
 *   1. API Key Authentication (X-API-Key header)
 *      - For external consumers (third-party integrations, mobile apps)
 *      - Keys are hashed with HMAC-SHA256 and stored in tblAPIKeys
 *      - Per-key rate limits, read from the account's plan and own number
 *        on each call (apiKeyRateLimitsNow()); the copy in tblAPIKeys is the fallback
 *      - Per-key SCOPE enforcement (Epic E7 stage 1, #54): a key's
 *        tblAPIKeys.permissions JSON is decoded by validateAPIKey() into
 *        $result['scopes'] and surfaced on authenticateAPIRequest()'s
 *        returned array; the router (public_html/api/v1/index.php) checks a
 *        route's 'requiredScope' against it via apiKeyRequestHasScope()
 *        below, replying 403 INSUFFICIENT_SCOPE when absent. Session/CSRF
 *        authentication is NEVER scope-limited (full user rights) - scope
 *        enforcement applies ONLY to the 'api_key' auth method.
 *
 *   2. Session-Based CSRF Authentication (X-CSRF-Token header)
 *      - For the web UI making AJAX requests
 *      - Uses the existing CSRF token validation from fn_csrf.php
 *      - Rate limits use global config settings
 *
 * Anonymous (unauthenticated) requests are allowed for public endpoints
 * (health check, types, formats) with stricter rate limits.
 *
 * Rate limiting is tracked in tblAPIRateLog with per-minute and per-day
 * windows. Entries older than 24 hours are periodically cleaned up.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2
 * @see         https://www.php.net/manual/en/function.hash-hmac.php
 * @see         https://www.php.net/manual/en/function.hash-equals.php
 * @see         https://www.php.net/manual/en/function.time.php
 * @see         https://cheatsheetseries.owasp.org/cheatsheets/REST_Security_Cheat_Sheet.html
 * @see         https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/429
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

// 🌍 Decision 0014: getClientIP() (used below for rate limiting) lives in
//    fn_client_ip.php. bootstrap.php loads it too; require_once does nothing
//    the second time. Loaded here so this file still works on its own (the
//    tests load single files).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_client_ip.php';
// ⏳ Looking a key up and whether it has ended (#236).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_key_expiry.php';

// ==============================================================================
// 📌 API Authentication Constants
// ==============================================================================

/**
 * @var string Expected prefix for API keys
 * All valid API keys start with this prefix followed by 40 hex characters.
 * @see fn_encryption.php - generateAPIKey()
 */
if (!defined('CUERCODE_API_KEY_PREFIX')) {
    define('CUERCODE_API_KEY_PREFIX', 'cuercode_');
}

/**
 * @var int Expected length of the full API key (prefix + 40 hex chars)
 * Format: cuercode_ (9 chars) + 40 hex chars = 49 total
 * @see fn_encryption.php - generateAPIKey() -> 'cuercode_' . bin2hex(random_bytes(20))
 */
if (!defined('CUERCODE_API_KEY_LENGTH')) {
    define('CUERCODE_API_KEY_LENGTH', 49);
}

/**
 * @var int Default rate limit per minute for anonymous requests
 * Can be overridden via the 'api_rate_limit_anonymous_per_min' setting in tblSettings.
 */
if (!defined('CUERCODE_API_ANON_RATE_PER_MIN')) {
    define('CUERCODE_API_ANON_RATE_PER_MIN', 10);
}

/**
 * @var int Default rate limit per day for anonymous requests
 * Can be overridden via the 'api_rate_limit_anonymous_per_day' setting in tblSettings.
 */
if (!defined('CUERCODE_API_ANON_RATE_PER_DAY')) {
    define('CUERCODE_API_ANON_RATE_PER_DAY', 100);
}

/**
 * 📋 The API limits a Global Admin sets on /admin/settings/ (section "API"),
 *    for calls WITHOUT a working key; a key's limits come from its account's
 *    plan. In pairs: calls a minute, calls a day. A test site uses the
 *    stricter of live's value and its own (siteCopySettingStricterKeys()).
 *
 * The one list the settings screen, the API and the developer pages use.
 * PURE.
 *
 * @return array<string, array{default: int, max: int}> Setting key => facts
 */
function apiLimitSettings(): array
{
    return [
        'api_rate_limit_anonymous_per_min'   => ['default' => CUERCODE_API_ANON_RATE_PER_MIN, 'max' => 1000],
        'api_rate_limit_anonymous_per_day'   => ['default' => CUERCODE_API_ANON_RATE_PER_DAY, 'max' => 100000],
        'api_rate_limit_csrf_per_min'        => ['default' => 30, 'max' => 1000],
        'api_rate_limit_csrf_per_day'        => ['default' => 1000, 'max' => 100000],
        'api_rate_limit_refused_key_per_min' => ['default' => 10, 'max' => 1000],
        'api_rate_limit_refused_key_per_day' => ['default' => 100, 'max' => 100000],
    ];
}

/**
 * 🔢 One of those limits as it applies now. A stored value above the most
 *    allowed counts as the most allowed. Anything that is not a whole number
 *    of at least 1 counts as the default, so a damaged setting can neither
 *    open the API nor shut everyone out.
 *
 * @param string $key A key of apiLimitSettings()
 * @return int
 */
function apiLimitSetting(string $key): int
{
    $facts = apiLimitSettings()[$key];
    if (!function_exists('getConfig')) {
        return $facts['default'];
    }

    $stored = getConfig($key, $facts['default']);
    $number = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (is_int($number)) {
        return min($number, $facts['max']);
    }
    // 🔢 A plain whole number too long for PHP to hold is above the most too.
    if (is_string($stored) && preg_match('/^\s*[1-9][0-9]*\s*$/D', $stored) === 1) {
        return $facts['max'];
    }

    return $facts['default'];
}

/**
 * 👤 The limits for calls without a key, by address.
 *
 * @return array{perMin: int, perDay: int}
 */
function apiAnonymousRateLimits(): array
{
    return [
        'perMin' => apiLimitSetting('api_rate_limit_anonymous_per_min'),
        'perDay' => apiLimitSetting('api_rate_limit_anonymous_per_day'),
    ];
}

/**
 * 🚫 The limits for calls with a key that does not work, by address, in a
 *    count of their own (CUERCODE_API_REFUSED_KEY_ENDPOINT).
 *
 * @return array{perMin: int, perDay: int}
 */
function apiRefusedKeyRateLimits(): array
{
    return [
        'perMin' => apiLimitSetting('api_rate_limit_refused_key_per_min'),
        'perDay' => apiLimitSetting('api_rate_limit_refused_key_per_day'),
    ];
}

// ==============================================================================
// 🔑 authenticateAPIRequest() - Authenticate an incoming API request
// ==============================================================================

/**
 * 🔑 Authenticate an incoming API request
 *
 * Checks for authentication credentials in the following priority order:
 *   1. X-API-Key header (API key authentication for external consumers)
 *   2. X-CSRF-Token header (session-based CSRF for web UI AJAX calls)
 *   3. Anonymous (no authentication - allowed for public endpoints)
 *
 * Returns an associative array describing the authentication result:
 *   - 'authenticated' (bool)       Whether the request is authenticated
 *   - 'method'        (string)     Authentication method: 'api_key', 'csrf', or 'anonymous'
 *   - 'apiKeyId'      (int|null)   The tblAPIKeys.apiKeyID if API key auth, null otherwise
 *   - 'apiKeyUserId'  (int|null)   That key's account (only present for a working key; #228)
 *   - 'unavailable'   (bool)       Only present, and true, when a key was sent but
 *                                  could not be checked (database outage; #230)
 *   - 'expiredCause'  (string)     Only present when the key sent has ended by itself
 *   - 'rateLimits'    (array)      Applicable rate limits ['perMin' => int, 'perDay' => int]
 *
 * @return array Authentication result array
 *
 * @see https://www.php.net/manual/en/reserved.variables.server.php
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers
 *
 * @example
 *   $auth = authenticateAPIRequest();
 *   if (!$auth['authenticated'] && $requiresAuth) {
 *       errorResponse('Authentication required.', 401, 'AUTH_REQUIRED');
 *   }
 */
function authenticateAPIRequest(): array
{
    // 📌 Default result: unauthenticated anonymous request
    $result = [
        'authenticated' => false,
        'method'        => 'anonymous',
        'apiKeyId'      => null,
        'rateLimits'    => apiAnonymousRateLimits(),
        // 🔒 Epic E7 stage 1 (#54): the AUTHENTICATED key's granted scopes
        // (decoded tblAPIKeys.permissions). Always an array (never null) so
        // apiKeyRequestHasScope() below never has to null-check. Irrelevant
        // for 'csrf'/'anonymous' methods - scope enforcement only reads this
        // when $result['method'] === 'api_key' (see the router's Scope
        // Enforcement section).
        'scopes'        => [],
    ];

    // ==================================================================
    // 📌 Priority 1: Check for X-API-Key header
    // PHP converts headers to uppercase with HTTP_ prefix in $_SERVER.
    // @see https://www.php.net/manual/en/reserved.variables.server.php
    // ==================================================================
    if (isset($_SERVER['HTTP_X_API_KEY'])) {
        $apiKey = $_SERVER['HTTP_X_API_KEY'];
    } else {
        $apiKey = '';
    }

    if ($apiKey !== '') {
        $keyValidation = validateAPIKey($apiKey);

        if ($keyValidation['valid']) {
            $result['authenticated'] = true;
            $result['method']        = 'api_key';
            $result['apiKeyId']      = $keyValidation['apiKeyId'];
            $result['apiKeyUserId']  = $keyValidation['userId'];
            $result['rateLimits']    = [
                'perMin' => $keyValidation['rateLimitPerMin'],
                'perDay' => $keyValidation['rateLimitPerDay'],
            ];
            // 🔒 Epic E7 stage 1 (#54): carry the key's decoded scopes
            // through to the router's scope-enforcement check.
            $result['scopes']        = $keyValidation['scopes'];

            return $result;
        }

        // ❌ API key was provided but is invalid
        // Return immediately with authentication failure rather than
        // falling through to CSRF or anonymous.
        $result['authenticated'] = false;
        $result['method']        = 'api_key';
        // 🛠️ #230: "could not check" is not "wrong key"; the router answers
        //    503 for it, so an app does not throw a good key away.
        if (!empty($keyValidation['unavailable'])) {
            $result['unavailable'] = true;
        } else {
            $result['rateLimits'] = apiRefusedKeyRateLimits();
            // ⏳ A key that has ended by itself is told so (401 API_KEY_EXPIRED).
            if (isset($keyValidation['expiredCause'])) {
                $result['expiredCause'] = $keyValidation['expiredCause'];
            }
        }

        return $result;
    }

    // ==================================================================
    // 📌 Priority 2: Check for CSRF token (session-based web UI auth)
    // The CSRF token comes from the X-CSRF-Token header ONLY. A
    // $_POST['csrf_token'] fallback (for classic form submissions) was
    // deliberately removed here (dead-code cleanup, E3 stage 1 security
    // review): the router (public_html/api/v1/index.php) mandates
    // Content-Type: application/json on every non-empty POST body and
    // rejects anything else with 415 BEFORE this function ever runs
    // (F-009) - PHP only auto-populates $_POST for
    // 'application/x-www-form-urlencoded'/'multipart/form-data' bodies, so
    // a real form POST can never reach here with a populated $_POST.
    // @see fn_csrf.php - validateCSRFToken()
    // ==================================================================
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'];
    } else {
        $csrfToken = '';
    }

    if ($csrfToken !== '' && function_exists('validateCSRFToken')) {
        if (validateCSRFToken($csrfToken)) {
            $result['authenticated'] = true;
            $result['method']        = 'csrf';
            // 📏 #206 M3: the same limits as the website's no-JavaScript
            //    generator form, read in ONE place.
            $result['rateLimits']    = apiCsrfRateLimits();

            return $result;
        }

        // ❌ CSRF token was provided but is invalid/expired
        $result['authenticated'] = false;
        $result['method']        = 'csrf';

        return $result;
    }

    // ==================================================================
    // 📌 Priority 3: Anonymous request
    // No credentials provided. The caller must determine whether
    // the endpoint allows anonymous access.
    // ==================================================================
    return $result;
}

// ==============================================================================
// 🔒 apiKeyRequestHasScope() - Scope enforcement check (Epic E7 stage 1, #54)
// ==============================================================================

/**
 * 🔒 Does an authenticated request's API key carry a required scope?
 *
 * Called by the router (public_html/api/v1/index.php) ONLY when
 * `$auth['method'] === 'api_key'` AND the matched route defines a
 * non-null 'requiredScope' - a session/CSRF-authenticated request is NEVER
 * scope-limited (full user rights) and never reaches this check at all.
 *
 * Fail-closed by construction: an $auth array missing/malformed 'scopes'
 * (should never happen via authenticateAPIRequest(), but defensive
 * regardless) is treated as "no scopes granted", not "everything allowed".
 *
 * @param array  $auth           The router's authentication context
 *                                (authenticateAPIRequest()'s return value).
 * @param string $requiredScope  The scope string the matched route requires
 *                                (e.g. 'generate', 'qrcodes:write').
 *
 * @return bool True if the key's granted scopes include $requiredScope.
 *
 * @see fn_api_keys.php - CUERCODE_API_KEY_SCOPE_ALLOWLIST (the scope taxonomy)
 * @see public_html/api/v1/index.php - the router's Scope Enforcement section
 *
 * @example
 *   $auth = authenticateAPIRequest();
 *   if ($auth['method'] === 'api_key' && !apiKeyRequestHasScope($auth, 'generate')) {
 *       errorResponse('Missing required scope: generate.', 403, 'INSUFFICIENT_SCOPE');
 *   }
 */
function apiKeyRequestHasScope(array $auth, string $requiredScope): bool
{
    if (!isset($auth['scopes']) || !is_array($auth['scopes'])) {
        return false;
    }

    return in_array($requiredScope, $auth['scopes'], true);
}

// ==============================================================================
// 🔒 isInteractiveSessionAuth() - shared session-only guard primitive (F-026)
// ==============================================================================

/**
 * 🔒 Is this authentication context an INTERACTIVE (CSRF/session) caller?
 *
 * The single shared primitive behind every "management is session-only"
 * guard in this codebase - both fn_api_keys.php's
 * apiKeyManagementAllowedFor() (the original CSRF-only key-management
 * guard, Epic E7 stage 1, #54) and fn_api_account.php's
 * accountManagementAllowedFor() (F-026 - the account-management
 * session-only fix, #52/#54) call THIS function rather than each
 * re-implementing the `$auth['method'] === 'csrf'` comparison, so there is
 * exactly ONE place that decision lives. A future third "session-only"
 * surface should call this directly (or via a thin, purpose-named wrapper
 * exactly like the two above) rather than re-deriving the comparison.
 *
 * Rationale (F-026): an X-API-Key-authenticated caller - even one holding
 * EVERY scope the allowlist defines - must never be able to manage API
 * keys OR manage the account itself (edit profile, list/revoke sessions,
 * change the password). API keys exist for programmatic QR operations
 * only; account/key control is reserved for an interactive session (the
 * web dashboard, or a native app operating on the user's own session/
 * token) - never a scoped key, which could otherwise self-escalate or let
 * a leaked low-scope key seize the whole account.
 *
 * @param array $auth The router's authentication context
 *                     (authenticateAPIRequest()'s return value).
 *
 * @return bool True only when $auth['method'] === 'csrf'.
 *
 * @see fn_api_keys.php    - apiKeyManagementAllowedFor()
 * @see fn_api_account.php - accountManagementAllowedFor()
 * @see SECURITY.md        - F-026
 */
function isInteractiveSessionAuth(array $auth): bool
{
    return isset($auth['method']) && $auth['method'] === 'csrf';
}

// ==============================================================================
// 🔐 validateAPIKey() - Validate an API key against the database
// ==============================================================================

/**
 * 🔐 Validate an API key against the tblAPIKeys database table
 *
 * Performs the following validation steps:
 *   1. Format check: must be 'cuercode_' + 40 hex characters (49 total)
 *   2. Hash the key with HMAC-SHA256 using hashAPIKey()
 *   3. Look up the hash in tblAPIKeys
 *   4. Check that it is switched on and has not ended (apiKeyRowState())
 *   4b. #229: check that the owning account (if the key has one) is 'active',
 *       the same test website sign-in uses. Nothing is changed on the key, so
 *       making the account active again brings its keys back
 *   5. Note the use: last used, one more call, and the new end date
 *
 * @param string $apiKey  The raw API key from the X-API-Key header
 * @param bool   $noteUse False when this request has already noted it
 *
 * @return array Validation result:
 *   - 'valid'           (bool)  Whether the key is valid, active, and unexpired
 *   - 'apiKeyId'        (int)   The tblAPIKeys.apiKeyID (0 if invalid). For the
 *                                old secret of a replaced key: the key that took over
 *   - 'userId'          (int|null) The account the key belongs to (#228)
 *   - 'rateLimitPerMin' (int)   Per-minute rate limit for this key
 *   - 'rateLimitPerDay' (int)   Per-day rate limit for this key
 *   - 'scopes'          (array) The key's decoded tblAPIKeys.permissions scope
 *                                list (Epic E7 stage 1, #54) - always an array,
 *                                empty when invalid/malformed/absent
 *   - 'unavailable'     (bool)  True when the key could NOT BE CHECKED (the
 *                                database did not answer; #230). 'valid' is
 *                                false too, but the key may well be a good one:
 *                                callers answer 503, never "wrong key"
 *   - 'expiredCause'    (string) Only present for a key that has ended by itself:
 *                                why (apiKeyExpiredMessage())
 *
 * @see fn_encryption.php - hashAPIKey()
 * @see https://www.php.net/manual/en/function.preg-match.php
 * @see https://www.php.net/manual/en/function.hash-equals.php
 *
 * @example
 *   $result = validateAPIKey('cuercode_a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2');
 *   if ($result['valid']) {
 *       echo 'API key is valid. Key ID: ' . $result['apiKeyId'];
 *   }
 */
function validateAPIKey(string $apiKey, bool $noteUse = true): array
{
    // 📌 Default result: invalid key
    $result = [
        'valid'           => false,
        'apiKeyId'        => 0,
        'userId'          => null,
        'rateLimitPerMin' => CUERCODE_API_ANON_RATE_PER_MIN,
        'rateLimitPerDay' => CUERCODE_API_ANON_RATE_PER_DAY,
        'scopes'          => [],
        'unavailable'     => false,
    ];

    // ==================================================================
    // 📌 Step 1: Validate key format
    // Expected format: cuercode_ + 40 hexadecimal characters
    // @see https://www.php.net/manual/en/function.preg-match.php
    // ==================================================================
    if (strlen($apiKey) !== CUERCODE_API_KEY_LENGTH) {
        return $result;
    }

    if (preg_match('/^cuercode_[0-9a-f]{40}$/', $apiKey) !== 1) {
        return $result;
    }

    // ==================================================================
    // 📌 Step 2: Hash the API key
    // The raw key is never stored in the database. We hash it with
    // HMAC-SHA256 and compare the hash against tblAPIKeys.apiKeyHash.
    // @see fn_encryption.php - hashAPIKey()
    // ==================================================================
    if (!function_exists('hashAPIKey')) {
        if (function_exists('logError')) {
            logError(
                'error',
                'API key validation failed',
                'hashAPIKey() function not available. Ensure fn_encryption.php is loaded.'
            );
        }
        $result['unavailable'] = true;
        return $result;
    }

    $keyHash = hashAPIKey($apiKey);

    // ==================================================================
    // 📌 Step 3: Look up the hash in tblAPIKeys
    // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    // ==================================================================
    if (!function_exists('dbQuery')) {
        $result['unavailable'] = true;
        return $result;
    }

    try {
        // ⏳ The key, its account's status and whether it has ended, by the ONE
        //    rule every place uses (fn_api_key_expiry.php).
        $row = apiKeyLookup($keyHash);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError(
                'error',
                'API key database lookup failed',
                $e->getMessage()
            );
        }
        // 🛠️ #230: we do not know whether this key is good.
        $result['unavailable'] = true;
        return $result;
    }

    // ❌ Key hash not found in database
    if ($row === null) {
        return $result;
    }

    // ==================================================================
    // 📌 Step 4: Does the key work? (apiKeyRowState())
    //
    // 📝 A refused key is counted in the request log and noted once a day in the
    //    activity log, never written to the error log on every call (plan 1.6:
    //    a program retrying a dead key filled it).
    // ==================================================================
    $state = apiKeyRowState($row);

    if ($state === 'off') {
        apiRecordRefusedKey((int) $row['apiKeyID'], 'switched off');
        apiKeyNoteRefusedUse($row, $state);
        return $result;
    }

    // ==================================================================
    // 📌 Step 4b (#229): a key acts for its account, so it works only while
    // that account could sign in to the website: status 'active' (the test in
    // loginUser() and currentUser(), fn_auth.php). Suspended, waiting
    // ('pending') and deleted accounts are refused, and so is a key naming an
    // account that does not exist. A temporary sign-in lock (lockedUntil) is
    // deliberately NOT checked: it does not end an existing sign-in either,
    // and anyone could cause it by guessing passwords. Nothing is written to
    // the key, so it works again as soon as the account is active. A key with
    // no account (userID NULL) is unaffected.
    // ==================================================================
    if ($state === 'account') {
        apiRecordRefusedKey((int) $row['apiKeyID'], 'its account is not active (suspended, waiting or deleted)');
        return $result;
    }

    // ==================================================================
    // 📌 Step 4c: a key that has ended by itself (decisions 0107 and 0119):
    // unused for too long, past a fixed end date, or an old secret after its
    // last days. Whoever holds it is told so, because they hold the whole key.
    // ==================================================================
    if ($state !== 'ok') {
        apiRecordRefusedKey((int) $row['apiKeyID'], 'expired');
        apiKeyNoteRefusedUse($row, $state);
        $result['expiredCause'] = (string) $row['endCause'];
        return $result;
    }

    // ==================================================================
    // 📌 Step 5: Timing-safe hash comparison
    // Even though we looked up by hash, we perform a timing-safe
    // comparison as an additional security measure.
    // @see https://www.php.net/manual/en/function.hash-equals.php
    // ==================================================================
    if (!hash_equals($row['apiKeyHash'], $keyHash)) {
        return $result;
    }

    // ==================================================================
    // 🔒 Step 5b: Decode the key's granted scopes (Epic E7 stage 1, #54).
    // A malformed/missing permissions value decodes to an empty scope list
    // (fail-closed - a key with no readable scopes can access nothing
    // scoped) rather than throwing or granting anything.
    // @see fn_api_keys.php - CUERCODE_API_KEY_SCOPE_ALLOWLIST, apiKeyRequestHasScope()
    // ==================================================================
    $decodedScopes = json_decode((string) $row['permissions'], true);
    if (!is_array($decodedScopes)) {
        $decodedScopes = [];
    }
    $normalizedScopes = [];
    foreach ($decodedScopes as $scopeValue) {
        if (is_string($scopeValue)) {
            $normalizedScopes[] = $scopeValue;
        }
    }

    // ==================================================================
    // ✅ Key is valid - populate result and update lastUsedAt
    // ==================================================================
    $result['valid']           = true;
    $result['apiKeyId']        = (int) $row['apiKeyID'];
    // 🔄 The old secret of a replaced key, in its last days, acts as the key that
    //    took over: one allowance, one key on the records it makes.
    if (isset($row['replacedByKeyID'])) {
        $result['apiKeyId'] = (int) $row['replacedByKeyID'];
    }
    // 👤 #228: the key's account, recorded on whatever this request makes.
    if (isset($row['userID'])) {
        $result['userId'] = (int) $row['userID'];
    }
    $result['rateLimitPerMin'] = (int) $row['rateLimitPerMin'];
    $result['rateLimitPerDay'] = (int) $row['rateLimitPerDay'];
    // 🔑 Plan 1.4: the limits of the account's plan and own number as they are
    //    now, not as they were when the key was made (the numbers on the key
    //    are the fallback). On a test copy the stricter of live's and its own.
    if (function_exists('apiKeyRateLimitsNow') && isset($row['userID'])) {
        [$result['rateLimitPerMin'], $result['rateLimitPerDay']] = apiKeyRateLimitsNow((int) $row['userID'], $result['rateLimitPerMin'], $result['rateLimitPerDay']);
    }
    $result['scopes']          = $normalizedScopes;

    // 📌 Note the use: when, how many, and the new end date (apiKeyNoteUse()).
    if ($noteUse) {
        try {
            apiKeyNoteUse($row);
        } catch (\Throwable $e) {
            // ⚠️ Non-critical: log but don't fail the authentication
            if (function_exists('logError')) {
                logError(
                    'warning',
                    'Failed to note the use of an API key',
                    'Key ID: ' . (int) $row['apiKeyID'] . ' | ' . $e->getMessage()
                );
            }
        }
    }

    return $result;
}

// ==============================================================================
// 📝 apiRecordRefusedKey() - which dead key is still being used
// ==============================================================================

/**
 * 📝 Note that a switched-off, expired or suspended key is still being used:
 *    one activity line per key per day, so the owner or an admin can find the
 *    program that still holds it. Never the key itself, only its number.
 *
 * @param int    $apiKeyId The tblAPIKeys.apiKeyID
 * @param string $reason   Why it was refused, in plain words
 * @return void
 */
function apiRecordRefusedKey(int $apiKeyId, string $reason): void
{
    if (function_exists('logActivityOncePerDay')) {
        logActivityOncePerDay('api_key_refused', 'api_key', $apiKeyId, 'API key ' . $apiKeyId . ' was used but refused: ' . $reason);
    }
}

// ==============================================================================
// 📏 apiCsrfRateLimits() - the website's own limits (#206 M3)
// ==============================================================================

/**
 * 📏 The limits for requests the website's own pages make for a visitor:
 *    the generator's script calls to the programming interface (signed with
 *    the page's CSRF token) AND the no-JavaScript generator form (#206 M3),
 *    so a visitor gets the same allowance with or without JavaScript.
 *
 * Settings api_rate_limit_csrf_per_min (30) and api_rate_limit_csrf_per_day
 * (1000), on the /admin/settings/ screen (section "API").
 *
 * @return array{perMin: int, perDay: int}
 */
function apiCsrfRateLimits(): array
{
    return [
        'perMin' => apiLimitSetting('api_rate_limit_csrf_per_min'),
        'perDay' => apiLimitSetting('api_rate_limit_csrf_per_day'),
    ];
}

// ==============================================================================
// 🚦 generatorFormRateCheck() - the no-JavaScript generator's limit (#206 M3)
// ==============================================================================

/**
 * 🚦 May this visitor make another code with the no-JavaScript generator
 *    form? (#206 M3: before this the form had no limit at all - the check
 *    made 60 large PDFs in 24 seconds.)
 *
 * The SAME count and the SAME limits as the generator's script calls
 * (checkRateLimit() on the visitor's address, apiCsrfRateLimits()), so
 * switching JavaScript off gives no extra allowance. An allowed request is
 * written to the same log (route 'generate-form'), so it counts against the
 * script calls too. Fails open when the database cannot be asked, exactly
 * like the programming interface.
 *
 * @param string $clientIP The visitor's address (getClientIP())
 * @return array{allowed: bool, retryAfter: int} retryAfter in seconds (0 when allowed)
 * @see checkRateLimit(), recordAPIRequest()
 */
function generatorFormRateCheck(string $clientIP): array
{
    $check = checkRateLimit(null, $clientIP, apiCsrfRateLimits());

    if (!$check['allowed']) {
        return [
            'allowed'    => false,
            'retryAfter' => (int) $check['retryAfter'],
        ];
    }

    recordAPIRequest(null, $clientIP, 'generate-form');

    return [
        'allowed'    => true,
        'retryAfter' => 0,
    ];
}

/**
 * 🚫 The name refused API keys are written under in the request log (#230).
 *
 * Refused keys are counted apart from everything else, by address. A route
 * name is one path segment without a slash, so no real request is ever logged
 * under this name.
 */
if (!defined('CUERCODE_API_REFUSED_KEY_ENDPOINT')) {
    define('CUERCODE_API_REFUSED_KEY_ENDPOINT', 'api/refused-key');
}

// ==============================================================================
// ⏱️ checkRateLimit() - Check rate limits for an API request
// ==============================================================================

/**
 * ⏱️ Check whether an API request exceeds rate limits
 *
 * Counts requests in tblAPIRateLog for the given API key ID (or IP address
 * for anonymous requests) within the per-minute and per-day windows.
 *
 * Returns an array indicating whether the rate limit is exceeded and
 * the remaining quota for both windows.
 *
 * @param int|null $apiKeyId   The tblAPIKeys.apiKeyID (null for anonymous/CSRF)
 * @param string   $ipAddress  The client IP address
 * @param array    $limits     Rate limits: ['perMin' => int, 'perDay' => int]
 *
 * @return array Rate limit check result:
 *   - 'allowed'       (bool) Whether the request is within limits
 *   - 'retryAfter'    (int)  Seconds until the limit resets (0 if allowed)
 *   - 'remainingMin'  (int)  Remaining requests in the current minute window
 *   - 'remainingDay'  (int)  Remaining requests in the current day window
 *   - 'limitPerMin'   (int)  The per-minute limit that was checked
 *   - 'limitPerDay'   (int)  The per-day limit that was checked
 *
 * @see https://www.php.net/manual/en/function.time.php
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/429
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Retry-After
 *
 * @example
 *   $rateCheck = checkRateLimit($auth['apiKeyId'], $clientIP, $auth['rateLimits']);
 *   if (!$rateCheck['allowed']) {
 *       header('Retry-After: ' . $rateCheck['retryAfter']);
 *       errorResponse('Rate limit exceeded.', 429, 'RATE_LIMIT_EXCEEDED');
 *   }
 */
function checkRateLimit(?int $apiKeyId, string $ipAddress, array $limits, bool $refusedKeys = false): array
{
    // 🚫 #230: by address, a count covers EITHER the refused keys OR everything
    //    else, never both, so neither uses up the other's allowance. The
    //    operator is one of two fixed strings, never anything sent to us.
    if ($refusedKeys) {
        $endpointMatch = '=';
    } else {
        $endpointMatch = '<>';
    }

    // 📌 Default result: allowed
    if (isset($limits['perMin'])) {
        $limitsPerMin = $limits['perMin'];
    } else {
        $limitsPerMin = CUERCODE_API_ANON_RATE_PER_MIN;
    }
    if (isset($limits['perDay'])) {
        $limitsPerDay = $limits['perDay'];
    } else {
        $limitsPerDay = CUERCODE_API_ANON_RATE_PER_DAY;
    }
    $result = [
        'allowed'      => true,
        'retryAfter'   => 0,
        'remainingMin' => $limitsPerMin,
        'remainingDay' => $limitsPerDay,
        'limitPerMin'  => $limitsPerMin,
        'limitPerDay'  => $limitsPerDay,
    ];

    if (!function_exists('dbQuery')) {
        return $result;
    }

    $perMin = $result['limitPerMin'];
    $perDay = $result['limitPerDay'];

    // ==================================================================
    // 📌 Count requests in the per-minute window
    // We count requests from the last 60 seconds.
    // @see https://www.php.net/manual/en/function.time.php
    // ==================================================================
    try {
        if ($apiKeyId !== null) {
            // 📌 Authenticated request: count by API key ID
            $minuteStmt = dbQuery(
                "SELECT COUNT(*) AS `requestCount` "
                . "FROM `tblAPIRateLog` "
                . "WHERE `apiKeyID` = ? "
                . "AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)",
                'i',
                [$apiKeyId]
            );
        } else {
            // 📌 Anonymous/CSRF request: count by visitor address (an
            //    IPv6 address as its /64 network, #177).
            $minuteStmt = dbQuery(
                "SELECT COUNT(*) AS `requestCount` "
                . "FROM `tblAPIRateLog` "
                . "WHERE `apiKeyID` IS NULL "
                . "AND `requestIP` = ? "
                . "AND `endpoint` " . $endpointMatch . " ? "
                . "AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)",
                'ss',
                [clientAddressCountingKey($ipAddress), CUERCODE_API_REFUSED_KEY_ENDPOINT]
            );
        }

        $minuteResult = $minuteStmt->get_result();
        $minuteRow    = $minuteResult->fetch_assoc();
        $minuteStmt->close();

        if (isset($minuteRow['requestCount'])) {
            $minuteCount = (int) $minuteRow['requestCount'];
        } else {
            $minuteCount = 0;
        }
        $result['remainingMin'] = max(0, $perMin - $minuteCount);

        // ❌ Per-minute limit exceeded
        if ($minuteCount >= $perMin) {
            $result['allowed']    = false;
            $result['retryAfter'] = 60; // Retry after 60 seconds
            return $result;
        }
    } catch (\Throwable $e) {
        // ⚠️ Rate limit check failed - allow the request
        // Failing open is acceptable here; the alternative (failing closed)
        // would deny service due to a database issue.
        if (function_exists('logError')) {
            logError('warning', 'Rate limit minute check failed', $e->getMessage());
        }
        return $result;
    }

    // ==================================================================
    // 📌 Count requests in the per-day window
    // We count requests from the last 24 hours.
    // ==================================================================
    try {
        if ($apiKeyId !== null) {
            $dayStmt = dbQuery(
                "SELECT COUNT(*) AS `requestCount` "
                . "FROM `tblAPIRateLog` "
                . "WHERE `apiKeyID` = ? "
                . "AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
                'i',
                [$apiKeyId]
            );
        } else {
            $dayStmt = dbQuery(
                "SELECT COUNT(*) AS `requestCount` "
                . "FROM `tblAPIRateLog` "
                . "WHERE `apiKeyID` IS NULL "
                . "AND `requestIP` = ? "
                . "AND `endpoint` " . $endpointMatch . " ? "
                . "AND `requestedAt` >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
                'ss',
                [clientAddressCountingKey($ipAddress), CUERCODE_API_REFUSED_KEY_ENDPOINT]
            );
        }

        $dayResult = $dayStmt->get_result();
        $dayRow    = $dayResult->fetch_assoc();
        $dayStmt->close();

        if (isset($dayRow['requestCount'])) {
            $dayCount = (int) $dayRow['requestCount'];
        } else {
            $dayCount = 0;
        }
        $result['remainingDay'] = max(0, $perDay - $dayCount);

        // ❌ Per-day limit exceeded
        if ($dayCount >= $perDay) {
            $result['allowed']    = false;
            $result['retryAfter'] = 3600; // Retry after 1 hour (approximate)
            return $result;
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Rate limit day check failed', $e->getMessage());
        }
        return $result;
    }

    return $result;
}

// ==============================================================================
// 🚦 apiEnforceRateLimit() - count one API request against its limit
// ==============================================================================

/**
 * 🚦 Check the limit for one API request, send the X-RateLimit-* headers, and
 *    write the request to the rate log. Answers 429 and stops when the limit
 *    is used up.
 *
 * The router calls this for every route with a limit, and for a refused API
 * key (#230) with the name CUERCODE_API_REFUSED_KEY_ENDPOINT, which has its
 * own count: a mistyped or expired key is told it is wrong (401) even when
 * the address has used up its ordinary allowance, and a program that keeps
 * retrying a dead key uses up nobody else's.
 *
 * This limits how many refusals an address is answered and logged; it does
 * not stop a key being checked, so a working key is never held back.
 *
 * @param int|null $apiKeyId The working key's id; null counts by address
 * @param array    $limits   ['perMin' => int, 'perDay' => int]
 * @param string   $endpoint The first part of the route, for the log
 * @return void
 */
function apiEnforceRateLimit(?int $apiKeyId, array $limits, string $endpoint): void
{
    $clientIP  = getClientIP();
    $rateCheck = checkRateLimit($apiKeyId, $clientIP, $limits, $endpoint === CUERCODE_API_REFUSED_KEY_ENDPOINT);

    // 🔐 F-011: when the limited window frees up (Unix seconds). retryAfter is
    //    0 when nothing is blocking; the next minute is then a sensible hint.
    if (isset($rateCheck['retryAfter']) && (int) $rateCheck['retryAfter'] > 0) {
        $rateLimitReset = time() + (int) $rateCheck['retryAfter'];
    } else {
        $rateLimitReset = time() + 60;
    }

    if (!headers_sent()) {
        if (!$rateCheck['allowed']) {
            // @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Retry-After
            header('Retry-After: ' . (int) $rateCheck['retryAfter']);
        }
        header('X-RateLimit-Limit: ' . (int) $rateCheck['limitPerMin']);
        header('X-RateLimit-Remaining: ' . (int) $rateCheck['remainingMin']);
        header('X-RateLimit-Reset: ' . $rateLimitReset);
    }

    if (!$rateCheck['allowed']) {
        errorResponse(
            'Rate limit exceeded. Please wait before making another request.',
            429,
            'RATE_LIMIT_EXCEEDED'
        );
    }

    recordAPIRequest($apiKeyId, $clientIP, $endpoint);
}

// ==============================================================================
// 📝 recordAPIRequest() - Record an API request in the rate log
// ==============================================================================

/**
 * 📝 Record an API request in the tblAPIRateLog table
 *
 * Inserts a row into the rate log for tracking purposes. This should be
 * called after successful authentication and rate limit checks, before
 * processing the actual request.
 *
 * 🌍 #177: the address is written as its COUNTING key
 * (clientAddressCountingKey(): an IPv6 address as its /64 network), because
 * this log exists only for the per-address limits. Records that say where
 * something came from keep the real address.
 *
 * Also triggers periodic cleanup of old rate log entries (approximately
 * once every 100 requests, based on random chance).
 *
 * @param int|null $apiKeyId    The tblAPIKeys.apiKeyID (null for anonymous/CSRF)
 * @param string   $ipAddress   The client IP address
 * @param string   $requestPath The API request path (e.g., 'generate', 'types')
 *
 * @return void
 *
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 * @see https://www.php.net/manual/en/function.random-int.php
 *
 * @example
 *   recordAPIRequest($auth['apiKeyId'], $clientIP, 'generate');
 */
function recordAPIRequest(?int $apiKeyId, string $ipAddress, string $requestPath): void
{
    if (!function_exists('dbQuery')) {
        return;
    }

    try {
        $stmt = dbQuery(
            "INSERT INTO `tblAPIRateLog` ("
            . "`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`"
            . ") VALUES (?, ?, ?, NOW())",
            'iss',
            [
                $apiKeyId,
                clientAddressCountingKey($ipAddress),
                mb_substr($requestPath, 0, 255),
            ]
        );
        $stmt->close();
    } catch (\Throwable $e) {
        // ⚠️ Non-critical: log but don't fail the API request
        if (function_exists('logError')) {
            logError('warning', 'Failed to record API request in rate log', $e->getMessage());
        }
    }

    // ==================================================================
    // 🧹 Periodic cleanup: ~1% chance per request
    // Rather than running a cron job, we piggyback cleanup on normal
    // API traffic. This keeps the rate log table from growing unbounded.
    // @see https://www.php.net/manual/en/function.random-int.php
    // ==================================================================
    try {
        if (random_int(1, 100) === 1) {
            cleanupRateLog();
        }
    } catch (\Throwable $e) {
        // ⚠️ Cleanup failure is non-critical
    }
}

// ==============================================================================
// 🧹 cleanupRateLog() - Delete old rate log entries
// ==============================================================================

/**
 * 🧹 Delete rate log entries older than 24 hours
 *
 * Removes expired entries from tblAPIRateLog to prevent the table from
 * growing unbounded. Since rate limits only check the last 24 hours,
 * older entries serve no purpose.
 *
 * This function is called periodically (via random chance in
 * recordAPIRequest()) rather than on every request to minimise
 * database overhead.
 *
 * @return void
 *
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 * @see https://dev.mysql.com/doc/refman/8.0/en/date-and-time-functions.html#function_date-sub
 *
 * @example
 *   cleanupRateLog(); // Deletes all entries older than 24 hours
 */
function cleanupRateLog(): void
{
    if (!function_exists('dbQuery')) {
        return;
    }

    try {
        $stmt = dbQuery(
            "DELETE FROM `tblAPIRateLog` "
            . "WHERE `requestedAt` < DATE_SUB(NOW(), INTERVAL 24 HOUR)",
            '',
            []
        );
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Rate log cleanup failed', $e->getMessage());
        }
    }
}

// ==============================================================================
// 🌍 getClientIP() - moved to fn_client_ip.php (decision 0014)
// ==============================================================================
// getClientIP() now lives in fn_client_ip.php, which bootstrap.php loads on
// EVERY page and which is required at the top of this file, so the API and
// the ordinary pages (sign-in, forgot password, sign-up, new link) all work
// out the visitor's address the same way. The old version here trusted the
// FIRST X-Forwarded-For entry, which a visitor writes themselves.
// @see fn_client_ip.php - getClientIP(), resolveClientAddress()
