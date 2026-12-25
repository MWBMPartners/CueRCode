<?php
/**
 * ==============================================================================
 * 📊 CueRCode - Activity Logging
 * ==============================================================================
 *
 * Path: _functions/fn_activity_log.php
 *
 * Provides functions for logging application activity events to the
 * tblActivityLog database table. This covers normal operational events
 * (not just errors), such as QR code generation, setting changes, API
 * calls, downloads, logins, and other user/system actions.
 *
 * Each log entry captures the activity type, detail, related entity,
 * user context, session, IP address, user agent, and optional JSON data.
 *
 * 🙈 ERROR-LOG FALLBACKS HIDE EMAIL ADDRESSES (#126): when the database is not
 * available, or the insert fails, logActivity() writes a one-line summary to
 * PHP's error log instead. That log is less protected than the database (on a
 * web request it is a server file; on the command line - the email queue
 * runner, run by cron - it is the terminal, which cron emails to the owner),
 * and for email events the detail is "To: <address> | Subject: ...". Since
 * #126 both fallbacks pass everything through cleanLogText()
 * (fn_log_mask.php), which replaces every address-shaped piece of text with
 * "[address]" and removes control characters. The DATABASE row keeps the
 * full detail, but not for ever (#129, #237): the email queue runner empties
 * the text of email entries after the email-record periods and keeps the bare
 * entry (emptyOldEmailActivityRows(), fn_email.php), and erasing an account takes
 * its address out of them (activityLogEraseEmailAddress(), below).
 *
 * @package     CueRCode
 * @subpackage  Logging
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.3.0 (#227: no raw session id is stored)
 * @since       Phase 1
 * @see         fn_log_mask.php - cleanLogText(), used by the error-log fallbacks (#126)
 * @see         https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 * @see         https://dev.mysql.com/doc/refman/8.0/en/json.html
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

// 🙈 #126: the error-log fallbacks below mask email addresses with
//    cleanLogText(). Loaded here as well as by bootstrap.php, because this
//    file must work even when loaded on its own (the tests and child
//    processes load single files). require_once works from the real file
//    path, so when bootstrap.php has already loaded it this does nothing.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_log_mask.php';

// 🔀 #151: cuercodeClampInt() (PHP 8.6 clamp() where it exists, max(min()) otherwise).
//    Loaded here as well as by bootstrap.php so this file works when loaded on its
//    own (the tests and the cron runner do that). require_once does nothing twice.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_compat.php';

// 🏷️ #210 P4: siteCopyRowTag() - every activity line says which copy of the
//    site wrote it (upgrade 0042). Loaded here for the same reason.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_site_copy_rows.php';

// ==============================================================================
// 🧽 Visitor details of an erased account (#237)
// ==============================================================================

/**
 * 🧽 Should the rest of this request write no internet address or browser
 *    name? An erasure switches it on, so no later line of the same request
 *    puts back what it has just emptied.
 *
 * @param bool|null $set True or false to set it; null only asks
 * @return bool
 */
function activityLogOmitVisitorDetails(?bool $set = null): bool
{
    static $omit = false;

    if ($set !== null) {
        $omit = $set;
    }

    return $omit;
}

/**
 * 🧽 Empty the internet address and browser name in every activity line of an
 *    account: lines it wrote (userID) and lines about it (entity "user"). The
 *    lines stay. A database error throws, so the caller undoes everything.
 *
 * @param int    $userID      The account
 * @param string $removedDate recordDetailsRemovedSql('tblActivityLog'), asked
 *                            before the caller's transaction
 * @return void
 */
function activityLogForgetVisitor(int $userID, string $removedDate): void
{
    // 📌 Two statements, so each uses its own index.
    foreach (['`userID` = ?', "`entityType` = 'user' AND `entityID` = ?"] as $where) {
        $stmt = dbQuery(
            'UPDATE `tblActivityLog` SET ' . $removedDate . '`requestIP` = NULL, `userAgent` = NULL WHERE ' . $where
            . ' AND (`requestIP` IS NOT NULL OR `userAgent` IS NOT NULL)',
            'i',
            [$userID]
        );
        $stmt->close();
    }
}

/**
 * 🧽 The same for the error log: empty the internet address and browser name
 *    in every line an account's requests wrote. The kept request headers go
 *    too, because they repeat the browser name (and, behind a proxy, the
 *    address). What went wrong, where and when stays. A database error throws,
 *    so the caller undoes everything.
 *
 * @param int    $userID      The account
 * @param string $removedDate recordDetailsRemovedSql('tblErrorLog'), asked
 *                            before the caller's transaction
 * @return void
 */
function errorLogForgetVisitor(int $userID, string $removedDate): void
{
    $stmt = dbQuery(
        'UPDATE `tblErrorLog` SET ' . $removedDate . '`requestIP` = NULL, `userAgent` = NULL, `requestHeaders` = NULL WHERE `userID` = ?'
        . ' AND (`requestIP` IS NOT NULL OR `userAgent` IS NOT NULL OR `requestHeaders` IS NOT NULL)',
        'i',
        [$userID]
    );
    $stmt->close();
}

// ==============================================================================
// 📝 logActivity() - Log an activity event
// ==============================================================================

/**
 * 📝 Log an activity event to the tblActivityLog database table
 *
 * Records a structured activity log entry with full request context.
 * This function is designed for normal operational events (as opposed to
 * logError() which is for errors and exceptions).
 *
 * Common activity types include:
 *   - qr_generated    : A QR code was generated
 *   - qr_downloaded   : A QR code was downloaded
 *   - setting_changed : A setting was modified
 *   - api_call        : An API request was made
 *   - login           : A user logged in
 *   - logout          : A user logged out
 *   - api_key_created : An API key was created
 *   - install         : Database was installed
 *
 * @param string      $type       The activity type identifier (e.g., 'qr_generated')
 * @param string      $detail     Human-readable description of the activity (default: '')
 * @param string|null $entityType Related entity type (e.g., 'qr_code', 'setting', 'api_key', 'user')
 * @param int|null    $entityID   ID of the related entity in its respective table
 * @param array       $extra      Additional context data stored as JSON in additionalData column.
 *                                Can contain any key-value pairs relevant to the activity.
 *
 * @return void
 *
 * @see https://www.php.net/manual/en/reserved.variables.server.php
 * @see https://www.php.net/manual/en/function.session-id.php
 * @see https://www.php.net/manual/en/function.json-encode.php
 *
 * @example
 *   // Log a QR code generation event
 *   logActivity(
 *       'qr_generated',
 *       'Generated PNG QR code for URL: https://example.com',
 *       'qr_code',
 *       42,
 *       ['format' => 'png', 'size' => 800, 'type' => 'url']
 *   );
 *
 *   // Log a setting change
 *   logActivity(
 *       'setting_changed',
 *       'Changed site_name from "Old Name" to "New Name"',
 *       'setting',
 *       15,
 *       ['key' => 'site_name', 'old_value' => 'Old Name', 'new_value' => 'New Name']
 *   );
 *
 *   // Log a simple event
 *   logActivity('api_call', 'GET /api/v1/generate');
 */
function logActivity(
    string  $type,
    string  $detail = '',
    ?string $entityType = null,
    ?int    $entityID = null,
    array   $extra = [],
    bool    $visitorDetails = true
): void {
    // 📝 The work is done by logActivityChecked() below; ordinary callers do
    //    not need to know whether the row was written, so the answer is
    //    simply not used here (behaviour unchanged since before Codex round 2).
    logActivityChecked($type, $detail, $entityType, $entityID, $extra, $visitorDetails);
}

/**
 * ✅ Log an activity event exactly like logActivity(), and SAY whether the
 *    database row was really written (independent review, Codex round 2
 *    finding R2-1, 2026-11-25).
 *
 * logActivity() never reports failure: when the database is missing or the
 * insert fails it writes a line to PHP's error log and carries on. That is
 * right for ordinary events, but not when the activity row stands in for an
 * admin change-log row (adminAuditOrFallback(), fn_admin.php, used before
 * the change-log table exists): there, a lost row must stop the admin action.
 * So this returns true ONLY when the insert ran and wrote exactly one row;
 * every other outcome (no database, an error, zero rows) returns false. The
 * error-log fallback lines are written exactly as before.
 *
 * @param string      $type       Activity type identifier (e.g. 'reauth.success')
 * @param string      $detail     Human-readable description
 * @param string|null $entityType Related entity type
 * @param int|null    $entityID   ID of the related entity
 * @param array       $extra      Extra context, stored as JSON
 *
 * @return bool True only when one tblActivityLog row was written
 */
function logActivityChecked(
    string  $type,
    string  $detail = '',
    ?string $entityType = null,
    ?int    $entityID = null,
    array   $extra = [],
    bool    $visitorDetails = true
): bool {
    // ==================================================================
    // 📋 Gather request context
    // @see https://www.php.net/manual/en/reserved.variables.server.php
    // ==================================================================

    // 👤 #228: who did it - the signed-in person, or on the API the account
    //    whose key or page token the request proved (fn_request_actor.php).
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_request_actor.php';
    $userID = requestActor()['userID'];

    // 🎫 A REFERENCE to the session, never the session id itself (#227).
    //    Whoever holds a live session id can take that session over, so a copy
    //    of it must not sit in a log table. What is stored is the first 16
    //    characters of its SHA-256 hash: enough to see which lines came from
    //    the same session, and the same value the error log stores
    //    (fn_error_handler.php, F-022), so the two can be matched. No secret
    //    key is needed: a session id is long and random, so it cannot be
    //    guessed back from the hash. The clean-up changes older rows the same
    //    way (scrubOldLogSecrets(), fn_email.php).
    // @see https://www.php.net/manual/en/function.session-id.php
    // @see https://www.php.net/manual/en/function.session-status.php
    $sessionID = null;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $rawSessionID = session_id();
        if (is_string($rawSessionID) && $rawSessionID !== '') {
            $sessionID = substr(hash('sha256', $rawSessionID), 0, 16);
        }
    }

    // 🌍 Client IP address - use getClientIP() if available (trusted proxy aware),
    // otherwise fall back to REMOTE_ADDR only (prevents IP spoofing via headers).
    // @see fn_client_ip.php - getClientIP() (decision 0014; loaded on every page)
    // @see https://www.php.net/manual/en/reserved.variables.server.php
    if (function_exists('getClientIP')) {
        $requestIP = getClientIP();
    } else {
        if (isset($_SERVER['REMOTE_ADDR'])) {
            $requestIP = $_SERVER['REMOTE_ADDR'];
        } else {
            $requestIP = 'unknown';
        }
    }

    // 🖥️ User agent string
    if (isset($_SERVER['HTTP_USER_AGENT'])) {
        $userAgent = $_SERVER['HTTP_USER_AGENT'];
    } else {
        $userAgent = 'unknown';
    }

    // 🌐 Build the full request URL
    // @see https://www.php.net/manual/en/reserved.variables.server.php
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $scheme = 'https';
    } else {
        $scheme = 'http';
    }
    if (isset($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
    } else {
        if (isset($_SERVER['SERVER_NAME'])) {
            $host = $_SERVER['SERVER_NAME'];
        } else {
            $host = 'unknown';
        }
    }
    if (isset($_SERVER['REQUEST_URI'])) {
        $requestURI = $_SERVER['REQUEST_URI'];
    } else {
        $requestURI = '/';
    }
    $requestURL = $scheme . '://' . $host . $requestURI;

    // 🧽 #237: no internet address or browser name on this line, when the
    //    caller says so or an account was erased earlier in this request.
    $storedIP    = mb_substr($requestIP, 0, 45);
    $storedAgent = null;
    if (!$visitorDetails || activityLogOmitVisitorDetails()) {
        $storedIP  = null;
        $userAgent = null;
    }

    // 📦 Encode additional data as JSON (or null if empty)
    // @see https://www.php.net/manual/en/function.json-encode.php
    if (!empty($extra)) {
        $additionalDataJSON = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $additionalDataJSON = null;
    }

    // 🙈 #227: no sign-in token in what is stored (or written to PHP's error
    //    log below). The page address also loses token, code, state and email
    //    values, exactly as in the error log: a one-time link may still work.
    //    The detail keeps its email address on purpose (#129 removes it later).
    $detail     = maskSessionTokensInPaths($detail);
    $requestURL = maskSecretQueryValues(maskSessionTokensInPaths($requestURL));
    if (is_string($additionalDataJSON)) {
        $additionalDataJSON = maskLogJson($additionalDataJSON, 'maskSessionTokensInPaths');
        if ($additionalDataJSON === '') {
            $additionalDataJSON = null;
        }
    }

    // ✂️ Cut AFTER masking, so a very long address or browser name can never
    //    make the database refuse the whole line.
    $detail     = cutToLogColumn('activityDetail', $detail);
    $requestURL = cutToLogColumn('requestURL', $requestURL);
    if ($userAgent !== null) {
        $storedAgent = mb_substr(cutToLogColumn('userAgent', (string) $userAgent), 0, 500);
    }

    // ==================================================================
    // 🗄️ Insert into tblActivityLog
    // Uses dbQuery() prepared statement from db_connect.php.
    // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    // ==================================================================
    try {
        // ✅ Verify dbQuery() is available
        if (!function_exists('dbQuery')) {
            // ❌ Database not available - fall back to error_log
            // @see https://www.php.net/manual/en/function.error-log.php
            if ($entityType !== null) {
                $entityTypeStr = $entityType;
            } else {
                $entityTypeStr = 'none';
            }
            if ($entityID !== null) {
                $entityIDStr = $entityID;
            } else {
                $entityIDStr = 'none';
            }
            // 🙈 #126: this is the plain-text channel (on the command line, the
            //    cron email). For email events $detail is "To: <address> |
            //    Subject: ...", so the type and detail go through cleanLogText(),
            //    which hides email addresses and control characters. The entity
            //    type and ID are code-supplied labels and a number, never personal.
            //    Rejected: leaving $detail out altogether - it would lose what
            //    happened, when only the address in it is personal.
            error_log(
                'CueRCode Activity [' . cleanLogText($type, 100) . ']: ' . cleanLogText($detail, 1000)
                . ' | Entity: ' . $entityTypeStr . ':' . $entityIDStr
            );
            // ❌ Only the error log has it - not a database row.
            return false;
        }

        // 🏷️ #210 P4: which copy wrote the line (upgrade 0042; before it,
        //    every copy writes as before - a log line is never acted on).
        $copyTag = siteCopyRowTag('tblActivityLog');

        $stmt = dbQuery(
            "INSERT INTO `tblActivityLog` ("
            . $copyTag['column']
            . "`activityType`, `activityDetail`, `entityType`, `entityID`, "
            . "`userID`, `sessionID`, `requestIP`, `userAgent`, `requestURL`, "
            . "`additionalData`"
            . ") VALUES (" . $copyTag['mark'] . "?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            // 🔗 bind_param type string - one letter per bound parameter, in order.
            // VERIFIED bind mapping (2026-06-28, B-020 fix):
            //   pos  type  param           PHP type   column type
            //   ---  ----  --------------  ---------  -------------------------
            //    1    s    activityType    string     VARCHAR(100)
            //    2    s    activityDetail  string     TEXT
            //    3    s    entityType      string|null VARCHAR(50)
            //    4    i    entityID        int|null   BIGINT UNSIGNED
            //    5    i    userID          int|null   INT UNSIGNED
            //    6    s    sessionID       string|null VARCHAR(128)  <-- was wrongly 'i'; a 16-character hash (#227)
            //    7    s    requestIP       string     VARCHAR(45)
            //    8    s    userAgent       string     VARCHAR(500)
            //    9    s    requestURL      string     VARCHAR(2048)
            //   10    s    additionalData  string|null JSON
            // 🐛 B-020 fix: sessionID (pos 6) is non-numeric text (a hex
            //    reference to the session, #227); the previous 'sssiiissss' bound it as an
            //    integer, coercing it to 0 and corrupting the stored value. The
            //    correct type string is 'sssiisssss'.
            //   (#210 P4: the copy's tag, when there is one, goes first.)
            $copyTag['types'] . 'sssiisssss',
            [
                ...$copyTag['params'],                // siteCopy (upgrade 0042), or nothing
                mb_substr($type, 0, 100),            // activityType (VARCHAR 100)
                $detail,                              // activityDetail (TEXT)
                $entityType,                          // entityType (VARCHAR 50, nullable)
                $entityID,                            // entityID (BIGINT UNSIGNED, nullable)
                $userID,                              // userID (INT UNSIGNED, nullable)
                $sessionID,                           // sessionID: hash reference, never the raw id (#227)
                $storedIP,                            // requestIP (VARCHAR 45, nullable)
                $storedAgent,                         // userAgent (VARCHAR 500, nullable)
                mb_substr($requestURL, 0, 2048),      // requestURL (VARCHAR 2048)
                $additionalDataJSON,                  // additionalData (JSON, nullable)
            ]
        );
        // ✅ R2-1: written only when the insert reports exactly one new row.
        $written = ($stmt->affected_rows === 1);
        $stmt->close();

        if (!$written) {
            error_log('CueRCode Activity Log FAILED [' . cleanLogText($type, 100) . ']: the insert wrote no row');
        }

        return $written;
    } catch (\Throwable $e) {
        // ❌ Database insert failed - fall back to error_log
        // We use error_log() directly instead of logError() to avoid potential
        // circular dependency issues (logError may also call logActivity in some setups).
        // @see https://www.php.net/manual/en/function.error-log.php
        //
        // 🔒 F-008 + #126: this is the plain-text channel (on the command line, the
        //    cron email). The database error can carry SQL text, so it goes through
        //    maskSensitiveForLog() when the error handler is loaded; everything goes
        //    through cleanLogText(), which hides email addresses and control characters.
        //    Before #126 this line printed the raw detail - for email events the
        //    recipient's address - and the raw driver message.
        //    Rejected: leaving $detail out (it loses what happened; only the address
        //    in it is personal), and reusing emailQueueSafeDetail() from fn_email.php
        //    (this file loads BEFORE fn_email.php, so a function_exists() check would
        //    silently skip the masking whenever fn_email.php was not loaded).
        $safeError = $e->getMessage();
        if (function_exists('maskSensitiveForLog')) {
            $safeError = maskSensitiveForLog($safeError);
        }
        error_log(
            'CueRCode Activity Log FAILED [' . cleanLogText($type, 100) . ']: ' . cleanLogText($detail, 1000)
            . ' | DB Error: ' . cleanLogText($safeError, 1000)
        );

        return false;
    }
}

// ==============================================================================
// 🗓️ logActivityOncePerDay() - the same event about one thing, once a day
// ==============================================================================

/**
 * 🗓️ Write an activity line about one thing only if none of the same type was
 *    written for it in the last 24 hours. For events that anybody can repeat
 *    as often as they like (a dead API key being retried), so they cannot
 *    fill the log.
 *
 * A short database "named lock" stops two requests at the same moment both
 * writing; a request that does not get it leaves the writing to the other.
 *
 * @param string $type       Activity type
 * @param string $entityType What it is about, for example 'api_key'
 * @param int    $entityID   Which one
 * @param string $detail     Plain description; never a secret
 * @return bool False when it is already recorded (or being recorded); true
 *              when this is the first today, also if it could not be written
 */
function logActivityOncePerDay(string $type, string $entityType, int $entityID, string $detail): bool
{
    if (!function_exists('dbQuery')) {
        return true;
    }

    // 🔒 Lock names are shared by the whole database server and are at most 64
    //    characters, so the database's name is part of what is hashed.
    $database = '';
    if (defined('DB_NAME')) {
        $database = DB_NAME;
    }
    $lockName = 'cuercode_once_' . substr(hash('sha256', $database . '|' . $type . '|' . $entityType . '|' . $entityID), 0, 40);

    try {
        $lockStmt = dbQuery('SELECT GET_LOCK(?, 0) AS `lockResult`', 's', [$lockName]);
        $lockRow  = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        if (!is_array($lockRow) || (int) $lockRow['lockResult'] !== 1) {
            return false;
        }

        try {
            $stmt = dbQuery(
                'SELECT `activityID` FROM `tblActivityLog` WHERE `entityType` = ? AND `entityID` = ? AND `activityType` = ? '
                . 'AND `createdAt` > DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1',
                'sis',
                [$entityType, $entityID, $type]
            );
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($row)) {
                return false;
            }

            // 🧽 No internet address or browser name: which thing it was is all
            //    that is needed, and these lines have no account to be erased with.
            logActivity($type, $detail, $entityType, $entityID, [], false);

            return true;
        } finally {
            $releaseStmt = dbQuery('SELECT RELEASE_LOCK(?)', 's', [$lockName]);
            $releaseStmt->close();
        }
    } catch (\Throwable $e) {
        error_log('CueRCode: a once-a-day activity line could not be written (' . get_class($e) . ')');

        return true;
    }
}

// ==============================================================================
// 📋 getRecentActivity() - Fetch recent activity log entries
// ==============================================================================

/**
 * 📋 Fetch recent activity log entries from the database
 *
 * Retrieves the most recent activity log entries ordered by timestamp
 * descending (newest first). Useful for admin dashboards, audit trails,
 * and monitoring application usage.
 *
 * Each returned row contains all columns from tblActivityLog, with the
 * additionalData JSON column decoded into a PHP array.
 *
 * @param int $limit Maximum number of entries to retrieve (default: 50, max: 1000)
 *
 * @return array Array of activity log entries (associative arrays), or empty array on failure
 *
 * @see https://www.php.net/manual/en/function.json-decode.php
 * @see https://www.php.net/manual/en/function.min.php
 *
 * @example
 *   // Get the 10 most recent activities
 *   $recent = getRecentActivity(10);
 *   foreach ($recent as $activity) {
 *       echo $activity['activityType'] . ': ' . $activity['activityDetail'] . PHP_EOL;
 *   }
 *
 *   // Get default (50) recent activities
 *   $activities = getRecentActivity();
 */
function getRecentActivity(int $limit = 50): array
{
    // 📌 Clamp the limit to a reasonable maximum to prevent excessive memory usage
    // @see https://www.php.net/manual/en/function.min.php
    // @see https://www.php.net/manual/en/function.max.php
    $limit = cuercodeClampInt($limit, 1, 1000);

    try {
        // ✅ Verify dbQuery() is available
        if (!function_exists('dbQuery')) {
            return [];
        }

        // 🗄️ Query the most recent activity entries
        // @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
        $stmt = dbQuery(
            "SELECT "
            . "`activityID`, `activityType`, `activityDetail`, `entityType`, `entityID`, "
            . "`userID`, `sessionID`, `requestIP`, `userAgent`, `requestURL`, "
            . "`additionalData`, `createdAt` "
            . "FROM `tblActivityLog` "
            . "ORDER BY `createdAt` DESC "
            . "LIMIT ?",
            'i',
            [$limit]
        );

        $result     = $stmt->get_result();
        $activities = [];

        // 🔄 Process each row
        while ($row = $result->fetch_assoc()) {
            // 📦 Decode the additionalData JSON column into a PHP array
            // @see https://www.php.net/manual/en/function.json-decode.php
            if ($row['additionalData'] !== null && $row['additionalData'] !== '') {
                $decodedData = json_decode($row['additionalData'], true);
                if ($decodedData !== null) {
                    $row['additionalData'] = $decodedData;
                } else {
                    $row['additionalData'] = [];
                }
            } else {
                $row['additionalData'] = [];
            }

            $activities[] = $row;
        }

        $stmt->close();

        return $activities;
    } catch (\Throwable $e) {
        // ❌ Query failed - log and return empty array
        if (function_exists('logError')) {
            logError('error', 'getRecentActivity failed', $e->getMessage());
        }
        return [];
    }
}

// ==============================================================================
// 🙈 #129: taking an erased account's address out of the email entries
// ==============================================================================

/**
 * 🗑️ Take one email address out of every email entry in the activity log
 *    (#129). The entries stay (what was sent, and when), the address goes.
 *
 * Called by eraseUserAccount() INSIDE its transaction, so the address is gone
 * exactly when the account is. It reads the matching rows first and then
 * changes them one by one by their number, so no range of the log is locked
 * and other pages can keep writing to it.
 *
 * ⚠️ What it does NOT do: an email still being sent at that very moment can
 * write one more entry afterwards; the retention clean-up removes it later.
 *
 * @param string $address The address being erased
 *
 * @return int How many entries were changed
 *
 * @throws \Throwable On a database error (the caller rolls back)
 */
function activityLogEraseEmailAddress(string $address): int
{
    if ($address === '') {
        return 0;
    }

    // 🛡️ "%", "_" and "\" are ordinary characters in an address but special in LIKE.
    $likePattern = 'To: ' . addcslashes($address, '\\%_') . ' |%';

    $stmt = dbQuery(
        'SELECT `activityID`, `activityDetail`, `additionalData` FROM `tblActivityLog` '
        . "WHERE `entityType` = 'email' AND `activityDetail` LIKE ?",
        's',
        [$likePattern]
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $changed = 0;

    foreach ($rows as $row) {
        $storedData = null;

        if ($row['additionalData'] !== null) {
            $storedData = (string) $row['additionalData'];
        }

        $replacement = activityLogEntryWithoutAddress((string) $row['activityDetail'], $storedData, $address);

        if ($replacement === null) {
            continue;
        }

        $updateStmt = dbQuery(
            'UPDATE `tblActivityLog` SET `activityDetail` = ?, `additionalData` = ? WHERE `activityID` = ?',
            'ssi',
            [$replacement['detail'], $replacement['additionalData'], (int) $row['activityID']]
        );
        $updateStmt->close();
        $changed++;
    }

    return $changed;
}
