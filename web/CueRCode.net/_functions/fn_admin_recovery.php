<?php
/**
 * ==============================================================================
 * 🆘 CueRCode - Emergency way back in for a locked-out Global Admin (#234)
 * ==============================================================================
 *
 * Path: _functions/fn_admin_recovery.php
 *
 * For an owner whose host has no command line (decision 0116). They make a
 * small text file on their own computer, upload it to the private folder
 * _auth_keys/ (which has no web address), and open /admin-recovery/. Being
 * able to put a file there proves they control the hosting; the long random
 * code, which is NOT in the file, proves they are the one who made it.
 *
 * WHAT KEEPS IT SAFE (every doubt is answered "no"):
 *   - without a valid file there is no page: /admin-recovery/ is a plain 404;
 *   - the live copy only (every copy shares the accounts, decision 0072), and
 *     HTTPS only, judged by the web server's own flag, never by a header;
 *   - the file is read as text, never run, and holds only the SHA-256 of the
 *     code. The code must be 64 hexadecimal characters, so a weak one that
 *     could be guessed from its hash is never accepted;
 *   - it lasts an hour at most, counted BOTH from now and from when the file
 *     arrived on the server, so a file dated next year cannot lie waiting;
 *   - after 3 wrong codes from one address in 15 minutes, more wrong ones from
 *     it are answered "too many" and not recorded. The right code always
 *     works, whatever was typed before. Wrong codes never cancel the file: the
 *     code is 256 random bits, so it cannot be guessed, and cancelling, or
 *     making a right code wait, would let a stranger keep the owner out. Only
 *     the right code for an account that may not be recovered cancels it;
 *   - one use: the file is removed before the change is kept, and the hash
 *     of every used or cancelled code stays in the change log, so uploading
 *     the same file again does nothing;
 *   - it only resets an account that ALREADY is a working Global Admin. It
 *     never makes an admin, gives a role or activates an account.
 *
 * One database "named lock" lets one attempt run at a time, so wrong codes
 * sent at the same moment are all counted and a code cannot be used twice.
 * The tries are counted in tblAdminAuditLog (never updated or deleted by any
 * code), so no database upgrade is needed. Only the first 20 for each file are
 * written there, so strangers cannot fill it.
 *
 * It uses no email, no Google/Microsoft sign-in and no human check, so it
 * works when those are broken, and it signs the admin in at the end because
 * the ordinary sign-in form may be the thing that is broken.
 *
 * 📦 LOADING: not loaded by bootstrap.php; only the page loads it. Loading it
 *    defines constants and functions only.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#234)
 * @see         docs/decisions/0116-emergency-admin-recovery-by-uploaded-file.md
 * @see         public_html/admin-recovery/index.php - the page
 * @see         tools/admin-recovery-file-maker.html - makes the file, offline
 * @see         _functions/fn_auth.php - accountRemoveOtherWaysIn(), loginUser()
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $adminRecoveryScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $adminRecoveryScriptFilename = '';
}
if (basename($adminRecoveryScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var string The recovery file's name, inside this copy's own _auth_keys/ folder. */
if (!defined('CUERCODE_ADMIN_RECOVERY_FILE_NAME')) {
    define('CUERCODE_ADMIN_RECOVERY_FILE_NAME', 'admin-recovery.txt');
}

/** @var int Longest a recovery file may last, in seconds. */
if (!defined('CUERCODE_ADMIN_RECOVERY_MAX_SECONDS')) {
    define('CUERCODE_ADMIN_RECOVERY_MAX_SECONDS', 3600);
}

/** @var int Seconds a file server's clock may differ from the web server's. */
if (!defined('CUERCODE_ADMIN_RECOVERY_CLOCK_SLACK')) {
    define('CUERCODE_ADMIN_RECOVERY_CLOCK_SLACK', 300);
}

/** @var int Largest recovery file that is read, in bytes. */
if (!defined('CUERCODE_ADMIN_RECOVERY_MAX_BYTES')) {
    define('CUERCODE_ADMIN_RECOVERY_MAX_BYTES', 2048);
}

/** @var int Most wrong codes written to the change log for one file. Later ones are refused all the same. */
if (!defined('CUERCODE_ADMIN_RECOVERY_MAX_LOGGED')) {
    define('CUERCODE_ADMIN_RECOVERY_MAX_LOGGED', 20);
}

/** @var int Wrong codes from one visitor address before more wrong ones are answered "too many" and not recorded. */
if (!defined('CUERCODE_ADMIN_RECOVERY_ADDRESS_WRONG')) {
    define('CUERCODE_ADMIN_RECOVERY_ADDRESS_WRONG', 3);
}

/** @var int Minutes they are counted for. */
if (!defined('CUERCODE_ADMIN_RECOVERY_ADDRESS_MINUTES')) {
    define('CUERCODE_ADMIN_RECOVERY_ADDRESS_MINUTES', 15);
}

/** @var string Named-lock name (at most 23 characters, see migrationLockNameSqlExpression()). */
if (!defined('CUERCODE_ADMIN_RECOVERY_LOCK_NAME')) {
    define('CUERCODE_ADMIN_RECOVERY_LOCK_NAME', 'cuercode_admin_recovery');
}

/** @var int Longest an attempt waits (seconds) for another one to finish. */
if (!defined('CUERCODE_ADMIN_RECOVERY_LOCK_WAIT')) {
    define('CUERCODE_ADMIN_RECOVERY_LOCK_WAIT', 5);
}

/** @var string entityType of every recovery row in the change log; the entityKey is the code's hash. */
if (!defined('CUERCODE_ADMIN_RECOVERY_ENTITY')) {
    define('CUERCODE_ADMIN_RECOVERY_ENTITY', 'recovery_file');
}

// ==============================================================================
// 🧠 PURE: the file and the code
// ==============================================================================

/**
 * 📄 Judge a recovery file. PURE.
 *
 * The file is exactly these four lines (either kind of line ending):
 *
 *     CueRCode admin recovery file v1
 *     code-sha256: <64 hexadecimal characters>
 *     email: <the Global Admin's address>
 *     expires-utc: 2026-12-24T15:30:00Z
 *
 * @param string $contents  The file's text
 * @param int    $changedAt When the file arrived on the server (its "changed" time,
 *                          which, unlike "modified", an upload cannot choose)
 * @param int    $now       Current Unix time
 * @return array{ok: bool, reason: string, hash: string, email: string, expiresAt: int}
 *         reason: '', 'malformed', 'expired' or 'too_far'
 */
function adminRecoveryFileCheck(string $contents, int $changedAt, int $now): array
{
    $result  = ['ok' => false, 'reason' => 'malformed', 'hash' => '', 'email' => '', 'expiresAt' => 0];
    $matches = [];

    // 📝 The optional first three bytes are the mark Windows Notepad may add.
    $pattern = '/\A(?:\xEF\xBB\xBF)?CueRCode admin recovery file v1\r?\n'
        . 'code-sha256: ([0-9a-f]{64})\r?\n'
        . 'email: ([^\r\n]{3,255})\r?\n'
        . 'expires-utc: ([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z)(?:\r?\n)*\z/';

    if (preg_match($pattern, $contents, $matches) !== 1) {
        return $result;
    }

    $email   = adminNormaliseEmail($matches[2]);
    $expires = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $matches[3], new \DateTimeZone('UTC'));

    // 📅 PHP quietly turns "31 February" into March; writing it back shows it.
    if ($email === '' || $expires === false || $expires->format('Y-m-d\TH:i:s\Z') !== $matches[3]) {
        return $result;
    }

    $expiresAt = $expires->getTimestamp();

    if ($expiresAt <= $now) {
        $result['reason'] = 'expired';
        return $result;
    }

    if ($expiresAt > $now + CUERCODE_ADMIN_RECOVERY_MAX_SECONDS
        || $expiresAt > $changedAt + CUERCODE_ADMIN_RECOVERY_MAX_SECONDS + CUERCODE_ADMIN_RECOVERY_CLOCK_SLACK) {
        $result['reason'] = 'too_far';
        return $result;
    }

    return ['ok' => true, 'reason' => '', 'hash' => $matches[1], 'email' => $email, 'expiresAt' => $expiresAt];
}

/**
 * 🔑 Is the typed code the one the file was made with? PURE.
 *
 * Spaces and line breaks picked up by copying are ignored, and capitals are
 * accepted. Anything that is not 64 hexadecimal characters, or that has too
 * little variety to have been made at random, is wrong even if its hash fits.
 *
 * @param string $typed    What was typed
 * @param string $fileHash The SHA-256 in the file
 * @return bool
 */
function adminRecoveryCodeMatches(#[\SensitiveParameter] string $typed, string $fileHash): bool
{
    $code = strtolower((string) preg_replace('/\s+/', '', $typed));

    if (preg_match('/\A[0-9a-f]{64}\z/', $code) !== 1 || count(count_chars($code, 1)) < 8) {
        return false;
    }

    return hash_equals($fileHash, hash('sha256', $code));
}

/**
 * 👤 Do these account rows name one working Global Admin? PURE. The same
 *    rule as the admin area itself (adminAccessDecision()): the role, active,
 *    and a checked email address. A waiting account that holds the role is
 *    refused: resetting it would turn it into a working admin.
 *
 * @param array<int, array> $rows From adminCliFindAccounts()
 * @return bool
 */
function adminRecoveryAccountAllowed(array $rows): bool
{
    if (count($rows) !== 1 || !isset($rows[0]['userID'])) {
        return false;
    }

    return adminAccessDecision(['userID' => (int) $rows[0]['userID']], $rows[0]) === 'admin';
}

/**
 * 🔒 Did the web server itself receive this request over HTTPS? PURE. A
 *    header such as X-Forwarded-Proto is ignored: a visitor can write one.
 *
 * @param array $server $_SERVER
 * @return bool
 */
function adminRecoveryIsHttps(array $server): bool
{
    if (!isset($server['HTTPS']) || !is_string($server['HTTPS'])) {
        return false;
    }

    return $server['HTTPS'] !== '' && strtolower($server['HTTPS']) !== 'off';
}

// ==============================================================================
// 📁 The file on the server
// ==============================================================================

/**
 * 📁 Where the recovery file goes: THIS copy's own _auth_keys/ folder, beside
 *    its credentials file. No other place is ever looked at.
 *
 * @return string
 */
function adminRecoveryFilePath(): string
{
    return CUERCODE_SITE_ROOT . '_auth_keys' . DIRECTORY_SEPARATOR . CUERCODE_ADMIN_RECOVERY_FILE_NAME;
}

/**
 * 📖 Read the file as text. A link to another file, a folder, or anything
 *    larger than a recovery file can be is not read.
 *
 * @param string $path Full path
 * @return array{state: string, contents: string, changedAt: int} state: 'missing', 'unreadable' or 'read'
 */
function adminRecoveryReadFile(string $path): array
{
    $result = ['state' => 'missing', 'contents' => '', 'changedAt' => 0];

    clearstatcache(true, $path);
    if (!is_link($path) && !file_exists($path)) {
        return $result;
    }

    $result['state'] = 'unreadable';
    if (is_link($path) || !is_file($path)) {
        return $result;
    }

    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return $result;
    }

    $details  = fstat($handle);
    $contents = stream_get_contents($handle, CUERCODE_ADMIN_RECOVERY_MAX_BYTES + 1);
    fclose($handle);

    if (!is_array($details) || !is_string($contents) || strlen($contents) > CUERCODE_ADMIN_RECOVERY_MAX_BYTES) {
        return $result;
    }

    return ['state' => 'read', 'contents' => $contents, 'changedAt' => (int) $details['ctime']];
}

/**
 * 🗑️ Remove the file and make sure it is gone.
 *
 * @param string $path Full path
 * @return bool True only when nothing is left at that path
 */
function adminRecoveryRemoveFile(string $path): bool
{
    @unlink($path);
    clearstatcache(true, $path);

    return !file_exists($path) && !is_link($path);
}

// ==============================================================================
// 🗄️ The change log: used, cancelled and wrong codes
// ==============================================================================

/**
 * 🔎 Has this code been used or cancelled, and how many wrong tries for its
 *    file are in the change log?
 *
 * @param string $hash The SHA-256 in the file
 * @return array{finished: bool, wrong: int}|null Null when the database could not say
 */
function adminRecoveryHistory(string $hash): ?array
{
    try {
        $stmt = dbQuery(
            "SELECT COALESCE(SUM(`action` IN ('admin.recovery', 'admin.recovery_cancelled')), 0) AS `finished`, "
            . "COALESCE(SUM(`action` = 'admin.recovery_failed'), 0) AS `wrong` "
            . 'FROM `tblAdminAuditLog` WHERE `entityType` = ? AND `entityKey` = ?',
            'ss',
            [CUERCODE_ADMIN_RECOVERY_ENTITY, $hash]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }

    if (!is_array($row)) {
        return null;
    }

    return ['finished' => ((int) $row['finished'] > 0), 'wrong' => (int) $row['wrong']];
}

/**
 * 🚦 How many wrong codes came from this visitor address lately, whatever
 *    file they were for? Only a few are written for each file, so there are few rows.
 *
 * @param string $ip getClientIP()
 * @return int The number, or -1 when it could not be read
 */
function adminRecoveryRecentWrongFromAddress(string $ip): int
{
    $count = 0;

    try {
        $stmt = dbQuery(
            "SELECT `requestIP` FROM `tblAdminAuditLog` WHERE `entityType` = ? AND `action` = 'admin.recovery_failed' "
            . 'AND `createdAt` > DATE_SUB(NOW(), INTERVAL ? MINUTE)',
            'si',
            [CUERCODE_ADMIN_RECOVERY_ENTITY, CUERCODE_ADMIN_RECOVERY_ADDRESS_MINUTES]
        );
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            // 🌍 One IPv6 connection counts as one visitor (its /64 network).
            if (clientAddressCountingKey((string) $row['requestIP']) === clientAddressCountingKey($ip)) {
                $count++;
            }
        }
        $stmt->close();
    } catch (\Throwable $e) {
        return -1;
    }

    return $count;
}

/**
 * 🧾 One recovery row for the change log. The code itself never comes near it.
 *
 * @param string      $action  'admin.recovery', 'admin.recovery_failed' or 'admin.recovery_cancelled'
 * @param string      $hash    The SHA-256 in the file
 * @param string      $outcome 'success' or 'refused'
 * @param string      $reason  Plain words
 * @param array       $changes From adminAuditChanges() or the same shape
 * @return bool True when written
 */
function adminRecoveryAudit(string $action, string $hash, string $outcome, string $reason, array $changes = []): bool
{
    $context = adminAuditRequestContext();

    return adminAuditWrite([
        'actorType'  => 'system',
        'actorLabel' => 'emergency recovery file',
        'action'     => $action,
        'entityType' => CUERCODE_ADMIN_RECOVERY_ENTITY,
        'entityKey'  => $hash,
        'outcome'    => $outcome,
        'changes'    => $changes,
        'reason'     => $reason,
        'requestIP'  => $context['requestIP'],
        'userAgent'  => $context['userAgent'],
    ]);
}

/**
 * ❎ Cancel a file for good: remember its code as finished, and remove it.
 *    Either one alone is enough to stop it, so both are always tried.
 *
 * @param string $hash   The SHA-256 in the file
 * @param string $path   Full path
 * @param string $reason Plain words for the change log
 * @return void
 */
function adminRecoveryCancel(string $hash, string $path, string $reason): void
{
    $recorded = adminRecoveryAudit('admin.recovery_cancelled', $hash, 'refused', $reason);
    $removed  = adminRecoveryRemoveFile($path);

    if ((!$recorded || !$removed) && function_exists('logError')) {
        logError('critical', 'An admin recovery file was cancelled only in part; delete it by hand', 'recorded: ' . (int) $recorded . ', removed: ' . (int) $removed);
    }
}

// ==============================================================================
// 🚪 May the page be shown at all?
// ==============================================================================

/**
 * 📝 Tell the owner, in the error log, why a file that IS there is refused
 *    (the page itself only ever says "not found"). At most once every ten
 *    minutes for each reason, so visitors cannot fill the log.
 *
 * @param string $reason One of the reasons adminRecoveryOffer() gives
 * @return void
 */
function adminRecoveryLogRefusal(string $reason): void
{
    $explanations = [
        'not_live'       => 'This is not the live copy. Recovery works only on the live copy, with the file in the live copy\'s own folder.',
        'not_https'      => 'The page was opened without HTTPS (or the web server was not told it was HTTPS). Open it with https://.',
        'unreadable'     => 'The file could not be read, is a link, or is too large.',
        'malformed'      => 'The file is not in the expected form. Make a new one with tools/admin-recovery-file-maker.html.',
        'expired'        => 'The file has run out. Make a new one.',
        'too_far'        => 'The file asks for more than one hour. Make a new one.',
        'database'       => 'The database could not be read, or upgrades 0002 and 0003 are not applied.',
        'already_closed' => 'This code has already been used or cancelled. Make a new file.',
    ];

    if (!isset($explanations[$reason]) || !function_exists('logError') || !function_exists('humanCheckStateLogDue')) {
        return;
    }

    if (humanCheckStateLogDue('log:admin_recovery:' . $reason, 600)) {
        logError('warning', 'Admin recovery file refused', $explanations[$reason]);
    }
}

/**
 * 🚪 Is there a valid recovery file on this copy, right now, that this
 *    request may use? Asked on every request, and again inside the lock.
 *
 * @param array $server $_SERVER
 * @return array{ok: bool, reason: string, hash: string, email: string, expiresAt: int, wrong: int}
 */
function adminRecoveryOffer(array $server): array
{
    $refused = ['ok' => false, 'reason' => 'missing', 'hash' => '', 'email' => '', 'expiresAt' => 0, 'wrong' => 0];

    $file = adminRecoveryReadFile(adminRecoveryFilePath());
    if ($file['state'] === 'missing') {
        return $refused;
    }

    $check  = ['hash' => '', 'email' => '', 'expiresAt' => 0];
    $reason = '';
    $wrong  = 0;

    if (siteCopyCurrent() !== 'live') {
        $reason = 'not_live';
    } elseif (!adminRecoveryIsHttps($server)) {
        $reason = 'not_https';
    } elseif ($file['state'] !== 'read') {
        $reason = 'unreadable';
    } else {
        $check  = adminRecoveryFileCheck($file['contents'], $file['changedAt'], time());
        $reason = $check['reason'];
    }

    if ($reason === '') {
        // 🔒 Upgrade 0003 is what ends a sign-in that is already under way.
        $history = null;
        if (adminTableExistsState('tblAdminAuditLog') === 'yes' && authSessionsValidFromReady()) {
            $history = adminRecoveryHistory($check['hash']);
        }

        if ($history === null) {
            $reason = 'database';
        } elseif ($history['finished']) {
            $reason = 'already_closed';
        } else {
            $wrong = $history['wrong'];
        }
    }

    if ($reason !== '') {
        adminRecoveryLogRefusal($reason);
        $refused['reason'] = $reason;
        return $refused;
    }

    return [
        'ok'        => true,
        'reason'    => '',
        'hash'      => $check['hash'],
        'email'     => $check['email'],
        'expiresAt' => $check['expiresAt'],
        'wrong'     => $wrong,
    ];
}

// ==============================================================================
// 🔁 One attempt
// ==============================================================================

/**
 * 🧱 The answer shape every step of an attempt gives.
 *
 * @param string $outcome 'done', 'not_found', 'busy', 'limited', 'wrong', 'password', 'closed' or 'failed'
 * @param string $message Plain words for the page
 * @return array{outcome: string, message: string, userID: int, email: string, removed: array<string, int>}
 */
function adminRecoveryAnswer(string $outcome, string $message): array
{
    return ['outcome' => $outcome, 'message' => $message, 'userID' => 0, 'email' => '', 'removed' => []];
}

/**
 * 🔁 Check one code and, when everything is right, reset the account. The
 *    caller has already checked the form's security token and origin.
 *
 * @param array  $server    $_SERVER
 * @param string $code      The typed recovery code
 * @param string $password  The new password
 * @param string $password2 The new password again
 * @return array{outcome: string, message: string, userID: int, email: string, removed: array<string, int>}
 */
function adminRecoveryAttempt(
    array $server,
    #[\SensitiveParameter] string $code,
    #[\SensitiveParameter] string $password,
    #[\SensitiveParameter] string $password2
): array {
    if (!adminLoadMigrationEngine() || !function_exists('migrationLockNameSqlExpression')) {
        return adminRecoveryAnswer('failed', 'Nothing was changed: the site is missing a program file. Upload the site again.');
    }

    $lockNameSql = migrationLockNameSqlExpression();

    try {
        $lockStmt = dbQuery(
            'SELECT GET_LOCK(' . $lockNameSql . ', ?) AS `gotLock`',
            'si',
            [CUERCODE_ADMIN_RECOVERY_LOCK_NAME, CUERCODE_ADMIN_RECOVERY_LOCK_WAIT]
        );
        $lockRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
    } catch (\Throwable $e) {
        $lockRow = null;
    }

    if (!is_array($lockRow) || (int) $lockRow['gotLock'] !== 1) {
        return adminRecoveryAnswer('busy', 'Nothing was changed: another attempt is running, or the database is busy. Try again in a minute.');
    }

    try {
        return adminRecoveryAttemptLocked($server, $code, $password, $password2);
    } finally {
        try {
            $releaseStmt = dbQuery('SELECT RELEASE_LOCK(' . $lockNameSql . ') AS `released`', 's', [CUERCODE_ADMIN_RECOVERY_LOCK_NAME]);
            $releaseStmt->get_result();
            $releaseStmt->close();
        } catch (\Throwable $e) {
            // The database frees it anyway when this connection closes.
        }
    }
}

/**
 * 🔁 The attempt itself, while no other attempt can run.
 *
 * @param array  $server    $_SERVER
 * @param string $code      The typed recovery code
 * @param string $password  The new password
 * @param string $password2 The new password again
 * @return array{outcome: string, message: string, userID: int, email: string, removed: array<string, int>}
 */
function adminRecoveryAttemptLocked(
    array $server,
    #[\SensitiveParameter] string $code,
    #[\SensitiveParameter] string $password,
    #[\SensitiveParameter] string $password2
): array {
    $path = adminRecoveryFilePath();

    // 🔎 Looked at again: an attempt just before this one may have used it.
    $offer = adminRecoveryOffer($server);
    if (!$offer['ok']) {
        return adminRecoveryAnswer('not_found', '');
    }

    // 🔐 The code comes first: the right one always works, whatever strangers
    //    (perhaps on the owner's own network) typed before it.
    if (!adminRecoveryCodeMatches($code, $offer['hash'])) {
        // 🚦 The limit for one address is for wrong codes only.
        $recentWrong = adminRecoveryRecentWrongFromAddress(getClientIP());
        if ($recentWrong < 0) {
            return adminRecoveryAnswer('failed', 'Nothing was changed: the database could not be read. Try again in a minute.');
        }
        if ($recentWrong >= CUERCODE_ADMIN_RECOVERY_ADDRESS_WRONG) {
            return adminRecoveryAnswer(
                'limited',
                'That recovery code is not right. Nothing was changed. Too many wrong codes came from your connection, so for up to ' . CUERCODE_ADMIN_RECOVERY_ADDRESS_MINUTES
                    . ' minutes more wrong ones are not recorded. The right code still works: use the one made with the file you uploaded last.'
            );
        }

        // 📌 The file is never cancelled here. A guess has no chance (256
        //    random bits), but a stranger could cancel every file the owner
        //    uploads. Past the limit nothing more is written, so strangers
        //    cannot fill the change log either.
        if ($offer['wrong'] < CUERCODE_ADMIN_RECOVERY_MAX_LOGGED
            && !adminRecoveryAudit('admin.recovery_failed', $offer['hash'], 'refused', 'A wrong recovery code was typed')
        ) {
            return adminRecoveryAnswer('failed', 'Nothing was changed: the database could not be written to. Try again in a minute.');
        }

        return adminRecoveryAnswer(
            'wrong',
            'That recovery code is not right. Nothing was changed. Use the code made with the file you uploaded last.'
        );
    }

    // 📏 The site's own password rules, as at sign-up.
    $passwordCheck = adminCliNewPasswordCheck($password, $password2, adminCliPasswordMinLength());
    if (!$passwordCheck['ok']) {
        return adminRecoveryAnswer('password', $passwordCheck['error']);
    }

    // 🔑 Hashed before the transaction: it is slow on purpose.
    try {
        $newHash = hashPassword($password);
    } catch (\Throwable $e) {
        return adminRecoveryAnswer('failed', 'Nothing was changed: the new password could not be stored safely. Try again.');
    }

    return adminRecoveryReset($offer['hash'], $offer['email'], $newHash, $path);
}

/**
 * 🔐 Reset the account, remove every other way in, write the change-log row
 *    and use up the file - all kept together or not at all.
 *
 * The file is removed as the LAST step before the change is kept. If it
 * cannot be removed, everything is undone. If the database then fails to keep
 * the change, the file is gone and nothing changed: the safe way round.
 *
 * @param string $hash    The SHA-256 in the file
 * @param string $email   The address in the file (tidied)
 * @param string $newHash The new password, already hashed
 * @param string $path    Full path of the file
 * @return array{outcome: string, message: string, userID: int, email: string, removed: array<string, int>}
 */
function adminRecoveryReset(string $hash, string $email, #[\SensitiveParameter] string $newHash, string $path): array
{
    $db = getDB();
    $transactionStarted = false;

    try {
        $db->begin_transaction();
        $transactionStarted = true;

        $rows = adminCliFindAccounts($email, true);
        if ($rows === null) {
            throw new \RuntimeException('the account could not be read');
        }

        if (!adminRecoveryAccountAllowed($rows)) {
            adminRollbackQuietly($db);
            // 🤐 One answer for "no such account", "not an admin", "suspended"...
            adminRecoveryCancel($hash, $path, 'The address in the recovery file is not a working Global Admin');
            return adminRecoveryAnswer(
                'closed',
                'Nothing was changed, and the recovery file has been cancelled: the email address in it is not that of a working Global Admin. Check the address, then make and upload a new file.'
            );
        }

        $userID = (int) $rows[0]['userID'];

        // 🔑 The password and the temporary sign-in lock. Nothing else about the
        //    account is touched, and the conditions are checked once more.
        $stmt = dbQuery(
            'UPDATE `tblUsers` SET `passwordHash` = ?, `failedLoginCount` = 0, `lockedUntil` = NULL '
            . "WHERE `userID` = ? AND `status` = 'active' AND `emailVerifiedAt` IS NOT NULL AND NOT " . adminSqlNotGlobalAdminCondition(),
            'si',
            [$newHash, $userID]
        );
        $changedRows = $stmt->affected_rows;
        $stmt->close();

        if ($changedRows !== 1) {
            throw new \RuntimeException('the account changed while it was being updated');
        }

        // 🚪 Every other way in (decision 0010), in the same transaction.
        $removed = accountRemoveOtherWaysIn($userID, true);

        $audited = adminRecoveryAudit(
            'admin.recovery',
            $hash,
            'success',
            'Emergency recovery (decision 0116): a new password was set for Global Admin account ' . $userID
                . ' with an uploaded recovery file, and every other way into the account was removed',
            [
                'userID'         => ['old' => null, 'new' => $userID],
                'password_reset' => ['old' => false, 'new' => true],
                'access_removed' => ['old' => null, 'new' => $removed],
            ]
        );
        if (!$audited) {
            throw new \RuntimeException('the change log could not be written');
        }

        if (!adminRecoveryRemoveFile($path)) {
            adminRollbackQuietly($db);
            if (function_exists('logError')) {
                logError('error', 'Admin recovery refused: the recovery file could not be removed', 'Let the website write to the _auth_keys folder, or delete the file by hand.');
            }
            return adminRecoveryAnswer(
                'failed',
                'Nothing was changed: the site is not allowed to delete the recovery file, so the file cannot be used. Let the website write to the _auth_keys folder, then try again.'
            );
        }

        $db->commit();
    } catch (\Throwable $e) {
        if ($transactionStarted) {
            adminRollbackQuietly($db);
        }
        if (function_exists('logError')) {
            logError('error', 'Admin recovery failed', get_class($e) . ': ' . $e->getMessage());
        }
        return adminRecoveryAnswer('failed', 'The change could not be saved. Try again; if this page has gone, make and upload a new recovery file.');
    }

    $answer = adminRecoveryAnswer('done', 'Your new password is set.');
    $answer['userID']  = $userID;
    $answer['email']   = (string) $rows[0]['email'];
    $answer['removed'] = $removed;

    return $answer;
}

// ==============================================================================
// ✉️ Afterwards
// ==============================================================================

/**
 * ✉️ Tell every working Global Admin. Never throws: the recovery is already
 *    kept, and broken email may be the very reason it was needed.
 *
 * @param string $email Address of the recovered account
 * @return int How many notices were put in the email queue
 */
function adminRecoveryNotifyAdmins(string $email): int
{
    $queued  = 0;
    $context = adminAuditRequestContext();

    $lines = [
        'The emergency recovery page was used on ' . gmdate('j M Y') . ' at ' . gmdate('H:i') . ' (UTC) to set a new password for the Global Admin account ' . $email . '.',
        'The request came from the internet address ' . (string) $context['requestIP'] . '.',
        'Every other way into that account was removed: signed-in sessions, API keys, password-reset links, linked Google and Microsoft sign-ins, and passkeys.',
        'If you or another Global Admin did this, there is nothing to do.',
        'If nobody you know did this, someone may have got into the web hosting account. Change the hosting and file-upload passwords straight away, then check the admin change log and the list of Global Admins.',
    ];

    try {
        $admins = adminCliListAdmins();
        if ($admins === null) {
            throw new \RuntimeException('the list of Global Admins could not be read');
        }

        foreach ($admins as $admin) {
            if (adminAccessDecision(['userID' => (int) $admin['userID']], ['roleID' => CUERCODE_ROLE_GLOBAL_ADMIN] + $admin) !== 'admin') {
                continue;
            }

            // 📄 The site's general notice template (its name is older than this use).
            $emailID = queueEmail((string) $admin['email'], 'dynamic_qr_notice', [
                'subject' => 'Emergency recovery was used on a CueRCode admin account',
                'heading' => 'Emergency recovery was used on a CueRCode admin account',
                'lines'   => $lines,
            ]);
            if ($emailID !== false) {
                $queued++;
            }
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('error', 'Admin recovery: the notice emails could not all be queued', get_class($e) . ': ' . $e->getMessage());
        }
    }

    return $queued;
}
