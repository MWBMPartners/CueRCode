<?php
/**
 * ==============================================================================
 * 👤 CueRCode - Own-Account Management API (Epic E3 stage 2b, #52/#12/#14/#23/#24)
 * ==============================================================================
 *
 * Path: _functions/fn_api_account.php
 *
 * The browser account-DASHBOARD's server-side surface: profile (display name +
 * avatar upload), active-session listing/revocation, and self-service password
 * change. Unlike fn_api_accounts.php (register/login/verify/reset - all
 * PRE-authentication or self-contained), every route in THIS file operates on
 * an ALREADY-authenticated caller's OWN account only - there is no code path
 * anywhere below that accepts a client-supplied userID/target account.
 *
 * Endpoints handled:
 *   - PATCH  /api/v1/account/profile          -> handleAccountProfilePatch()
 *   - GET    /api/v1/account/sessions         -> handleAccountSessionsList()
 *   - DELETE /api/v1/account/sessions/{id}    -> handleAccountSessionDelete()
 *   - POST   /api/v1/account/change-password  -> handleAccountChangePassword()
 *   - GET    /api/v1/account/export           -> handleAccountDataExport()   (#37/#52, GDPR/CCPA export)
 *   - POST   /api/v1/account/erase            -> handleAccountErase()       (#37/#52, GDPR/CCPA erasure)
 *
 * GDPR/CCPA DATA-SUBJECT RIGHTS (#37, epic #52 - see DEV_NOTES.md/SECURITY.md
 * for the full write-up and privacy.php Section 11 for the public-facing
 * rights disclosure):
 *   - **collectAccountExportData()/handleAccountDataExport()**: a complete,
 *     machine-readable JSON export of ONLY the caller's own data - profile,
 *     saved QR codes (metadata + payload, never the rendered image blob),
 *     sessions (masked identifier + ip/ua/times, never a replayable raw
 *     session token), subscriptions + payment ledger (own rows only), linked
 *     SSO providers (provider name + masked subject + linkedAt, never
 *     tokensEncrypted), and API keys (prefix/name/scopes only, reusing
 *     listApiKeysForUser() - never the secret or its hash). Session-only
 *     (accountManagementAllowedFor()) and unconditionally scoped to the
 *     caller's own resolved userID - there is no field anywhere in this
 *     request that can target another account.
 *   - **eraseUserAccount()/handleAccountErase()**: erases the caller's OWN
 *     account by ANONYMIZATION, never a hard DELETE of the tblUsers row -
 *     see eraseUserAccount()'s own docblock for the exact anonymize-vs-
 *     retain scope. Requires the caller's CURRENT password (verified
 *     timing-safely via verifyPassword() - wrong password -> 401
 *     INVALID_PASSWORD) and an explicit `confirm: true` in the request body
 *     (missing/false -> 400 CONFIRMATION_REQUIRED) on top of the same
 *     session-only guard. A single MySQL transaction wraps every mutating
 *     statement so the anonymization is atomic - either all of it lands, or
 *     none of it does.
 *
 * Split, like fn_auth.php / fn_api_accounts.php, into:
 *   1. "Engine" functions (updateUserDisplayName(), storeUserAvatarFile(),
 *      deleteUserAvatarFiles(), changeUserPassword(), listUserSessions(),
 *      revokeUserSession()) - framework-agnostic, no jsonResponse()/
 *      errorResponse() calls, plain scalar args, plain result arrays. Reused
 *      by BOTH the JSON API handlers below AND public_html/account/index.php's
 *      own no-JS <form> POST fallback handling, so the two intake paths
 *      (AJAX-JSON and a real browser form submit) share one code path per
 *      concern rather than diverging.
 *   2. HTTP handler functions (handleAccountProfilePatch(), etc.) - read the
 *      router's parsed JSON body / route params, validate shape, call the
 *      engine functions, and emit errorResponse()/successResponse().
 *
 * OWN-SCOPED SECURITY POSTURE (the whole point of this stage - see SECURITY.md):
 *   - **Session-only management (F-026, #52/#54)**: all four HTTP handlers
 *     below (handleAccountProfilePatch(), handleAccountSessionsList(),
 *     handleAccountSessionDelete(), handleAccountChangePassword()) require
 *     an INTERACTIVE (CSRF/session) caller - accountManagementAllowedFor()
 *     is the FIRST statement in every one of them, refusing an
 *     X-API-Key-authenticated request (however broadly scoped) with 403
 *     ACCOUNT_MANAGEMENT_FORBIDDEN. API keys exist for programmatic QR
 *     operations only; account control (profile/sessions/password) is
 *     reserved for the user's own interactive session/token, mirroring
 *     fn_api_keys.php's identical apiKeyManagementAllowedFor() guard - see
 *     accountManagementAllowedFor()'s own docblock for the full rationale.
 *   - Every function/handler resolves the caller's userID from the
 *     SERVER-SIDE session/API-key identity ONLY (resolveUserIdFromAuth(),
 *     fn_features.php) - there is no "user_id"/"target_user" field anywhere
 *     in these request bodies that has any effect.
 *   - Session revocation (revokeUserSession()) re-checks `userID = ?` in the
 *     SAME UPDATE statement that performs the revoke (not a separate
 *     SELECT-then-trust-it check) - a session ID that exists but belongs to
 *     a DIFFERENT user affects zero rows and is reported as 404, never 403
 *     (a 403 would confirm the session ID exists and belongs to someone else -
 *     the same non-disclosure convention fn_api_qrcodes.php established).
 *   - changeUserPassword() re-verifies the CALLER'S current password
 *     server-side before accepting a new one (never trusts "I'm already
 *     logged in" alone for this specific, high-value action) and revokes
 *     every OTHER session for the account on success (a stolen session
 *     cookie must not survive the legitimate owner changing their password).
 *   - Avatar upload never accepts a caller-supplied file PATH - only base64
 *     IMAGE BYTES (validated content, not a path) or (no-JS path) a genuine
 *     $_FILES upload validated by validateImageUpload(); the on-disk
 *     filename is always userID-derived, never caller-supplied.
 *   - SVG is explicitly REJECTED for avatars (unlike the existing QR logo
 *     upload pipeAvatarline, which does accept SVG) - see
 *     decodeAndValidateAvatarBase64()'s docblock for the specific rationale
 *     (an uploaded SVG avatar would later be served back through
 *     public_html/account/avatar/index.php with Content-Type: image/svg+xml;
 *     if a user ever navigates DIRECTLY to that URL rather than viewing it
 *     inside an <img> tag, the browser renders the SVG as a full document and
 *     WOULD execute any embedded <script>/event-handler payload in the site's
 *     own origin - a self-stored-XSS foothold this stage closes by simply
 *     not allowing that file type here, regardless of the general logo
 *     pipeline's more permissive stance for a very different rendering path).
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (Epic E3 stage 2b, #52/#12/#14/#23/#24)
 * @see         fn_auth.php          - currentUser(), CUERCODE_SESSION_TOKEN_KEY, resolveAvatarUrl()
 * @see         fn_features.php      - resolveUserIdFromAuth()
 * @see         fn_password.php      - verifyPassword(), hashPassword(), validatePasswordPolicy()
 * @see         fn_qr_logo.php       - saveBase64LogoToTemp() (reused for avatar decode/validation)
 * @see         fn_validation.php    - validateImageUpload() (the no-JS $_FILES upload path)
 * @see         public_html/account/avatar/index.php - the session-gated avatar streaming endpoint
 * @see         SECURITY.md          - the IDOR/own-scope audit recorded for this stage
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

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var int Maximum display name length (matches tblUsers.displayName VARCHAR(100)). */
if (!defined('CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN')) {
    define('CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN', 100);
}

/** @var string 64-lowercase-hex session identifier shape (matches tblUserSessions.sessionID CHAR(64)). */
if (!defined('CUERCODE_ACCOUNT_SESSION_ID_REGEX')) {
    define('CUERCODE_ACCOUNT_SESSION_ID_REGEX', '/^[0-9a-f]{64}$/');
}

/** @var int Minimum new-password length fallback (matches fn_password.php's own default). */
if (!defined('CUERCODE_ACCOUNT_PASSWORD_MIN_LENGTH_FALLBACK')) {
    define('CUERCODE_ACCOUNT_PASSWORD_MIN_LENGTH_FALLBACK', 8);
}

/**
 * @var string Domain used for the non-reversible placeholder email address an
 * erased account's tblUsers.email is replaced with (#37/#52 - see
 * buildErasedAccountEmail()). '.invalid' is the IANA-reserved TLD for exactly
 * this purpose (RFC 2606) - it can never resolve or be re-registered, so a
 * placeholder address built from it can never accidentally collide with, or
 * later be reassigned to, a genuine mailbox.
 * @see https://www.rfc-editor.org/rfc/rfc2606
 */
if (!defined('CUERCODE_ACCOUNT_ERASED_EMAIL_DOMAIN')) {
    define('CUERCODE_ACCOUNT_ERASED_EMAIL_DOMAIN', 'deleted.invalid');
}

// ==============================================================================
// 🔒 accountManagementAllowedFor() - session-only management guard (F-026)
// ==============================================================================

/**
 * 🔒 Is this authentication context allowed to manage the account?
 *
 * **F-026 fix (#52/#54)**: account management - editing the profile
 * (display name/avatar), listing/revoking sessions, and changing the
 * password - is reserved for an INTERACTIVE (CSRF/session) caller ONLY.
 * Before this fix, every route in this file was wired `auth => true,
 * requiredScope => null` in the router with no additional guard inside the
 * handler, so ANY authenticated API key - even one scoped ONLY for
 * `generate`/`preview` QR operations - could edit the profile, enumerate
 * every active session (including their masked identifiers), revoke a
 * session out from under the legitimate owner, or drive the change-password
 * flow. That violates least privilege and was inconsistent with this exact
 * file's sibling, fn_api_keys.php, whose apiKeyManagementAllowedFor() has
 * required an interactive session since Epic E7 stage 1.
 *
 * Mirrors fn_api_keys.php's apiKeyManagementAllowedFor() EXACTLY - both now
 * delegate to the ONE shared primitive, isInteractiveSessionAuth()
 * (fn_api_auth.php), so the two guards can never silently drift apart.
 * An X-API-Key-authenticated caller - even one holding EVERY scope the
 * allowlist defines - is refused (403 ACCOUNT_MANAGEMENT_FORBIDDEN):
 * API keys exist for programmatic QR operations, NEVER for account
 * control. A native app (or any other programmatic client) manages the
 * account via the user's own interactive session/token, never via a
 * scoped API key.
 *
 * @param array $auth The router's authentication context (fn_api_auth.php).
 *
 * @return bool True only when $auth['method'] === 'csrf'.
 *
 * @see fn_api_auth.php - isInteractiveSessionAuth() (the shared primitive)
 * @see fn_api_keys.php - apiKeyManagementAllowedFor() (the identical pattern this mirrors)
 * @see SECURITY.md     - F-026
 */
function accountManagementAllowedFor(array $auth): bool
{
    // 📌 fn_api_auth.php is always loaded before this file by the router
    // (public_html/api/v1/index.php's $apiFunctionFiles order) - defensive
    // function_exists() fallback keeps this file independently includable
    // (e.g. by tests/test_account_ui.php, which never loads fn_api_auth.php).
    if (function_exists('isInteractiveSessionAuth')) {
        return isInteractiveSessionAuth($auth);
    }

    return isset($auth['method']) && $auth['method'] === 'csrf';
}

// ==============================================================================
// 🎭 maskTokenForDisplay() - Pure display-masking helper (no I/O)
// ==============================================================================

/**
 * 🎭 Mask all but the trailing N characters of a token/identifier for display.
 *
 * Mirrors the existing convention in _includes/footer.php's debug panel
 * (F-019: never render a full session identifier verbatim in the UI) - reused
 * here for the account "active sessions" list so a shoulder-surfing screenshot
 * cannot capture a full, copy-pasteable session identifier.
 *
 * @param string $token         The raw token/identifier to mask.
 * @param int    $visibleSuffix How many trailing characters remain visible (default 8).
 *
 * @return string The masked string (e.g. '••••••••••••••••••••••••••••••••••••••••••••••••••••••a1b2c3d4').
 */
function maskTokenForDisplay(string $token, int $visibleSuffix = 8): string
{
    $length = strlen($token);

    if ($visibleSuffix < 0) {
        $visibleSuffix = 0;
    }

    if ($length <= $visibleSuffix) {
        return $token;
    }

    // 📌 PHP quirk guard: substr($token, -0) is NOT an empty string - a
    // negative-zero offset is treated as offset 0, which returns the WHOLE
    // remaining string, not nothing. Handled explicitly here so a clamped
    // $visibleSuffix of 0 (e.g. from a caller-supplied negative value) fully
    // masks the token instead of silently appending it back in full.
    if ($visibleSuffix === 0) {
        return str_repeat('•', $length);
    }

    return str_repeat('•', $length - $visibleSuffix) . substr($token, -$visibleSuffix);
}

// ==============================================================================
// 🖼️ Avatar storage helpers (no DB access - pure file I/O)
// ==============================================================================

/**
 * 🗑️ Delete any existing avatar file(s) for a user, regardless of extension.
 *
 * A user's avatar filename is always `{userID}.{ext}` - since the extension
 * can change between uploads (e.g. a PNG replaced by a JPEG), this removes
 * every `{userID}.*` match under `_uploads/avatars/` before a new file is
 * written, so no orphaned old-format file lingers on disk.
 *
 * @param int $userID The tblUsers.userID whose avatar file(s) to remove.
 *
 * @return void
 *
 * @see https://www.php.net/manual/en/function.glob.php
 */
function deleteUserAvatarFiles(int $userID): void
{
    // 🖼️ #210 (decision 0080): the shared uploads folder's avatars/.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $avatarsDir = uploadsFolder('avatars');

    if (!is_dir($avatarsDir)) {
        return;
    }

    // 📌 glob() a specific numeric-prefixed pattern only - never a caller-
    // influenced fragment, so this can never be tricked into matching outside
    // this one user's own file(s).
    $matches = glob($avatarsDir . $userID . '.*');

    if ($matches === false) {
        return;
    }

    foreach ($matches as $existingFile) {
        if (is_file($existingFile)) {
            if (!@unlink($existingFile) && function_exists('logError')) {
                logError('warning', 'A stored account picture could not be removed', 'userID: ' . $userID);
            }
        }
    }
}

/**
 * 💾 Move a validated, decoded avatar image into permanent per-user storage.
 *
 * The destination filename is ALWAYS `{userID}.{extension}` under
 * `_uploads/avatars/` - deterministic and never derived from caller input
 * (the extension is resolved server-side from the validated MIME sub-type,
 * never from a client-supplied filename).
 *
 * @param int    $userID         The owning tblUsers.userID.
 * @param string $sourceFilePath An existing, readable source file (a temp file
 *                                 already produced by saveBase64LogoToTemp() or
 *                                 a validated $_FILES['avatar']['tmp_name']).
 * @param string $extension      The destination file extension (e.g. 'png', 'jpg').
 *
 * @return string|null The relative avatarPath to store in tblUsers.avatarPath
 *                      (e.g. 'avatars/42.png'), or null on failure.
 */
function storeUserAvatarFile(int $userID, string $sourceFilePath, string $extension): ?string
{
    if (!is_file($sourceFilePath)) {
        return null;
    }

    // 🔒 The picture of an account that is not active is not replaced.
    if (!accountIsActiveNow($userID)) {
        return null;
    }

    // 🖼️ #210 (decision 0080): the shared uploads folder's avatars/; the
    //    stored path ('avatars/42.png') is relative to the uploads folder.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $avatarsDir = uploadsFolder('avatars');

    if (!is_dir($avatarsDir)) {
        $created = @mkdir($avatarsDir, 0755, true);
        if ($created === false) {
            if (function_exists('logError')) {
                logError('error', 'Failed to create avatars upload directory', 'Path: ' . $avatarsDir);
            }
            return null;
        }
    }

    // 🧹 Remove any prior avatar (possibly a different extension) BEFORE
    // writing the new one, so no stale file of the old format lingers.
    deleteUserAvatarFiles($userID);

    // 📌 Sanitise the extension to a small allowlist regardless of caller
    // input - defence in depth even though callers today only pass a
    // pre-validated value.
    $extension = strtolower(trim($extension));
    $allowedExtensions = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    if (!in_array($extension, $allowedExtensions, true)) {
        $extension = 'png';
    }

    $relativePath   = 'avatars' . '/' . $userID . '.' . $extension;
    $destinationAbs = $avatarsDir . $userID . '.' . $extension;

    // 📌 copy() rather than rename() - the source may be on a temp filesystem
    // mounted separately from _uploads/ on some hosts (rename() across
    // filesystems fails); copy() always works, and we clean up the source
    // ourselves afterward.
    $copied = @copy($sourceFilePath, $destinationAbs);

    if ($copied === false) {
        if (function_exists('logError')) {
            logError('error', 'Failed to store avatar file', 'Destination: ' . $destinationAbs);
        }
        return null;
    }

    @chmod($destinationAbs, 0644);
    @unlink($sourceFilePath);

    return $relativePath;
}

/**
 * 🔎 Decode + validate a base64 avatar data URI, rejecting SVG explicitly.
 *
 * Reuses saveBase64LogoToTemp() (fn_qr_logo.php) for the actual decode/size/
 * pixel-dimension validation (the "reuse the validated image path" instruction
 * from the E3 stage 2b scope) - this wrapper's ONLY additional job is to
 * reject `image/svg+xml` BEFORE that reused function ever runs, for the
 * self-stored-XSS reason documented in this file's header docblock.
 *
 * @param string $dataUri The raw 'data:image/...;base64,...' string from the request body.
 *
 * @return array{valid: bool, tempPath: string|null, extension: string|null, error: string|null}
 *
 * @see fn_qr_logo.php - saveBase64LogoToTemp()
 */
function decodeAndValidateAvatarBase64(string $dataUri): array
{
    $result = [
        'valid'     => false,
        'tempPath'  => null,
        'extension' => null,
        'error'     => null,
    ];

    if (preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,/i', $dataUri, $matches) !== 1) {
        $result['error'] = 'Field "avatar_base64" is not a valid image data URI.';
        return $result;
    }

    $imageType = strtolower($matches[1]);

    // 🔐 Avatars explicitly EXCLUDE svg+xml - see this file's header docblock
    // for the self-stored-XSS rationale (the logo pipeline's SVG support does
    // not carry the same risk, since a logo is composited into a raster/SVG
    // QR canvas server-side, never served back as a directly-navigable
    // Content-Type: image/svg+xml document the way an avatar is).
    if ($imageType === 'svg+xml' || $imageType === 'svg') {
        $result['error'] = 'SVG images are not supported for avatars. Please upload a PNG, JPEG, GIF, or WebP image.';
        return $result;
    }

    if (!function_exists('saveBase64LogoToTemp')) {
        if (function_exists('loadQRGenerationFunctions')) {
            loadQRGenerationFunctions();
        }
    }

    if (!function_exists('saveBase64LogoToTemp')) {
        $result['error'] = 'The image upload service is temporarily unavailable. Please try again later.';
        return $result;
    }

    // 📏 Decision 0068 limits LOGOS only: a profile picture keeps the older
    //    4096-pixel limit.
    $tempPath = saveBase64LogoToTemp($dataUri, max(CUERCODE_LOGO_MAX_WIDTH, CUERCODE_LOGO_MAX_HEIGHT));

    if ($tempPath === null) {
        $result['error'] = 'The uploaded image is invalid, too large, or exceeds the maximum pixel dimensions.';
        return $result;
    }

    $extensionMap = [
        'png'  => 'png',
        'jpeg' => 'jpg',
        'jpg'  => 'jpg',
        'gif'  => 'gif',
        'webp' => 'webp',
    ];

    if (isset($extensionMap[$imageType])) {
        $extension = $extensionMap[$imageType];
    } else {
        $extension = 'png';
    }

    $result['valid']     = true;
    $result['tempPath']  = $tempPath;
    $result['extension'] = $extension;

    return $result;
}

/**
 * 🔎 Validate a genuine $_FILES['avatar'] upload (the no-JS <form> path).
 *
 * Reuses validateImageUpload() (fn_validation.php - the same validator the
 * QR logo $_FILES intake path uses) for the actual upload-shape/size/MIME/
 * pixel-dimension checks, then applies the SAME avatar-specific SVG
 * rejection as decodeAndValidateAvatarBase64() (see that function's
 * docblock for the self-stored-XSS rationale) before accepting the file.
 *
 * @param array $file The raw $_FILES['avatar'] array.
 *
 * @return array{valid: bool, tmpPath: string|null, extension: string|null, error: string|null}
 *
 * @see fn_validation.php - validateImageUpload()
 */
function validateAvatarFileUpload(array $file): array
{
    $result = [
        'valid'     => false,
        'tmpPath'   => null,
        'extension' => null,
        'error'     => null,
    ];

    if (!function_exists('validateImageUpload')) {
        $result['error'] = 'The image upload service is temporarily unavailable. Please try again later.';
        return $result;
    }

    // 📏 A dedicated, smaller cap than the generic 5 MB default - an avatar
    // has no legitimate reason to be that large.
    $uploadValidation = validateImageUpload($file, 2 * 1024 * 1024);

    if (!$uploadValidation['valid']) {
        $result['error'] = (string) $uploadValidation['error'];
        return $result;
    }

    // 🔐 Re-detect the MIME type ourselves (validateImageUpload() already did
    // this internally but does not return it) so avatars can explicitly
    // reject svg+xml regardless of the general upload validator's more
    // permissive allowlist.
    $detectedMime = '';
    if (function_exists('mime_content_type')) {
        $detectedMime = (string) mime_content_type($file['tmp_name']);
    } elseif (class_exists('finfo')) {
        $finfo        = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->file($file['tmp_name']);
    }
    $detectedMime = strtolower(trim($detectedMime));

    if ($detectedMime === 'image/svg+xml') {
        $result['error'] = 'SVG images are not supported for avatars. Please upload a PNG, JPEG, GIF, or WebP image.';
        return $result;
    }

    $mimeExtensionMap = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    if (isset($mimeExtensionMap[$detectedMime])) {
        $extension = $mimeExtensionMap[$detectedMime];
    } else {
        $result['error'] = 'File type not allowed for avatars. Accepted types: PNG, JPEG, GIF, WebP.';
        return $result;
    }

    $result['valid']     = true;
    $result['tmpPath']   = $file['tmp_name'];
    $result['extension'] = $extension;

    return $result;
}

// ==============================================================================
// 🧩 Engine functions - framework-agnostic, DB-touching, no HTTP shaping
// ==============================================================================

/**
 * 🔎 Is this account active? A locking read, so it waits for an erasure that
 * is under way and answers with what that erasure committed. False when it
 * cannot be read.
 *
 * @param int $userID The tblUsers.userID.
 *
 * @return bool
 */
function accountIsActiveNow(int $userID): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            "SELECT `userID` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LOCK IN SHARE MODE",
            'i',
            [$userID]
        );
        $active = ($stmt->get_result()->fetch_assoc() !== null);
        $stmt->close();
        return $active;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Account status lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * 📝 Update a user's display name. Only an ACTIVE account is changed.
 *
 * @param int    $userID      The caller's own tblUsers.userID.
 * @param string $displayName The new display name (already trimmed/length-checked by the caller).
 *
 * @return bool True on success; false on a database error or when the account is not active.
 */
function updateUserDisplayName(int $userID, string $displayName): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblUsers` SET `displayName` = ? WHERE `userID` = ? AND `status` = 'active'",
            'si',
            [$displayName, $userID]
        );
        $changed = $stmt->affected_rows;
        $stmt->close();
        // 📌 No row changed also happens when the name is the same as before.
        return $changed > 0 || accountIsActiveNow($userID);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Display name update failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * 🗓️ Save how long a member's unsaved codes are kept, already checked with
 *    codeKeepCheckAccountChoice() (#232). Only an ACTIVE account is changed.
 *
 * @param int      $userID   The caller's own tblUsers.userID.
 * @param int|null $keepDays Days, -1 = until deleted, null = as the site does.
 *
 * @return bool True on success; false on a database error or when the account is not active.
 */
function updateUserCodeKeepDays(int $userID, ?int $keepDays): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    try {
        return codeKeepSetAccountChoice($userID, $keepDays);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Code keeping time update failed', 'userID: ' . $userID . ' | ' . get_class($e));
        }
        return false;
    }
}

/**
 * 🖼️ Persist a resolved avatarPath (or clear it) for a user.
 *
 * @param int         $userID     The caller's own tblUsers.userID.
 * @param string|null $avatarPath The relative avatarPath to store, or null to clear it.
 *
 * @return bool True on success; false on a database error or when the account is not active.
 */
function setUserAvatarPath(int $userID, ?string $avatarPath): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            "UPDATE `tblUsers` SET `avatarPath` = ? WHERE `userID` = ? AND `status` = 'active'",
            'si',
            [$avatarPath, $userID]
        );
        $changed = $stmt->affected_rows;
        $stmt->close();
        // 📌 No row changed also happens when the path is the same as before.
        if ($changed > 0 || accountIsActiveNow($userID)) {
            return true;
        }

        // 🗑️ Erased while the picture was being stored: the file just written
        //    must not stay.
        $goneStmt = dbQuery("SELECT `userID` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'deleted'", 'i', [$userID]);
        $isErased = ($goneStmt->get_result()->fetch_assoc() !== null);
        $goneStmt->close();
        if ($isErased) {
            deleteUserAvatarFiles($userID);
        }
        return false;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Avatar path update failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * 📋 List a user's own currently-active sessions.
 *
 * Unconditionally scoped to `WHERE userID = ?` - there is no parameter that
 * widens this to another user's sessions. Only non-revoked, non-expired
 * sessions are returned (a revoked/expired session is not "active").
 *
 * @param int         $userID           The caller's own tblUsers.userID.
 * @param string|null $currentSessionId The CURRENT request's own session token
 *                                       (from $_SESSION[CUERCODE_SESSION_TOKEN_KEY]),
 *                                       used only to flag which row is "this device".
 *
 * @return array List of session rows: id, masked_id, ip, user_agent, created_at,
 *               last_seen_at, is_current. Empty array on DB error (fail-closed -
 *               never fabricates a session).
 */
function listUserSessions(int $userID, ?string $currentSessionId): array
{
    if (!function_exists('dbQuery')) {
        return [];
    }

    try {
        $stmt = dbQuery(
            'SELECT `sessionID`, `ipAddress`, `userAgent`, `createdAt`, `lastSeenAt` '
            . 'FROM `tblUserSessions` '
            . 'WHERE `userID` = ? AND `revokedAt` IS NULL AND `expiresAt` > NOW() '
            . 'ORDER BY `lastSeenAt` DESC',
            'i',
            [$userID]
        );
        $result = $stmt->get_result();
        $rows   = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'List user sessions failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return [];
    }

    $sessions = [];

    foreach ($rows as $row) {
        $sessionId = (string) $row['sessionID'];

        $sessions[] = [
            'id'           => $sessionId,
            'masked_id'    => maskTokenForDisplay($sessionId),
            'ip'           => $row['ipAddress'],
            'user_agent'   => $row['userAgent'],
            'created_at'   => (string) $row['createdAt'],
            'last_seen_at' => (string) $row['lastSeenAt'],
            'is_current'   => ($currentSessionId !== null && hash_equals($sessionId, $currentSessionId)),
        ];
    }

    return $sessions;
}

/**
 * 🚫 Revoke ONE of the caller's own sessions.
 *
 * The UPDATE's WHERE clause checks `userID = ?` in the SAME statement that
 * performs the revoke - a sessionID that exists but belongs to a DIFFERENT
 * user (or does not exist at all, or is already revoked) affects zero rows,
 * which the caller reports as 404 (never 403 - see this file's header
 * docblock for the non-disclosure rationale).
 *
 * @param int    $userID    The caller's own tblUsers.userID.
 * @param string $sessionId The tblUserSessions.sessionID to revoke (already
 *                            format-validated by the caller).
 *
 * @return bool True if a row was actually revoked, false if not found/not
 *              owned/already revoked, or on a database error.
 */
function revokeUserSession(int $userID, string $sessionId): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    try {
        $stmt = dbQuery(
            'UPDATE `tblUserSessions` SET `revokedAt` = NOW() '
            . 'WHERE `sessionID` = ? AND `userID` = ? AND `revokedAt` IS NULL',
            'si',
            [$sessionId, $userID]
        );
        $revoked = ($stmt->affected_rows === 1);
        $stmt->close();
        return $revoked;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Session revoke failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * 🚪 "Sign out everywhere": end EVERY sign-in for the caller's own account,
 *    including this one and any sign-in still being checked somewhere else.
 *
 * Final review I-1 (2026-11-25): the account page used to list the sessions
 * and end them one by one. A sign-in that had already checked the password
 * but not yet written its session row was not on that list, so it survived.
 * Now ONE transaction locks the account row (the same lock order as
 * everywhere else), moves the "sessions valid from" mark
 * (authMoveSessionsValidFrom()) - which also stops that late session - and
 * ends every session row. Nothing else changes (no password, API key or
 * linked sign-in), as for a voluntary password change (decision 0016).
 *
 * @param int $userID The caller's own tblUsers.userID.
 * @return bool True when it was done; false on a database error (nothing changed).
 */
function accountSignOutEverywhere(int $userID): bool
{
    if (!function_exists('dbQuery') || !function_exists('getDB') || !function_exists('authMoveSessionsValidFrom')) {
        return false;
    }

    $db      = getDB();
    $started = false;

    try {
        $db->begin_transaction();
        $started = true;

        // 🔐 The account row first.
        $lockStmt = dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE', 'i', [$userID]);
        $lockRow  = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!is_array($lockRow)) {
            throw new \RuntimeException('account not found');
        }

        // 🕐 Every session (and every sign-in under way) stops counting.
        authMoveSessionsValidFrom($userID);

        // 🎫 And every session row is marked ended (the sessions list).
        $revokeStmt = dbQuery(
            'UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `userID` = ? AND `revokedAt` IS NULL',
            'i',
            [$userID]
        );
        $revokeStmt->close();

        $db->commit();
    } catch (\Throwable $e) {
        if ($started) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackError) {
                // The original problem is the one logged below.
            }
        }
        if (function_exists('logError')) {
            logError('error', 'Sign out everywhere failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return false;
    }

    return true;
}

/**
 * 🔑 Change the caller's own password after verifying their CURRENT password.
 *
 * On success every OTHER sign-in for the account ends - including a sign-in
 * that is still being checked somewhere else - and the CURRENT session (if its
 * ID is supplied) stays signed in, so the person is not thrown out of the
 * device they just used. API keys and linked Google/Microsoft sign-ins are
 * deliberately left alone (decision 0016,
 * docs/decisions/0016-voluntary-password-change-signs-out-everywhere-only.md;
 * a "Forgot password" reset does the fuller clean-up of decision 0013).
 *
 * 🔒 Final review I-1 (2026-11-25): the old version read the password, checked
 *    it, and later wrote the new one with no condition on the stored value. A
 *    change already under way (say by someone holding an old session and the
 *    old password) could then overwrite a password reset that finished in
 *    between - the reset's new password was lost and the other person's
 *    password won. Now, in this order:
 *      1. read the stored password (no lock) and check the typed current
 *         password against it - slow on purpose, so done OUTSIDE any lock;
 *      2. check the new password's strength and hash it - also slow, also
 *         outside the lock;
 *      3. ONE transaction, in the same lock order as everywhere else (the
 *         account row, then the session row): lock the account and the kept
 *         session and check the session is still good
 *         (authLockLiveSessionForUser()); read the stored password again
 *         FOR UPDATE and require it to be byte-for-byte the one checked in
 *         step 1 ("optimistic" check: if it changed meanwhile, refuse and
 *         change nothing); write the new password only WHERE the stored value
 *         is still the one checked; move the "sessions valid from" mark
 *         (authMoveSessionsValidFrom()); end every other session; and give
 *         the kept session the new mark so it stays signed in.
 *    The lock is held only for those few quick statements, never through the
 *    slow password work. A reset locks the same account row first, so the two
 *    happen strictly one after the other: if the reset is first, this either
 *    finds the session ended or the password changed, and refuses.
 *
 * @param int         $userID             The caller's own tblUsers.userID.
 * @param string      $currentPassword    The candidate CURRENT plaintext password.
 * @param string      $newPassword        The candidate NEW plaintext password.
 * @param string|null $keepSessionId      The CURRENT session's own token - kept
 *                                          signed in, and required to still be good.
 *                                          Null ends ALL sessions.
 *
 * @return array{success: bool, httpCode: int, errorCode: string|null, message: string, data: array}
 *
 * @see fn_password.php - verifyPassword(), validatePasswordPolicy(), hashPassword()
 * @see fn_auth.php     - authLockLiveSessionForUser(), authMoveSessionsValidFrom()
 */
function changeUserPassword(int $userID, #[\SensitiveParameter] string $currentPassword, #[\SensitiveParameter] string $newPassword, ?string $keepSessionId): array
{
    $unavailableResult = [
        'success'   => false,
        'httpCode'  => 503,
        'errorCode' => 'SERVICE_UNAVAILABLE',
        'message'   => 'Password change is temporarily unavailable. Please try again later.',
        'data'      => [],
    ];

    if (!function_exists('dbQuery') || !function_exists('getDB')) {
        return $unavailableResult;
    }

    // 🧱 The lock and mark helpers live in fn_auth.php (loaded with every
    //    session-backed page and the API). Without them this change cannot be
    //    made safely, so it is refused rather than done the old, unsafe way.
    if (!function_exists('authLockLiveSessionForUser') || !function_exists('authMoveSessionsValidFrom') || !function_exists('authSessionsValidFromReady')) {
        return $unavailableResult;
    }

    // 🔒 Independent review (Codex C3 finding 4, 2026-11-25): before database
    //    upgrade 0003 a change cannot end a sign-in already under way, so it
    //    is refused (plainly) until the upgrade is applied.
    if (!authSessionsValidFromReady()) {
        return authUpgradeNeededResult('change');
    }

    // ------------------------------------------------------------------
    // 🔍 Step 1: read the stored password (no lock) and check the typed one.
    // ------------------------------------------------------------------
    try {
        $stmt = dbQuery(
            'SELECT `passwordHash` FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Change-password lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'LOOKUP_FAILED',
            'message'   => 'Password could not be changed. Please try again later.',
            'data'      => [],
        ];
    }

    if ($row === null) {
        // 📌 The caller's own session resolved to a userID that no longer has
        // a tblUsers row (should not normally happen) - fail closed.
        return [
            'success'   => false,
            'httpCode'  => 404,
            'errorCode' => 'NOT_FOUND',
            'message'   => 'Account not found.',
            'data'      => [],
        ];
    }

    // 📌 An account with no password (Google/Microsoft only) has NULL here;
    //    verifyPassword() never matches an empty stored value.
    $checkedHash = '';
    if ($row['passwordHash'] !== null) {
        $checkedHash = (string) $row['passwordHash'];
    }

    if ($checkedHash === '' || !verifyPassword($currentPassword, $checkedHash)) {
        return [
            'success'   => false,
            'httpCode'  => 401,
            'errorCode' => 'INVALID_CURRENT_PASSWORD',
            'message'   => 'Your current password is incorrect.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 💪 Step 2: the new password's strength, and its hash (slow, unlocked).
    // ------------------------------------------------------------------
    $minLength = CUERCODE_ACCOUNT_PASSWORD_MIN_LENGTH_FALLBACK;
    if (function_exists('getConfig')) {
        $minLength = (int) getConfig('password_min_length', $minLength);
    }

    $policy = validatePasswordPolicy($newPassword, $minLength);

    if (!$policy['valid']) {
        return [
            'success'   => false,
            'httpCode'  => 422,
            'errorCode' => 'WEAK_PASSWORD',
            'message'   => (string) $policy['error'],
            'data'      => [],
        ];
    }

    try {
        $newHash = hashPassword($newPassword);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Password hashing failed during change-password', $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'HASH_FAILED',
            'message'   => 'Password could not be changed. Please try again later.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 🔒 Step 3: ONE short transaction - lock, re-check, write, sign out others.
    // ------------------------------------------------------------------
    $keepSession = ($keepSessionId !== null && $keepSessionId !== '');
    $refusal     = null;
    $db          = getDB();
    $started     = false;

    try {
        $db->begin_transaction();
        $started = true;

        // 🔐 3a. The account row FIRST, then (when one is kept) the session
        //     row - the same order as a reset, so the two never deadlock.
        if ($keepSession) {
            $stillGood = authLockLiveSessionForUser($userID, (string) $keepSessionId);
        } else {
            $lockStmt  = dbQuery('SELECT `status` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE', 'i', [$userID]);
            $lockRow   = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();
            $stillGood = (is_array($lockRow) && (string) $lockRow['status'] === 'active');
        }

        if (!$stillGood) {
            $refusal = 'session_ended';
            throw new \RuntimeException('cuercode_change_password_refused');
        }

        // 🔁 3b. The stored password again, under the lock. It must be
        //     exactly the one checked in step 1.
        $hashStmt = dbQuery('SELECT `passwordHash` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE', 'i', [$userID]);
        $hashRow  = $hashStmt->get_result()->fetch_assoc();
        $hashStmt->close();

        $storedNow = '';
        if (is_array($hashRow) && $hashRow['passwordHash'] !== null) {
            $storedNow = (string) $hashRow['passwordHash'];
        }

        if (!hash_equals($checkedHash, $storedNow)) {
            $refusal = 'changed_meanwhile';
            throw new \RuntimeException('cuercode_change_password_refused');
        }

        // ✍️ 3c. Write the new password ONLY while the stored value is still
        //     the one checked (a fresh hash always differs from the old one,
        //     because each hash has its own random salt, so one row changes).
        $updateStmt = dbQuery(
            'UPDATE `tblUsers` SET `passwordHash` = ? WHERE `userID` = ? AND `passwordHash` = ?',
            'sis',
            [$newHash, $userID, $checkedHash]
        );
        $written = $updateStmt->affected_rows;
        $updateStmt->close();

        if ($written !== 1) {
            $refusal = 'changed_meanwhile';
            throw new \RuntimeException('cuercode_change_password_refused');
        }

        // 🕐 3d. Move the sign-in mark: every other session - and any sign-in
        //     still being checked with the old password - stops working.
        $newMark = authMoveSessionsValidFrom($userID);

        // 🚪 3e. End every other session row (tidy, and the sessions list).
        if ($keepSession) {
            $revokeStmt = dbQuery(
                'UPDATE `tblUserSessions` SET `revokedAt` = NOW() '
                . 'WHERE `userID` = ? AND `revokedAt` IS NULL AND `sessionID` != ?',
                'is',
                [$userID, (string) $keepSessionId]
            );
        } else {
            $revokeStmt = dbQuery(
                'UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `userID` = ? AND `revokedAt` IS NULL',
                'i',
                [$userID]
            );
        }
        $revokeStmt->close();

        // 🎫 3f. The kept session takes the NEW mark, so it stays signed in.
        if ($keepSession && $newMark !== null) {
            $keepStmt = dbQuery(
                'UPDATE `tblUserSessions` SET `sessionsValidFromSeen` = ? WHERE `sessionID` = ? AND `userID` = ? AND `revokedAt` IS NULL',
                'ssi',
                [$newMark, (string) $keepSessionId, $userID]
            );
            $kept = $keepStmt->affected_rows;
            $keepStmt->close();

            if ($kept !== 1) {
                // The session was locked and good a moment ago, so this
                // should never happen; refuse rather than sign the person out
                // of the device they are using.
                throw new \RuntimeException('the kept session could not be given the new sign-in mark');
            }
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($started) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackError) {
                // The original problem is the one reported below.
            }
        }

        if ($refusal === 'session_ended') {
            return [
                'success'   => false,
                'httpCode'  => 401,
                'errorCode' => 'AUTH_REQUIRED',
                'message'   => 'Your sign-in has ended (for example because the password was reset). Please sign in again; your password was not changed.',
                'data'      => [],
            ];
        }

        if ($refusal === 'changed_meanwhile') {
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'PASSWORD_CHANGED_MEANWHILE',
                'message'   => 'Your password was changed somewhere else while this was being saved, so nothing was changed. Please try again with your current password.',
                'data'      => [],
            ];
        }

        if (function_exists('logError')) {
            logError('error', 'Password update failed during change-password', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'UPDATE_FAILED',
            'message'   => 'Password could not be changed. Please try again later.',
            'data'      => [],
        ];
    }

    // 📝 After the commit: the log can never undo or block the change.
    if (function_exists('logActivity')) {
        logActivity('password_changed', 'User changed their own password', 'user', $userID, []);
    }

    return [
        'success'   => true,
        'httpCode'  => 200,
        'errorCode' => null,
        'message'   => 'Your password has been changed. You have been signed out of all other devices.',
        'data'      => [],
    ];
}

// ==============================================================================
// 🌐 HTTP handler functions - JSON API router-facing
// ==============================================================================

// ------------------------------------------------------------------------
// ✏️ handleAccountProfilePatch() - PATCH /api/v1/account/profile
// ------------------------------------------------------------------------

/**
 * ✏️ Handle PATCH /api/v1/account/profile
 *
 * Own-account only: the caller's userID is resolved server-side via
 * resolveUserIdFromAuth() - there is no request field that targets any other
 * account. Accepts any combination of:
 *   - "display_name"  (string)       - new display name.
 *   - "avatar_base64" (string)       - a 'data:image/...;base64,...' data URI.
 *   - "remove_avatar" (bool true)    - clears the custom avatar (falls back to
 *                                       Gravatar/default placeholder).
 *   - "code_keep_days" (int or null) - #232: days a code made from now on and
 *                                       not saved is kept; -1 = until deleted;
 *                                       null = as the site does.
 *
 * @param array $requestBody The parsed JSON request body.
 * @param array $auth        The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountProfilePatch(array $requestBody, array $auth): void
{
    // 🔐 F-026: account management is session-only - refuse an
    // API-key-authenticated caller BEFORE resolving/touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    $displayNameProvided = array_key_exists('display_name', $requestBody);
    $avatarProvided       = isset($requestBody['avatar_base64']) && is_string($requestBody['avatar_base64']) && trim($requestBody['avatar_base64']) !== '';
    $removeAvatar         = isset($requestBody['remove_avatar']) && $requestBody['remove_avatar'] === true;

    $keepDaysProvided     = array_key_exists('code_keep_days', $requestBody);

    if (!$displayNameProvided && !$avatarProvided && !$removeAvatar && !$keepDaysProvided) {
        errorResponse(
            'No updatable fields were supplied. Provide "display_name", "avatar_base64", "remove_avatar" and/or "code_keep_days".',
            400,
            'NO_FIELDS'
        );
        return;
    }

    // ------------------------------------------------------------------
    // 🗓️ #232: how long unsaved codes are kept. Checked before anything is
    //    changed, saved with the rest below.
    // ------------------------------------------------------------------
    $keepDays = null;
    if ($keepDaysProvided) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
        if ($requestBody['code_keep_days'] !== null) {
            $asked = codeKeepReadRequest(['keep_days' => $requestBody['code_keep_days']]);
            if (!$asked['valid']) {
                errorResponse('Field "code_keep_days" must be a whole number of days (1 or more), -1 to keep codes until you delete them, or null to follow the site.', 400, 'INVALID_KEEP_DAYS');
                return;
            }
            $keepDays = $asked['days'];
        }
        $check = codeKeepCheckAccountChoice($currentUserId, $keepDays);
        if ($check['errorCode'] === 'KEEP_DAYS_OUT_OF_RANGE') {
            errorResponse(
                $check['message'],
                400,
                'KEEP_DAYS_OUT_OF_RANGE',
                ['shortest_days' => $check['limits']['shortest'], 'longest_days' => $check['limits']['longest'], 'until_deleted_allowed' => $check['limits']['untilDeleted']]
            );
            return;
        }
        if (!$check['ok']) {
            errorResponse($check['message'], 503, 'SERVICE_UNAVAILABLE');
            return;
        }
    }

    // ------------------------------------------------------------------
    // 📝 Display name
    // ------------------------------------------------------------------
    if ($displayNameProvided) {
        $rawDisplayName = $requestBody['display_name'];

        if ($rawDisplayName !== null && !is_string($rawDisplayName)) {
            errorResponse('Field "display_name" must be a string or null.', 400, 'INVALID_REQUEST');
            return;
        }

        if ($rawDisplayName !== null) {
        $displayName = trim($rawDisplayName);
    } else {
        $displayName = '';
    }

        if (mb_strlen($displayName) > CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN) {
            errorResponse(
                'Field "display_name" is too long. Maximum ' . CUERCODE_ACCOUNT_DISPLAY_NAME_MAX_LEN . ' characters.',
                400,
                'INVALID_REQUEST'
            );
            return;
        }

        if (!updateUserDisplayName($currentUserId, $displayName)) {
            errorResponse('Your display name could not be updated. Please try again.', 500, 'UPDATE_FAILED');
            return;
        }
    }

    // ------------------------------------------------------------------
    // 🖼️ Avatar (upload takes precedence over an explicit remove flag if
    // both are somehow sent together).
    // ------------------------------------------------------------------
    if ($avatarProvided) {
        $decoded = decodeAndValidateAvatarBase64((string) $requestBody['avatar_base64']);

        if (!$decoded['valid']) {
            errorResponse((string) $decoded['error'], 422, 'INVALID_AVATAR');
            return;
        }

        $storedPath = storeUserAvatarFile($currentUserId, (string) $decoded['tempPath'], (string) $decoded['extension']);

        if ($storedPath === null) {
            errorResponse('Your avatar could not be saved. Please try again.', 500, 'AVATAR_SAVE_FAILED');
            return;
        }

        if (!setUserAvatarPath($currentUserId, $storedPath)) {
            errorResponse('Your avatar could not be saved. Please try again.', 500, 'AVATAR_SAVE_FAILED');
            return;
        }
    } elseif ($removeAvatar) {
        // 🔒 The path first: it is refused for an account that is not active,
        //    and then its file is not touched either.
        if (!setUserAvatarPath($currentUserId, null)) {
            errorResponse('Your avatar could not be removed. Please try again.', 500, 'AVATAR_REMOVE_FAILED');
            return;
        }

        deleteUserAvatarFiles($currentUserId);
    }

    // 🗓️ #232: for codes made from now on only.
    if ($keepDaysProvided && !updateUserCodeKeepDays($currentUserId, $keepDays)) {
        errorResponse('How long your codes are kept could not be saved. Please try again.', 500, 'UPDATE_FAILED');
        return;
    }

    if (function_exists('logActivity')) {
        logActivity(
            'profile_updated',
            'User updated their own profile',
            'user',
            $currentUserId,
            [
                'displayNameChanged' => $displayNameProvided,
                'avatarChanged'      => $avatarProvided,
                'avatarRemoved'      => $removeAvatar && !$avatarProvided,
                'codeKeepDaysChanged' => $keepDaysProvided,
            ]
        );
    }

    successResponse([], 'Profile updated successfully.');
}

// ------------------------------------------------------------------------
// 📋 handleAccountSessionsList() - GET /api/v1/account/sessions
// ------------------------------------------------------------------------

/**
 * 📋 Handle GET /api/v1/account/sessions
 *
 * Lists ONLY the caller's own active sessions - see listUserSessions().
 *
 * @param array $auth The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountSessionsList(array $auth): void
{
    // 🔐 F-026: account management is session-only - refuse an
    // API-key-authenticated caller BEFORE resolving/touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (isset($_SESSION[CUERCODE_SESSION_TOKEN_KEY])) {
        $currentSessionId = (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY];
    } else {
        $currentSessionId = null;
    }

    $sessions = listUserSessions($currentUserId, $currentSessionId);

    // 🕰️ Converted here, not in listUserSessions(): the account page reads
    //    that function too, in the database's own shape.
    $apiSessions = [];
    foreach ($sessions as $session) {
        $apiSessions[] = apiDateFields($session, ['created_at', 'last_seen_at']);
    }

    successResponse(['sessions' => $apiSessions], 'Sessions retrieved successfully.');
}

// ------------------------------------------------------------------------
// 🚫 handleAccountSessionDelete() - DELETE /api/v1/account/sessions/{id}
// ------------------------------------------------------------------------

/**
 * 🚫 Handle DELETE /api/v1/account/sessions/{id}
 *
 * Own-account only - see revokeUserSession()'s docblock for the IDOR
 * posture (a session ID that is not the caller's own is reported as 404).
 *
 * @param string $sessionId The tblUserSessions.sessionID route parameter.
 * @param array  $auth      The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountSessionDelete(string $sessionId, array $auth): void
{
    // 🔐 F-026: account management is session-only - refuse an
    // API-key-authenticated caller BEFORE resolving/touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (preg_match(CUERCODE_ACCOUNT_SESSION_ID_REGEX, $sessionId) !== 1) {
        errorResponse('Invalid session identifier format.', 400, 'INVALID_REQUEST');
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    $revoked = revokeUserSession($currentUserId, $sessionId);

    if (!$revoked) {
        // 🔐 Not found, not owned, or already revoked - all reported
        // identically as 404 (never 403 - see this file's header docblock).
        errorResponse('Session not found.', 404, 'NOT_FOUND');
        return;
    }

    if (function_exists('logActivity')) {
        logActivity('session_revoked', 'User revoked one of their own sessions', 'user_session', null, []);
    }

    successResponse([], 'Session revoked successfully.');
}

// ------------------------------------------------------------------------
// 🔑 handleAccountChangePassword() - POST /api/v1/account/change-password
// ------------------------------------------------------------------------

/**
 * 🔑 Handle POST /api/v1/account/change-password
 *
 * Own-account only. Requires "current_password" and "new_password" - see
 * changeUserPassword() for the full behaviour (current-password
 * re-verification, new-password policy check, other-session revocation).
 *
 * @param array $requestBody The parsed JSON request body.
 * @param array $auth        The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountChangePassword(array $requestBody, array $auth): void
{
    // 🔐 F-026: account management is session-only - refuse an
    // API-key-authenticated caller BEFORE resolving/touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!isset($requestBody['current_password']) || !is_string($requestBody['current_password'])
        || !isset($requestBody['new_password']) || !is_string($requestBody['new_password'])
    ) {
        errorResponse('Both "current_password" and "new_password" fields are required.', 400, 'INVALID_REQUEST');
        return;
    }

    $currentPassword = $requestBody['current_password'];
    $newPassword     = $requestBody['new_password'];

    if ($currentPassword === '' || $newPassword === '') {
        errorResponse('Both "current_password" and "new_password" fields are required.', 400, 'INVALID_REQUEST');
        return;
    }

    if (mb_strlen($currentPassword) > CUERCODE_PASSWORD_MAX_LENGTH || mb_strlen($newPassword) > CUERCODE_PASSWORD_MAX_LENGTH) {
        errorResponse('Password field exceeds the maximum allowed length.', 400, 'INVALID_REQUEST');
        return;
    }

    if (isset($_SESSION[CUERCODE_SESSION_TOKEN_KEY])) {
        $currentSessionId = (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY];
    } else {
        $currentSessionId = null;
    }

    $result = changeUserPassword($currentUserId, $currentPassword, $newPassword, $currentSessionId);

    if (!$result['success']) {
        errorResponse($result['message'], $result['httpCode'], (string) $result['errorCode']);
        return;
    }

    successResponse($result['data'], $result['message'], $result['httpCode']);
}

// ==============================================================================
// 📦 GDPR/CCPA data-subject rights (#37, epic #52) - export + erasure
// ==============================================================================

// ------------------------------------------------------------------------
// 📤 collectAccountExportData() - gather the caller's OWN data, own-scoped
// ------------------------------------------------------------------------

/**
 * 📤 Collect a complete, machine-readable snapshot of ONE user's own data.
 *
 * Every query below is unconditionally scoped to `WHERE userID = ?` (or, for
 * saved-code payments, to a subscriptionID that itself was just fetched
 * scoped to that same userID) - there is no parameter here that could ever
 * widen the result to another account. Deliberately excludes anything the
 * account-management own-scope security posture treats as a secret:
 *   - Sessions: only maskTokenForDisplay()'d identifiers (via
 *     listUserSessions()) - never the raw, replayable session token.
 *   - Linked SSO providers: only the provider name + masked subject +
 *     linkedAt (via listLinkedOAuthProvidersForUser()) - NEVER
 *     tblUserOAuth.tokensEncrypted.
 *   - API keys: only prefix/name/scopes/rate-limits/timestamps (via
 *     listApiKeysForUser(), which never SELECTs apiKeyHash in the first
 *     place - see that function's own docblock).
 *   - Saved QR codes: the payload/customisation/metadata are included, but
 *     NOT qrFilePath (an internal server filesystem path) and not the
 *     rendered image bytes themselves - the payload is enough to
 *     regenerate an identical image on request.
 *   - Dynamic QR codes (#188): each as the API shows it to its owner
 *     (dynamicQrMemberExportCodes(), fn_dynamic_qr_member.php): the short
 *     address, destinations, state, total scans, any change waiting for its
 *     safety check and any account-deletion choice - never internal notes,
 *     an administrator's suspension wording, or anything about the people
 *     who scanned or reported a code.
 *
 * @param int $userID The caller's own tblUsers.userID (already resolved
 *                     server-side by the handler - never a client-supplied value).
 *
 * @return array{
 *   exported_at: string,
 *   profile: array|null,
 *   saved_qr_codes: array,
 *   sessions: array,
 *   subscriptions: array,
 *   linked_sso_providers: array,
 *   api_keys: array,
 *   dynamic_qr_codes: array|null,
 *   web_link_codes: array|null,
 *   dynamic_qr_review_flags: array,
 *   uploaded_logos: array|null
 * }
 *   (#197 M2) uploaded_logos holds each uploaded logo once, by the
 *   logo_data_ref a dynamic code's style names it with.
 *
 * @see handleAccountDataExport() - the HTTP handler that calls this
 * @see fn_oauth.php   - listLinkedOAuthProvidersForUser()
 * @see fn_api_keys.php - listApiKeysForUser()
 */
function collectAccountExportData(int $userID): array
{
    return accountExportParts($userID, false);
}

/**
 * 📤 The parts of a member's data download (#197 M2): collectAccountExportData()
 *    with everything, or - with $streamed true - everything except the two
 *    parts that can be large, dynamic_qr_codes and uploaded_logos, which are
 *    then null and written one at a time by accountExportWrite().
 *
 * Scoped to the one member exactly as collectAccountExportData() describes;
 * $streamed only decides WHEN the dynamic codes are read, never whose.
 *
 * @param int  $userID   The caller's own tblUsers.userID (resolved server-side)
 * @param bool $streamed Leave the two large parts for accountExportWrite()
 * @return array<string, mixed> The keys collectAccountExportData() documents
 */
function accountExportParts(int $userID, bool $streamed): array
{
    $export = [
        // 📌 gmdate('c')-equivalent (ISO 8601, UTC) - matches the rest of this
        // codebase's response 'timestamp' convention (fn_response.php).
        'exported_at'          => gmdate('Y-m-d\TH:i:s+00:00'),
        'profile'              => null,
        'saved_qr_codes'       => [],
        // 👤 #228: codes this account made and did not save.
        'unsaved_qr_codes'     => [],
        'sessions'             => [],
        'subscriptions'        => [],
        'linked_sso_providers' => [],
        'second_sign_in_step'  => null,
        'api_keys'             => [],
        'dynamic_qr_codes'     => [],
        'web_link_codes'       => [],
        'dynamic_qr_review_flags' => [],
        // 🖼️ #197 M2: each uploaded logo once (always the last part).
        'uploaded_logos'       => [],
    ];

    if (!function_exists('dbQuery')) {
        return $export;
    }

    // ------------------------------------------------------------------
    // 👤 Profile
    // ------------------------------------------------------------------
    // 🗓️ #232 (upgrade 0047): how long their codes are kept.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    $keepColumn     = 'NULL AS `codeKeepDays`, ';
    $keepCodeColumn = 'NULL AS `keepUntil`, ';
    if (qrSiteCopyColumnReady()) {
        $keepColumn     = '`codeKeepDays`, ';
        $keepCodeColumn = 'q.`keepUntil`, ';
    }
    try {
        $stmt = dbQuery(
            'SELECT `userID`, `email`, `emailVerifiedAt`, `displayName`, `firstName`, `lastName`, ' . $keepColumn
            . '`avatarPath`, `status`, `lastLoginAt`, `createdAt`, `updatedAt` '
            . 'FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
            'i',
            [$userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row !== null) {
            $hasAvatar = ($row['avatarPath'] !== null && trim((string) $row['avatarPath']) !== '');

            $export['profile'] = [
                'email'             => (string) $row['email'],
                'email_verified_at' => apiDateTime($row['emailVerifiedAt']),
                'display_name'      => $row['displayName'],
                'first_name'        => $row['firstName'],
                'last_name'         => $row['lastName'],
                // 📌 A boolean flag, never the raw file path/bytes - the
                // avatar image itself is fetched separately via the
                // session-gated /account/avatar/ endpoint if wanted.
                'has_custom_avatar' => $hasAvatar,
                'status'            => (string) $row['status'],
                'last_login_at'     => apiDateTime($row['lastLoginAt']),
                'created_at'        => apiDateTime((string) $row['createdAt']),
                'updated_at'        => apiDateTime((string) $row['updatedAt']),
                // 🗓️ #232: -1 = until deleted; null = nothing chosen.
                'code_keep_days'    => $row['codeKeepDays'],
            ];
        }
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'Account export: profile lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 📚 Saved QR codes (metadata + payload, NEVER the rendered image blob)
    // ------------------------------------------------------------------
    // 🔐 #225: sealed records are decrypted here, for their owner, as the
    //    download is written (accountExportOpenCodeRow()).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    try {
        $stmt = dbQuery(
            'SELECT q.`qrID`, q.`qrUUID`, t.`typeName`, q.`qrLabel`, q.`qrPayload`, q.`qrInputData`, ' . contentStoreSelectSql('q')
            . 'q.`qrOptions`, q.`qrOutputFormat`, q.`isPublic`, q.`downloadCount`, '
            . $keepCodeColumn . appReferenceSelectSql('q') . 'q.`createdAt`, q.`updatedAt` '
            . 'FROM `tblQRCodes` q '
            . 'LEFT JOIN `tblQRCodeTypes` t ON q.`qrTypeID` = t.`typeID` '
            . 'WHERE q.`userID` = ? AND q.`deletedAt` IS NULL '
            . 'ORDER BY q.`createdAt` ASC',
            'i',
            [$userID]
        );
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $row       = accountExportOpenCodeRow($row);
            $inputData = null;
            if ($row['qrInputData'] !== null) {
                $decodedInput = json_decode((string) $row['qrInputData'], true);
                if (is_array($decodedInput)) {
                    $inputData = $decodedInput;
                }
            }

            $customization = null;
            if ($row['qrOptions'] !== null) {
                $decodedOptions = json_decode((string) $row['qrOptions'], true);
                if (is_array($decodedOptions)) {
                    $customization = $decodedOptions;
                }
            }

            $typeName = null;
            if ($row['typeName'] !== null) {
                $typeName = (string) $row['typeName'];
            }

            $export['saved_qr_codes'][] = [
                'uuid'           => (string) $row['qrUUID'],
                'type'           => $typeName,
                'label'          => $row['qrLabel'],
                'external_ref'   => $row['externalRef'],
                'payload'        => $row['qrPayload'],
                'input_data'     => $inputData,
                'customization'  => $customization,
                'format'         => (string) $row['qrOutputFormat'],
                'is_public'      => (bool) $row['isPublic'],
                'download_count' => (int) $row['downloadCount'],
                'created_at'     => apiDateTime((string) $row['createdAt']),
                'updated_at'     => apiDateTime((string) $row['updatedAt']),
                'keep_until'     => apiDateTime($row['keepUntil']),
                'could_not_be_read' => $row['couldNotBeRead'],
            ];
        }
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'Account export: saved QR codes lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 👤 #228: codes made by this account but never saved. No plan limits
    //    how many there are, so the streamed download writes them in batches.
    // ------------------------------------------------------------------
    if ($streamed) {
        $export['unsaved_qr_codes'] = null;
    } else {
        $export['unsaved_qr_codes'] = iterator_to_array(accountExportUnsavedCodesEach($userID), false);
    }

    // ------------------------------------------------------------------
    // 🎫 Sessions - masked identifier + ip/ua/times ONLY, never a raw,
    // replayable session token (reuses listUserSessions(), then strips its
    // 'id'/'is_current' fields - this export is a data snapshot, not a
    // session-management surface).
    // ------------------------------------------------------------------
    if (function_exists('listUserSessions')) {
        foreach (listUserSessions($userID, null) as $sessionRow) {
            $export['sessions'][] = [
                'masked_id'    => $sessionRow['masked_id'],
                'ip'           => $sessionRow['ip'],
                'user_agent'   => $sessionRow['user_agent'],
                'created_at'   => apiDateTime($sessionRow['created_at']),
                'last_seen_at' => apiDateTime($sessionRow['last_seen_at']),
            ];
        }
    }

    // ------------------------------------------------------------------
    // 💳 Subscriptions + their payment ledger (Epic E4) - own rows only.
    // ------------------------------------------------------------------
    try {
        $stmt = dbQuery(
            'SELECT s.`subscriptionID`, p.`planKey`, p.`planName`, s.`status`, '
            . 's.`currentPeriodStart`, s.`currentPeriodEnd`, s.`provider`, '
            . 's.`providerSubscriptionRef`, s.`createdAt`, s.`updatedAt` '
            . 'FROM `tblSubscriptions` s '
            . 'LEFT JOIN `tblSubscriptionPlans` p ON s.`planID` = p.`planID` '
            . 'WHERE s.`userID` = ? '
            . 'ORDER BY s.`createdAt` ASC',
            'i',
            [$userID]
        );
        $result = $stmt->get_result();
        $subscriptionRows = [];
        while ($row = $result->fetch_assoc()) {
            $subscriptionRows[] = $row;
        }
        $stmt->close();

        // 💷 Decision 0042: amounts are stored with three decimal places, so
        //    each is written in its currency's own (pounds "12.50", not
        //    "12.500"; dinars "1.234"). fn_money.php is pure (functions only).
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_money.php';

        foreach ($subscriptionRows as $subRow) {
            $subscriptionId = (int) $subRow['subscriptionID'];
            $payments       = [];

            try {
                $payStmt = dbQuery(
                    'SELECT `provider`, `providerTxnRef`, `amount`, `currency`, `status`, `createdAt` '
                    . 'FROM `tblPayments` WHERE `subscriptionID` = ? ORDER BY `createdAt` ASC',
                    'i',
                    [$subscriptionId]
                );
                $payResult = $payStmt->get_result();
                while ($payRow = $payResult->fetch_assoc()) {
                    $payments[] = [
                        'provider'         => (string) $payRow['provider'],
                        'provider_txn_ref' => (string) $payRow['providerTxnRef'],
                        'amount'           => moneyStoredDecimalForOutput((string) $payRow['amount'], (string) $payRow['currency']),
                        'currency'         => (string) $payRow['currency'],
                        'status'           => (string) $payRow['status'],
                        'created_at'       => apiDateTime((string) $payRow['createdAt']),
                    ];
                }
                $payStmt->close();
            } catch (\Throwable $e) {
                readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
                if (function_exists('logError')) {
                    logError('error', 'Account export: payments lookup failed', 'subscriptionID: ' . $subscriptionId . ' | ' . $e->getMessage());
                }
            }

            $export['subscriptions'][] = [
                'plan_key'                  => $subRow['planKey'],
                'plan_name'                 => $subRow['planName'],
                'status'                    => (string) $subRow['status'],
                'current_period_start'      => apiDateTime($subRow['currentPeriodStart']),
                'current_period_end'        => apiDateTime($subRow['currentPeriodEnd']),
                'provider'                  => $subRow['provider'],
                'provider_subscription_ref' => $subRow['providerSubscriptionRef'],
                'created_at'                => apiDateTime((string) $subRow['createdAt']),
                'updated_at'                => apiDateTime((string) $subRow['updatedAt']),
                'payments'                  => $payments,
            ];
        }
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        if (function_exists('logError')) {
            logError('error', 'Account export: subscriptions lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 🔗 Linked SSO providers - reuses listLinkedOAuthProvidersForUser()
    // (fn_oauth.php), which already masks the subject identifier and never
    // returns tokensEncrypted.
    // 🧾 #208 M3: the two readers below are loaded here, not assumed. The
    //    /account/export/ page never loaded fn_api_keys.php, so its download
    //    always had an empty "api_keys" list while looking complete.
    // ------------------------------------------------------------------
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_oauth.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_keys.php';
    if (function_exists('listLinkedOAuthProvidersForUser')) {
        foreach (listLinkedOAuthProvidersForUser($userID) as $linkedProvider) {
            $export['linked_sso_providers'][] = [
                'provider'       => $linkedProvider['provider'],
                'display_name'   => $linkedProvider['display_name'],
                'masked_subject' => $linkedProvider['masked_subject'],
                'linked_at'      => apiDateTime($linkedProvider['linked_at']),
            ];
        }
    }

    // ------------------------------------------------------------------
    // 🔐 #218: the second sign-in step: whether it is on, and the names and
    // dates of its apps and passkeys. Never a secret, a key or a code.
    // ------------------------------------------------------------------
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_second_step.php';
    if (function_exists('dbQuery')) {
        $export['second_sign_in_step'] = secondStepExport($userID);
    }

    // ------------------------------------------------------------------
    // 🔑 API keys - reuses listApiKeysForUser() (fn_api_keys.php), which
    // never SELECTs apiKeyHash and never returns the raw secret.
    // ------------------------------------------------------------------
    if (function_exists('listApiKeysForUser')) {
        foreach (listApiKeysForUser($userID) as $apiKeyRow) {
            $export['api_keys'][] = apiDateFields($apiKeyRow, CUERCODE_API_KEY_DATE_FIELDS);
        }
    }

    // ------------------------------------------------------------------
    // 🔗 Dynamic QR codes (#188) - every code the member owns, as the API
    // shows it to them (no internal notes, nobody else's details).
    // ------------------------------------------------------------------
    if (!function_exists('dynamicQrMemberExportCodes')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
    }
    $exportLogos = new \ArrayObject();
    if ($streamed) {
        // 📤 #197 M2: written one at a time by accountExportWrite().
        $export['dynamic_qr_codes'] = null;
    } else {
        $export['dynamic_qr_codes'] = dynamicQrMemberExportCodes($userID, $exportLogos);
    }

    // 🔗 The short links of their web-link codes, read in small groups: an app
    //    can have thousands.
    if (!function_exists('webLinkMemberExportEach')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    }
    if ($streamed) {
        $export['web_link_codes'] = null;
    } else {
        $export['web_link_codes'] = iterator_to_array(webLinkMemberExportEach($userID), false);
    }

    // 🚩 Decision 0056: any review flag on the account (when it was raised,
    //    the earlier address found harmful, whether it has been reviewed;
    //    never the administrator's note).
    if (!function_exists('linkReviewFlagsForExport')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    }
    foreach (linkReviewFlagsForExport($userID) as $reviewFlag) {
        $export['dynamic_qr_review_flags'][] = apiDateFields($reviewFlag, ['raised_at', 'reviewed_at']);
    }

    // 🖼️ #197 M2: each uploaded logo once, last.
    if ($streamed) {
        $export['uploaded_logos'] = null;
    } else {
        $export['uploaded_logos'] = iterator_to_array(dynamicQrMemberExportLogosEach($exportLogos), true);
    }

    return $export;
}

// ------------------------------------------------------------------------
// 🔓 accountExportOpenCodeRow() - one code's contents for the download (#225)
// ------------------------------------------------------------------------

/**
 * 🔓 A code's record opened for "Download my data".
 *
 * ONE damaged record must not stop a member getting the rest of their data:
 * it comes back with qrPayload and qrOptions null and couldNotBeRead true, so
 * it is listed as unreadable, and its record number is logged. But when this
 * copy cannot show it holds the key the record names, nothing says the record
 * is damaged - every record under that key would read as broken - so the
 * exception goes on to the caller, which refuses the whole download for now.
 *
 * @param array<string, mixed> $row A tblQRCodes row with its content columns
 * @return array<string, mixed> The row, with 'couldNotBeRead' added
 *
 * @throws ContentStoreException When the key is missing or wrong on this copy
 */
function accountExportOpenCodeRow(array $row): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    try {
        $row                   = contentStoreOpenRow($row);
        $row['couldNotBeRead'] = false;

        return $row;
    } catch (ContentStoreException $e) {
        $recordOnly = contentStoreRowKeyIsProven($row);
        if (function_exists('logError')) {
            logError('error', 'Account export: a stored code could not be decrypted', 'qrID: ' . (int) $row['qrID'] . ' | ' . logErrorKind($e));
        }
        if (!$recordOnly) {
            throw $e;
        }
    }

    $row['qrPayload']      = null;
    $row['qrOptions']      = null;
    $row['couldNotBeRead'] = true;

    return $row;
}

// ------------------------------------------------------------------------
// 👤 accountExportUnsavedCodesEach() - codes made and not saved (#228)
// ------------------------------------------------------------------------

/**
 * 👤 The codes a member made and did not save, oldest first, read 200 at a
 *    time. Deleted ones are left out, as for saved codes. A read failure is
 *    noted, so the download is refused rather than looking complete.
 *
 * @param int $userID The member (resolved server-side)
 * @return \Generator<int, array<string, mixed>>
 */
function accountExportUnsavedCodesEach(int $userID): \Generator
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    if (!function_exists('dbQuery') || !qrMadeByColumnReady()) {
        return;
    }

    // 🔑 Codes made with a key before upgrade 0046 have no recorded maker:
    //    they are the key's account's.
    $madeBy       = 'q.`madeByUserID` = ?';
    $madeByTypes  = 'i';
    $madeByValues = [$userID];
    try {
        $keyIds = qrAccountApiKeyIds($userID);
    } catch (\Throwable $e) {
        readFailureNote($e);
        return;
    }
    if ($keyIds !== []) {
        $madeBy       = '(q.`madeByUserID` = ? OR (q.`madeByUserID` IS NULL AND q.`apiKeyID` IN ('
            . implode(', ', array_fill(0, count($keyIds), '?')) . ')))';
        $madeByTypes .= str_repeat('i', count($keyIds));
        $madeByValues = array_merge($madeByValues, $keyIds);
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    $keepCodeColumn = 'NULL AS `keepUntil`, ';
    if (qrSiteCopyColumnReady()) {
        $keepCodeColumn = 'q.`keepUntil`, ';
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $afterId = 0;
    do {
        try {
            $stmt = dbQuery(
                'SELECT q.`qrID`, q.`qrUUID`, t.`typeName`, q.`qrPayload`, q.`qrOptions`, q.`qrOutputFormat`, ' . appReferenceSelectSql('q') . contentStoreSelectSql('q') . $keepCodeColumn . 'q.`createdAt` '
                . 'FROM `tblQRCodes` q '
                . 'LEFT JOIN `tblQRCodeTypes` t ON q.`qrTypeID` = t.`typeID` '
                . 'WHERE ' . $madeBy . ' AND q.`userID` IS NULL AND q.`deletedAt` IS NULL AND q.`qrID` > ? '
                // 🔗 A dynamic code's pictures are not "codes you made and
                //    did not save": dynamic codes have their own section.
                . "AND (t.`typeName` IS NULL OR t.`typeName` <> 'dynamic_url') "
                . 'ORDER BY q.`qrID` ASC LIMIT 200',
                $madeByTypes . 'i',
                array_merge($madeByValues, [$afterId])
            );
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } catch (\Throwable $e) {
            readFailureNote($e);
            if (function_exists('logError')) {
                logError('error', 'Account export: unsaved QR codes lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
            }
            return;
        }

        foreach ($rows as $row) {
            $afterId = (int) $row['qrID'];
            try {
                $row = accountExportOpenCodeRow($row);
            } catch (ContentStoreException $e) {
                readFailureNote($e);
                return;
            }
            $customization = null;
            if ($row['qrOptions'] !== null) {
                $decodedOptions = json_decode((string) $row['qrOptions'], true);
                if (is_array($decodedOptions)) {
                    $customization = $decodedOptions;
                }
            }

            yield [
                'uuid'          => (string) $row['qrUUID'],
                'type'          => $row['typeName'],
                'external_ref'  => $row['externalRef'],
                'payload'       => $row['qrPayload'],
                'customization' => $customization,
                'format'        => (string) $row['qrOutputFormat'],
                'created_at'    => apiDateTime((string) $row['createdAt']),
                'keep_until'    => apiDateTime($row['keepUntil']),
                'could_not_be_read' => $row['couldNotBeRead'],
            ];
        }
    } while (count($rows) === 200);
}

// ------------------------------------------------------------------------
// 📤 accountExportWrite() - write "Download my data" a piece at a time
// ------------------------------------------------------------------------

/**
 * 📤 Write a member's data download as JSON, a piece at a time (#197 M2).
 *
 * Before, the whole download was built in memory and then turned into one
 * JSON text: with about 30 dynamic codes carrying large uploaded logos that
 * passed PHP's memory limit, and the member got an error instead of their
 * data. Now everything except the dynamic codes is gathered as before
 * (small), each dynamic code is read, written and forgotten in turn, and
 * each uploaded logo is written once at the end (uploaded_logos). Memory
 * stays about the size of one code's style, however many codes there are.
 *
 * The result is the same JSON document collectAccountExportData() gives
 * (the same keys in the same order), optionally inside the API's usual
 * envelope ({"success": true, "message": ..., "data": ..., "timestamp": ...}).
 *
 * 🚫 #206 L1: a part that cannot be written as JSON is no longer written as
 *    `null` (which left a download that looked complete but was not): text
 *    that is not valid UTF-8 has the bad bytes replaced (U+FFFD), and any
 *    other failure STOPS the download with an exception. Callers send the
 *    download through accountExportBuffered(), so the member then gets an
 *    error, never a part-finished file.
 *
 * @param int           $userID   The member (resolved server-side)
 * @param callable      $write    Receives each piece of text, in order
 * @param string|null   $message  The API envelope's message; null writes the bare document
 * @return void
 * @throws \RuntimeException When a part cannot be written as JSON
 */
function accountExportWrite(int $userID, callable $write, ?string $message = null): void
{
    $flags  = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $encode = static function (mixed $value) use ($flags): string {
        $json = json_encode($value, $flags);
        if ($json === false) {
            // 🚫 #206 L1: never a silent "null" in the member's data.
            throw new \RuntimeException('Account export: a part could not be written as JSON: ' . json_last_error_msg());
        }
        return $json;
    };

    // 🧾 #208 M3: any part that cannot be read makes the whole download an
    //    error (the readers it uses note failures in fn_read_failures.php;
    //    each used to answer "nothing", which looked like a complete file).
    $failuresBefore = readFailureCount();

    $export = accountExportParts($userID, true);

    if ($message !== null) {
        $write('{"success":true,"message":' . $encode($message) . ',"data":');
    }
    $write('{');

    $logos = new \ArrayObject();
    $first = true;
    foreach ($export as $key => $value) {
        // 📌 A comma before every part but the first.
        $separator = ',';
        if ($first) {
            $separator = '';
        }
        $write($separator . PHP_EOL . $encode((string) $key) . ':');
        $first = false;

        if ($key === 'unsaved_qr_codes' && $value === null) {
            // 👤 #228: one at a time.
            $write('[');
            $firstCode = true;
            foreach (accountExportUnsavedCodesEach($userID) as $code) {
                $separator = ',';
                if ($firstCode) {
                    $separator = '';
                }
                $write($separator . PHP_EOL . $encode($code));
                $firstCode = false;
            }
            $write(']');
        } elseif ($key === 'web_link_codes' && $value === null) {
            // 🔗 As with the unsaved codes.
            $write('[');
            $firstCode = true;
            foreach (webLinkMemberExportEach($userID) as $code) {
                $separator = ',';
                if ($firstCode) {
                    $separator = '';
                }
                $write($separator . PHP_EOL . $encode($code));
                $firstCode = false;
            }
            $write(']');
        } elseif ($key === 'dynamic_qr_codes' && $value === null) {
            // 🔗 One code at a time.
            $write('[');
            $firstCode = true;
            if (function_exists('dynamicQrMemberExportCodesEach')) {
                foreach (dynamicQrMemberExportCodesEach($userID, $logos) as $code) {
                    $separator = ',';
                    if ($firstCode) {
                        $separator = '';
                    }
                    $write($separator . PHP_EOL . $encode($code));
                    $firstCode = false;
                }
            }
            $write(']');
        } elseif ($key === 'uploaded_logos' && $value === null) {
            // 🖼️ Each uploaded logo once.
            $write('{');
            $firstLogo = true;
            if (function_exists('dynamicQrMemberExportLogosEach')) {
                foreach (dynamicQrMemberExportLogosEach($logos) as $logoRef => $logoData) {
                    $separator = ',';
                    if ($firstLogo) {
                        $separator = '';
                    }
                    $write($separator . PHP_EOL . $encode((string) $logoRef) . ':' . $encode($logoData));
                    $firstLogo = false;
                }
            }
            $write('}');
        } else {
            $write($encode($value));
        }
    }

    // 🧾 #208 M3: checked after every part (the dynamic codes and logos are
    //    read while they are written), before the document is finished.
    if (readFailureCount() !== $failuresBefore) {
        throw new \RuntimeException('Account export: a part could not be read from the database');
    }

    $write(PHP_EOL . '}');
    if ($message !== null) {
        $write(',"timestamp":' . $encode(gmdate('Y-m-d\TH:i:s+00:00')) . '}');
    }
}

// ------------------------------------------------------------------------
// 🔐 CuercodeExportCipherFilter - keeps the export's temporary file unreadable
// ------------------------------------------------------------------------

/**
 * 🔐 A stream filter that encrypts or decrypts (the same operation) with
 *    AES-256 in counter mode: the output is as long as the input, so the
 *    download's length is still the file's length.
 *
 * @see https://www.php.net/manual/en/class.php-user-filter.php
 */
class CuercodeExportCipherFilter extends \php_user_filter
{
    /** @var int Bytes already passed through, so the counter carries on. */
    private int $position = 0;

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $length = strlen($bucket->data);
            $skip   = $this->position % 16;
            $result = openssl_encrypt(
                str_repeat("\0", $skip) . $bucket->data,
                'aes-256-ctr',
                $this->params['key'],
                OPENSSL_RAW_DATA,
                $this->params['nonce'] . pack('J', intdiv($this->position, 16))
            );
            if ($result === false) {
                return PSFS_ERR_FATAL;
            }
            $bucket->data     = substr($result, $skip);
            $this->position  += $length;
            $consumed        += $length;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}

// ------------------------------------------------------------------------
// 📦 accountExportBuffered() - the whole download, or nothing (#206 L1)
// ------------------------------------------------------------------------

/**
 * 📦 Write a member's data download into a temporary buffer first, and hand
 *    it back only when it is complete (#206 L1).
 *
 * The pieces are encrypted as they are written and decrypted as they are
 * read (CuercodeExportCipherFilter), with a key that lives only in this
 * request, so nothing readable reaches the temporary file.
 *
 * Before, the download was written straight to the visitor: if anything
 * failed part-way (a database error, a part that could not be written) the
 * visitor had already been told "200 OK" and got a cut-off file that looked
 * like a finished download. Now the pieces go into php://temp (kept in
 * memory up to 2 MB, then in a temporary file PHP deletes itself), so memory
 * stays small (#197 M2) and the caller can still answer with an error.
 *
 * @param int         $userID  The member (resolved server-side)
 * @param string|null $message The API envelope's message; null for the bare document
 * @return resource|null The complete download, positioned at its start (the
 *                       caller sends it and closes it); null when it failed
 *                       (the reason is logged, never shown)
 * @see accountExportWrite()
 * @see https://www.php.net/manual/en/wrappers.php.php#wrappers.php.memory
 */
function accountExportBuffered(int $userID, ?string $message = null)
{
    $buffer = fopen('php://temp/maxmemory:' . (2 * 1024 * 1024), 'w+b');
    if ($buffer === false) {
        if (function_exists('logError')) {
            logError('error', 'Account export: no temporary buffer could be opened', '');
        }
        return null;
    }

    try {
        // 🔐 #225: the temporary file holds only encrypted bytes.
        $secret = ['key' => random_bytes(32), 'nonce' => random_bytes(8)];
        if (!in_array('cuercode.export-cipher', stream_get_filters(), true)
            && !stream_filter_register('cuercode.export-cipher', CuercodeExportCipherFilter::class)
        ) {
            throw new \RuntimeException('Account export: the buffer could not be protected');
        }
        $writing = stream_filter_append($buffer, 'cuercode.export-cipher', STREAM_FILTER_WRITE, $secret);
        if ($writing === false) {
            throw new \RuntimeException('Account export: the buffer could not be protected');
        }

        accountExportWrite($userID, static function (string $piece) use ($buffer): void {
            if (fwrite($buffer, $piece) !== strlen($piece)) {
                throw new \RuntimeException('Account export: the temporary buffer could not be written');
            }
        }, $message);

        // 📖 From here on the same bytes are only read, and decrypted.
        if (!stream_filter_remove($writing) || !rewind($buffer)
            || stream_filter_append($buffer, 'cuercode.export-cipher', STREAM_FILTER_READ, $secret) === false
        ) {
            throw new \RuntimeException('Account export: the buffer could not be read back');
        }
    } catch (\Throwable $e) {
        fclose($buffer);
        if (function_exists('logError')) {
            logError('error', 'Account export failed part-way; nothing was sent', $e->getMessage());
        }
        return null;
    }

    return $buffer;
}

/**
 * 📤 Send a finished download from accountExportBuffered() with its exact
 *    length, then close it.
 *
 * @param resource $buffer The complete download
 * @return void
 * @see https://www.php.net/manual/en/function.fpassthru.php
 */
function accountExportSendBuffer($buffer): void
{
    $stat = fstat($buffer);
    if (is_array($stat) && isset($stat['size']) && !headers_sent()) {
        header('Content-Length: ' . (int) $stat['size']);
    }
    fpassthru($buffer);
    fclose($buffer);
}

// ------------------------------------------------------------------------
// 🌐 handleAccountDataExport() - GET /api/v1/account/export
// ------------------------------------------------------------------------

/**
 * 🌐 Handle GET /api/v1/account/export
 *
 * Session-only (F-026 pattern) - see accountManagementAllowedFor(). Streams
 * the JSON body with a Content-Disposition: attachment header so a browser
 * (or a JS `fetch()` reading the response) downloads it as a file rather than
 * rendering it inline. Rate-limited via the router's normal per-route
 * 'rateLimit' => true (the same tblAPIRateLog mechanism as every other
 * account/* route - no bespoke limiter needed here).
 *
 * @param array $auth The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountDataExport(array $auth): void
{
    // 🔐 F-026 pattern: account data export is session-only - refuse an
    // API-key-authenticated caller BEFORE touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The data-export service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    if (function_exists('logActivity')) {
        // 📌 PII-free by design: only the userID (entityID) is logged, never
        // the email/display name/payloads that were just exported.
        logActivity('account_data_exported', 'User exported their own account data', 'user', $currentUserId, []);
    }

    // 📄 #206 (older finding): the file is named after what it holds - an
    //    XML answer was saved as "cuercode-data-export.json".
    $exportAsXml = function_exists('determineResponseFormat') && determineResponseFormat() === 'xml';

    // 📥 Content-Disposition: attachment - mirrors fn_api_download.php's
    // established convention for a caller-triggered file download.
    if (!headers_sent()) {
        if ($exportAsXml) {
            header('Content-Disposition: attachment; filename="cuercode-data-export.xml"');
        } else {
            header('Content-Disposition: attachment; filename="cuercode-data-export.json"');
        }
    }

    // 📄 XML answers are still built in one piece (successResponse()).
    //    🧾 #208 M3: complete, or the same error as the JSON download.
    if ($exportAsXml) {
        $failuresBefore = readFailureCount();
        $exportData     = collectAccountExportData($currentUserId);
        if (readFailureCount() !== $failuresBefore) {
            if (function_exists('logError')) {
                logError('error', 'Account export failed part-way; nothing was sent', 'A part could not be read from the database (XML)');
            }
            if (!headers_sent()) {
                header_remove('Content-Disposition');
            }
            errorResponse('Your data download could not be made just now. Please try again later.', 500, 'EXPORT_FAILED');
            return; // @codeCoverageIgnore - errorResponse exits
        }
        successResponse($exportData, 'Your account data export is ready.');
        return; // @codeCoverageIgnore - successResponse exits
    }

    // 📦 #206 L1: the whole download is made first; a failure part-way is
    //    an error answer, never a cut-off file sent as "200 OK".
    $exportBuffer = accountExportBuffered($currentUserId, 'Your account data export is ready.');
    if ($exportBuffer === null) {
        if (!headers_sent()) {
            header_remove('Content-Disposition');
        }
        errorResponse('Your data download could not be made just now. Please try again later.', 500, 'EXPORT_FAILED');
        return;
    }

    // 📤 #197 M2: JSON is written a piece at a time, with the same headers
    //    and envelope as jsonResponse() (fn_response.php).
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        if (function_exists('emitCorsHeaders')) {
            emitCorsHeaders();
        }
    }
    accountExportSendBuffer($exportBuffer);
    exit;
}

// ------------------------------------------------------------------------
// 🗑️ eraseUserAccount() - own-account erasure by ANONYMIZATION
// ------------------------------------------------------------------------

/**
 * 🔤 Build the non-reversible placeholder email address an erased account's
 * tblUsers.email is replaced with.
 *
 * Deterministic per userID (not random), so support can tell from the number
 * alone which record it is, while remaining completely non-reversible - there is no way to
 * recover the original email address from this placeholder.
 *
 * @param int $userID The tblUsers.userID being erased.
 *
 * @return string e.g. 'deleted-42@deleted.invalid'
 */
function buildErasedAccountEmail(int $userID): string
{
    return 'deleted-' . $userID . '@' . CUERCODE_ACCOUNT_ERASED_EMAIL_DOMAIN;
}

/**
 * 📧 Take an address out of our records of emails: the queue and the activity
 *    log's email entries. An email still waiting to go to it is not sent. The
 *    records stay, with their status and times.
 *
 * Call inside the caller's transaction. A database error throws.
 *
 * @param string $address     The address being removed
 * @param string $placeholder What takes its place (buildErasedAccountEmail())
 * @param string $why         Kept with an email that was still waiting
 * @return void
 */
function accountEraseEmailRecords(string $address, string $placeholder, string $why): void
{
    // 📌 Fourth-round review, Info 5: EXACTLY this address only. The column's
    //    own comparison would also catch an accented look-alike.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email_match.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_activity_log.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
    $removed = recordDetailsRemovedSql('tblEmailQueue');

    // 📮 Waiting (or given up but able to be re-sent): marked skipped.
    $queueStmt = dbQuery(
        'UPDATE `tblEmailQueue` SET ' . $removed . "`status` = 'skipped', `paramsJSON` = NULL, `toName` = NULL, `toAddress` = ?, `lastError` = ? "
        . 'WHERE ' . emailExactMatchSql('toAddress') . " AND `status` IN ('queued', 'failed') AND `sentAt` IS NULL",
        'ssss',
        array_merge([$placeholder, $why], emailExactMatchParams($address))
    );
    $queueStmt->close();

    // 📧 #129: already sent or skipped: the address, name and details go.
    $finishedStmt = dbQuery(
        'UPDATE `tblEmailQueue` SET ' . $removed . '`toAddress` = ?, `toName` = NULL, `paramsJSON` = NULL, `updatedAt` = `updatedAt` '
        . 'WHERE ' . emailExactMatchSql('toAddress') . " AND `status` IN ('sent', 'skipped', 'failed')",
        'sss',
        array_merge([$placeholder], emailExactMatchParams($address))
    );
    $finishedStmt->close();

    // 📋 #129: ...and the activity log's email entries.
    activityLogEraseEmailAddress($address);
}

/**
 * 🧽 Set aside every code of an account and blank what was put in it: the
 * saved ones, those made and not saved, those made with its keys before
 * upgrade 0046, and ones the member had already deleted. What stays is the
 * bare record (number, id, type, dates). Dynamic codes keep working from
 * tblQRRedirects, which this does not touch (decision 0050).
 *
 * Call inside the erasure's transaction, after the account row is locked.
 * A database error throws, so the whole erasure is undone.
 *
 * @param int  $userID       The account being erased
 * @param bool $dynamicReady Whether dynamic codes can be read (upgrade 0011)
 * @return array<int, int> The qrIDs blanked (for removing their files)
 */
function accountEraseCodeContent(int $userID, bool $dynamicReady): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $madeByReady = qrMadeByColumnReady();

    // 📌 None of these reads says FOR UPDATE. The server may answer them by
    //    combining two indexes, which locked other people's unsaved codes too.
    //    They need no lock: nothing can add a code to this account while its
    //    row is locked (saveQRCodeRecord() and POST /save both share-lock that
    //    row first), and these are the transaction's first plain reads of the
    //    codes, so they see everything committed before the lock was given.
    $lookups = [['SELECT `qrID` FROM `tblQRCodes` WHERE `userID` = ?', [$userID]]];
    if ($madeByReady) {
        $lookups[] = ['SELECT `qrID` FROM `tblQRCodes` WHERE `madeByUserID` = ? AND `userID` IS NULL', [$userID]];
    }
    $keyIds = qrAccountApiKeyIds($userID);
    if ($keyIds !== []) {
        $sql = 'SELECT `qrID` FROM `tblQRCodes` WHERE `userID` IS NULL AND `apiKeyID` IN ('
            . implode(', ', array_fill(0, count($keyIds), '?')) . ')';
        if ($madeByReady) {
            $sql .= ' AND `madeByUserID` IS NULL';
        }
        $lookups[] = [$sql, $keyIds];
    }
    if ($dynamicReady) {
        // 🖼️ Pictures of their dynamic codes drawn before makers were kept.
        //    Only a code that is nobody else's: a link alone does not make
        //    another account's code theirs.
        $sql    = 'SELECT `q`.`qrID` FROM `tblQRRedirects` /* any kind of link */ AS `r` INNER JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `r`.`qrID` '
            . 'WHERE `r`.`ownerUserID` = ? AND (`q`.`userID` IS NULL OR `q`.`userID` = ?)';
        $values = [$userID, $userID];
        if ($madeByReady) {
            $sql     .= ' AND (`q`.`madeByUserID` IS NULL OR `q`.`madeByUserID` = ?)';
            $values[] = $userID;
        }
        $lookups[] = [$sql, $values];
    }

    $ids = [];
    foreach ($lookups as [$sql, $values]) {
        $stmt = dbQuery($sql, str_repeat('i', count($values)), $values);
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $ids[(int) $row['qrID']] = (int) $row['qrID'];
        }
        $stmt->close();
    }
    $ids = array_values($ids);

    // 📌 In small batches: given a long list that is a large part of the table,
    //    MariaDB reads the whole table for this change and so locks every row,
    //    including other people's codes. Batches do not help while the table is
    //    small and this member owns most of it: every row is then locked until
    //    the transaction ends.
    // 🔐 #225: the sealed form of the contents goes too, once it can exist.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    $clearSealed = '';
    if (contentStoreReady()) {
        $clearSealed = '`contentSealed` = NULL, `contentKeyID` = NULL, ';
    }
    // 🔖 And the app's own reference (upgrade 0064).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $clearSealed .= appReferenceBlankSql();
    // 🗓️ #232: no date still to come either. #237: a date that has PASSED says
    //    when the code expired, so it stays on the record (the job that empties
    //    expired codes never looks at a record with `deletedAt`).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    if (qrSiteCopyColumnReady()) {
        $clearSealed .= '`keepUntil` = CASE WHEN `keepUntil` <= NOW() THEN `keepUntil` ELSE NULL END, ';
    }
    foreach (array_chunk($ids, 100) as $chunk) {
        $stmt = dbQuery(
            "UPDATE `tblQRCodes` SET `deletedAt` = COALESCE(`deletedAt`, NOW()), `qrPayload` = '', `qrInputData` = NULL, " . $clearSealed
            . "`qrOptions` = '{}', `qrLabel` = NULL, `qrFrameLabel` = NULL, `qrLogoPath` = NULL, `isPublic` = 0, "
            . '`requestIP` = NULL, `userAgent` = NULL, '
            // 🖼️ #232: every erased record has a path, which is the mark that
            //    its files are still to be removed. It goes only once the
            //    folder has been looked at (dynamicQrRemovePictureFiles()).
            . "`qrFilePath` = COALESCE(NULLIF(`qrFilePath`, ''), CONCAT('qrcodes/', LOWER(`qrUUID`), '.', LOWER(`qrOutputFormat`))) "
            . 'WHERE `qrID` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
            str_repeat('i', count($chunk)),
            $chunk
        );
        $stmt->close();
    }

    return $ids;
}

/**
 * 🗑️ Erase the caller's OWN account by ANONYMIZATION (#37, epic #52).
 *
 * **ANONYMIZE, NEVER DELETE** (decisions 0120 and 0124 - see DEV_NOTES.md
 * "Account erasure: the details go, the record stays"):
 *   - tblUsers PII is cleared/replaced in place: `email` -> a non-reversible
 *     `deleted-<userID>@deleted.invalid` placeholder (buildErasedAccountEmail()),
 *     `displayName` -> 'Deleted user', `firstName`/`lastName` -> NULL,
 *     `avatarPath` -> NULL (and the avatar FILE is deleted from disk),
 *     `passwordHash` -> NULL (login is no longer possible for this row under
 *     ANY credential), `status` -> 'deleted', `erasedAt` -> NOW().
 *   - ALL sessions are revoked (tblUserSessions.revokedAt = NOW()), and the
 *     internet address and browser name are emptied in every one (#237).
 *   - ALL API keys are deactivated (tblAPIKeys.isActive = 0) - never deleted,
 *     so a future admin audit can still see how many keys the account had -
 *     and their names are emptied (#237).
 *   - ALL emailed links are ended and lose the visitor's address
 *     (recordEndAccountLinks()).
 *   - ALL linked SSO identities are ended and emptied (recordForgetSignIns()) -
 *     these rows carry no independent audit value once the local account
 *     they point at is anonymized.
 *   - ALL their QR codes, saved or not, are set aside (deletedAt) and their
 *     content blanked, and the picture files removed
 *     (accountEraseCodeContent()). Only the bare record stays.
 *   - the internet address and browser name are emptied in the activity log
 *     and error log lines of the account (#237).
 *   - #129: the address is replaced in tblEmailQueue records (all but one
 *     being sent at that moment) and in the activity log's email entries.
 *   - tblSubscriptions/tblPayments rows are DELIBERATELY left untouched:
 *     they carry no PII of their own beyond the (now-anonymized) userID
 *     foreign key, and this codebase's existing FK posture already treats
 *     financial/audit records as retain-don't-cascade (tblPayments'
 *     `fk_payment_subscription` is `ON DELETE RESTRICT`, not `CASCADE` -
 *     see install.sql's own comment on that table). Anonymizing the parent
 *     tblUsers row in place - rather than deleting it - is what keeps this
 *     referential integrity intact automatically, with zero extra code.
 *
 * ATOMICITY: every mutating statement above runs inside ONE MySQL
 * transaction (`getDB()->begin_transaction()`/`commit()`/`rollback()`) - the
 * anonymization either lands completely, or (on any failure) not at all.
 *
 * SECURITY GATES (own-account-only, password-confirmed, confirmation-gated -
 * see this file's header docblock and SECURITY.md):
 *   - `$confirm` must be explicitly `true` - the caller (handleAccountErase())
 *     already required a literal `"confirm": true` in the request body
 *     before calling this; a missing/false value here still fails closed.
 *   - The CALLER'S current password is re-verified via `verifyPassword()`
 *     (timing-safe, same primitive `changeUserPassword()` uses) - a wrong
 *     password returns 401 INVALID_PASSWORD and NOTHING is mutated. The
 *     check runs outside any lock (it is slow on purpose); inside the
 *     transaction the account row is locked and the stored password must
 *     still be byte-for-byte the one checked, and the erase itself is
 *     conditional on it - so a reset or change that lands in between means
 *     409 PASSWORD_CHANGED_MEANWHILE and nothing is erased (final review I-1).
 *   - `$userID` is always resolved server-side from the caller's own session
 *     identity by `handleAccountErase()` - there is no "target user"
 *     parameter anywhere in this function or its caller that could ever
 *     erase a DIFFERENT account.
 *   - 🛡️ A GLOBAL ADMIN cannot erase their own account here (task 7n Phase
 *     1B, plan §6.5): it is refused with 409 GLOBAL_ADMIN_CANNOT_ERASE and
 *     nothing is changed. Their admin access must be removed first (by
 *     another Global Admin, or with _includes/cli/admin_access.php revoke),
 *     and the LAST Global Admin can never be removed - so the site can
 *     never be left with nobody able to run it. Checked before the password,
 *     so the answer is the same whatever password was typed.
 *
 * 🔗 DYNAMIC CODES (decision 0050, #184): the member chooses what happens to
 * ALL their dynamic codes - "switch_off" (the default), "keep_30_days",
 * "keep_90_days", "keep_1_year" or "keep_forever". Anything else is refused
 * (400 INVALID_DYNAMIC_CODES_CHOICE) before anything is changed. Their
 * per-person dynamic-code lock is ALWAYS held across the transaction (429
 * DYNAMIC_LOCK_BUSY when a request of theirs is being dealt with; #190
 * Medium 1), and the codes are counted only once it is held; every create
 * and change reads the account again inside that lock, so nothing of theirs
 * can land after the deletion. When the member has codes, the database
 * upgrade 0011 must be applied (503 UPGRADE_WAITING otherwise). With no codes,
 * it works on a database with any upgrade missing (#190 Low 1). Inside the
 * transaction each code records the deletion and the choice
 * (dynamicQrMarkOwnerErased()); Go2My.Link is never called inside it. Straight
 * after, for "switch_off", a few codes are switched off at once; the rest,
 * and kept codes when their time comes, are switched off by the every-minute
 * cron job (fn_dynamic_qr_member.php). A suspended code stays suspended.
 *
 * @param int                  $userID             The caller's own tblUsers.userID (already
 *                                                 resolved server-side - never client-supplied).
 * @param string               $currentPassword    The candidate CURRENT plaintext password.
 * @param bool                 $confirm            Must be true (the caller already enforces
 *                                                 this at the request-shape level too).
 * @param string               $dynamicCodesChoice What happens to the member's dynamic codes (decision 0050)
 * @param array<string, mixed> $options            'go2mylink' (tests only)
 *
 * @return array{success: bool, httpCode: int, errorCode: string|null, message: string, data: array}
 *
 * @see handleAccountErase()   - the HTTP handler that calls this
 * @see buildErasedAccountEmail()
 * @see deleteUserAvatarFiles() - the avatar-file removal helper (this file, above)
 * @see https://www.php.net/manual/en/mysqli.begin-transaction.php
 */
function eraseUserAccount(int $userID, #[\SensitiveParameter] string $currentPassword, bool $confirm, string $dynamicCodesChoice = 'switch_off', #[\SensitiveParameter] array $options = []): array
{
    if (!$confirm) {
        return [
            'success'   => false,
            'httpCode'  => 400,
            'errorCode' => 'CONFIRMATION_REQUIRED',
            'message'   => 'You must explicitly confirm this irreversible action.',
            'data'      => [],
        ];
    }

    if (!function_exists('dbQuery') || !function_exists('getDB')) {
        return [
            'success'   => false,
            'httpCode'  => 503,
            'errorCode' => 'SERVICE_UNAVAILABLE',
            'message'   => 'Account erasure is temporarily unavailable. Please try again later.',
            'data'      => [],
        ];
    }

    // 🧪 #210 P8 (decision 0076): a test site shares the live database, so
    //    it deletes only accounts a Global Admin marked as test accounts;
    //    others are told to use the live site. Checked before anything is
    //    read or changed. Live: '' at once (unchanged).
    $copyRefusal = siteCopyAccountDeletionRefusal($userID);
    if ($copyRefusal !== '') {
        return [
            'success'   => false,
            'httpCode'  => 403,
            'errorCode' => 'TEST_SITE_REAL_ACCOUNT',
            'message'   => $copyRefusal,
            'data'      => [],
        ];
    }

    // 🔗 Decision 0050: what happens to the member's dynamic codes. Checked
    //    before anything else is read or changed.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
    if (dynamicQrErasureChoiceFrom($dynamicCodesChoice) === null) {
        return [
            'success'   => false,
            'httpCode'  => 400,
            'errorCode' => 'INVALID_DYNAMIC_CODES_CHOICE',
            'message'   => 'Choose what happens to your dynamic codes: switch_off, keep_30_days, keep_90_days, keep_1_year or keep_forever.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 🔑 Step 1: verify the CALLER'S current password (timing-safe;
    // password_verify() is inherently constant-time relative to the hash).
    // A password-less (SSO-only) account has passwordHash === NULL/'' -
    // verifyPassword() treats an empty stored hash as "never matches", so
    // such an account cannot self-erase via THIS endpoint at all (an
    // acceptable, documented limitation - see DEV_NOTES.md).
    // ------------------------------------------------------------------
    try {
        $lookupStmt = dbQuery(
            "SELECT `passwordHash`, `roleID` FROM `tblUsers` WHERE `userID` = ? AND `status` != 'deleted' LIMIT 1",
            'i',
            [$userID]
        );
        $row = $lookupStmt->get_result()->fetch_assoc();
        $lookupStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Account erasure: password lookup failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'LOOKUP_FAILED',
            'message'   => 'Your account could not be erased. Please try again later.',
            'data'      => [],
        ];
    }

    if ($row === null) {
        // 📌 Already anonymized (or never existed) - since currentUser()
        // requires status = 'active' to authenticate at all, a genuinely
        // authenticated caller reaching this point should never hit this
        // branch in normal operation; kept as a defensive, non-mutating
        // fail-safe against an unexpected race.
        return [
            'success'   => false,
            'httpCode'  => 409,
            'errorCode' => 'ALREADY_ERASED',
            'message'   => 'This account has already been erased.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 🛡️ Step 1b: a Global Admin cannot erase their own account (task 7n
    // Phase 1B, plan §6.5). fn_admin.php is loaded only when the account
    // has SOME role set (staff - rare), to ask adminRoleIsGlobalAdmin();
    // if that file is missing, ANY role set is refused (fail closed).
    // ------------------------------------------------------------------
    if ($row['roleID'] !== null) {
        $adminFunctionsPath = __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
        if (is_file($adminFunctionsPath)) {
            require_once $adminFunctionsPath;
        }

        $isGlobalAdmin = true;
        if (function_exists('adminRoleIsGlobalAdmin')) {
            $isGlobalAdmin = adminRoleIsGlobalAdmin($row['roleID']);
        }

        if ($isGlobalAdmin) {
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'GLOBAL_ADMIN_CANNOT_ERASE',
                'message'   => 'This account is a Global Admin, so it cannot be deleted here. Its admin access must be removed first, by another Global Admin or on the server command line.',
                'data'      => [],
            ];
        }
    }

    $storedHash = (string) $row['passwordHash'];

    if (!verifyPassword($currentPassword, $storedHash)) {
        return [
            'success'   => false,
            'httpCode'  => 401,
            'errorCode' => 'INVALID_PASSWORD',
            'message'   => 'Your current password is incorrect.',
            'data'      => [],
        ];
    }

    $anonymizedEmail = buildErasedAccountEmail($userID);

    // ------------------------------------------------------------------
    // 🔒 Step 2: anonymize + revoke + deactivate + unlink + soft-delete, all
    // inside ONE transaction. dbQuery() always reuses the SAME cached mysqli
    // connection for the lifetime of this request (see fn_api_qrcodes.php's
    // acquireSaveLimitLock() docblock for the detailed rationale this
    // mirrors), so every statement below genuinely participates in the same
    // transaction as $db->begin_transaction()/commit()/rollback().
    // ------------------------------------------------------------------
    // 🛡️ The UPDATE below asks fn_admin.php for the "not a Global Admin" SQL
    // condition (roleID text lives only there - plan §9 guard b). If that
    // file cannot be loaded, fail closed: erase nothing.
    $adminFunctionsPathForErase = __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
    if (!function_exists('adminSqlNotGlobalAdminCondition') && is_file($adminFunctionsPathForErase)) {
        require_once $adminFunctionsPathForErase;
    }
    if (!function_exists('adminSqlNotGlobalAdminCondition')) {
        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'ERASE_FAILED',
            'message'   => 'Your account could not be erased. No changes were made - please try again or contact support.',
            'data'      => [],
        ];
    }

    // ------------------------------------------------------------------
    // 🔗 Step 1c (decision 0050): the member's dynamic codes. Their
    // per-person lock is ALWAYS taken first and held until the transaction
    // has finished (round-eleven review, Medium 1, #190: before, it was taken
    // only when the member already had codes, so a create of a first code
    // that was waiting for the lock could land after the deletion and stay
    // live for ever). Every create and change re-reads the account inside
    // the same lock, so none of theirs can land afterwards. The codes are
    // counted only once the lock is held; with codes, upgrade 0011 must be
    // in place (the choice is kept on each code).
    // ------------------------------------------------------------------
    if (!acquireDynamicCodeLimitLock($userID)) {
        return [
            'success'   => false,
            'httpCode'  => 429,
            'errorCode' => 'DYNAMIC_LOCK_BUSY',
            'message'   => 'A change to one of your dynamic codes is being dealt with. Nothing was changed. Please try again in a moment.',
            'data'      => [],
        ];
    }
    $dynamicLockHeld  = true;
    $dynamicCodesHeld = dynamicQrCountHeldCodes($userID);
    // 🔗 And the short links of their web-link codes: the same choice covers them.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $webLinksHeld     = webLinkCountWorking($userID);
    $dynamicReady     = dynamicQrUpgrade0011Ready();
    $dynamicRefusal   = null;
    if ($dynamicCodesHeld === null || $webLinksHeld === null) {
        $dynamicRefusal = [
            'success'   => false,
            'httpCode'  => 503,
            'errorCode' => 'SERVICE_UNAVAILABLE',
            'message'   => 'Your dynamic codes and short links could not be read, so your account was NOT erased. Please try again later.',
            'data'      => [],
        ];
    } elseif ($dynamicCodesHeld > 0 && !$dynamicReady) {
        $dynamicRefusal = [
            'success'   => false,
            'httpCode'  => 503,
            'errorCode' => 'UPGRADE_WAITING',
            'message'   => 'Your account cannot be erased until a site update is finished, because you have dynamic codes. Nothing was changed. Please try again later.',
            'data'      => [],
        ];
    }
    if ($dynamicRefusal !== null) {
        releaseDynamicCodeLimitLock($userID);
        return $dynamicRefusal;
    }
    $erasedAtTime = time();

    $db                  = getDB();
    $erasedCodeIds       = [];
    $transactionStarted  = false;
    $conflictDuringErase = false;
    $adminRefusedDuringErase = false;
    $passwordChangedDuringErase = false;

    try {
        // 🗓️ #232: what they chose goes too, once upgrade 0047 has the column.
        //    Asked before the transaction, so it does not fix what that sees.
        $clearKeepDays = '';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
        if (qrSiteCopyColumnReady()) {
            $clearKeepDays = '`codeKeepDays` = NULL, ';
        }
        // 🎫 #237: is there a table of emailed sign-in requests (upgrade 0005)?
        //    When that cannot be told, yes: the statement then fails and
        //    nothing is erased, rather than an address being left behind.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
        $signInRequestsReady = (recordColumnReady('tblEmailSignInRequests', 'requestIP') !== false);
        // 🗓️ ...and the dates of upgrade 0062, asked now for the same reason
        //    (recordColumnReady() remembers the answers).
        $sessionsRemovedAt = recordDetailsRemovedSql('tblUserSessions');
        recordLinkEndSql('tblPasswordResets', 'account_erased');
        recordColumnReady('tblLinkTrust', 'removedAt');
        recordColumnReady('tblUserOAuth', 'endedAt');
        recordColumnReady('tblAPIRetryLabels', 'activeLabel');
        $keysOffPiece = recordKeyOffSql('account_erased');
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_activity_log.php';
        $activityRemovedAt = recordDetailsRemovedSql('tblActivityLog');
        $errorRemovedAt    = recordDetailsRemovedSql('tblErrorLog');

        // 🧽 #237: from here on this request writes no internet address or
        //    browser name (a fault below, account_erased, switch-off lines,
        //    anything later), so no line puts back what is emptied. Undone
        //    below when the account is not erased after all.
        activityLogOmitVisitorDetails(true);

        $db->begin_transaction();
        $transactionStarted = true;

        // 🔒 Final review I-1 (2026-11-25): the password was checked above,
        //    outside any lock (the check is slow on purpose). Lock the account
        //    row now and require the stored password to be EXACTLY the one
        //    that was checked. If a password reset or change landed in
        //    between, the person who typed the OLD password must not be able
        //    to erase the account: nothing is changed and they are told so.
        //    The account row is the first thing locked, the same order as a
        //    reset, so the two never wait for each other in a circle.
        $lockStmt = dbQuery(
            'SELECT `passwordHash`, `status`, `email` FROM `tblUsers` WHERE `userID` = ? LIMIT 1 FOR UPDATE',
            'i',
            [$userID]
        );
        $lockedRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!is_array($lockedRow) || (string) $lockedRow['status'] === 'deleted') {
            $conflictDuringErase = true;
            throw new \RuntimeException('cuercode_erase_conflict');
        }

        $storedNow = '';
        if ($lockedRow['passwordHash'] !== null) {
            $storedNow = (string) $lockedRow['passwordHash'];
        }

        if (!hash_equals($storedHash, $storedNow)) {
            $passwordChangedDuringErase = true;
            throw new \RuntimeException('cuercode_erase_conflict');
        }

        // 👤 Anonymize tblUsers PII in place (re-checks status != 'deleted'
        // and the checked password in the SAME statement - a concurrent
        // double-erase, or a password changed meanwhile, affects 0 rows).
        $anonymizeStmt = dbQuery(
            "UPDATE `tblUsers` SET "
            . "`email` = ?, "
            . "`displayName` = 'Deleted user', "
            . "`firstName` = NULL, "
            . "`lastName` = NULL, "
            . "`avatarPath` = NULL, " . $clearKeepDays
            . "`passwordHash` = NULL, "
            . "`status` = 'deleted', "
            . "`erasedAt` = NOW(), "
            . "`failedLoginCount` = 0, "
            . "`lockedUntil` = NULL "
            . "WHERE `userID` = ? AND `status` != 'deleted' AND `passwordHash` = ? "
            // 🛡️ Check and erase in ONE statement: if the account was made a
            // Global Admin after the check above, no row is changed.
            . 'AND ' . adminSqlNotGlobalAdminCondition(),
            'sis',
            [$anonymizedEmail, $userID, $storedHash]
        );
        $anonymized = ($anonymizeStmt->affected_rows === 1);
        $anonymizeStmt->close();

        if (!$anonymized) {
            // 🔎 Zero rows changed: either the account was erased a moment
            // ago, or it became a Global Admin after the check above. Look
            // again to give the right refusal.
            $recheckStmt = dbQuery(
                'SELECT `roleID` FROM `tblUsers` WHERE `userID` = ? LIMIT 1',
                'i',
                [$userID]
            );
            $recheckRow = $recheckStmt->get_result()->fetch_assoc();
            $recheckStmt->close();

            if ($recheckRow !== null && adminRoleIsGlobalAdmin($recheckRow['roleID'])) {
                $adminRefusedDuringErase = true;
            } else {
                $conflictDuringErase = true;
            }
            throw new \RuntimeException('cuercode_erase_conflict');
        }

        // 🎫 Revoke ALL sessions (not merely the current one).
        $sessionsStmt = dbQuery(
            'UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `userID` = ? AND `revokedAt` IS NULL',
            'i',
            [$userID]
        );
        $sessionsStmt->close();
        // 🧽 #237: ...and take the internet address and browser name out of
        //    every one of them, ended earlier or just now. The records stay.
        $sessionDetailsStmt = dbQuery(
            'UPDATE `tblUserSessions` SET ' . $sessionsRemovedAt . '`ipAddress` = NULL, `userAgent` = NULL WHERE `userID` = ?',
            'i',
            [$userID]
        );
        $sessionDetailsStmt->close();

        // 🔑 Deactivate ALL API keys (soft-revoke, matching
        // revokeApiKeyForUser()'s own convention - never a hard delete).
        $keysStmt = dbQuery(
            'UPDATE `tblAPIKeys` SET ' . $keysOffPiece . '`isActive` = 0 WHERE `userID` = ? AND `isActive` = 1',
            'i',
            [$userID]
        );
        $keysStmt->close();
        // 🧽 #237: the names they gave their keys go (a name can say who they
        //    are). A second statement, so a key switched off long ago keeps
        //    that state and only loses its name.
        $keyNamesStmt = dbQuery('UPDATE `tblAPIKeys` SET `apiKeyName` = NULL WHERE `userID` = ?', 'i', [$userID]);
        $keyNamesStmt->close();

        // 🔗 End ALL linked sign-ins and passkeys and empty the identity in
        //    them (Codex C3 finding 2, 2026-11-25: passkeys had been left
        //    behind). The bare records stay (#237, decision 0121).
        recordForgetSignIns($userID, 'account_erased');

        // 🎫 ...and end every emailed link of the account: password reset,
        // email check and emailed sign-in. The records stay, used up or
        // cancelled, without the visitor's address and browser (#237).
        recordEndAccountLinks($userID, $signInRequestsReady);

        // 📧 ...and stop any email still WAITING to go to the erased address
        // (queued, or given up but still able to be re-sent): it is marked skipped, and its
        // link, name and address are removed. An email being sent at this
        // very moment is left to finish; already-sent emails are removed by
        // the queue's normal clean-up.
        // Records of emails already sent, and the activity log's email
        // entries, lose the address too (accountEraseEmailRecords()).
        accountEraseEmailRecords((string) $lockedRow['email'], $anonymizedEmail, 'Account erased before this email was sent');

        // 🧽 #237: the internet address and browser name in the activity log
        //    lines of this account, or about it.
        activityLogForgetVisitor($userID, $activityRemovedAt);
        // 🧽 ...and in its error log lines, with the request headers.
        errorLogForgetVisitor($userID, $errorRemovedAt);

        // 📚 Every code of this account, saved or not, is set aside and its
        //    CONTENT blanked here, in the same transaction. The picture
        //    files are removed after the commit.
        $erasedCodeIds = accountEraseCodeContent($userID, $dynamicReady);

        // 🔗 Decision 0050: every dynamic code records the deletion and the
        // member's choice (and loses its earlier destination copy and its
        // pictures). In this same transaction: all of it, or none.
        if ($dynamicReady) {
            dynamicQrMarkOwnerErased($userID, $dynamicCodesChoice, $erasedAtTime);
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackError) {
                // 🛡️ Best-effort - a failed rollback cannot make the
                // already-caught failure any worse; logged below either way.
            }
        }
        // 🧽 Nothing was erased, so lines are written in full again.
        if (function_exists('activityLogOmitVisitorDetails')) {
            activityLogOmitVisitorDetails(false);
        }

        if ($adminRefusedDuringErase) {
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'GLOBAL_ADMIN_CANNOT_ERASE',
                'message'   => 'This account is a Global Admin, so it cannot be deleted here. Its admin access must be removed first, by another Global Admin or on the server command line.',
                'data'      => [],
            ];
        }

        if ($passwordChangedDuringErase) {
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'PASSWORD_CHANGED_MEANWHILE',
                'message'   => 'Your password was changed while this was being handled, so your account was NOT erased. Please sign in again and try once more.',
                'data'      => [],
            ];
        }

        if ($conflictDuringErase) {
            return [
                'success'   => false,
                'httpCode'  => 409,
                'errorCode' => 'ALREADY_ERASED',
                'message'   => 'This account has already been erased.',
                'data'      => [],
            ];
        }

        if (function_exists('logError')) {
            logError('error', 'Account erasure transaction failed', 'userID: ' . $userID . ' | ' . $e->getMessage());
        }

        return [
            'success'   => false,
            'httpCode'  => 500,
            'errorCode' => 'ERASE_FAILED',
            'message'   => 'Your account could not be erased. No changes were made - please try again or contact support.',
            'data'      => [],
        ];
    } finally {
        // 🔓 Let the member's dynamic-code lock go, whatever happened.
        if ($dynamicLockHeld) {
            releaseDynamicCodeLimitLock($userID);
        }
    }

    // ------------------------------------------------------------------
    // 🖼️ Step 2b: delete the avatar FILE from disk (file I/O only - never
    // part of the DB transaction above, best-effort/non-fatal exactly like
    // every other avatar-removal call site in this file).
    // ------------------------------------------------------------------
    deleteUserAvatarFiles($userID);

    // 🧹 The picture files of their codes (every file named for them, recorded
    //    or not), BEFORE Go2My.Link is called, so a slow or interrupted call
    //    cannot leave them behind. A file that
    //    cannot be removed keeps its path, is logged by record number, and is
    //    tried again by the every-minute job
    //    (dynamicQrRetryErasedPictureFiles()).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';

    foreach (array_chunk($erasedCodeIds, 500) as $idChunk) {
        dynamicQrRemovePictureFiles($idChunk);
    }

    // 🧹 Round-eleven review, Low 5 (#190): and the files of their dynamic
    //    codes' pictures, set aside in the transaction (best effort).
    if ($dynamicCodesHeld > 0) {
        dynamicQrRemoveOwnerPictureFiles($userID);
    }

    // ------------------------------------------------------------------
    // 🔗 Step 3 (decision 0050): switch a few codes that are due now off at
    // once (stopping at the first Go2My.Link cannot take) - all of them for
    // "switch off", and, whatever the choice, codes the member had already
    // switched off or that were never made (#190 Low 4: nothing to keep
    // working, so their destinations go now). The every-minute cron job does
    // the rest, so this can never undo or block the erasure.
    // ------------------------------------------------------------------
    if ($dynamicReady && $dynamicCodesHeld > 0) {
        try {
            dynamicQrApplyErasureSwitchOffs(array_merge($options, ['userId' => $userID, 'batch' => CUERCODE_ERASURE_SWITCH_OFF_AT_ONCE, 'stopAtFirstFailure' => true, 'timeBudget' => CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET]));
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('warning', 'Account erasure: switching dynamic codes off at once failed; the cron job will do it', 'userID: ' . $userID . ' | ' . get_class($e));
            }
        }
    }

    // ------------------------------------------------------------------
    // 📝 Step 4: PII-free audit log entry - userID (entityID) ONLY, never
    // the email/name that was just anonymized.
    // ------------------------------------------------------------------
    if (function_exists('logActivity')) {
        logActivity('account_erased', 'User erased their own account (anonymization)', 'user', $userID, ['dynamicCodes' => $dynamicCodesHeld, 'webLinkCodes' => $webLinksHeld, 'dynamicCodesChoice' => $dynamicCodesChoice]);
    }

    $dynamicSwitchOffAt = null;
    if ($dynamicCodesHeld > 0) {
        $dynamicSwitchOffAt = dynamicQrErasureDueAt($dynamicCodesChoice, $erasedAtTime);
    }
    $webLinksSwitchOffAt = null;
    if ($webLinksHeld > 0) {
        $webLinksSwitchOffAt = dynamicQrErasureDueAt($dynamicCodesChoice, $erasedAtTime);
    }

    return [
        'success'   => true,
        'httpCode'  => 200,
        'errorCode' => null,
        'message'   => 'Your account has been erased. You have been signed out.',
        'data'      => [
            'erased_at'     => apiDateTime(gmdate('Y-m-d H:i:s', $erasedAtTime)),
            'dynamic_codes' => [
                'count'         => $dynamicCodesHeld,
                'choice'        => $dynamicCodesChoice,
                'switch_off_at' => apiDateTime($dynamicSwitchOffAt),
            ],
            'web_link_codes' => [
                'count'         => $webLinksHeld,
                'choice'        => $dynamicCodesChoice,
                'switch_off_at' => apiDateTime($webLinksSwitchOffAt),
            ],
        ],
    ];
}

// ------------------------------------------------------------------------
// 🌐 handleAccountErase() - POST /api/v1/account/erase
// ------------------------------------------------------------------------

/**
 * 🌐 Handle POST /api/v1/account/erase
 *
 * Session-only (F-026 pattern), own-account-only (userID resolved server-
 * side, never from the request body), password-confirmed, and
 * confirmation-gated (`"confirm": true` required in the body on top of the
 * password). Ends the session on success via logoutCurrentUser().
 *
 * Request body: {"current_password": "...", "confirm": true, "dynamic_codes": "switch_off"}
 * ("dynamic_codes" is optional; decision 0050 - see eraseUserAccount())
 *
 * @param array $requestBody The parsed JSON request body.
 * @param array $auth        The router's authentication context.
 *
 * @return void (terminates via errorResponse()/successResponse())
 */
function handleAccountErase(array $requestBody, array $auth): void
{
    // 🔐 F-026 pattern: account erasure is session-only - refuse an
    // API-key-authenticated caller BEFORE touching anything else.
    if (!accountManagementAllowedFor($auth)) {
        errorResponse(
            'Account management requires an interactive session; API keys cannot manage the account.',
            403,
            'ACCOUNT_MANAGEMENT_FORBIDDEN'
        );
        return;
    }

    if (function_exists('resolveUserIdFromAuth')) {
        $currentUserId = resolveUserIdFromAuth($auth);
    } else {
        $currentUserId = null;
    }

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!isset($requestBody['current_password']) || !is_string($requestBody['current_password']) || trim($requestBody['current_password']) === '') {
        errorResponse('Field "current_password" is required.', 400, 'INVALID_REQUEST');
        return;
    }

    $currentPassword = $requestBody['current_password'];

    if (mb_strlen($currentPassword) > CUERCODE_PASSWORD_MAX_LENGTH) {
        errorResponse('Password field exceeds the maximum allowed length.', 400, 'INVALID_REQUEST');
        return;
    }

    // 🔐 Confirmation gate: an explicit boolean `true` is required - anything
    // else (absent, "true" string, 1, etc.) fails closed.
    $confirm = isset($requestBody['confirm']) && $requestBody['confirm'] === true;

    if (!$confirm) {
        errorResponse(
            'You must explicitly confirm this irreversible action by sending "confirm": true.',
            400,
            'CONFIRMATION_REQUIRED'
        );
        return;
    }

    // 🔗 Decision 0050: "dynamic_codes" - what happens to the member's dynamic
    // codes. Absent means "switch_off" (the default); anything else that is
    // not one of the five words is refused before anything is changed.
    $dynamicCodesChoice = 'switch_off';
    if (array_key_exists('dynamic_codes', $requestBody)) {
        $dynamicCodesChoice = $requestBody['dynamic_codes'];
        if (!is_string($dynamicCodesChoice)) {
            errorResponse('Field "dynamic_codes" must be one of: switch_off, keep_30_days, keep_90_days, keep_1_year, keep_forever.', 400, 'INVALID_DYNAMIC_CODES_CHOICE');
            return;
        }
    }

    $result = eraseUserAccount($currentUserId, $currentPassword, $confirm, $dynamicCodesChoice);

    if (!$result['success']) {
        errorResponse($result['message'], $result['httpCode'], (string) $result['errorCode']);
        return;
    }

    // 🚪 End the session now that the account has been anonymized - every
    // session row was already revoked inside eraseUserAccount()'s
    // transaction, so this call's own UPDATE affects 0 rows; its real job
    // here is clearing THIS request's $_SESSION token and regenerating the
    // PHP session id so the browser is left in a genuinely logged-out state.
    if (function_exists('logoutCurrentUser')) {
        logoutCurrentUser();
    }

    successResponse($result['data'], $result['message'], $result['httpCode']);
}
