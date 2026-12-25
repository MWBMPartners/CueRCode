<?php
/**
 * ==============================================================================
 * 📚 CueRCode - Saved-Codes API (Epic E3 stage 2a, #52/#24, B-001/B-002)
 * ==============================================================================
 *
 * Path: _functions/fn_api_qrcodes.php
 *
 * The FIRST ownership-scoped resource surface in CueRCode: lets an
 * authenticated user claim a previously-generated QR code into their account
 * (POST /save), list/inspect their own saved codes (GET /qrcodes,
 * GET /qrcodes/{uuid}), edit them (PATCH /qrcodes/{uuid}), and remove them
 * (DELETE /qrcodes/{uuid}). Every single-object route re-fetches the row and
 * checks ownership BEFORE any read/mutate/delete - see the "IDOR posture"
 * section below and SECURITY.md for the audit this stage's routes underwent.
 *
 * Endpoints handled:
 *   - POST   /api/v1/save              -> handleSaveQRCode()
 *   - GET    /api/v1/qrcodes           -> handleListQRCodes()
 *   - GET    /api/v1/qrcodes/{uuid}    -> handleQrCodeItem() -> handleGetQRCode()
 *   - PATCH  /api/v1/qrcodes/{uuid}    -> handleQrCodeItem() -> handlePatchQRCode()
 *   - DELETE /api/v1/qrcodes/{uuid}    -> handleQrCodeItem() -> handleDeleteQRCode()
 *
 * (The router matches a route PATTERN, not a pattern+method pair - see
 * public_html/api/v1/index.php - so GET/PATCH/DELETE on the same
 * "qrcodes/{uuid}" pattern share ONE route table entry and ONE handler,
 * handleQrCodeItem(), which reads $_SERVER['REQUEST_METHOD'] and delegates to
 * the method-specific function. This mirrors handleBulkGenerate()'s existing
 * convention of a router-facing handler that does its own body/context reads.)
 *
 * IDOR posture (the whole point of this stage - see SECURITY.md):
 *   - EVERY route resolves the caller's userID from the SERVER-SIDE
 *     session/API-key identity ONLY (resolveUserIdFromAuth(), fn_features.php)
 *     - never from a client-supplied field. There is no "userID" the caller
 *       can pass in a request body/query string that has any effect here.
 *   - EVERY single-object route (GET/PATCH/DELETE one uuid, and /save's
 *     claim-or-update branch) re-fetches the row via fetchQrCodeRowByUuid()
 *     and checks ownership via the qrCodeIs*By() pure predicates below BEFORE
 *     any read/mutate/delete - there is no code path that trusts a prior
 *     check or a cached result.
 *   - A code that is NOT owned by the caller AND NOT public is reported as
 *     404 NOT_FOUND, never 403 - a 403 would confirm the UUID exists and
 *     belongs to someone else (existence disclosure / enumeration surface).
 *   - GET /qrcodes (the list) NEVER accepts an "isPublic passthrough" for
 *     other users' rows - the WHERE clause is unconditionally
 *     `userID = <caller>`, full stop; there is no filter that widens it.
 *   - /save is additionally guarded against CLAIM-HIJACKING: a code already
 *     owned by a DIFFERENT user cannot be "re-saved" by the caller (also
 *     404, not a 409/403, for the same non-disclosure reason above).
 *
 * Public-code policy (owner/design decision, see DEV_NOTES.md):
 *   - A newly-saved code defaults to isPublic=0 (private) unless the caller
 *     explicitly passes is_public=true - opt-in, not opt-out.
 *   - isPublic=1 grants READ access (GET /qrcodes/{uuid}, GET /download/{uuid})
 *     to ANY authenticated caller, not just the owner. It NEVER grants write
 *     access - PATCH/DELETE always require true ownership regardless of the
 *     isPublic flag (qrCodeIsWritableBy() ignores isPublic entirely).
 *
 * Soft-delete decision (owner/design decision, see DEV_NOTES.md/SECURITY.md):
 *   - DELETE sets `deletedAt` rather than removing the row, which preserves
 *     an audit trail. #232: since there is no undo, what the code contained
 *     and its picture are removed at once (codeRetentionDeleteSaved()); only
 *     a bare record (number, id, type, format, dates) stays. Every query in this file filters `deletedAt IS NULL`,
 *     so a soft-deleted code is invisible to list/get/patch/delete/download
 *     and does NOT count against the caller's saved_codes plan limit.
 *
 * Concurrency posture - the saved_codes plan-limit TOCTOU fix (SECURITY.md
 * F-023, HIGH, closed 2026-07-10):
 *   - `POST /save`'s plan-limit CHECK (countSavedQrCodesForUser() vs.
 *     limitFor('saved_codes', ...)) and the claim UPDATE that follows it are
 *     NOT independent statements any more for a genuinely new claim - they
 *     are serialised, per caller, by a MySQL SESSION advisory lock
 *     (acquireSaveLimitLock()/releaseSaveLimitLock() below). Without this,
 *     N truly-concurrent /save requests for N DIFFERENT unclaimed UUIDs from
 *     the SAME user could each pass the count check before any claim
 *     landed, blowing straight past the caller's plan cap - proven live
 *     against a scratch database: 5 parallel OS processes took a cap-2 user
 *     to 6 saved codes (see SECURITY.md F-023 for the full before/after
 *     evidence). The pre-existing `UPDATE ... WHERE (userID IS NULL OR
 *     userID = ?)` guard only ever stopped two requests racing for the SAME
 *     qrID - it does nothing when the qrIDs differ, which is exactly the
 *     gap this closes.
 *   - A transaction + `SELECT ... FOR UPDATE` would NOT have fixed this: the
 *     row being claimed is, at SELECT time, owned by NOBODY
 *     (`userID IS NULL`), so there is no row yet "belonging" to this user's
 *     future claim for row-level locking to lock against (a phantom-row
 *     problem - InnoDB can only lock rows that already match a WHERE
 *     predicate at lock time, and this user's claim doesn't match any row
 *     until AFTER the race is already lost).
 *   - `GET_LOCK()` returning 0 (timeout) or NULL (error) fails SAFE: the
 *     request is rejected with `429 SAVE_LOCK_BUSY` + a `Retry-After` header
 *     rather than proceeding unserialised, which would silently reopen the
 *     exact race this fix exists to close.
 *
 * @package     CueRCode
 * @subpackage  API
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2 (Epic E3 stage 2a, #52/#24)
 * @see         fn_features.php      - limitFor('saved_codes', ...), resolveUserIdFromAuth()
 * @see         fn_api_download.php  - handleDownload() ownership hardening (this stage)
 * @see         fn_api_generate.php  - buildCustomizationFromRequest(), validateCustomization()
 * @see         fn_qr_generate.php   - saveQRToFile(), the original generation pipeline this
 *                                     file's regenerateQrOutputForPatch() mirrors for a PATCH
 * @see         SECURITY.md          - the IDOR audit recorded for this stage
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

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/**
 * @var string UUID v4 format regex - IDENTICAL pattern to fn_api_download.php's
 * inline check (kept in sync deliberately; see isValidQrUuid()).
 */
// 🕰️ Dates in API answers (RFC 3339): apiDateTime(), apiDateFields().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_dates.php';
// 🙈 logErrorKind(): a failure is logged by its kind, never its message.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_log_mask.php';

if (!defined('CUERCODE_QR_UUID_REGEX')) {
    define('CUERCODE_QR_UUID_REGEX', '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i');
}

/** @var int Maximum length of a saved code's caller-supplied label (matches tblQRCodes.qrLabel VARCHAR(150)). */
if (!defined('CUERCODE_QRCODES_MAX_LABEL_LEN')) {
    define('CUERCODE_QRCODES_MAX_LABEL_LEN', 150);
}

/** @var int Default page size for GET /qrcodes when ?per_page= is absent/invalid. */
if (!defined('CUERCODE_QRCODES_DEFAULT_PER_PAGE')) {
    define('CUERCODE_QRCODES_DEFAULT_PER_PAGE', 20);
}

/** @var int Hard cap on ?per_page= regardless of what the caller requests. */
if (!defined('CUERCODE_QRCODES_MAX_PER_PAGE')) {
    define('CUERCODE_QRCODES_MAX_PER_PAGE', 100);
}

/** @var int Maximum length of the ?type= filter (matches tblQRCodeTypes.typeName VARCHAR(100)). */
if (!defined('CUERCODE_QRCODES_MAX_TYPE_FILTER_LEN')) {
    define('CUERCODE_QRCODES_MAX_TYPE_FILTER_LEN', 100);
}

/**
 * @var string Prefix for the per-user MySQL advisory lock name used to
 * serialise the `saved_codes` plan-limit check + claim (SECURITY.md F-023 -
 * closes a TOCTOU race; see acquireSaveLimitLock()/releaseSaveLimitLock()
 * and handleSaveQRCode() below). The full lock name is this prefix
 * concatenated with the caller's userID (e.g. "cuercode_save:42") - well
 * under MySQL's 64-character GET_LOCK() name limit for any realistic
 * userID.
 */
if (!defined('CUERCODE_SAVE_LOCK_NAME_PREFIX')) {
    define('CUERCODE_SAVE_LOCK_NAME_PREFIX', 'cuercode_save:');
}

/**
 * @var int Seconds GET_LOCK() will wait for the per-user save-limit lock
 * before giving up (returning 0). Kept short - the critical section it
 * guards is a handful of fast, indexed queries, never anything slow.
 */
if (!defined('CUERCODE_SAVE_LOCK_TIMEOUT_SECONDS')) {
    define('CUERCODE_SAVE_LOCK_TIMEOUT_SECONDS', 5);
}

/**
 * @var int Retry-After header value (seconds) sent with the 429 response
 * when GET_LOCK() times out - a short backoff, since lock contention on
 * this critical section is expected to clear in well under a second.
 */
if (!defined('CUERCODE_SAVE_LOCK_RETRY_AFTER_SECONDS')) {
    define('CUERCODE_SAVE_LOCK_RETRY_AFTER_SECONDS', 2);
}

// ==============================================================================
// 🧮 Pure helpers (no DB, no I/O) - unit-testable in isolation
// ==============================================================================

// ------------------------------------------------------------------------
// 🆔 isValidQrUuid() - UUID v4 shape check
// ------------------------------------------------------------------------

/**
 * 🆔 Validate that a string is a well-formed UUID v4.
 *
 * @param string $uuid The candidate UUID string.
 *
 * @return bool True if it matches the UUID v4 shape.
 */
function isValidQrUuid(string $uuid): bool
{
    return preg_match(CUERCODE_QR_UUID_REGEX, $uuid) === 1;
}

// ------------------------------------------------------------------------
// 🔐 qrCodeIsReadableBy() / qrCodeIsWritableBy() / qrCodeIsDownloadableBy()
//    - the single source of truth for every ownership decision in this file
//    (and, via qrCodeIsDownloadableBy(), fn_api_download.php).
// ------------------------------------------------------------------------

/**
 * 🔐 Is a QR code record readable (GET /qrcodes/{uuid}) by the given caller?
 *
 * @param int|null $ownerUserId  The row's userID (null = never claimed/saved).
 * @param bool     $isPublic     The row's isPublic flag.
 * @param int|null $callerUserId The resolved caller identity (null = could not
 *                                be resolved from the auth context - treated
 *                                as "nobody", never as a wildcard match).
 *
 * @return bool True if readable.
 */
function qrCodeIsReadableBy(?int $ownerUserId, bool $isPublic, ?int $callerUserId): bool
{
    if ($isPublic) {
        return true;
    }

    return $ownerUserId !== null && $callerUserId !== null && $ownerUserId === $callerUserId;
}

/**
 * 🔐 Is a QR code record writable (PATCH/DELETE, and the "claim" branch of
 * /save) by the given caller? isPublic is DELIBERATELY irrelevant here - a
 * public code is readable by anyone but writable ONLY by its true owner.
 *
 * @param int|null $ownerUserId  The row's userID (null = unclaimed - nobody owns it yet).
 * @param int|null $callerUserId The resolved caller identity.
 *
 * @return bool True if writable.
 */
function qrCodeIsWritableBy(?int $ownerUserId, ?int $callerUserId): bool
{
    return $ownerUserId !== null && $callerUserId !== null && $ownerUserId === $callerUserId;
}

/**
 * 🔐 Is a QR code record downloadable (GET /download/{uuid}) by the given caller?
 *
 * A code that is not saved but records who made it (#228) is downloadable by
 * that account only. An UNCLAIMED, anonymously made code (both null - or one
 * made before upgrade 0046) has no owner whose privacy could be violated, so
 * it remains downloadable by any AUTHENTICATED caller - this preserves the
 * pre-existing generate -> download flow (see fn_api_download.php's docblock).
 * Once a code IS claimed (ownerUserId !== null), the normal
 * owner-or-public rule applies.
 *
 * @param int|null $ownerUserId  The row's userID.
 * @param bool     $isPublic     The row's isPublic flag.
 * @param int|null $callerUserId The resolved caller identity.
 * @param int|null $makerUserId  The row's madeByUserID (null = made anonymously).
 *
 * @return bool True if downloadable.
 */
function qrCodeIsDownloadableBy(?int $ownerUserId, bool $isPublic, ?int $callerUserId, ?int $makerUserId = null): bool
{
    if ($ownerUserId === null) {
        // 👤 #228: not saved yet, but made by an account: that account only.
        if ($makerUserId !== null && !$isPublic) {
            return $callerUserId !== null && $callerUserId === $makerUserId;
        }
        return true;
    }

    if ($isPublic) {
        return true;
    }

    return $callerUserId !== null && $callerUserId === $ownerUserId;
}

// ------------------------------------------------------------------------
// 🏷️ validateQrLabelInput() - Sanitise/validate the "label" request field
// ------------------------------------------------------------------------

/**
 * 🏷️ Validate a caller-supplied "label" field (POST /save, PATCH /qrcodes/{uuid}).
 *
 * An explicit empty string clears the label (treated identically to null).
 * A field that was never present in the request body at all (isProvided=false)
 * means "leave the existing value untouched" - distinguished from an explicit
 * null (which means "clear it").
 *
 * @param mixed $rawLabel   The raw value from the request body (any type).
 * @param bool  $isProvided Whether the "label" key was present in the request
 *                          body at all (array_key_exists(), not isset() - a
 *                          caller sending `"label": null` must still count as
 *                          "provided").
 *
 * @return array{valid: bool, value: string|null, provided: bool, error: string|null}
 */
function validateQrLabelInput(mixed $rawLabel, bool $isProvided): array
{
    if (!$isProvided) {
        return ['valid' => true, 'value' => null, 'provided' => false, 'error' => null];
    }

    if ($rawLabel === null) {
        return ['valid' => true, 'value' => null, 'provided' => true, 'error' => null];
    }

    if (!is_string($rawLabel)) {
        return [
            'valid'    => false,
            'value'    => null,
            'provided' => true,
            'error'    => 'Field "label" must be a string or null.',
        ];
    }

    $trimmed = trim($rawLabel);

    if ($trimmed === '') {
        // 🧹 An explicit empty string clears the label (same as null).
        return ['valid' => true, 'value' => null, 'provided' => true, 'error' => null];
    }

    if (mb_strlen($trimmed) > CUERCODE_QRCODES_MAX_LABEL_LEN) {
        return [
            'valid'    => false,
            'value'    => null,
            'provided' => true,
            'error'    => 'Field "label" is too long. Maximum ' . CUERCODE_QRCODES_MAX_LABEL_LEN . ' characters.',
        ];
    }

    return ['valid' => true, 'value' => $trimmed, 'provided' => true, 'error' => null];
}

// ------------------------------------------------------------------------
// 🔎 sanitizeQrTypeFilter() - Normalise the ?type= list filter
// ------------------------------------------------------------------------

/**
 * 🔎 Normalise the optional "?type=" query filter for GET /qrcodes.
 *
 * @param mixed $rawType The raw query parameter value (any type).
 *
 * @return string|null Lower-cased, trimmed, length-capped filter value, or
 *                      null when absent/blank/non-string (no filter applied).
 */
function sanitizeQrTypeFilter(mixed $rawType): ?string
{
    if (!is_string($rawType)) {
        return null;
    }

    $trimmed = strtolower(trim($rawType));

    if ($trimmed === '') {
        return null;
    }

    return mb_substr($trimmed, 0, CUERCODE_QRCODES_MAX_TYPE_FILTER_LEN);
}

// ------------------------------------------------------------------------
// 📄 clampPaginationParams() - Pure pagination-parameter clamp
// ------------------------------------------------------------------------

/**
 * 📄 Clamp raw page/per_page query values into safe, bounded integers.
 *
 * @param mixed $rawPage    The raw "?page=" value (any type).
 * @param mixed $rawPerPage The raw "?per_page=" value (any type).
 * @param int   $defaultPerPage Fallback per_page when absent/invalid/non-positive.
 * @param int   $maxPerPage     Hard ceiling on per_page.
 *
 * @return array{page: int, per_page: int, offset: int}
 */
function clampPaginationParams(
    mixed $rawPage,
    mixed $rawPerPage,
    int $defaultPerPage = CUERCODE_QRCODES_DEFAULT_PER_PAGE,
    int $maxPerPage = CUERCODE_QRCODES_MAX_PER_PAGE
): array {
    $page = (int) $rawPage;
    if ($page < 1) {
        $page = 1;
    }

    $perPage = (int) $rawPerPage;
    if ($perPage < 1) {
        $perPage = $defaultPerPage;
    }
    if ($perPage > $maxPerPage) {
        $perPage = $maxPerPage;
    }

    return [
        'page'     => $page,
        'per_page' => $perPage,
        'offset'   => ($page - 1) * $perPage,
    ];
}

// ==============================================================================
// 🗄️ DB-touching helpers
// ==============================================================================

/**
 * 🗓️ The keepUntil column for a SELECT on tblQRCodes. Before upgrade 0047
 *    adds it nothing is deleted by date, so it is then NULL: until deleted.
 *
 * @param string $alias The table's name or alias in that SELECT
 * @return string
 */
function qrKeepColumnsSql(string $alias = 'q'): string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
    if (!qrSiteCopyColumnReady()) {
        return 'NULL AS `keepUntil`, ';
    }

    return '`' . $alias . '`.`keepUntil`, ';
}

// ------------------------------------------------------------------------
// 🔎 fetchQrCodeRowByUuid() - The ONE lookup every single-object route uses
// ------------------------------------------------------------------------

/**
 * 🔎 Fetch a tblQRCodes row (joined to its type name) by UUID.
 *
 * Every route in this file that operates on a single object
 * (GET/PATCH/DELETE /qrcodes/{uuid}, POST /save) calls this EXACT function -
 * there is no second, divergent lookup path anywhere in this file, so a
 * future change to the ownership/soft-delete filtering only has to happen
 * once, here.
 *
 * @param string $uuid The QR code's UUID v4 (already format-validated by the caller).
 *
 * @return array|null The row (qrID, qrUUID, qrTypeID, typeName, qrPayload,
 *                     qrOptions, qrOutputFormat, qrFilePath, qrFileSize,
 *                     userID, isPublic, qrLabel, downloadCount, createdAt,
 *                     updatedAt, keepUntil, externalRef), or null if not found /
 *                     soft-deleted / DB unavailable. Once upgrade 0047 is
 *                     there, also contentSealed and contentKeyID: the row is returned AS
 *                     STORED, so deleting never needs a key. A caller that
 *                     reads the contents opens it with contentStoreOpenRow().
 */
function fetchQrCodeRowByUuid(string $uuid): ?array
{
    if (!function_exists('dbQuery')) {
        return null;
    }

    // 👤 #228: the maker, once upgrade 0046 has added the column.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $makerColumn = '';
    if (qrMadeByColumnReady()) {
        $makerColumn = '`q`.`madeByUserID`, ';
    }

    // 🔐 #225: the sealed form's columns, once upgrade 0047 has added them.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    $contentColumns = contentStoreSelectSql('q') . qrKeepColumnsSql();
    // 🔖 The app's own reference, once upgrade 0064 has added it. Only for the
    //    account that made or saved the code: no answer to anybody else has it.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $contentColumns .= appReferenceSelectSql('q');

    try {
        $stmt = dbQuery(
            // 🔤 Round-nine review, Info 8: every name back-quoted, aliases too.
            'SELECT `q`.`qrID`, `q`.`qrUUID`, `q`.`qrTypeID`, `t`.`typeName`, `q`.`qrPayload`, '
            . '`q`.`qrOptions`, `q`.`qrOutputFormat`, `q`.`qrFilePath`, `q`.`qrFileSize`, '
            . $makerColumn . $contentColumns . '`q`.`apiKeyID`, `q`.`userID`, `q`.`isPublic`, `q`.`qrLabel`, `q`.`downloadCount`, '
            . '`q`.`createdAt`, `q`.`updatedAt`, '
            . '(SELECT COUNT(*) FROM `tblQRRedirects` /* any kind of link */ AS `r` WHERE `r`.`qrID` = `q`.`qrID`) AS `linkedDynamicCodes` '
            . 'FROM `tblQRCodes` AS `q` '
            . 'LEFT JOIN `tblQRCodeTypes` AS `t` ON `q`.`qrTypeID` = `t`.`typeID` '
            . 'WHERE `q`.`qrUUID` = ? AND `q`.`deletedAt` IS NULL '
            . 'LIMIT 1',
            's',
            [$uuid]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Saved QR code lookup by UUID failed', $e->getMessage());
        }
        return null;
    }
}

// ------------------------------------------------------------------------
// 🔢 countSavedQrCodesForUser() - Live count backing the saved_codes limit
// ------------------------------------------------------------------------

/**
 * 🔢 Count a user's currently-saved (non-soft-deleted) QR codes.
 *
 * @param int $userId The tblUsers.userID to count for.
 *
 * @return int The live count (0 if the DB is unavailable or the query fails -
 *             fail-open on the COUNT itself; the actual save is still gated
 *             by limitFor() afterwards, so a transient count failure cannot
 *             grant an unbounded save - worst case it under-counts by one
 *             request, not indefinitely).
 */
function countSavedQrCodesForUser(int $userId): int
{
    if (!function_exists('dbQuery')) {
        return 0;
    }

    try {
        $stmt = dbQuery(
            'SELECT COUNT(*) AS `savedCount` FROM `tblQRCodes` WHERE `userID` = ? AND `deletedAt` IS NULL',
            'i',
            [$userId]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row !== null && isset($row['savedCount'])) {
            return (int) $row['savedCount'];
        }

        return 0;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Saved QR code count failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
        return 0;
    }
}

// ------------------------------------------------------------------------
// 🔒 acquireSaveLimitLock() / releaseSaveLimitLock() - Per-user MySQL
//    advisory lock serialising the saved_codes count-check + claim
//    (SECURITY.md F-023 - closes the TOCTOU race documented in this file's
//    header docblock and in handleSaveQRCode() below).
// ------------------------------------------------------------------------

/**
 * 🔒 Acquire a per-user MySQL SESSION advisory lock guarding the
 * `saved_codes` plan-limit count-check + claim critical section.
 *
 * WHY an advisory lock and not a transaction + `SELECT ... FOR UPDATE`: the
 * code being claimed is, at SELECT time, owned by NOBODY (`userID IS
 * NULL`) - row-level locking can only lock rows that already match a WHERE
 * predicate, so there is no row yet "belonging" to this user's future claim
 * to lock against (a phantom-row problem). A per-user advisory lock instead
 * serialises the ENTIRE check+claim critical section for one user,
 * regardless of which qrID(s) are involved - exactly the property needed:
 * N concurrent /save calls for N DIFFERENT unclaimed UUIDs from the SAME
 * user must not all pass the count check before any claim lands.
 *
 * `GET_LOCK()`/`RELEASE_LOCK()` are SESSION- (connection-)scoped in MySQL.
 * `dbQuery()` -> `getDB()` (`_includes/db_connect.php`) returns the SAME
 * cached `mysqli` connection for the lifetime of one PHP request (a static
 * variable, not a fresh connection per call), so the lock acquired here,
 * the count-check, the claim UPDATE, and `releaseSaveLimitLock()` below all
 * run on that ONE connection - never split across two different sessions,
 * which would make the lock meaningless.
 *
 * Nested-safe: MySQL (5.7.5+) allows one session to hold multiple
 * DIFFERENT named locks simultaneously without releasing an existing one,
 * and re-acquiring the SAME name from the SAME session that already holds
 * it succeeds immediately (still released by a single RELEASE_LOCK() call -
 * not reference-counted). This codebase never calls
 * acquireSaveLimitLock() re-entrantly, but the property holds regardless.
 *
 * @param int $userId The tblUsers.userID to lock (one advisory lock per user).
 *
 * @return bool True if the lock was acquired within
 *              CUERCODE_SAVE_LOCK_TIMEOUT_SECONDS; false on timeout
 *              (another /save for this SAME user is already mid-flight) or
 *              on any DB error - FAIL SAFE: the caller must NOT proceed
 *              unserialised when this returns false.
 *
 * @see https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_get-lock
 */
function acquireSaveLimitLock(int $userId): bool
{
    if (!function_exists('dbQuery')) {
        return false;
    }

    $lockName = CUERCODE_SAVE_LOCK_NAME_PREFIX . $userId;

    try {
        $lockStmt = dbQuery(
            'SELECT GET_LOCK(?, ?) AS `lockResult`',
            'si',
            [$lockName, CUERCODE_SAVE_LOCK_TIMEOUT_SECONDS]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Save-limit advisory lock acquisition failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
        return false;
    }

    // 📌 GET_LOCK() returns 1 (acquired), 0 (timeout), or NULL (error) -
    // ANYTHING other than a genuine 1 is treated as "not acquired."
    return $lockRow !== null && isset($lockRow['lockResult']) && (int) $lockRow['lockResult'] === 1;
}

/**
 * 🔓 Release the per-user advisory lock acquired by acquireSaveLimitLock().
 *
 * Best-effort by design: a failure to release is logged but never thrown,
 * and never leaves the lock stuck - the lock is connection-scoped, and
 * MySQL automatically releases ALL of a session's advisory locks the moment
 * that connection closes (i.e. at the end of this PHP request, whether via
 * a normal return OR `exit()` inside errorResponse()/successResponse()), so
 * a release failure here cannot leave the lock held indefinitely for
 * future requests.
 *
 * @param int $userId The SAME tblUsers.userID passed to acquireSaveLimitLock().
 *
 * @return void
 */
function releaseSaveLimitLock(int $userId): void
{
    if (!function_exists('dbQuery')) {
        return;
    }

    $lockName = CUERCODE_SAVE_LOCK_NAME_PREFIX . $userId;

    try {
        $releaseStmt = dbQuery('SELECT RELEASE_LOCK(?) AS `releaseResult`', 's', [$lockName]);
        $releaseStmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'Save-limit advisory lock release failed', 'userID: ' . $userId . ' | ' . $e->getMessage());
        }
    }
}

// ------------------------------------------------------------------------
// 📄 qrPatchDrawnLayout() - a PATCH records only the PDF layout it draws
//    (#197)
// ------------------------------------------------------------------------

/** @var string What a PATCH answers when it could not redraw a print layout (#197). */
if (!defined('CUERCODE_QR_PATCH_LAYOUT_NOTE')) {
    define('CUERCODE_QR_PATCH_LAYOUT_NOTE', 'Changing a saved code redraws a PDF in the Standard layout only, so this code is now a Standard PDF and is recorded as one. To get the accessible, tactile or label-sheet layout, make the code again with POST /generate.');
}

/**
 * 📄 The customisation a PATCH keeps, saying only what it really drew (#197).
 *
 * regenerateQrOutputForPatch() draws every PDF in the Standard layout (the
 * accessible, tactile and label-sheet layouts need the original typed
 * details for their caption, which are not kept). Before this, a code made
 * in, say, the tactile layout and then restyled was drawn Standard but still
 * recorded as tactile. Now:
 *   - a PDF is recorded with pdf_layout 'standard', and when another layout
 *     was asked for (or kept) the answer carries a plain note saying so;
 *   - any other format keeps no pdf_layout at all (it has no layout).
 * PURE.
 *
 * @param array<string, mixed> $customization After buildCustomizationFromRequest()
 * @return array{customization: array<string, mixed>, note: string|null}
 */
function qrPatchDrawnLayout(array $customization): array
{
    $format = 'png';
    if (isset($customization['format']) && is_string($customization['format'])) {
        $format = strtolower(trim($customization['format']));
    }

    $askedLayout = 'standard';
    if (isset($customization['pdf_layout']) && is_string($customization['pdf_layout'])) {
        $askedLayout = strtolower(trim($customization['pdf_layout']));
    }

    if ($format !== 'pdf') {
        unset($customization['pdf_layout']);

        return ['customization' => $customization, 'note' => null];
    }

    $customization['pdf_layout'] = 'standard';
    $note = null;
    if ($askedLayout !== '' && $askedLayout !== 'standard') {
        $note = CUERCODE_QR_PATCH_LAYOUT_NOTE;
    }

    return ['customization' => $customization, 'note' => $note];
}

// ------------------------------------------------------------------------
// 🖼️ qrPatchNeedsLogoAgain() - a restyle of a code made with an uploaded
//    logo, without the logo (#195 M1)
// ------------------------------------------------------------------------

/**
 * 🖼️ Does this merged PATCH customisation (the kept choices with the new
 *    ones on top) still ask for the uploaded logo the record no longer holds
 *    (#195 M1: a kept record says only "upload", qrOptionsForStorage())? Then
 *    the new picture cannot be drawn as asked, and the PATCH is refused
 *    (400 LOGO_NOT_KEPT) instead of silently leaving the logo out. PURE.
 *
 * @param array<string, mixed> $mergedRaw
 * @return bool
 */
function qrPatchNeedsLogoAgain(array $mergedRaw): bool
{
    if (!isset($mergedRaw['logo']) || !is_string($mergedRaw['logo']) || strtolower(trim($mergedRaw['logo'])) !== 'upload') {
        return false;
    }

    return !isset($mergedRaw['logo_data']) || !is_string($mergedRaw['logo_data']) || trim($mergedRaw['logo_data']) === '';
}

// ------------------------------------------------------------------------
// 🎨 regenerateQrOutputForPatch() - Re-render an existing payload with new
//    customisation (PATCH /qrcodes/{uuid} when "customization" is supplied)
// ------------------------------------------------------------------------

/**
 * 🎨 Re-render a QR code's image from its EXISTING payload with new customisation.
 *
 * Mirrors generateQRCode()'s render/logo/frame steps (fn_qr_generate.php)
 * for a scenario that function does not support: updating the visual
 * presentation of an ALREADY-SAVED code in place (same UUID, same qrID) -
 * generateQRCode() always creates a brand-new row/UUID, which would break a
 * saved code's stable download_url. Kept as its own function (rather than
 * refactoring generateQRCode()) to avoid touching that already-audited,
 * heavily-exercised pipeline within this stage's scope.
 *
 * ⚠️ Scope note: unlike generateQRCode(), this does NOT apply the E5/#49
 * accessible/tactile/Avery PDF composition step (fn_qr_accessible_pdf.php) -
 * every PDF is drawn in the STANDARD layout. The PATCH handler records it as
 * Standard and tells the caller (qrPatchDrawnLayout(), #197); use POST
 * /generate + POST /save for those layouts.
 *
 * @param string $payload       The QR code's existing, already-encoded payload string.
 * @param array  $customization Sanitised customisation (buildCustomizationFromRequest() shape).
 *
 * @return array{success: bool, output: string, mimeType: string, fileExtension: string, error: string|null}
 *
 * @see fn_qr_generate.php - generateQRCode() (the pipeline this mirrors)
 */
function regenerateQrOutputForPatch(string $payload, array $customization): array
{
    $result = [
        'success'       => false,
        'output'        => '',
        'mimeType'      => '',
        'fileExtension' => 'png',
        'error'         => null,
    ];

    if (isset($customization['format'])) {
        $format = strtolower(trim((string) $customization['format']));
    } else {
        $format = 'png';
    }

    try {
        if (!function_exists('buildQROptions')) {
            throw new \RuntimeException('Options builder not available. Ensure fn_qr_options.php is loaded.');
        }

        $customization['payload'] = $payload;

        // 📌 Logo overlays require high error correction for reliable scanning
        // (same rule generateQRCode() applies).
        if (!empty($customization['logo'])) {
            if (isset($customization['ecc'])) {
                $currentEcc = strtoupper(trim((string) $customization['ecc']));
            } else {
                $currentEcc = 'M';
            }
            if ($currentEcc !== 'H') {
                $customization['ecc'] = 'H';
            }
        }

        // 📄 #195 M3: a PDF with a logo, a frame or a see-through background
        //    is drawn as the preview's PNG first and put on a PDF page.
        $drawFormat = $format;
        if ($format === 'pdf' && qrPdfNeedsPicture($customization)) {
            $drawFormat = 'png';
        }

        // 🧠 #197 M1: that picture is drawn at most CUERCODE_QR_PDF_PICTURE_MAX_PX
        //    wide and enlarged on the PDF page (as generateQRCode() does).
        $drawOverrides = ['format' => $drawFormat];
        $pdfPageScale  = 1.0;
        if ($drawFormat !== $format) {
            $pdfPicturePlan        = qrPdfPicturePlan($customization);
            $drawOverrides['size'] = $pdfPicturePlan['size'];
            $pdfPageScale          = $pdfPicturePlan['pageScale'];
        }

        $qrOptions = buildQROptions(array_merge($customization, $drawOverrides));
        // 🔳 #194: CueRCode's writers for solid corner markers when chosen.
        $qrcode    = qrCodeRendererFor($qrOptions);
        $qrOutput  = $qrcode->render($payload);
    } catch (\Throwable $e) {
        $result['error'] = 'Failed to regenerate QR code image: ' . $e->getMessage();
        if (function_exists('logError')) {
            logError('error', 'PATCH QR code regeneration failed', logErrorKind($e));
        }
        return $result;
    }

    if (function_exists('mapOutputFormat')) {
        $formatMapping = mapOutputFormat($format);
    } else {
        $formatMapping = ['mimeType' => 'image/png', 'fileExtension' => 'png'];
    }

    // 📌 Post-process: logo overlay (mirrors generateQRCode() Step 5).
    if (!empty($customization['logo'])) {
        // 📌 Declared before the try so the finally block below can always see it.
        $logoPath = null;
        try {
            if (function_exists('getLogoPath')) {
                $logoPath = getLogoPath($customization['logo']);
            }

            if ($logoPath !== null) {
                // 📌 Full notation (project rule): each option with its default.
                if (isset($customization['logo_size_pct'])) {
                    $patchLogoSizePct = (int) $customization['logo_size_pct'];
                } else {
                    $patchLogoSizePct = 20;
                }
                if (isset($customization['logo_padding'])) {
                    $patchLogoPadding = (bool) $customization['logo_padding'];
                } else {
                    $patchLogoPadding = true;
                }
                if (isset($customization['logo_padding_pct'])) {
                    $patchLogoPaddingPct = (int) $customization['logo_padding_pct'];
                } else {
                    $patchLogoPaddingPct = 15;
                }
                if (isset($customization['logo_padding_shape'])) {
                    $patchLogoPaddingShape = $customization['logo_padding_shape'];
                } else {
                    $patchLogoPaddingShape = 'circle';
                }

                $logoConfig = [
                    'size_pct'      => $patchLogoSizePct,
                    'padding'       => $patchLogoPadding,
                    'padding_pct'   => $patchLogoPaddingPct,
                    'padding_shape' => $patchLogoPaddingShape,
                    'output_format' => $drawFormat,
                ];

                if ($drawFormat === 'svg' && function_exists('overlayLogoOnSVG')) {
                    $qrOutput = overlayLogoOnSVG($qrOutput, $logoPath, $logoConfig);
                } elseif ($drawFormat !== 'pdf' && function_exists('overlayLogoOnRaster')) {
                    $qrOutput = overlayLogoOnRaster($qrOutput, $logoPath, $logoConfig);
                }
            }
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('warning', 'Logo overlay failed during PATCH regeneration', logErrorKind($e));
            }
        } finally {
            // 🧹 Codex C5 finding 3: delete the base64 logo's temp file.
            if (function_exists('cleanUpLogoPath')) {
                cleanUpLogoPath($customization['logo'], $logoPath);
            }
        }
    }

    // 📌 Post-process: frame rendering (mirrors generateQRCode() Step 6).
    if (isset($customization['frame_style'])) {
        $frameStyle = strtolower(trim((string) $customization['frame_style']));
    } else {
        $frameStyle = 'none';
    }

    if ($frameStyle !== 'none' && $frameStyle !== '') {
        try {
            $frameConfig = [];
            if (function_exists('getFrameConfig')) {
                $frameConfig = getFrameConfig($customization);
            }

            if (isset($frameConfig['style'])) {
                $frameConfigStyle = $frameConfig['style'];
            } else {
                $frameConfigStyle = 'none';
            }

            if (!empty($frameConfig) && $frameConfigStyle !== 'none') {
                if ($drawFormat === 'svg' && function_exists('addFrameToSVG')) {
                    $qrOutput = addFrameToSVG($qrOutput, $frameConfig);
                } elseif ($drawFormat !== 'pdf' && function_exists('addFrameToRaster')) {
                    $qrOutput = addFrameToRaster($qrOutput, $frameConfig, $drawFormat);
                }
            }
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('warning', 'Frame rendering failed during PATCH regeneration', logErrorKind($e));
            }
        }
    }

    // 📄 #195 M3: the picture drawn for a PDF goes on a PDF page (or fails).
    if ($drawFormat !== $format) {
        try {
            $qrOutput = qrPdfFromPicture($qrOutput, $pdfPageScale);
        } catch (\Throwable $e) {
            $result['error'] = 'The PDF could not be made: ' . $e->getMessage();
            return $result;
        }
    }

    $result['success']       = true;
    $result['output']        = $qrOutput;
    $result['mimeType']      = $formatMapping['mimeType'];
    $result['fileExtension'] = $formatMapping['fileExtension'];

    return $result;
}

// ==============================================================================
// 💾 handleSaveQRCode() - POST /api/v1/save
// ==============================================================================

/**
 * 💾 Handle POST /api/v1/save
 *
 * Claims an existing (previously-generated) QR code into the authenticated
 * caller's account, or - if the caller already owns it - updates its
 * label/visibility. Enforces the caller's plan `saved_codes` limit (-1 =
 * unlimited) ONLY when this is a genuinely NEW claim (an already-owned code
 * being re-saved does not consume a fresh slot).
 *
 * Request body: {"uuid": "...", "label": "..." (optional), "is_public": bool (optional),
 * "keep_days": days or -1 (optional: a saved code is otherwise kept until deleted)}
 *
 * An API key with "save" may claim a code. Changing one that is already saved
 * (keeping time, name, public) also needs "qrcodes:write" (403 without it):
 * otherwise "save" alone could have a saved code deleted or made public.
 *
 * @param array $requestBody The parsed JSON request body.
 * @param array $auth        The router's authentication context (fn_api_auth.php).
 *
 * @return void (sends a JSON/XML response and exits)
 *
 * @see resolveUserIdFromAuth() (fn_features.php), limitFor() (fn_features.php)
 */
function handleSaveQRCode(array $requestBody, array $auth): void
{
    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if (!isset($requestBody['uuid']) || !is_string($requestBody['uuid']) || trim($requestBody['uuid']) === '') {
        errorResponse('Missing required field: uuid. Provide the UUID returned by /generate.', 400, 'MISSING_FIELD');
        return;
    }

    $uuid = trim($requestBody['uuid']);

    if (!isValidQrUuid($uuid)) {
        errorResponse('Invalid QR code identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $labelProvided   = array_key_exists('label', $requestBody);
    $labelValidation = validateQrLabelInput($requestBody['label'] ?? null, $labelProvided);

    if (!$labelValidation['valid']) {
        errorResponse((string) $labelValidation['error'], 400, 'INVALID_LABEL');
        return;
    }

    $isPublicProvided = array_key_exists('is_public', $requestBody);

    // 🔖 A save does not set the app's own reference.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    appReferenceRefuseHere($requestBody, 'Send it when you make the code, or change it with PATCH /qrcodes/{uuid}. Nothing was saved.');

    // 🗓️ #232: how long to keep it, when the request says.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_generate.php';
    $keepDays = apiKeepDaysOrRefuse($requestBody, true);

    $isPublic = null;
    if ($isPublicProvided) {
        $isPublic = (bool) $requestBody['is_public'];
    }
    // 🔐 #232: may this caller change a code that is already saved? A signed-in
    //    person may; an API key only with "qrcodes:write". Fails closed.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_auth.php';
    $editAllowed = isInteractiveSessionAuth($auth) || apiKeyRequestHasScope($auth, 'qrcodes:write');

    $outcome = saveQrCodeForUser(
        $currentUserId,
        $uuid,
        ['labelProvided' => $labelValidation['provided'], 'label' => $labelValidation['value'], 'isPublic' => $isPublic, 'keepDays' => $keepDays, 'editAllowed' => $editAllowed]
    );

    // ==================================================================
    // 📤 React to the outcome - the per-user lock (if any was acquired) is
    // now guaranteed released, so it is safe to call errorResponse()/
    // successResponse() (both call exit()) from here on.
    // ==================================================================
    if ($outcome['type'] === 'unavailable') {
        errorResponse('The saved-codes service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    if ($outcome['type'] === 'edit_not_allowed') {
        errorResponse(
            'This code is already saved. Changing its name, visibility or keeping time needs an API key with the "qrcodes:write" scope.',
            403,
            'INSUFFICIENT_SCOPE',
            ['required_scope' => 'qrcodes:write']
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if ($outcome['type'] === 'dynamic') {
        errorResponse(
            'Dynamic codes are kept with your dynamic codes, so they cannot be added to saved codes.',
            409,
            'DYNAMIC_CODE_NOT_SAVEABLE'
        );
        return; // @codeCoverageIgnore - errorResponse exits
    }

    if ($outcome['type'] === 'busy') {
        if (!headers_sent()) {
            header('Retry-After: ' . CUERCODE_SAVE_LOCK_RETRY_AFTER_SECONDS);
        }

        errorResponse(
            'The saved-codes service is busy processing another request for your account. '
            . 'Please try again shortly.',
            429,
            'SAVE_LOCK_BUSY'
        );
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    if ($outcome['type'] === 'limit_reached') {
        $extraData = ['plan_limit' => $outcome['limit']];
        if (function_exists('resolveUpgradeUrl')) {
            $extraData['upgrade_url'] = resolveUpgradeUrl();
        }

        errorResponse(
            'You have reached your plan\'s saved-codes limit (' . $outcome['limit'] . '). '
            . 'Upgrade your plan to save more codes.',
            402,
            'SAVED_CODES_LIMIT_REACHED',
            $extraData
        );
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    if ($outcome['type'] === 'save_failed') {
        errorResponse('This QR code could not be saved. Please try again.', 500, 'SAVE_FAILED');
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    if ($outcome['type'] === 'not_found') {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    if ($outcome['type'] === 'conflict') {
        errorResponse(
            'This QR code could not be saved (it may have just been claimed by another request).',
            409,
            'SAVE_CONFLICT'
        );
        return; // @codeCoverageIgnore - errorResponse() exits
    }

    // 🎉 Only 'success' remains at this point.
    $confirmedRow = $outcome['row'];
    $isNewClaim   = $outcome['isNewClaim'];

    if ($isNewClaim) {
        $message  = 'QR code saved to your account.';
        $httpCode = 201;
    } else {
        $message  = 'QR code updated.';
        $httpCode = 200;
    }

    $responseData = [
        'uuid'      => $uuid,
        'label'     => $confirmedRow['qrLabel'],
        'is_public' => (bool) $confirmedRow['isPublic'],
        // 🗓️ #232: null means "until deleted".
        'keep_until' => apiDateTime($confirmedRow['keepUntil']),
        'external_ref' => $confirmedRow['externalRef'],
    ];

    successResponse($responseData, $message, $httpCode);
}

// ==============================================================================
// 💾 saveQrCodeForUser() - the save itself, for the API and the account page
// ==============================================================================

/**
 * 💾 Claim a code into a member's account, or update one they already saved:
 *    every check, the plan's limit and the write. It sends no answer.
 *
 * @param int                                                                            $currentUserId The member
 * @param string                                                                         $uuid          A well-formed code id
 * @param array{labelProvided: bool, label: string|null, isPublic: bool|null, keepDays: int|null, editAllowed?: bool} $wanted
 *        isPublic null: as it is (a new claim is private); keepDays null: until
 *        deleted, or as it is when already saved; -1: until deleted. The
 *        caller has checked label and keepDays. editAllowed false (left out:
 *        true): a code already saved is not written to at all, and asking for
 *        a change to it is refused
 * @return array<string, mixed> 'type': 'success' (with 'row' and 'isNewClaim'),
 *        'limit_reached' (with 'limit'), 'not_found', 'dynamic', 'conflict',
 *        'busy', 'save_failed', 'edit_not_allowed' or 'unavailable'
 */
function saveQrCodeForUser(int $currentUserId, string $uuid, array $wanted): array
{
    if (!function_exists('dbQuery')) {
        return ['type' => 'unavailable'];
    }

    $row = fetchQrCodeRowByUuid($uuid);

    if ($row === null) {
        return ['type' => 'not_found'];
    }

    $existingOwnerId = $row['userID'] !== null ? (int) $row['userID'] : null;

    // 🔐 IDOR guard: a code already claimed by ANOTHER user is reported
    // identically to "not found" - prevents claim-hijacking of someone else's
    // saved code and avoids confirming the UUID belongs to somebody else.
    if ($existingOwnerId !== null && $existingOwnerId !== $currentUserId) {
        return ['type' => 'not_found'];
    }

    // 🔗 WP4c (#166): a DYNAMIC code's picture is never claimed into saved
    // codes. A claimed picture could then be shown, re-drawn or made public
    // through the saved-codes routes whatever the code's state, which would
    // get round the rule that only an "active" code's picture is given out
    // (dynamicQrImageGate()). Not the code's owner: the same 404 as unknown.
    // Round-seven review, Info 5 (#182): by its type OR a linked code.
    if (dynamicQrPictureNeedsGate($row)) {
        $dynamicOwnerId = null;
        if (function_exists('dynamicQrImageGate')) {
            $dynamicOwnerId = dynamicQrImageGate((int) $row['qrID'], $currentUserId)['ownerUserID'];
        }
        if ($dynamicOwnerId === null || $dynamicOwnerId !== $currentUserId) {
            return ['type' => 'not_found'];
        }
        return ['type' => 'dynamic'];
    }

    // 👤 #228: not saved yet, but another account made it: the same 404, so
    //    nobody can take a code by knowing its id. Who made a code never
    //    changes, so this one check before the save is enough.
    $makerUserId = null;
    if ($existingOwnerId === null) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
        $makerUserId = qrCodeMakerUserId($row);
    }
    if ($makerUserId !== null && $makerUserId !== $currentUserId) {
        return ['type' => 'not_found'];
    }

    $isNewClaim = ($existingOwnerId === null);

    // 🔐 #232: a caller that may not edit can only repeat a save that changes
    //    nothing. A number of days always sets a new date; -1 changes only a
    //    code that has a date. Nothing is written either way.
    $editAllowed = true;
    if (isset($wanted['editAllowed'])) {
        $editAllowed = $wanted['editAllowed'];
    }
    if (!$isNewClaim && !$editAllowed) {
        $keepChanges = $wanted['keepDays'] !== null
            && ($wanted['keepDays'] !== -1 || $row['keepUntil'] !== null);
        $labelChanges  = $wanted['labelProvided'] && $wanted['label'] !== $row['qrLabel'];
        $publicChanges = $wanted['isPublic'] !== null && $wanted['isPublic'] !== (bool) $row['isPublic'];
        if ($keepChanges || $labelChanges || $publicChanges) {
            return ['type' => 'edit_not_allowed'];
        }
        return ['type' => 'success', 'row' => $row, 'isNewClaim' => false];
    }

    // 📌 Resolve the effective label/is_public to persist - an omitted field
    // preserves the row's EXISTING value (so calling /save a second time on an
    // already-owned code without repeating every field is a harmless no-op
    // for that field). Pure computation - deliberately resolved BEFORE the
    // locked critical section below so nothing but real DB work happens
    // while the per-user advisory lock is held.
    if ($wanted['labelProvided']) {
        $effectiveLabel = $wanted['label'];
    } else {
        $effectiveLabel = $row['qrLabel'];
    }

    if ($wanted['isPublic'] !== null) {
        $effectiveIsPublic = (int) $wanted['isPublic'];
    } else {
        // 🔐 Public-code policy: a BRAND NEW claim defaults to private (0)
        // unless the caller explicitly opts in; an already-owned code being
        // re-saved keeps its current visibility when is_public is omitted.
        $effectiveIsPublic = $isNewClaim ? 0 : (int) $row['isPublic'];
    }

    // ==================================================================
    // 🔒 F-023 FIX: atomic saved_codes count-check + claim critical section
    // ==================================================================
    // TOCTOU (High, SECURITY.md F-023): the saved_codes plan-limit COUNT
    // check and the claim UPDATE used to be two independent statements with
    // no serialisation between them. N TRULY-CONCURRENT /save requests for N
    // DIFFERENT unclaimed UUIDs from the SAME user could each pass the count
    // check before any claim landed, blowing straight past the plan cap
    // (proven live: 5 parallel OS processes took a cap-2 user to 6 saved
    // codes - see SECURITY.md F-023 for the full before/after evidence).
    // The `UPDATE ... WHERE (userID IS NULL OR userID = ?)` guard a few
    // lines below only ever stopped two requests racing for the SAME qrID -
    // it does nothing when the qrIDs differ, which is exactly the gap this
    // closes.
    //
    // Fixed with acquireSaveLimitLock()/releaseSaveLimitLock() (defined
    // above) - a per-user MySQL SESSION advisory lock - rather than a
    // transaction + `SELECT ... FOR UPDATE`: the code being claimed is, at
    // SELECT time, owned by NOBODY (`userID IS NULL`), so there is no row
    // yet "belonging" to this user's future claim for row-level locking to
    // lock against (a phantom-row problem). The advisory lock instead
    // serialises the WHOLE check+claim section per user, which is the
    // property actually needed. Only a genuinely NEW claim needs this lock -
    // an already-owned code being re-saved has no plan-limit check to race
    // ($isNewClaim above), so $lockAcquired stays false and that path runs
    // exactly as it did before this fix.
    //
    // ⚠️ errorResponse()/successResponse() call exit() internally, and
    // PHP's `finally` block does NOT run past an exit() call (only a normal
    // return or a thrown exception triggers `finally` - verified: exit()
    // bypasses it entirely). So NEITHER function may be called from inside
    // the try{} below - the critical section only ever populates $outcome,
    // the lock is released in `finally` (guaranteed - normal completion,
    // any caught exception, AND the belt-and-braces outer catch all funnel
    // through it), and errorResponse()/successResponse() are called
    // AFTERWARDS, once the lock is provably already free.
    // ==================================================================

    $lockAcquired = false;

    if ($isNewClaim) {
        $lockAcquired = acquireSaveLimitLock($currentUserId);

        if (!$lockAcquired) {
            // ⏱️ GET_LOCK() timed out (another /save for this SAME user is
            // already mid-flight) or errored. FAIL SAFE - do NOT proceed
            // unserialised; that would silently reopen the exact race this
            // fix exists to close.
            return ['type' => 'busy'];
        }
    }

    // 📌 $outcome is populated ONLY inside the try/finally below and
    // consumed ONLY after it - see the "why" comment block above.
    $outcome = null;

    try {
        if ($isNewClaim) {
            $savedCount = countSavedQrCodesForUser($currentUserId);
            $limit      = function_exists('limitFor') ? limitFor('saved_codes', $currentUserId) : 0;

            // 🔢 -1 = unlimited (see fn_features.php's limitFor() convention).
            if ($limit !== -1 && $savedCount >= $limit) {
                $outcome = ['type' => 'limit_reached', 'limit' => $limit];
            }
        }

        if ($outcome === null) {
            // 🗑️ The account is read and share-locked in the same transaction
            //    as the claim. An erasure locks that row first, so either this
            //    save commits before the erasure reads the codes, or it waits
            //    and then finds the account is no longer active. A plain read,
            //    or the foreign key's own lock, would let a live code land
            //    under a deleted account.
            $db                 = null;
            $transactionStarted = false;
            // 🗓️ #232: a saved code is kept until deleted, or for the days asked
            //    for with it. Its date is set by the SAME statement that saves
            //    it, so the job that deletes codes sees either neither change
            //    or both. A code the job has already set aside is not found.
            //    (Asked before the transaction, so it does not fix what the
            //    transaction sees.) Saving a saved code again without a time
            //    leaves its date alone. keepUntil comes first: the database
            //    sets the columns in order, and the rule must still be the old one.
            $keepSaved  = '';
            $keepTypes  = '';
            $keepValues = [];
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_generate.php';
            if (qrSiteCopyColumnReady()) {
                $keepSaved = "`keepUntil` = IF(`keepRule` = 'saved' AND `userID` IS NOT NULL, `keepUntil`, NULL), `keepRule` = 'saved', ";
                if ($wanted['keepDays'] !== null) {
                    $keepSaved = "`keepUntil` = NULL, `keepRule` = 'saved', ";
                }
                if ($wanted['keepDays'] !== null && $wanted['keepDays'] > 0) {
                    $keepSaved  = "`keepUntil` = DATE_ADD(NOW(), INTERVAL ? DAY), `keepRule` = 'saved', ";
                    $keepTypes  = 'i';
                    $keepValues = [$wanted['keepDays']];
                }
            }
            try {
                $db = getDB();
                $db->begin_transaction();
                $transactionStarted = true;

                $accountStmt = dbQuery(
                    "SELECT `userID` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LOCK IN SHARE MODE",
                    'i',
                    [$currentUserId]
                );
                $accountActive = ($accountStmt->get_result()->fetch_assoc() !== null);
                $accountStmt->close();

                if ($accountActive) {
                    // 🔒 Atomic claim: the WHERE guard re-checks ownership at
                    // UPDATE time (not merely at the SELECT above) so two
                    // concurrent /save calls for the SAME anonymous code cannot
                    // both "win" the claim - defence in depth alongside the
                    // per-user advisory lock above, which closes the
                    // DIFFERENT-qrID race the WHERE guard alone cannot.
                    // 🔐 #232: a caller that may not edit only ever writes
                    //    to a code nobody has saved, even if one was saved
                    //    between the read above and here.
                    $claimableBy = '(`userID` IS NULL OR `userID` = ?)';
                    if (!$editAllowed) {
                        $claimableBy = '(`userID` IS NULL AND ? > 0)';
                    }
                    $updateStmt = dbQuery(
                        'UPDATE `tblQRCodes` SET ' . $keepSaved . '`userID` = ?, `qrLabel` = ?, `isPublic` = ?, `updatedAt` = NOW() '
                        . 'WHERE `qrID` = ? AND ' . $claimableBy . ' AND `deletedAt` IS NULL',
                        $keepTypes . 'isiii',
                        array_merge($keepValues, [$currentUserId, $effectiveLabel, $effectiveIsPublic, (int) $row['qrID'], $currentUserId])
                    );
                    $updateStmt->close();
                    // 🔗 A code made without an account brings its short link along.
                    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
                    webLinkClaimForSaver((int) $row['qrID'], $currentUserId);
                } else {
                    $outcome = ['type' => 'conflict'];
                }

                $db->commit();
            } catch (\Throwable $e) {
                if ($transactionStarted) {
                    try {
                        $db->rollback();
                    } catch (\Throwable $rollbackError) {
                        // 🛡️ Best effort; the failure is logged below.
                    }
                }
                if (function_exists('logError')) {
                    logError('error', 'Save QR code failed', 'uuid: ' . $uuid . ' | ' . logErrorKind($e));
                }
                $outcome = ['type' => 'save_failed'];
            }
        }

        if ($outcome === null) {
            // ✅ Re-fetch to confirm the caller now genuinely owns the row -
            // sidesteps mysqli affected_rows' "0 rows" ambiguity
            // (matched-but-unchanged vs. matched-nothing) with a definitive
            // read instead.
            $confirmedRow = fetchQrCodeRowByUuid($uuid);

            // 🗑️ #232: deleted meanwhile (its keeping time passed). Asked on
            //    its own, because "null" above also means "could not be read".
            $deletedMeanwhile = false;
            if ($confirmedRow === null) {
                $goneStmt = dbQuery('SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ? LIMIT 1', 'i', [(int) $row['qrID']]);
                $goneRow  = $goneStmt->get_result()->fetch_assoc();
                $goneStmt->close();
                $deletedMeanwhile = (!is_array($goneRow) || $goneRow['deletedAt'] !== null);
            }

            if ($deletedMeanwhile) {
                $outcome = ['type' => 'not_found'];
            } elseif ($confirmedRow === null || $confirmedRow['userID'] === null || (int) $confirmedRow['userID'] !== $currentUserId) {
                $outcome = ['type' => 'conflict'];
            } else {
                $outcome = ['type' => 'success', 'row' => $confirmedRow];
            }
        }
    } catch (\Throwable $e) {
        // 🛡️ Belt-and-braces: every DB call above already has its own
        // catch, so this should never trigger in practice - but if some
        // OTHER unexpected throwable escaped, it still cannot leave the
        // lock held (the finally below still runs for a caught-here
        // exception; only exit() would skip it, and nothing in this try
        // calls exit()).
        if (function_exists('logError')) {
            logError('error', 'Unexpected error in save critical section', 'uuid: ' . $uuid . ' | ' . logErrorKind($e));
        }
        $outcome = ['type' => 'save_failed'];
    } finally {
        if ($lockAcquired) {
            releaseSaveLimitLock($currentUserId);
        }
    }

    if ($outcome['type'] === 'success') {
        $outcome['isNewClaim'] = $isNewClaim;
        if (function_exists('logActivity')) {
            logActivity(
                'qr_saved',
                'Saved QR code to account: ' . $uuid,
                'qr_code',
                (int) $outcome['row']['qrID'],
                ['uuid' => $uuid, 'isNewClaim' => $isNewClaim]
            );
        }
    }

    return $outcome;
}

// ==============================================================================
// 📋 handleListQRCodes() - GET /api/v1/qrcodes
// ==============================================================================

/**
 * 📋 Handle GET /api/v1/qrcodes
 *
 * Lists ONLY the caller's own codes (qrCodesOfAccount()); there is no code path that widens this to another user's
 * rows or to public codes belonging to someone else. Supports pagination
 * (?page=, ?per_page=, capped) and an optional ?type= filter.
 *
 * ?saved=false (#232) lists the codes the caller MADE and did not save
 * instead; whose they are is decided by codeUnsavedMadeBySql() alone.
 * ?saved=all lists both. ?external_ref= finds codes by the app's own reference
 * (fn_app_reference.php).
 *
 * @param array $auth The router's authentication context.
 *
 * @return void (sends a JSON/XML response and exits)
 */
function handleListQRCodes(array $auth): void
{
    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The saved-codes service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    if (isset($_GET['page'])) {
        $rawPage = $_GET['page'];
    } else {
        $rawPage = 1;
    }
    if (isset($_GET['per_page'])) {
        $rawPerPage = $_GET['per_page'];
    } else {
        $rawPerPage = CUERCODE_QRCODES_DEFAULT_PER_PAGE;
    }

    $pagination = clampPaginationParams($rawPage, $rawPerPage);

    if (isset($_GET['type'])) {
        $typeFilter = sanitizeQrTypeFilter($_GET['type']);
    } else {
        $typeFilter = null;
    }

    // 📚 Saved codes unless asked otherwise.
    $which = 'true';
    if (isset($_GET['saved'])) {
        if (!in_array($_GET['saved'], ['true', 'false', 'all'], true)) {
            errorResponse('Query parameter "saved" must be true, false or all.', 400, 'INVALID_REQUEST');
            return; // @codeCoverageIgnore - errorResponse exits
        }
        $which = $_GET['saved'];
    }

    // 🔖 The app's own reference. A wrong one is refused: an empty list would
    //    say "you have no such code".
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $referenceFilter = null;
    if (isset($_GET['external_ref'])) {
        if (!is_string($_GET['external_ref']) || !appReferenceIsValid($_GET['external_ref'])) {
            errorResponse('Query parameter "external_ref" must be ' . CUERCODE_APP_REFERENCE_RULE, 400, 'INVALID_EXTERNAL_REF');
            return; // @codeCoverageIgnore - errorResponse exits
        }
        if (!appReferenceUsable()) {
            appReferenceSendUnavailable('Nothing was looked up.');
            return; // @codeCoverageIgnore - errorResponse exits
        }
        $referenceFilter = $_GET['external_ref'];
    }

    try {
        $found = qrCodesOfAccount($currentUserId, $which, $pagination['per_page'], $pagination['offset'], $typeFilter, $referenceFilter);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'List QR codes failed', 'userID: ' . $currentUserId . ' | ' . logErrorKind($e));
        }
        errorResponse('An error occurred while listing your QR codes.', 500, 'LIST_FAILED');
        return;
    }

    qrCodeListAnswer($found['rows'], $found['total'], $pagination, $which);
}

/**
 * 📚 One page of an account's codes, newest first. Never anybody else's: every
 *    part of the query names the account. A failed read THROWS.
 *
 * @param int         $userID    The account
 * @param string      $which     'true' (saved), 'false' (made and not saved) or 'all'
 * @param int         $perPage
 * @param int         $offset
 * @param string|null $typeName  Only this type (lower case)
 * @param string|null $reference Only codes with this reference, made on this copy of the site
 * @return array{total: int, rows: array<int, array<string, mixed>>}
 */
function qrCodesOfAccount(int $userID, string $which, int $perPage, int $offset, ?string $typeName = null, #[\SensitiveParameter] ?string $reference = null): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    $search = ['sql' => '', 'types' => '', 'params' => []];
    if ($reference !== null) {
        $search = appReferenceSearchSql($reference);
    }

    // 🧩 Each kind has its own condition, so each can use its own index.
    $parts = [];
    if ($which !== 'false') {
        $parts[] = ['sql' => '`tblQRCodes`.`userID` = ? AND `tblQRCodes`.`deletedAt` IS NULL', 'types' => 'i', 'params' => [$userID]];
    }
    if ($which !== 'true') {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
        $parts[] = codeUnsavedMadeBySql($userID);
    }

    $conditions = [];
    $types      = '';
    $values     = [];
    foreach ($parts as $part) {
        $conditions[] = $part['sql'] . $search['sql'];
        $types       .= $part['types'] . $search['types'];
        $values       = array_merge($values, $part['params'], $search['params']);
    }

    // 📌 A code is saved or it is not, so no code is found twice.
    $typeJoin = ' LEFT JOIN `tblQRCodeTypes` ON `tblQRCodeTypes`.`typeID` = `tblQRCodes`.`qrTypeID`';
    if (count($conditions) === 1) {
        $from = ' FROM `tblQRCodes`' . $typeJoin . ' WHERE ' . $conditions[0];
    } else {
        $from = ' FROM (SELECT `tblQRCodes`.`qrID` AS `foundID` FROM `tblQRCodes` WHERE ' . $conditions[0]
            . ' UNION ALL SELECT `tblQRCodes`.`qrID` AS `foundID` FROM `tblQRCodes` WHERE ' . $conditions[1]
            . ') AS `found` INNER JOIN `tblQRCodes` ON `tblQRCodes`.`qrID` = `found`.`foundID`' . $typeJoin . ' WHERE `tblQRCodes`.`deletedAt` IS NULL';
    }
    if ($typeName !== null) {
        $from    .= ' AND LOWER(`tblQRCodeTypes`.`typeName`) = ?';
        $types   .= 's';
        $values[] = $typeName;
    }

    $stmt = dbQuery('SELECT COUNT(*) AS `total`' . $from, $types, $values);
    $row  = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $total = (int) $row['total'];

    $stmt = dbQuery(
        'SELECT `tblQRCodes`.`qrUUID`, `tblQRCodeTypes`.`typeName`, `tblQRCodes`.`userID`, `tblQRCodes`.`qrLabel`, `tblQRCodes`.`qrOutputFormat`, `tblQRCodes`.`isPublic`, '
        . qrKeepColumnsSql('tblQRCodes') . appReferenceSelectSql('tblQRCodes')
        . '`tblQRCodes`.`downloadCount`, `tblQRCodes`.`createdAt`, `tblQRCodes`.`updatedAt`'
        . $from . ' ORDER BY `tblQRCodes`.`createdAt` DESC, `tblQRCodes`.`qrID` DESC LIMIT ? OFFSET ?',
        $types . 'ii',
        array_merge($values, [$perPage, $offset])
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return ['total' => $total, 'rows' => $rows];
}

/**
 * 📤 Send one page of codes, saved or not.
 *
 * @param array<int, array<string, mixed>>               $rows
 * @param int                                            $total      How many there are in all
 * @param array{page: int, per_page: int, offset: int}   $pagination
 * @param string                                         $which      'true' (saved), 'false' (made and not saved) or 'all'
 *
 * @return void (sends the response and exits)
 */
function qrCodeListAnswer(array $rows, int $total, array $pagination, string $which): void
{
    $message = 'Unsaved QR codes retrieved successfully.';
    if ($which === 'true') {
        $message = 'Saved QR codes retrieved successfully.';
    } elseif ($which === 'all') {
        $message = 'QR codes retrieved successfully.';
    }

    $items = [];
    foreach ($rows as $row) {
        $items[] = [
            'uuid'           => (string) $row['qrUUID'],
            'type'           => $row['typeName'] !== null ? (string) $row['typeName'] : null,
            'label'          => $row['qrLabel'],
            'format'         => (string) $row['qrOutputFormat'],
            'is_public'      => (bool) $row['isPublic'],
            'download_count' => (int) $row['downloadCount'],
            'download_url'   => '/api/v1/download/' . $row['qrUUID'],
            'created_at'     => apiDateTime((string) $row['createdAt']),
            'updated_at'     => apiDateTime((string) $row['updatedAt']),
            'saved'          => ($row['userID'] !== null),
            // 🗓️ #232: null means "until deleted".
            'keep_until'     => apiDateTime($row['keepUntil']),
            'external_ref'   => $row['externalRef'],
        ];
    }

    if ($pagination['per_page'] > 0) {
        $totalPages = (int) ceil($total / $pagination['per_page']);
    } else {
        $totalPages = 0;
    }

    successResponse(
        [
            'items'      => $items,
            'pagination' => [
                'page'        => $pagination['page'],
                'per_page'    => $pagination['per_page'],
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
        ],
        $message
    );
}

// ==============================================================================
// 🔎 handleGetQRCode() - GET /api/v1/qrcodes/{uuid}
// ==============================================================================

/**
 * 🔎 Handle GET /api/v1/qrcodes/{uuid}
 *
 * Allowed only if the caller owns the code, it is public, or the caller made
 * it and nobody has saved it (#232) - otherwise 404
 * (never 403, to avoid disclosing that a private UUID belonging to someone
 * else exists).
 *
 * @param string $uuid The QR code's UUID v4.
 * @param array  $auth The router's authentication context.
 *
 * @return void (sends a JSON/XML response and exits)
 */
function handleGetQRCode(string $uuid, array $auth): void
{
    if (!isValidQrUuid($uuid)) {
        errorResponse('Invalid QR code identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if (!function_exists('dbQuery')) {
        errorResponse('The saved-codes service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $row = fetchQrCodeRowByUuid($uuid);

    if ($row === null) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    $ownerUserId = $row['userID'] !== null ? (int) $row['userID'] : null;
    $isPublic    = (bool) $row['isPublic'];

    // 🔐 IDOR guard: re-checked HERE, on THIS row, right before the read -
    // not inferred from any earlier request/cache.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    $isTheirs = qrCodeIsWritableBy($ownerUserId, $currentUserId) || codeUnsavedIsOf((int) $row['qrID'], $currentUserId);
    if (!$isTheirs && !qrCodeIsReadableBy($ownerUserId, $isPublic, $currentUserId)) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    $responseData = [
        'uuid'           => (string) $row['qrUUID'],
        'type'           => $row['typeName'] !== null ? (string) $row['typeName'] : null,
        'label'          => $row['qrLabel'],
        'format'         => (string) $row['qrOutputFormat'],
        'is_public'      => $isPublic,
        'download_count' => (int) $row['downloadCount'],
        'download_url'   => '/api/v1/download/' . $row['qrUUID'],
        'created_at'     => apiDateTime((string) $row['createdAt']),
        'updated_at'     => apiDateTime((string) $row['updatedAt']),
        'saved'          => ($ownerUserId !== null),
        // 🗓️ #232: null means "until deleted".
        'keep_until'     => apiDateTime($row['keepUntil']),
        'external_ref'   => $row['externalRef'],
    ];
    // 🔖 The app's own reference: never in an answer to somebody else reading
    //    a public code, not even that there can be one.
    if (!$isTheirs) {
        unset($responseData['external_ref']);
    }
    // 🔗 Its short link and where that leads, for the person whose code it is.
    if ($isTheirs) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
        $shortLink = webLinkAnswerForCode((int) $row['qrID']);
        if ($shortLink !== null) {
            $responseData['short_link'] = $shortLink;
        }
    }

    successResponse($responseData, 'QR code retrieved successfully.');
}

// ==============================================================================
// ✏️ handlePatchQRCode() - PATCH /api/v1/qrcodes/{uuid}
// ==============================================================================

/**
 * ✏️ Handle PATCH /api/v1/qrcodes/{uuid}
 *
 * Ownership is checked FIRST, before any other field of the request body is
 * even read - a non-owned code (including a public one, since isPublic never
 * grants write access) is reported as 404. Updatable fields: "label",
 * "is_public", "external_ref" (null empties it) and "customization" (visual
 * re-render only - content/destination changes are out of this stage's scope).
 *
 * A code the caller made and did not save may have its "external_ref" changed,
 * and nothing else.
 *
 * @param string $uuid        The QR code's UUID v4.
 * @param array  $requestBody The parsed JSON request body.
 * @param array  $auth        The router's authentication context.
 *
 * @return void (sends a JSON/XML response and exits)
 */
function handlePatchQRCode(string $uuid, array $requestBody, array $auth): void
{
    if (!isValidQrUuid($uuid)) {
        errorResponse('Invalid QR code identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The saved-codes service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $row = fetchQrCodeRowByUuid($uuid);

    if ($row === null) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    $ownerUserId = $row['userID'] !== null ? (int) $row['userID'] : null;

    // 🔐 IDOR guard FIRST - before validating/reading anything else in the
    // request body. Not owned -> 404 (never 403 - see file header).
    $labelProvided         = array_key_exists('label', $requestBody);
    $isPublicProvided      = array_key_exists('is_public', $requestBody);
    $customizationProvided = isset($requestBody['customization']) && is_array($requestBody['customization']);
    $referenceProvided     = array_key_exists('external_ref', $requestBody);

    if (!qrCodeIsWritableBy($ownerUserId, $currentUserId)) {
        // 🔖 A code this account made and did not save: its reference only.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
        if ($referenceProvided && !$labelProvided && !$isPublicProvided && !array_key_exists('customization', $requestBody)
            && codeUnsavedIsOf((int) $row['qrID'], $currentUserId)
        ) {
            patchUnsavedCodeReference($row, $requestBody['external_ref'], $currentUserId);
            return;
        }
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    // 🔗 Round-nine review, Info 5 (decision 0047): relabelling a dynamic
    //    code's picture needs the "dynamic" scope too.
    qrCodeRequireDynamicScopeFor($row, $auth);

    if (!$labelProvided && !$isPublicProvided && !$customizationProvided && !$referenceProvided) {
        errorResponse(
            'No updatable fields were supplied. Provide "label", "is_public", "external_ref" and/or "customization".',
            400,
            'NO_FIELDS'
        );
        return;
    }

    $labelValidation = validateQrLabelInput($requestBody['label'] ?? null, $labelProvided);

    if (!$labelValidation['valid']) {
        errorResponse((string) $labelValidation['error'], 400, 'INVALID_LABEL');
        return;
    }

    // 🔖 Checked before anything is redrawn.
    if ($referenceProvided) {
        patchReferenceOrRefuse($row, $requestBody['external_ref']);
    }

    // ------------------------------------------------------------------
    // 🎨 Regenerate the image ONLY when a customisation payload is present.
    // ------------------------------------------------------------------
    $newQrOptionsJson = null;
    $newFormat        = null;
    $newFilePath      = null;
    $newFileSize      = null;
    // 🔐 #225: $sealing = the redraw is stored encrypted; $sealedBefore = the
    //    bundle as read, when the record already was encrypted.
    $sealing          = false;
    $sealedBefore     = null;
    $oldStored        = null;
    $savedPath        = null;
    $newSealed        = null;
    $writeKey         = null;
    $oldReal          = null;
    $newReal          = null;
    $optionsAsRead    = null;
    // 🗣️ #197: plain-English notes for the caller (empty when there is nothing to say).
    $patchNotes       = [];

    if ($customizationProvided) {
        if (function_exists('loadQRGenerationFunctions')) {
            loadQRGenerationFunctions();
        }

        if (!function_exists('buildCustomizationFromRequest') || !function_exists('validateCustomization')) {
            errorResponse('The QR customisation service is unavailable. Please try again later.', 503, 'SERVICE_UNAVAILABLE');
            return;
        }

        // 🔐 #225: a sealed record is opened here, only because it is about to
        //    be redrawn. It must be redrawn SEALED (never back to plain), so
        //    the key to write with is checked before any work is done.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
        // 📌 The stored style text exactly as read (for the check before a
        //    plain record is switched to the encrypted form).
        $optionsAsRead = (string) $row['qrOptions'];
        if (contentStoreRowIsSealed($row)) {
            $sealedBefore = (string) $row['contentSealed'];
            try {
                $row = contentStoreOpenRow($row);
            } catch (ContentStoreException $e) {
                if (function_exists('logError')) {
                    logError('error', 'A stored code could not be decrypted', 'qrID: ' . (int) $row['qrID'] . ' | ' . logErrorKind($e));
                }
                errorResponse('This QR code cannot be read at the moment, so it was not changed. Please try again later.', 503, 'CONTENT_UNREADABLE');
                return;
            }
            $writeKey = contentStoreCurrentKey();
            if ($writeKey === null || !contentStoreKeyReady($writeKey['name'], $writeKey['key'])) {
                if (function_exists('logError')) {
                    logError('error', 'No usable content key: a stored code was not redrawn', 'qrID: ' . (int) $row['qrID']);
                }
                errorResponse('This QR code cannot be redrawn at the moment, so it was not changed. Please try again later.', 503, 'CONTENT_KEY_UNAVAILABLE');
                return;
            }
            $sealing = true;
        } else {
            // 🔐 A plain record redrawn while encryption is on is saved
            //    encrypted; with no usable key it is left as it is.
            $write = contentStorePrepareWrite();
            if ($write['mode'] === 'none') {
                errorResponse('This QR code cannot be redrawn at the moment, so it was not changed. Please try again later.', 503, 'CONTENT_KEY_UNAVAILABLE');
                return;
            }
            if ($write['mode'] === 'sealed') {
                $sealing  = true;
                $writeKey = ['name' => $write['name'], 'key' => $write['key']];
            }
        }

        $storedOptions = json_decode((string) $row['qrOptions'], true);
        if (!is_array($storedOptions)) {
            $storedOptions = [];
        }

        // 📌 Merge semantics: fields OMITTED from this PATCH's customisation
        // object inherit the STORED value; only explicitly-supplied fields
        // change. Raw patch values take precedence over the stored ones.
        $mergedRaw     = array_merge($storedOptions, $requestBody['customization']);

        // 🖼️ #195 M1: an uploaded logo's picture is not kept (the record says
        //    only "upload"), so a new style for a code that had one needs the
        //    logo sent again, or another logo, or none. Refused rather than
        //    silently drawn without it.
        if (qrPatchNeedsLogoAgain($mergedRaw)) {
            errorResponse(
                'This code was made with a logo you uploaded, and we do not keep uploaded logos. To change its style, send the logo again (logo "upload" with logo_data), choose another logo, or send logo as an empty value to draw it without one.',
                400,
                'LOGO_NOT_KEPT'
            );
            return;
        }

        // 🔤 A list where text belongs is refused, as when a code is made.
        $typeProblem = qrCustomizationTypeProblem($mergedRaw);
        if ($typeProblem !== null) {
            errorResponse($typeProblem, 400, 'INVALID_CUSTOMIZATION');
            return;
        }

        $customization = buildCustomizationFromRequest($mergedRaw);

        if (function_exists('applyAccessiblePreset')) {
            $customization = applyAccessiblePreset($customization);
        }

        $accessibleMeta = null;
        if (isset($customization['_accessible_meta']) && is_array($customization['_accessible_meta'])) {
            $accessibleMeta = $customization['_accessible_meta'];
            unset($customization['_accessible_meta']);

            if (isset($accessibleMeta['contrast_level']) && $accessibleMeta['contrast_level'] === 'fail') {
                errorResponse(
                    'Accessible preset rejected: the foreground/background contrast ratio ('
                        . $accessibleMeta['contrast_ratio']
                        . ':1) is below the WCAG minimum of 3:1 required for the accessible preset. '
                        . 'Choose a higher-contrast foreground/background colour pair.',
                    422,
                    'ACCESSIBLE_CONTRAST_TOO_LOW'
                );
                return;
            }
        }

        // --------------------------------------------------------------
        // 🛡️ Reject an unsafe base64 SVG logo (F-024, #52)
        // Mirrors fn_api_generate.php's handleGenerate()/handlePreview()
        // identical check, so a PATCH that swaps in a malicious SVG logo
        // gets the SAME distinct 422 LOGO_SVG_REJECTED instead of a
        // generic 400 or a silently logo-less regeneration.
        // @see fn_qr_logo.php - rejectUnsafeBase64SvgLogo()
        // --------------------------------------------------------------
        // 🛂 #208 M2: the same logo checks as making a code
        //    (qrUploadedLogoRefusal(), fn_qr_logo.php): LOGO_SVG_REJECTED,
        //    LOGO_TOO_LARGE (decision 0068) or LOGO_NOT_USABLE.
        $logoRefusal = qrUploadedLogoRefusal($customization);
        if ($logoRefusal !== null) {
            errorResponse($logoRefusal['message'], 422, $logoRefusal['errorCode']);
            return;
        }

        $validationError = validateCustomization($customization);

        if ($validationError !== null) {
            errorResponse($validationError, 400, 'INVALID_CUSTOMIZATION');
            return;
        }

        // 📄 #197: record only the PDF layout this PATCH really draws.
        $patchLayout   = qrPatchDrawnLayout($customization);
        $customization = $patchLayout['customization'];
        if ($patchLayout['note'] !== null) {
            $patchNotes[] = $patchLayout['note'];
        }

        // 📐 Decision 0070 (#207): a picture format is redrawn at most
        //    qrPictureMaxSize() pixels, as generateQRCode() does; the record
        //    keeps the size drawn and the answer says so.
        $pictureCap    = qrCapPictureSize($customization);
        $customization = $pictureCap['customization'];
        if ($pictureCap['note'] !== null) {
            $patchNotes[] = $pictureCap['note'];
        }

        $renderResult = regenerateQrOutputForPatch((string) $row['qrPayload'], $customization);

        if (!$renderResult['success']) {
            $regenError = $renderResult['error'] ?? 'Unknown error.';
            errorResponse('QR code regeneration failed: ' . $regenError, 422, 'REGENERATION_FAILED');
            return;
        }

        if ($sealing) {
            // 🔐 #225: a NEW file each time; the old one goes only after the
            //    record has been switched.
            $savedPath = contentStoreWritePicture($renderResult['output'], (string) $row['qrUUID'], (string) $renderResult['fileExtension'], $writeKey['name'], $writeKey['key']);
        } else {
            // 🖼️ #232: a new file here too, never over the one the record
            //    points at (qrSaveRedrawnPicture()).
            $savedPath = qrSaveRedrawnPicture((string) $renderResult['output'], (string) $row['qrUUID'], (string) $renderResult['fileExtension']);
        }

        if ($savedPath === null) {
            errorResponse('The regenerated QR code image could not be saved. Please try again.', 500, 'FILE_SAVE_FAILED');
            return;
        }

        // 🧹 The picture this one replaces, removed further down once the
        // record points at the new file. #210: the
        // old path is found only inside the uploads folder (uploadsResolve()),
        // so a stored value can never point the removal anywhere else.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
        if (is_string($row['qrFilePath'])) {
            $oldStored = $row['qrFilePath'];
        }
        $oldReal = uploadsResolve($oldStored, 'qrcodes');
        // 📌 With no stored path the picture is where downloads look for it.
        if ($oldStored === null || $oldStored === '') {
            $oldFormat = 'png';
            if (isset($row['qrOutputFormat'])) {
                $oldFormat = strtolower(trim((string) $row['qrOutputFormat']));
            }
            $oldReal = uploadsResolve('qrcodes/' . (string) $row['qrUUID'] . '.' . $oldFormat, 'qrcodes');
        }
        $newReal = realpath($savedPath);
        if ($newReal === false) {
            $newReal = null;
        }

        // 🖼️ #195 M1: kept without an uploaded logo's picture.
        $newQrOptionsJson = json_encode(qrOptionsForStorage($customization), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newFormat        = $renderResult['fileExtension'];
        // 🖼️ #210 (decision 0080): kept relative to the uploads folder.
        $newFilePath      = uploadsRelativeFromAbsolute($savedPath);
        $newFileSize      = strlen($renderResult['output']);

        if ($sealing) {
            try {
                $newSealed = contentStoreSealRow((int) $row['qrID'], (string) $row['qrPayload'], (string) $newQrOptionsJson, $writeKey['key']);
            } catch (ContentStoreException $e) {
                @unlink($savedPath);
                errorResponse('The QR code could not be updated. Please try again.', 500, 'UPDATE_FAILED');
                return;
            }
        }
    }

    // ------------------------------------------------------------------
    // 💾 Persist the update - the WHERE clause re-guards ownership (defence
    // in depth even though it was already checked above).
    // ------------------------------------------------------------------
    $setClauses = [];
    $bindTypes  = '';
    $bindValues = [];

    if ($labelProvided) {
        $setClauses[] = '`qrLabel` = ?';
        $bindTypes   .= 's';
        $bindValues[] = $labelValidation['value'];
    }

    if ($isPublicProvided) {
        $setClauses[] = '`isPublic` = ?';
        $bindTypes   .= 'i';
        $bindValues[] = ((bool) $requestBody['is_public']) ? 1 : 0;
    }

    if ($referenceProvided) {
        $setClauses[] = '`externalRef` = ?';
        $bindTypes   .= 's';
        $bindValues[] = $requestBody['external_ref'];
    }

    if ($customizationProvided) {
        if ($sealing) {
            // 🔐 #225: the style goes only inside the bundle.
            $setClauses[] = '`contentSealed` = ?';
            $bindTypes   .= 's';
            $bindValues[] = $newSealed;

            $setClauses[] = '`contentKeyID` = ?';
            $bindTypes   .= 's';
            $bindValues[] = $writeKey['name'];

            // 🧹 Was plain until now: the readable columns are emptied in the
            //    same statement.
            if ($sealedBefore === null) {
                $setClauses[] = "`qrPayload` = ''";
                $setClauses[] = "`qrOptions` = '{}'";
                $setClauses[] = '`qrInputData` = NULL';
                $setClauses[] = '`qrFrameLabel` = NULL';
                $setClauses[] = '`qrLogoPath` = NULL';
            }
        } else {
            $setClauses[] = '`qrOptions` = ?';
            $bindTypes   .= 's';
            $bindValues[] = $newQrOptionsJson;
        }

        $setClauses[] = '`qrOutputFormat` = ?';
        $bindTypes   .= 's';
        $bindValues[] = $newFormat;

        $setClauses[] = '`qrFilePath` = ?';
        $bindTypes   .= 's';
        $bindValues[] = $newFilePath;

        $setClauses[] = '`qrFileSize` = ?';
        $bindTypes   .= 'i';
        $bindValues[] = $newFileSize;
    }

    $setClauses[] = '`updatedAt` = NOW()';

    $bindTypes   .= 'ii';
    $bindValues[] = (int) $row['qrID'];
    $bindValues[] = $currentUserId;

    // 🔐 #225: a redraw changes the record only if it is still as it was read:
    //    the same bundle (sealed), or still not sealed (plain).
    $stillAsRead = '';
    if ($customizationProvided && $sealedBefore !== null) {
        $stillAsRead  = ' AND `contentSealed` = ?';
        $bindTypes   .= 's';
        $bindValues[] = $sealedBefore;
    } elseif ($customizationProvided) {
        // 📌 A plain record: the file name, which every redraw changes (#232),
        //    so the picture and the saved style always come from one redraw.
        //    The style text too: a copy of the site still running an older
        //    program redraws over the same file name. (Compared as bytes:
        //    MySQL's JSON type does not equal a plain string.)
        if (contentStoreReady()) {
            $stillAsRead = ' AND `contentSealed` IS NULL AND `contentKeyID` IS NULL';
        }
        $stillAsRead .= ' AND `qrFilePath` <=> ? AND CAST(`qrOptions` AS BINARY) = ?';
        $bindTypes   .= 'ss';
        $bindValues[] = $oldStored;
        $bindValues[] = $optionsAsRead;
    }

    try {
        $updateStmt = dbQuery(
            'UPDATE `tblQRCodes` SET ' . implode(', ', $setClauses) . ' WHERE `qrID` = ? AND `userID` = ? AND `deletedAt` IS NULL' . $stillAsRead,
            $bindTypes,
            $bindValues
        );
        $changedRows = $updateStmt->affected_rows;
        $updateStmt->close();

        // 🔐 #225: someone else changed the record while the picture was being
        //    redrawn. Ours is thrown away and theirs is left alone. (Every
        //    redraw has a new file name, so 0 rows can only mean that.)
        if ($customizationProvided && $changedRows === 0) {
            if ($savedPath !== null) {
                @unlink($savedPath);
            }
            errorResponse('The QR code changed while it was being redrawn. Please try again.', 409, 'CODE_CHANGED');
            return;
        }

        // 🧹 The record now points at the new file, so the old one goes (only
        //    now: had the update failed, it would still be the code's picture).
        if ($customizationProvided && $oldReal !== null && $oldReal !== $newReal
            && !@unlink($oldReal) && is_file($oldReal) && function_exists('logError')
        ) {
            logError('warning', 'A replaced picture could not be removed', 'qrID: ' . (int) $row['qrID']);
        }
        // 🧹 Deleted (or the account erased) while the picture was redrawn.
        if ($customizationProvided) {
            qrRemoveFileIfCodeGone((int) $row['qrID'], $savedPath);
        }
    } catch (\Throwable $e) {
        // 🧹 The update may have happened before the error (a lost
        //    connection), so the record is read again on a new connection and
        //    only a file it does not point at is removed.
        if ($customizationProvided && $savedPath !== null) {
            qrPatchTidyAfterError((int) $row['qrID'], $newReal, $oldReal);
        }
        if (function_exists('logError')) {
            logError('error', 'Update saved QR code failed', 'uuid: ' . $uuid . ' | ' . logErrorKind($e));
        }
        errorResponse('The QR code could not be updated. Please try again.', 500, 'UPDATE_FAILED');
        return;
    }

    if (function_exists('logActivity')) {
        logActivity(
            'qr_updated',
            'Updated saved QR code: ' . $uuid,
            'qr_code',
            (int) $row['qrID'],
            [
                'uuid'                 => $uuid,
                'labelChanged'         => $labelProvided,
                'visibilityChanged'    => $isPublicProvided,
                'customizationChanged' => $customizationProvided,
                'referenceChanged'     => $referenceProvided,
            ]
        );
    }

    $refreshed    = fetchQrCodeRowByUuid($uuid);
    $newReference = null;
    if (isset($refreshed['externalRef'])) {
        $newReference = $refreshed['externalRef'];
    }

    successResponse(
        [
            'uuid'       => $uuid,
            'label'      => $refreshed['qrLabel'] ?? null,
            'is_public'  => (bool) ($refreshed['isPublic'] ?? 0),
            'format'     => $refreshed['qrOutputFormat'] ?? null,
            'updated_at' => apiDateTime($refreshed['updatedAt'] ?? null),
            // 🗓️ #232: a change here never moves the date.
            'keep_until' => apiDateTime($refreshed['keepUntil'] ?? null),
            // 🗣️ #197: what the change could not do as asked (an empty list when nothing).
            'notes'      => $patchNotes,
            'external_ref' => $newReference,
        ],
        'QR code updated successfully.'
    );
}

/**
 * 🔖 May a code's reference be changed to this? Sends the refusal itself (and
 *    ends) when not.
 *
 * @param array<string, mixed> $row   From fetchQrCodeRowByUuid()
 * @param mixed                $asked The request's "external_ref" (null empties it)
 * @return void
 */
function patchReferenceOrRefuse(array $row, #[\SensitiveParameter] mixed $asked): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_app_reference.php';
    if ($asked !== null && (!is_string($asked) || !appReferenceIsValid($asked))) {
        errorResponse('Field "external_ref" must be null (to remove it) or ' . CUERCODE_APP_REFERENCE_RULE . ' Nothing was changed.', 400, 'INVALID_EXTERNAL_REF');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    if (!function_exists('dynamicQrPictureNeedsGate')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
    }
    if (dynamicQrPictureNeedsGate($row)) {
        errorResponse('"external_ref" cannot be used with dynamic codes yet. Nothing was changed.', 400, 'EXTERNAL_REF_NOT_POSSIBLE');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    if (!appReferenceUsable()) {
        appReferenceSendUnavailable('Nothing was changed.');
    }
}

/**
 * 🔖 Change the reference of a code its maker has not saved, and answer.
 *
 * @param array<string, mixed> $row    From fetchQrCodeRowByUuid()
 * @param mixed                $asked  The request's "external_ref"
 * @param int                  $userID The account that made the code
 * @return void (sends the response and exits)
 */
function patchUnsavedCodeReference(array $row, #[\SensitiveParameter] mixed $asked, int $userID): void
{
    patchReferenceOrRefuse($row, $asked);
    $uuid = (string) $row['qrUUID'];
    try {
        appReferenceSetOnUnsaved((int) $row['qrID'], $userID, $asked);
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Update of an unsaved QR code failed', 'uuid: ' . $uuid . ' | ' . logErrorKind($e));
        }
        errorResponse('The QR code could not be updated. Please try again.', 500, 'UPDATE_FAILED');
        return; // @codeCoverageIgnore - errorResponse exits
    }

    // 🗑️ Gone meanwhile (deleted, or its keeping time passed)?
    $refreshed = fetchQrCodeRowByUuid($uuid);
    if ($refreshed === null) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return; // @codeCoverageIgnore - errorResponse exits
    }
    if (function_exists('logActivity')) {
        logActivity('qr_updated', 'Updated unsaved QR code: ' . $uuid, 'qr_code', (int) $row['qrID'], ['uuid' => $uuid, 'referenceChanged' => true]);
    }

    successResponse(
        [
            'uuid'         => $uuid,
            'label'        => $refreshed['qrLabel'],
            'is_public'    => (bool) $refreshed['isPublic'],
            'format'       => (string) $refreshed['qrOutputFormat'],
            'updated_at'   => apiDateTime($refreshed['updatedAt']),
            'keep_until'   => apiDateTime($refreshed['keepUntil']),
            'notes'        => [],
            'external_ref' => $refreshed['externalRef'],
        ],
        'QR code updated successfully.'
    );
}

// ==============================================================================
// 🧹 Tidying up after a redraw whose update failed, or may have failed
// ==============================================================================

/**
 * 🔎 Where a record's picture is NOW, read on a NEW connection (the usual one
 *    may be the thing that broke). The read takes a shared lock, so an update
 *    still finishing on the old connection is waited for.
 *
 * @param int $qrID
 * @return array{deleted: bool, path: string|null}|null Null when it cannot be read
 */
function qrPatchReadStoredAfresh(int $qrID): ?array
{
    try {
        $port = 3306;
        if (defined('DB_PORT')) {
            $port = (int) DB_PORT;
        }
        $db = new \mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, $port);
        if ($db->connect_errno !== 0) {
            return null;
        }
        $db->set_charset('utf8mb4');
        $stmt = $db->prepare('SELECT `qrFilePath`, `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ? LIMIT 1 LOCK IN SHARE MODE');
        if ($stmt === false) {
            $db->close();
            return null;
        }
        $stmt->bind_param('i', $qrID);
        if (!$stmt->execute()) {
            $db->close();
            return null;
        }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $db->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return ['deleted' => true, 'path' => null];
    }

    return ['deleted' => ($row['deletedAt'] !== null), 'path' => $row['qrFilePath']];
}

/**
 * 🧮 Which of the two pictures may be removed after a failed redraw. PURE.
 *    The one the record points at is always kept.
 *
 * @param bool        $deleted The code has been deleted
 * @param string|null $pointed The full path the record points at (null: none)
 * @param string|null $new     The picture just written
 * @param string|null $old     The picture from before
 * @return array<int, string>
 */
function qrPatchFilesToRemoveAfterError(bool $deleted, ?string $pointed, ?string $new, ?string $old): array
{
    if ($deleted) {
        if ($new === null) {
            return [];
        }
        return [$new];
    }
    // ✅ The update did happen: the old picture is the spare one.
    if ($new !== null && $pointed === $new) {
        if ($old !== null && $old !== $new) {
            return [$old];
        }
        return [];
    }
    // 🔀 Another redraw switched it to a picture of its own: both of ours are
    //    spare (#232).
    if ($pointed !== null && $pointed !== $old) {
        $spare = [];
        foreach ([$new, $old] as $file) {
            if ($file !== null && !in_array($file, $spare, true)) {
                $spare[] = $file;
            }
        }
        return $spare;
    }
    // ↩️ It did not: the new picture is the spare one (unless it was written
    //    over the old file).
    if ($new !== null && $new !== $old) {
        return [$new];
    }

    return [];
}

/**
 * 🧹 After an error following a redraw: keep whatever the record points at,
 *    remove the spare. If that cannot be told, keep both and log it.
 *
 * @param int         $qrID
 * @param string|null $new
 * @param string|null $old
 * @return void
 */
function qrPatchTidyAfterError(int $qrID, ?string $new, ?string $old): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_uploads.php';
    $found   = qrPatchReadStoredAfresh($qrID);
    $pointed = null;
    $known   = ($found !== null);
    if ($found !== null && $found['path'] !== null && $found['path'] !== '') {
        $pointed = uploadsResolve((string) $found['path'], 'qrcodes');
        // ⚠️ A path that cannot be followed tells nothing.
        $known = ($pointed !== null);
    }
    if (!$known) {
        if (function_exists('logError')) {
            logError('warning', 'A redraw failed and its record could not be checked; both pictures were kept', 'qrID: ' . $qrID);
        }
        return;
    }

    foreach (qrPatchFilesToRemoveAfterError($found['deleted'], $pointed, $new, $old) as $spare) {
        if (is_file($spare) && !@unlink($spare) && function_exists('logError')) {
            logError('warning', 'A spare picture could not be removed', 'qrID: ' . $qrID);
        }
    }
}

// ==============================================================================
// 🗑️ handleDeleteQRCode() - DELETE /api/v1/qrcodes/{uuid}
// ==============================================================================

/**
 * 🗑️ Handle DELETE /api/v1/qrcodes/{uuid}
 *
 * Deletes a code the caller OWNS, or one they made and nobody has saved (#232):
 * its contents and picture are removed and a bare record stays (see the file
 * header). Ownership is checked before any
 * mutation; not owned -> 404.
 *
 * @param string $uuid The QR code's UUID v4.
 * @param array  $auth The router's authentication context.
 *
 * @return void (sends a JSON/XML response and exits)
 */
function handleDeleteQRCode(string $uuid, array $auth): void
{
    if (!isValidQrUuid($uuid)) {
        errorResponse('Invalid QR code identifier format.', 400, 'INVALID_UUID');
        return;
    }

    $currentUserId = function_exists('resolveUserIdFromAuth') ? resolveUserIdFromAuth($auth) : null;

    if ($currentUserId === null) {
        errorResponse('Unable to resolve the authenticated account for this request.', 401, 'AUTH_REQUIRED');
        return;
    }

    if (!function_exists('dbQuery')) {
        errorResponse('The saved-codes service is temporarily unavailable.', 503, 'SERVICE_UNAVAILABLE');
        return;
    }

    $row = fetchQrCodeRowByUuid($uuid);

    if ($row === null) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    $ownerUserId = $row['userID'] !== null ? (int) $row['userID'] : null;

    // 🔐 IDOR guard - neither owned, nor made by the caller and not saved -> 404
    //    (never 403).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_code_retention.php';
    $isUnsaved = codeUnsavedIsOf((int) $row['qrID'], $currentUserId);
    if (!qrCodeIsWritableBy($ownerUserId, $currentUserId) && !$isUnsaved) {
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    // 🔗 Round-nine review, Info 5 (decision 0047): a dynamic code's picture
    //    cannot be drawn again, so deleting it needs the "dynamic" scope too.
    qrCodeRequireDynamicScopeFor($row, $auth);

    // 🗑️ #232: contents and picture go at once; a bare record stays. Each
    //    statement checks again whose code it is.
    // 🔗 ?stop_link=true: also end the short link of a web-link code, so that
    //    printed copies stop working. Without it they go on (decision 0129).
    $stopLink = false;
    if (isset($_GET['stop_link'])) {
        if (!in_array($_GET['stop_link'], ['true', 'false'], true)) {
            errorResponse('Query parameter "stop_link" must be true or false.', 400, 'INVALID_REQUEST');
            return;
        }
        $stopLink = ($_GET['stop_link'] === 'true');
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_web_links.php';
    $linkStopped = null;
    $wasDeleted  = true;
    try {
        $linkStopped = webLinkStopForDeletedCode((int) $row['qrID'], $currentUserId, $stopLink);
        if ($isUnsaved) {
            $wasDeleted = codeRetentionDeleteUnsaved((int) $row['qrID'], $currentUserId);
        } else {
            codeRetentionDeleteSaved((int) $row['qrID'], $currentUserId);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Delete saved QR code failed', 'uuid: ' . $uuid . ' | ' . logErrorKind($e));
        }
        errorResponse('The QR code could not be deleted. Please try again.', 500, 'DELETE_FAILED');
        return;
    }
    if (!$wasDeleted) {
        // 📌 Saved, or gone, since it was looked at.
        errorResponse('QR code not found.', 404, 'NOT_FOUND');
        return;
    }

    if (function_exists('logActivity')) {
        logActivity('qr_deleted', 'Deleted QR code: ' . $uuid, 'qr_code', (int) $row['qrID'], ['uuid' => $uuid]);
    }

    // 💬 Only a code that held a working short link gets the extra words.
    if ($linkStopped === null) {
        successResponse([], 'QR code deleted successfully.');
        return;
    }
    successResponse(['short_link_stopped' => $linkStopped], 'QR code deleted successfully. ' . webLinkDeletedNote($linkStopped));
}

// ==============================================================================
// 🔀 handleQrCodeItem() - Router-facing dispatcher for GET/PATCH/DELETE /qrcodes/{uuid}
// ==============================================================================

/**
 * 🔗 Round-nine review, Info 5 (decision 0047): an API key may delete or
 *    relabel the picture of a DYNAMIC code (dynamicQrPictureNeedsGate():
 *    its type, or a code linked to it) only with the separate "dynamic"
 *    scope - nothing can draw that picture again, so a key without it could
 *    leave the member with a counted code and no picture. A website session
 *    is not scope-limited. Answers 403 INSUFFICIENT_SCOPE and stops, or
 *    returns.
 *
 * @param array<string, mixed> $row  From fetchQrCodeRowByUuid()
 * @param array<string, mixed> $auth
 * @return void
 */
function qrCodeRequireDynamicScopeFor(array $row, array $auth): void
{
    if (!function_exists('dynamicQrPictureNeedsGate')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_redirects.php';
    }
    if (!dynamicQrPictureNeedsGate($row)) {
        return;
    }

    $allowed = false;
    if (function_exists('apiKeyAllowsDynamicCodes')) {
        $allowed = apiKeyAllowsDynamicCodes($auth);
    } elseif (!isset($auth['method']) || $auth['method'] !== 'api_key') {
        $allowed = true;
    }
    if ($allowed) {
        return;
    }

    errorResponse(
        'This API key does not have the required scope: "dynamic". Deleting or relabelling a dynamic code\'s picture is part of that separate permission: create a key with it in your account dashboard.',
        403,
        'INSUFFICIENT_SCOPE',
        ['required_scope' => 'dynamic']
    );
}

/**
 * 🔀 Dispatch a "/qrcodes/{uuid}" request to the method-specific handler.
 *
 * The router (public_html/api/v1/index.php) matches a route by PATTERN, not
 * by pattern+method - GET/PATCH/DELETE on "qrcodes/{uuid}" therefore share
 * ONE route table entry and ONE handler. This function reads
 * $_SERVER['REQUEST_METHOD'] (already validated against the route's allowed
 * methods list by the router before dispatch) and calls the appropriate
 * method-specific function above.
 *
 * @param string $uuid        The QR code's UUID v4 (from the route parameter).
 * @param array  $requestBody The parsed JSON request body (only meaningful for PATCH).
 * @param array  $auth        The router's authentication context.
 *
 * @return void (delegates to a handler that sends the response and exits)
 */
function handleQrCodeItem(string $uuid, array $requestBody, array $auth): void
{
    if (isset($_SERVER['REQUEST_METHOD'])) {
        $method = strtoupper($_SERVER['REQUEST_METHOD']);
    } else {
        $method = 'GET';
    }

    switch ($method) {
        case 'PATCH':
            handlePatchQRCode($uuid, $requestBody, $auth);
            return;

        case 'DELETE':
            handleDeleteQRCode($uuid, $auth);
            return;

        case 'GET':
        default:
            handleGetQRCode($uuid, $auth);
            return;
    }
}
