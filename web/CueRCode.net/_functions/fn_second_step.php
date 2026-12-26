<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - The second sign-in step (#218, decision 0139)
 * ==============================================================================
 *
 * Path: _functions/fn_second_step.php
 *
 * After the password (or Google, Microsoft, or the emailed link), an account
 * that has the step on must also give a code from its authenticator app, use a
 * passkey, or type a one-time recovery code.
 *
 * HOW IT IS KEPT TIGHT (.claude/plans/second-sign-in-step-plan.md):
 *   - issueUserSession() (fn_auth.php) is the one place every way of signing in
 *     goes through. For an account with the step on it makes no session, only a
 *     note in this browser's own session that the first half was right
 *     (secondStepWaitingStart()). secondStepSignIn() makes the session.
 *   - currentUser() refuses a session that has not passed the step, so nothing
 *     else could let one through either.
 *   - Before upgrade 0072 the step cannot be on, and all is as it was.
 *
 * The codes themselves are in fn_totp.php, the passkey checks in
 * fn_passkeys.php; both are pure. This file has the rules and the records.
 *
 * ⚠️ Loading it defines constants and functions only.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         ../public_html/login/second-step/index.php   - the step itself
 * @see         ../public_html/account/second-step/index.php - turning it on and off
 * @see         docs/decisions/0139-second-sign-in-step.md
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $secondStepScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $secondStepScriptFilename = '';
}
if (basename($secondStepScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_record_keeping.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_totp.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_passkeys.php';

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var string What issueUserSession() answers when the second step is still to come. Never a session number (those are 64 characters). */
const CUERCODE_SECOND_STEP_WAITING = 'second-step';

/** @var string The page where the second step is done. */
const CUERCODE_SECOND_STEP_PAGE = '/login/second-step/';

/** @var string The page where it is turned on and off. */
const CUERCODE_SECOND_STEP_ACCOUNT_PAGE = '/account/second-step/';

/** @var string $_SESSION key: the first half was right, the second is awaited. */
const CUERCODE_SECOND_STEP_WAITING_KEY = 'cuercode_second_step_waiting';

/** @var string $_SESSION key: the questions passkeys are to sign, one for each purpose. */
const CUERCODE_SECOND_STEP_CHALLENGE_KEY = 'cuercode_second_step_challenge';

/** @var string $_SESSION key: the secret of an app that is being set up (encrypted). */
const CUERCODE_SECOND_STEP_SETUP_KEY = 'cuercode_second_step_setup';

/** @var string $_SESSION key: "confirm it is you" was passed, and when. */
const CUERCODE_SECOND_STEP_CONFIRM_KEY = 'cuercode_second_step_confirm';

/** @var int Seconds somebody has for the second step, and that a confirmation or a set-up lasts. */
const CUERCODE_SECOND_STEP_SECONDS = 600;

/** @var int Seconds a passkey question lasts (as long as the page it is on). */
const CUERCODE_SECOND_STEP_CHALLENGE_SECONDS = 600;

/** @var int Wrong tries for one password entry; then the password is asked for again. */
const CUERCODE_SECOND_STEP_TRIES = 10;

/** @var int Wrong tries from one visitor address in an hour. */
const CUERCODE_SECOND_STEP_ADDRESS_PER_HOUR = 30;

/** @var string The name wrong tries are noted under in the request log. */
const CUERCODE_SECOND_STEP_ENDPOINT = 'page/second-step';

/** @var array<int, int> Wrong app codes in a row => seconds codes are then refused after each further one. */
const CUERCODE_SECOND_STEP_LOCKS = [20 => 86400, 10 => 3600, 5 => 900];

/** @var int Recovery codes in a set. */
const CUERCODE_RECOVERY_CODE_COUNT = 10;

/** @var int Characters in one (5 random bits each: 80 bits). */
const CUERCODE_RECOVERY_CODE_LENGTH = 16;

/** @var string Without I, L, O and U, which are easily misread. */
const CUERCODE_RECOVERY_CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/** @var int Most passkeys one account may have. */
const CUERCODE_PASSKEYS_PER_ACCOUNT = 20;

/** @var string Setting: must Global Admins have the step? Off until the owner switches it on (decision 0139). */
const CUERCODE_SETTING_ADMIN_SECOND_STEP = 'admin_second_step_required';

// ==============================================================================
// 🧠 PURE
// ==============================================================================

/**
 * 🔒 How long are app codes refused after this many wrong ones in a row? PURE.
 *
 * @param int $wrongInARow Counting the one just typed
 * @return int Seconds (0 = not yet)
 */
function secondStepLockSeconds(int $wrongInARow): int
{
    foreach (CUERCODE_SECOND_STEP_LOCKS as $from => $seconds) {
        if ($wrongInARow >= $from) {
            return $seconds;
        }
    }

    return 0;
}

/**
 * 🎲 One new recovery code, without the dashes.
 *
 * @return string
 */
function recoveryCodeMake(): string
{
    $code = '';
    foreach (str_split(random_bytes(CUERCODE_RECOVERY_CODE_LENGTH)) as $byte) {
        // 🎯 256 is a multiple of 32, so every character is equally likely.
        $code .= CUERCODE_RECOVERY_CODE_ALPHABET[ord($byte) & 31];
    }

    return $code;
}

/**
 * 👀 A recovery code as it is shown: ABCD-EFGH-JKMN-PQRS. PURE.
 *
 * @param string $code
 * @return string
 */
function recoveryCodeShow(#[\SensitiveParameter] string $code): string
{
    return implode('-', str_split($code, 4));
}

/**
 * 🧹 What was typed, as a recovery code: spaces, dashes and small letters are
 *    put right, and letters that are not used are read as what they look like. PURE.
 *
 * @param string $typed
 * @return string '' when it cannot be one
 */
function recoveryCodeClean(#[\SensitiveParameter] string $typed): string
{
    if (strlen($typed) > 128) {
        return '';
    }
    $code = strtr(strtoupper((string) preg_replace('/[\s\-]+/', '', $typed)), ['I' => '1', 'L' => '1', 'O' => '0']);

    if (strlen($code) !== CUERCODE_RECOVERY_CODE_LENGTH || strspn($code, CUERCODE_RECOVERY_CODE_ALPHABET) !== CUERCODE_RECOVERY_CODE_LENGTH) {
        return '';
    }

    return $code;
}

/**
 * 🔐 What is stored instead of a recovery code. PURE.
 *
 * A plain fingerprint is enough: with 80 random bits nobody can try them all.
 * It uses no site key on purpose, so the codes still work when ENCRYPTION_KEY
 * was lost or changed and authenticator apps no longer do.
 *
 * @param int    $userID
 * @param string $code From recoveryCodeClean() or recoveryCodeMake()
 * @return string
 */
function recoveryCodeHash(int $userID, #[\SensitiveParameter] string $code): string
{
    return hash('sha256', 'cuercode-recovery-code|' . $userID . '|' . $code);
}

/**
 * 📝 A name for an app or passkey, tidied. PURE.
 *
 * @param mixed  $typed
 * @param string $otherwise
 * @return string
 */
function secondStepName(mixed $typed, string $otherwise): string
{
    if (!is_string($typed)) {
        return $otherwise;
    }
    $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($typed, 'UTF-8')));
    if ($name === '') {
        return $otherwise;
    }

    return mb_substr($name, 0, 100);
}

// ==============================================================================
// ❓ Is it there, is it on?
// ==============================================================================

/**
 * 🧱 Is upgrade 0072 applied? When that cannot be told the answer is yes: what
 *    follows then fails and nobody is signed in, rather than the step being
 *    skipped (as in authSessionsValidFromReady()).
 *
 * @return bool
 */
function secondStepReady(): bool
{
    return recordColumnReady('tblUsers', 'secondStepOnAt') !== false;
}

/**
 * ❓ Has this account turned the step on?
 *
 * @param int $userID
 * @return bool|null Null when the database could not say
 */
function secondStepIsOn(int $userID): ?bool
{
    if (!secondStepReady()) {
        return false;
    }
    try {
        $stmt = dbQuery('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return $row['secondStepOnAt'] !== null;
}

/**
 * 👑 Must Global Admins have the step (a setting, the same on every copy)?
 *    When the setting is there but cannot be read, yes.
 *
 * @return bool
 */
function secondStepRequiredForAdmins(): bool
{
    if (!secondStepReady() || !function_exists('getConfig')) {
        return false;
    }
    $value = getConfig(CUERCODE_SETTING_ADMIN_SECOND_STEP, null);
    if ($value === null) {
        return in_array(configStoredValueState(CUERCODE_SETTING_ADMIN_SECOND_STEP), ['present', 'error'], true);
    }

    return $value === true || $value === 1 || $value === '1';
}

/**
 * 🌍 The website name and addresses passkeys use on this copy ('' = none here).
 *
 * @return array{id: string, origins: array<int, string>}
 */
function secondStepPasskeySite(): array
{
    $host = '';
    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
    }
    $siteUrl = '';
    if (function_exists('getConfig')) {
        $siteUrl = (string) getConfig('site_url', '');
    }

    return passkeySite($siteUrl, $host);
}

/**
 * 📋 The working apps and passkeys of an account, and how many recovery codes
 *    are left. Never a secret.
 *
 * @param int $userID
 * @return array{apps: array<int, array<string, mixed>>, passkeys: array<int, array<string, mixed>>, codesLeft: int}|null
 *         Null when it could not be read
 */
function secondStepMethods(int $userID): ?array
{
    $methods = ['apps' => [], 'passkeys' => [], 'codesLeft' => 0];
    if (!secondStepReady()) {
        return $methods;
    }

    try {
        $stmt = dbQuery(
            'SELECT `secondStepAppID`, `nickname`, `createdAt`, `lastUsedAt` FROM `tblSecondStepApps` '
            . 'WHERE `userID` = ? AND `endedAt` IS NULL ORDER BY `secondStepAppID`',
            'i',
            [$userID]
        );
        $methods['apps'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $methods['passkeys'] = secondStepPasskeyRows($userID);

        $stmt = dbQuery(
            'SELECT COUNT(*) AS `codesLeft` FROM `tblSecondStepRecoveryCodes` WHERE `userID` = ? AND `usedAt` IS NULL AND `endedAt` IS NULL',
            'i',
            [$userID]
        );
        $methods['codesLeft'] = (int) $stmt->get_result()->fetch_assoc()['codesLeft'];
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('readFailureNote')) {
            readFailureNote($e);
        }
        if (function_exists('logError')) {
            logError('error', 'The second sign-in step of an account could not be read', 'userID ' . $userID . ' | ' . $e->getMessage());
        }
        return null;
    }

    return $methods;
}

/**
 * 🔑 The working passkeys of an account. A database error is thrown.
 *
 * Working means: not ended (decision 0121), with a key, and made for a known
 * website name.
 *
 * @param int  $userID
 * @param bool $lock Lock the records (inside a transaction)
 * @return array<int, array<string, mixed>>
 */
function secondStepPasskeyRows(int $userID, bool $lock = false): array
{
    $lockSql = '';
    if ($lock) {
        $lockSql = ' FOR UPDATE';
    }
    $stmt = dbQuery('SELECT * FROM `tblWebAuthnCredentials` WHERE `userID` = ? ORDER BY `webauthnID`' . $lockSql, 'i', [$userID]);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $working = [];
    foreach ($rows as $row) {
        if (secondStepPasskeyWorks($row)) {
            $working[] = $row;
        }
    }

    return $working;
}

/**
 * 🚫 Does this passkey record still work? PURE.
 *
 * @param array<string, mixed> $row A whole record (SELECT *)
 * @return bool
 */
function secondStepPasskeyWorks(array $row): bool
{
    return array_key_exists('endedAt', $row) && $row['endedAt'] === null
        && !str_starts_with((string) $row['credentialID'], CUERCODE_ENDED_SIGN_IN_PREFIX)
        && (string) $row['publicKey'] !== ''
        && isset($row['relyingPartyID']) && (string) $row['relyingPartyID'] !== '';
}

/**
 * 🔑 The identities of the passkeys that belong to this website name. PURE.
 *
 * @param array<int, array<string, mixed>> $passkeys From secondStepMethods()
 * @param string                           $relyingPartyID
 * @return array<int, string>
 */
function secondStepPasskeyIDs(array $passkeys, string $relyingPartyID): array
{
    $ids = [];
    foreach ($passkeys as $passkey) {
        if ($relyingPartyID !== '' && (string) $passkey['relyingPartyID'] === $relyingPartyID) {
            $ids[] = (string) $passkey['credentialID'];
        }
    }

    return $ids;
}

// ==============================================================================
// ⏳ The first half was right: waiting for the second
// ==============================================================================

/**
 * ⏳ Remember, in this browser's own session on the server, that the first half
 *    of signing in was right. Nobody is signed in by this.
 *
 * @param int         $userID
 * @param string|null $sessionsValidFromSeen As in issueUserSession(): if the password is
 *                                           reset meanwhile, the second half fails
 * @return void
 */
function secondStepWaitingStart(int $userID, ?string $sessionsValidFromSeen): void
{
    // 🔐 A new session number, as at any sign-in; and whoever was signed in
    //    here before no longer is.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    unset($_SESSION[CUERCODE_SESSION_TOKEN_KEY], $_SESSION[CUERCODE_SECOND_STEP_CHALLENGE_KEY], $_SESSION[CUERCODE_SECOND_STEP_CONFIRM_KEY], $_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY]);

    $_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY] = [
        'userID'    => $userID,
        'validFrom' => $sessionsValidFromSeen,
        'startedAt' => time(),
        'tries'     => 0,
        'next'      => '/account/',
    ];
}

/**
 * ⏳ Who is waiting for the second half in this browser? Null when nobody is,
 *    or it took too long.
 *
 * @return array{userID: int, validFrom: string|null, startedAt: int, tries: int, next: string}|null
 */
function secondStepWaiting(): ?array
{
    if (!isset($_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY]) || !is_array($_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY])) {
        return null;
    }
    $waiting = $_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY];
    $age     = time() - (int) $waiting['startedAt'];

    if ($age < 0 || $age > CUERCODE_SECOND_STEP_SECONDS || (int) $waiting['tries'] >= CUERCODE_SECOND_STEP_TRIES) {
        secondStepWaitingForget();
        return null;
    }

    return $waiting;
}

/**
 * 🧹 Forget it ("Start again", or done).
 *
 * @return void
 */
function secondStepWaitingForget(): void
{
    unset($_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY]);
    secondStepChallengeForget('sign_in');
}

/**
 * ➡️ Where to go after the first half: the second step's page when that is
 *    still to come (which then goes on to $next), otherwise $next.
 *
 * @param string $next Already checked to be a page of this site
 * @return string
 */
function secondStepNextPage(string $next): string
{
    if (secondStepWaiting() === null) {
        return $next;
    }
    $_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY]['next'] = $next;

    return CUERCODE_SECOND_STEP_PAGE;
}

// ==============================================================================
// ❓ Passkey questions
// ==============================================================================

/**
 * ❓ A new question for a passkey, remembered for one purpose.
 *
 * @param string $purpose 'sign_in', 'confirm' or 'new'
 * @param int    $userID
 * @return string Bytes
 */
function secondStepChallengeMake(string $purpose, int $userID): string
{
    $challenge = random_bytes(32);
    $_SESSION[CUERCODE_SECOND_STEP_CHALLENGE_KEY][$purpose] = [
        'userID'    => $userID,
        'challenge' => bin2hex($challenge),
        'madeAt'    => time(),
    ];

    return $challenge;
}

/**
 * ❓ Take the question back. It works once, whatever the answer is.
 *
 * @param string $purpose
 * @param int    $userID
 * @return string Bytes; '' when there is none, it is too old, or for another account
 */
function secondStepChallengeTake(string $purpose, int $userID): string
{
    if (!isset($_SESSION[CUERCODE_SECOND_STEP_CHALLENGE_KEY][$purpose])) {
        return '';
    }
    $stored = $_SESSION[CUERCODE_SECOND_STEP_CHALLENGE_KEY][$purpose];
    secondStepChallengeForget($purpose);
    $age = time() - (int) $stored['madeAt'];

    if ((int) $stored['userID'] !== $userID || $age < 0 || $age > CUERCODE_SECOND_STEP_CHALLENGE_SECONDS) {
        return '';
    }

    return (string) hex2bin($stored['challenge']);
}

/**
 * 🔑 The form for a passkey: its question, empty fields for the answer, and a
 *    button that cuercode-passkeys.js shows when the browser can do it. PURE,
 *    but for the security token.
 *
 * @param string               $action    The page the form is sent to
 * @param string               $kind      'use' or 'new'
 * @param array<string, mixed> $options   passkeyOptionsUse() or passkeyOptionsNew()
 * @param string               $button    Words on the button
 * @param string               $innerHtml More fields, already HTML
 * @return string HTML
 */
function secondStepPasskeyFormHtml(string $action, string $kind, array $options, string $button, string $innerHtml = ''): string
{
    $escape = static function (string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $fields = ['passkey_id', 'passkey_client_data', 'passkey_authenticator_data', 'passkey_signature'];
    if ($kind === 'new') {
        $fields = ['passkey_id', 'passkey_client_data', 'passkey_attestation', 'passkey_transports'];
    }

    $html = '<form method="POST" action="' . $escape($action) . '" class="mb-4" data-passkey="' . $escape($kind) . '" data-passkey-options="'
        . $escape((string) json_encode($options, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) . '">' . csrfField();
    foreach ($fields as $field) {
        $html .= '<input type="hidden" name="' . $field . '" value="">';
    }

    return $html . $innerHtml
        . '<div class="d-grid"><button type="button" class="btn btn-primary btn-lg js-passkey-button" hidden>'
        . '<i class="fa-solid fa-key me-1" aria-hidden="true"></i> ' . $escape($button) . '</button></div>'
        . '<p class="small text-body-secondary mb-0 js-passkey-unavailable">Passkeys need JavaScript and a browser that supports them.</p>'
        . '<p class="small mt-2 mb-0 js-passkey-status" role="status"></p></form>';
}

/**
 * 📬 Which kind of answer did a form send? PURE.
 *
 * @param array<string, mixed> $post
 * @return string 'app', 'recovery', 'passkey' or ''
 */
function secondStepMethodPosted(array $post): string
{
    if (isset($post['passkey_id']) && is_string($post['passkey_id']) && $post['passkey_id'] !== '') {
        return 'passkey';
    }
    if (!isset($post['second_step_method']) || !is_string($post['second_step_method'])) {
        return '';
    }
    if ($post['second_step_method'] === 'code' && isset($post['second_step_code']) && is_string($post['second_step_code'])) {
        // 🔎 One box for either: only an app's code is 6 digits.
        if (totpCleanCode($post['second_step_code']) !== '') {
            return 'app';
        }
        return 'recovery';
    }
    if (in_array($post['second_step_method'], ['app', 'recovery'], true)) {
        return $post['second_step_method'];
    }

    return '';
}

/**
 * 🧹 Forget a question.
 *
 * @param string $purpose
 * @return void
 */
function secondStepChallengeForget(string $purpose): void
{
    unset($_SESSION[CUERCODE_SECOND_STEP_CHALLENGE_KEY][$purpose]);
}

// ==============================================================================
// ✅ Checking one answer
// ==============================================================================

/**
 * 🧱 The shape of every answer below. PURE.
 *
 * @param string $reason  '' = right; 'wrong', 'locked', 'limited', 'used', 'unavailable', 'expired' or 'refused'
 * @param string $message Plain words for the page ('' when right)
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepAnswer(string $reason, string $message = ''): array
{
    return ['ok' => ($reason === ''), 'reason' => $reason, 'message' => $message];
}

/**
 * 🔢 Check a code from the authenticator app, count a wrong one, and use up a
 *    right one. The account's record is locked meanwhile, so answers sent at the
 *    same moment are looked at one after the other: a code works once, and every
 *    wrong one counts.
 *
 * @param int    $userID
 * @param string $typed
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepCheckAppCode(int $userID, #[\SensitiveParameter] string $typed): array
{
    $code = totpCleanCode($typed);
    if ($code === '') {
        // 🈳 A slip, not a guess: it cannot be right, so it is not counted.
        return secondStepAnswer('refused', 'Type the 6 digits your authenticator app shows for CueRCode.');
    }

    $db      = getDB();
    $started = false;
    $wrong   = 0;

    try {
        $db->begin_transaction();
        $started = true;

        $stmt = dbQuery(
            'SELECT `secondStepFailedCount`, (`secondStepLockedUntil` IS NOT NULL AND `secondStepLockedUntil` > NOW()) AS `isLocked` '
            . "FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LIMIT 1 FOR UPDATE",
            'i',
            [$userID]
        );
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $stmt = dbQuery(
            'SELECT `secondStepAppID`, `secretEncrypted`, `lastUsedStep` FROM `tblSecondStepApps` '
            . 'WHERE `userID` = ? AND `endedAt` IS NULL ORDER BY `secondStepAppID` DESC LIMIT 1',
            'i',
            [$userID]
        );
        $app = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!is_array($account) || !is_array($app)) {
            $db->rollback();
            return secondStepAnswer('refused', 'This account has no authenticator app. Use a passkey or a recovery code.');
        }
        if ((int) $account['isLocked'] === 1) {
            $db->rollback();
            return secondStepAnswer('locked', secondStepLockedMessage());
        }

        try {
            $secret = decryptValue((string) $app['secretEncrypted']);
        } catch (\Throwable $e) {
            // 🛡️ Never "then let them in": the step stays, by another method.
            $db->rollback();
            if (function_exists('logError')) {
                logError('critical', 'The secret of an authenticator app could not be opened (was ENCRYPTION_KEY changed?)', 'userID ' . $userID);
            }
            return secondStepAnswer('unavailable', 'Your authenticator app cannot be checked at the moment. Use a passkey or a recovery code instead.');
        }

        $period = totpMatchingPeriod($secret, $code, time());
        unset($secret);

        if ($period >= 0 && $period <= (int) $app['lastUsedStep']) {
            $db->rollback();
            return secondStepAnswer('used', 'That code has been used already. Wait for your app to show the next one.');
        }

        if ($period < 0) {
            $wrong = min((int) $account['secondStepFailedCount'] + 1, 65535);
            $lock  = secondStepLockSeconds($wrong);
            $stmt  = dbQuery(
                'UPDATE `tblUsers` SET `secondStepFailedCount` = ?, `secondStepLockedUntil` = IF(? > 0, DATE_ADD(NOW(), INTERVAL ? SECOND), NULL) WHERE `userID` = ?',
                'iiii',
                [$wrong, $lock, $lock, $userID]
            );
            $stmt->close();
            $db->commit();
            $started = false;
        } else {
            $stmt = dbQuery(
                'UPDATE `tblSecondStepApps` SET `lastUsedStep` = ?, `lastUsedAt` = NOW() WHERE `secondStepAppID` = ?',
                'ii',
                [$period, (int) $app['secondStepAppID']]
            );
            $stmt->close();
            secondStepClearWrongCount($userID);
            $db->commit();
            return secondStepAnswer('');
        }
    } catch (\Throwable $e) {
        if ($started) {
            authRollbackQuietly($db);
        }
        return secondStepUnavailable('An authenticator code could not be checked', $userID, $e);
    }

    // 📧 Somebody who gets this far knows the password: tell the owner, once
    //    for each longer wait.
    if (isset(CUERCODE_SECOND_STEP_LOCKS[$wrong])) {
        if (function_exists('logActivity')) {
            logActivity('second_step_locked', 'Authenticator codes are refused for a while after ' . $wrong . ' wrong ones in a row', 'user', $userID, ['wrong' => $wrong]);
        }
        secondStepNotify($userID, 'Wrong sign-in codes on your CueRCode account', [
            'Somebody signed in to your account as far as the second step, and then typed ' . $wrong . ' wrong authenticator codes in a row. They were not let in.',
            'If that was you, wait a while, or use a passkey or a recovery code.',
            'If it was not you, somebody knows your password. Change it now with "Forgot password" on the sign-in page. Your second step stays on.',
        ]);
    }
    if (secondStepLockSeconds($wrong) > 0) {
        return secondStepAnswer('wrong', secondStepLockedMessage());
    }

    return secondStepAnswer('wrong', 'That code is not right. Check that it is the one for CueRCode, and that the time on your device is set automatically.');
}

/**
 * 🗣️ Said while app codes are refused. PURE.
 *
 * @return string
 */
function secondStepLockedMessage(): string
{
    return 'Too many wrong codes. Authenticator codes are refused for a while. A passkey or a recovery code still works.';
}

/**
 * 🧹 Somebody passed the step: the wrong codes before it no longer count.
 *    A database error is thrown.
 *
 * @param int $userID
 * @return void
 */
function secondStepClearWrongCount(int $userID): void
{
    $stmt = dbQuery('UPDATE `tblUsers` SET `secondStepFailedCount` = 0, `secondStepLockedUntil` = NULL WHERE `userID` = ?', 'i', [$userID]);
    $stmt->close();
}

/**
 * ⚠️ A check that could not be done is never a pass.
 *
 * @param string     $what   For the error log
 * @param int        $userID
 * @param \Throwable $error
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepUnavailable(string $what, int $userID, \Throwable $error): array
{
    if (function_exists('logError')) {
        logError('error', $what, 'userID ' . $userID . ' | ' . get_class($error) . ': ' . $error->getMessage());
    }

    return secondStepAnswer('unavailable', 'That could not be checked just now. Please try again in a minute.');
}

/**
 * 🛟 Check a recovery code and use it up, in one statement.
 *
 * @param int    $userID
 * @param string $typed
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepCheckRecoveryCode(int $userID, #[\SensitiveParameter] string $typed): array
{
    $code = recoveryCodeClean($typed);
    if ($code === '') {
        return secondStepAnswer('refused', 'A recovery code has ' . CUERCODE_RECOVERY_CODE_LENGTH . ' letters and digits, for example ABCD-EFGH-JKMN-PQRS.');
    }

    try {
        $stmt = dbQuery(
            'UPDATE `tblSecondStepRecoveryCodes` SET `usedAt` = NOW(), `codeHash` = NULL '
            . 'WHERE `userID` = ? AND `codeHash` = ? AND `usedAt` IS NULL AND `endedAt` IS NULL',
            'is',
            [$userID, recoveryCodeHash($userID, $code)]
        );
        $used = ($stmt->affected_rows === 1);
        $stmt->close();
        if ($used) {
            secondStepClearWrongCount($userID);
        }
    } catch (\Throwable $e) {
        return secondStepUnavailable('A recovery code could not be checked', $userID, $e);
    }

    if (!$used) {
        return secondStepAnswer('wrong', 'That recovery code is not right, or it has been used already. Each one works once.');
    }

    $methods = secondStepMethods($userID);
    $left    = 0;
    if ($methods !== null) {
        $left = $methods['codesLeft'];
    }
    if (function_exists('logActivity')) {
        logActivity('second_step_recovery_code_used', 'A recovery code was used for the second sign-in step', 'user', $userID, ['codes_left' => $left]);
    }
    secondStepNotify($userID, 'A recovery code was used on your CueRCode account', [
        'A one-time recovery code was just used for the second sign-in step of your account. Codes left: ' . $left . '.',
        'If that was you, there is nothing to do, but make new codes on your account page before they run out.',
        'If it was not you, change your password now with "Forgot password" on the sign-in page, then make new recovery codes.',
    ]);

    return secondStepAnswer('');
}

/**
 * 🔑 Check a passkey's answer to the question of this browser.
 *
 * @param int                  $userID
 * @param array<string, mixed> $post    passkey_id, passkey_client_data, passkey_authenticator_data, passkey_signature
 * @param string               $purpose 'sign_in' or 'confirm'
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepCheckPasskey(int $userID, array $post, string $purpose): array
{
    $wrong     = secondStepAnswer('wrong', 'That passkey could not be checked. Try again, or use another way.');
    $challenge = secondStepChallengeTake($purpose, $userID);
    if ($challenge === '') {
        return secondStepAnswer('expired', 'That took too long, or the page was opened twice. Please try the passkey again.');
    }

    $parts = [];
    foreach (['passkey_id', 'passkey_client_data', 'passkey_authenticator_data', 'passkey_signature'] as $name) {
        $parts[$name] = null;
        if (isset($post[$name]) && is_string($post[$name])) {
            $parts[$name] = passkeyBase64UrlDecode($post[$name]);
        }
        if ($parts[$name] === null) {
            return $wrong;
        }
    }

    $site    = secondStepPasskeySite();
    $db      = getDB();
    $started = false;

    try {
        $db->begin_transaction();
        $started = true;
        $row     = null;
        foreach (secondStepPasskeyRows($userID, true) as $candidate) {
            // 🔤 Compared here, letter for letter: the database does not tell
            //    capitals apart.
            if ($site['id'] !== '' && (string) $candidate['relyingPartyID'] === $site['id']
                && hash_equals((string) $candidate['credentialID'], passkeyBase64UrlEncode($parts['passkey_id']))
            ) {
                $row = $candidate;
            }
        }
        if ($row === null) {
            $db->rollback();
            return $wrong;
        }

        $check = passkeyCheckUse(
            $parts['passkey_client_data'],
            $parts['passkey_authenticator_data'],
            $parts['passkey_signature'],
            (string) base64_decode((string) $row['publicKey'], true),
            (int) $row['signCount'],
            $challenge,
            $site['id'],
            $site['origins']
        );
        if (!$check['ok']) {
            $db->rollback();
            if ($check['reason'] === 'count' && function_exists('logActivity')) {
                logActivity('second_step_passkey_count', 'A passkey was refused: its counter did not go up, so there may be a copy of it', 'user', $userID, ['passkey' => (int) $row['webauthnID']]);
            }
            return $wrong;
        }

        $stmt = dbQuery('UPDATE `tblWebAuthnCredentials` SET `signCount` = ?, `lastUsedAt` = NOW() WHERE `webauthnID` = ?', 'ii', [$check['count'], (int) $row['webauthnID']]);
        $stmt->close();
        secondStepClearWrongCount($userID);
        $db->commit();
    } catch (\Throwable $e) {
        if ($started) {
            authRollbackQuietly($db);
        }
        return secondStepUnavailable('A passkey could not be checked', $userID, $e);
    }

    return secondStepAnswer('');
}

/**
 * ✅ Check whichever kind of answer was sent, within the limit for one visitor
 *    address.
 *
 * @param int                  $userID
 * @param string               $method  'app', 'recovery' or 'passkey'
 * @param array<string, mixed> $post    second_step_code, or the passkey_... values
 * @param string               $purpose 'sign_in' or 'confirm'
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepCheck(int $userID, string $method, #[\SensitiveParameter] array $post, string $purpose): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_auth.php';
    $address = getClientIP();
    if (countLinkRequestsFromIp($address, CUERCODE_SECOND_STEP_ENDPOINT) >= CUERCODE_SECOND_STEP_ADDRESS_PER_HOUR) {
        return secondStepAnswer('limited', 'Too many wrong tries came from your connection. Please try again in an hour.');
    }

    $typed = '';
    if (isset($post['second_step_code']) && is_string($post['second_step_code'])) {
        $typed = $post['second_step_code'];
    }

    if ($method === 'app') {
        $answer = secondStepCheckAppCode($userID, $typed);
    } elseif ($method === 'recovery') {
        $answer = secondStepCheckRecoveryCode($userID, $typed);
    } elseif ($method === 'passkey') {
        $answer = secondStepCheckPasskey($userID, $post, $purpose);
    } else {
        $answer = secondStepAnswer('refused', 'Choose how you want to do the second step.');
    }

    if ($answer['reason'] === 'wrong') {
        recordAPIRequest(null, $address, CUERCODE_SECOND_STEP_ENDPOINT);
    }

    return $answer;
}

/**
 * 🎫 The second half of signing in: check the answer and, when it is right, make
 *    the session. The only place where a session is made for an account that has
 *    the step on.
 *
 * @param string               $method
 * @param array<string, mixed> $post
 * @return array{ok: bool, reason: string, message: string, next: string}
 *         reason 'start_again': the password is needed again
 */
function secondStepSignIn(string $method, #[\SensitiveParameter] array $post): array
{
    $startAgain = secondStepAnswer('start_again', 'That took too long, or there were too many wrong tries. Please sign in again.') + ['next' => ''];
    $waiting    = secondStepWaiting();
    if ($waiting === null) {
        return $startAgain;
    }
    $userID = (int) $waiting['userID'];
    $answer = secondStepCheck($userID, $method, $post, 'sign_in');

    if (!$answer['ok']) {
        if ($answer['reason'] === 'wrong') {
            $_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY]['tries'] = (int) $waiting['tries'] + 1;
            if (secondStepWaiting() === null) {
                return $startAgain;
            }
        }
        return $answer + ['next' => ''];
    }

    $userAgent = '';
    if (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])) {
        $userAgent = $_SERVER['HTTP_USER_AGENT'];
    }
    secondStepWaitingForget();
    $session = authWriteUserSession($userID, getClientIP(), $userAgent, $waiting['validFrom'], $method);
    if ($session === '') {
        // 🕐 The password was reset meanwhile, for example.
        return $startAgain;
    }

    try {
        $stmt = dbQuery('UPDATE `tblUsers` SET `lastLoginAt` = NOW() WHERE `userID` = ?', 'i', [$userID]);
        $stmt->close();
    } catch (\Throwable $e) {
        // 📅 Only a date; the person is signed in.
    }

    return secondStepAnswer('') + ['next' => (string) $waiting['next']];
}

// ==============================================================================
// 🙋 "Confirm it is you", before anything about the step is changed
// ==============================================================================

/**
 * 🎫 Facts about this browser's session: how old it is, and how long ago the
 *    second step was passed in it.
 *
 * @param int $userID
 * @return array{sessionAge: int, stepAge: int|null}|null Null when it cannot be read
 */
function secondStepSessionFacts(int $userID): ?array
{
    if (!isset($_SESSION[CUERCODE_SESSION_TOKEN_KEY]) || !secondStepReady()) {
        return null;
    }
    try {
        $stmt = dbQuery(
            'SELECT TIMESTAMPDIFF(SECOND, `createdAt`, NOW()) AS `sessionAge`, TIMESTAMPDIFF(SECOND, `secondStepAt`, NOW()) AS `stepAge` '
            . 'FROM `tblUserSessions` WHERE `sessionID` = ? AND `userID` = ? LIMIT 1',
            'si',
            [(string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY], $userID]
        );
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $stepAge = null;
    if ($row['stepAge'] !== null) {
        $stepAge = (int) $row['stepAge'];
    }

    return ['sessionAge' => (int) $row['sessionAge'], 'stepAge' => $stepAge];
}

/**
 * ❓ What has to be shown to confirm it is you: the password (or a fresh sign-in
 *    for an account that has none), and an answer to the step unless it was
 *    passed a few minutes ago.
 *
 * @param int $userID
 * @return array{password: bool, signInAgain: bool, step: bool}|null Null when it cannot be read
 */
function secondStepConfirmNeeds(int $userID): ?array
{
    $isOn  = secondStepIsOn($userID);
    $facts = secondStepSessionFacts($userID);
    if ($isOn === null || $facts === null) {
        return null;
    }
    try {
        $stmt = dbQuery("SELECT (`passwordHash` IS NOT NULL AND `passwordHash` <> '') AS `hasPassword` FROM `tblUsers` WHERE `userID` = ? LIMIT 1", 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $hasPassword = ((int) $row['hasPassword'] === 1);

    return [
        'password'    => $hasPassword,
        'signInAgain' => (!$hasPassword && $facts['sessionAge'] > CUERCODE_SECOND_STEP_SECONDS),
        'step'        => ($isOn && ($facts['stepAge'] === null || $facts['stepAge'] > CUERCODE_SECOND_STEP_SECONDS)),
    ];
}

/**
 * 🙋 Is a confirmation still fresh, for this account and this very sign-in?
 *
 * @param int $userID
 * @return bool
 */
function secondStepConfirmed(int $userID): bool
{
    if (!isset($_SESSION[CUERCODE_SECOND_STEP_CONFIRM_KEY], $_SESSION[CUERCODE_SESSION_TOKEN_KEY]) || !is_array($_SESSION[CUERCODE_SECOND_STEP_CONFIRM_KEY])) {
        return false;
    }
    $stored = $_SESSION[CUERCODE_SECOND_STEP_CONFIRM_KEY];
    $age    = time() - (int) $stored['at'];

    return (int) $stored['userID'] === $userID
        && hash_equals((string) $stored['session'], hash('sha256', (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY]))
        && $age >= 0 && $age <= CUERCODE_SECOND_STEP_SECONDS;
}

/**
 * 🙋 One try at confirming it is you.
 *
 * @param int                  $userID
 * @param array<string, mixed> $post current_password, second_step_method, second_step_code or passkey_...
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepConfirm(int $userID, #[\SensitiveParameter] array $post): array
{
    $needs = secondStepConfirmNeeds($userID);
    if ($needs === null) {
        return secondStepAnswer('unavailable', 'That could not be checked just now. Please try again in a minute.');
    }
    if ($needs['signInAgain']) {
        return secondStepAnswer('refused', 'Your account has no password. Sign out, sign in again with Google or Microsoft, and come straight back here.');
    }

    if ($needs['password']) {
        $password = '';
        if (isset($post['current_password']) && is_string($post['current_password'])) {
            $password = $post['current_password'];
        }
        if ($password === '' || strlen($password) > 4096) {
            return secondStepAnswer('refused', 'Type your password.');
        }
        // 🔑 The same check, count and lock-out as in the admin area.
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';
        $checked = adminVerifyReauthPassword($userID, $password);
        if ($checked['unavailable']) {
            return secondStepAnswer('unavailable', 'Your password could not be checked just now. Please try again in a minute.');
        }
        if (!$checked['ok']) {
            return secondStepAnswer('wrong', 'That password is not right, or there were too many wrong tries. Nothing was changed.');
        }
    }

    if ($needs['step']) {
        $answer = secondStepCheck($userID, secondStepMethodPosted($post), $post, 'confirm');
        if (!$answer['ok']) {
            return $answer;
        }
    }

    $_SESSION[CUERCODE_SECOND_STEP_CONFIRM_KEY] = [
        'userID'  => $userID,
        'session' => hash('sha256', (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY]),
        'at'      => time(),
    ];

    return secondStepAnswer('');
}

// ==============================================================================
// ➕ Turning it on, adding and removing
// ==============================================================================

/**
 * 🔁 Run one change to an account's second step: only for a confirmed person
 *    whose sign-in is still good, with the account's record locked, and all of it
 *    or none of it.
 *
 * @param int      $userID
 * @param callable $change Does the work; returns the answer to give. Anything but ok undoes it all
 * @return array{ok: bool, reason: string, message: string, codes?: array<int, string>}
 */
function secondStepChange(int $userID, callable $change): array
{
    if (recordColumnReady('tblUsers', 'secondStepOnAt') !== true) {
        return secondStepAnswer('unavailable', 'The second sign-in step is not available yet. Nothing was changed.');
    }
    if (function_exists('siteCopySaveRefusal') && !siteCopyIsKnown(siteCopyCurrent())) {
        return secondStepAnswer('refused', siteCopySaveRefusal());
    }
    if (!secondStepConfirmed($userID)) {
        return secondStepAnswer('confirm', 'Please confirm it is you first. Nothing was changed.');
    }

    $db      = getDB();
    $started = false;
    try {
        $db->begin_transaction();
        $started = true;
        if (!authLockLiveSessionForUser($userID)) {
            $db->rollback();
            return secondStepAnswer('refused', 'Your sign-in has ended. Please sign in again; nothing was changed.');
        }
        $answer = $change();
        if (!$answer['ok']) {
            $db->rollback();
            return $answer;
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($started) {
            authRollbackQuietly($db);
        }
        if (function_exists('logError')) {
            logError('error', 'The second sign-in step could not be changed', 'userID ' . $userID . ' | ' . get_class($e) . ': ' . $e->getMessage());
        }
        return secondStepAnswer('unavailable', 'That could not be saved. Nothing was changed. Please try again.');
    }

    return $answer;
}

/**
 * 🛟 End the unused recovery codes and make a new set (inside a transaction).
 *
 * @param int $userID
 * @return array<int, string> The new codes, as shown to their owner this once
 */
function secondStepNewRecoveryCodes(int $userID): array
{
    secondStepEndRecoveryCodes($userID, 'replaced');

    $shown = [];
    for ($made = 0; $made < CUERCODE_RECOVERY_CODE_COUNT; $made++) {
        $code = recoveryCodeMake();
        $stmt = dbQuery('INSERT INTO `tblSecondStepRecoveryCodes` (`userID`, `codeHash`, `createdAt`) VALUES (?, ?, NOW())', 'is', [$userID, recoveryCodeHash($userID, $code)]);
        $stmt->close();
        $shown[] = recoveryCodeShow($code);
    }

    return $shown;
}

/**
 * 🚫 End the recovery codes that were not used (inside a transaction).
 *
 * @param int    $userID
 * @param string $reason
 * @return void
 */
function secondStepEndRecoveryCodes(int $userID, string $reason): void
{
    $stmt = dbQuery(
        'UPDATE `tblSecondStepRecoveryCodes` SET `endedAt` = NOW(), `endedReason` = ?, `codeHash` = NULL WHERE `userID` = ? AND `usedAt` IS NULL AND `endedAt` IS NULL',
        'si',
        [$reason, $userID]
    );
    $stmt->close();
}

/**
 * ✅ A method was just added and proven (inside a transaction): turn the step on
 *    if it was off, with a first set of recovery codes, and count this very
 *    sign-in as having passed it. Every other sign-in of the account ends.
 *
 * @param int    $userID
 * @param string $method 'app' or 'passkey'
 * @return array<int, string> New recovery codes ([] when it was on already)
 */
function secondStepTurnOn(int $userID, string $method): array
{
    $stmt = dbQuery(
        'UPDATE `tblUsers` SET `secondStepOnAt` = NOW(), `secondStepFailedCount` = 0, `secondStepLockedUntil` = NULL WHERE `userID` = ? AND `secondStepOnAt` IS NULL',
        'i',
        [$userID]
    );
    $turnedOn = ($stmt->affected_rows === 1);
    $stmt->close();
    $stmt = dbQuery(
        'UPDATE `tblUserSessions` SET `secondStepAt` = NOW(), `secondStepMethod` = ? WHERE `sessionID` = ? AND `userID` = ?',
        'ssi',
        [$method, (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY], $userID]
    );
    $stmt->close();
    if (!$turnedOn) {
        return [];
    }

    // 🚪 Every other sign-in would be refused anyway; ending them says so in
    //    the list on the account page.
    $stmt = dbQuery(
        'UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `userID` = ? AND `revokedAt` IS NULL AND `sessionID` <> ?',
        'is',
        [$userID, (string) $_SESSION[CUERCODE_SESSION_TOKEN_KEY]]
    );
    $stmt->close();

    return secondStepNewRecoveryCodes($userID);
}

/**
 * 🔢 Start setting up an authenticator app, or carry on with one already
 *    started: its secret waits, encrypted, in this browser's own session.
 *
 * @param int  $userID
 * @param bool $fresh Make a new secret
 * @return string The secret, as bytes ('' = none started, or it cannot be kept safely)
 */
function secondStepAppSetUp(int $userID, bool $fresh): string
{
    if ($fresh) {
        $secret = random_bytes(CUERCODE_TOTP_SECRET_BYTES);
        try {
            $_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY] = ['userID' => $userID, 'secret' => encryptValue($secret), 'at' => time()];
        } catch (\Throwable $e) {
            if (function_exists('logError')) {
                logError('error', 'An authenticator app could not be set up: its secret cannot be encrypted', get_class($e));
            }
            return '';
        }
        return $secret;
    }

    if (!isset($_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY]) || !is_array($_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY])) {
        return '';
    }
    $stored = $_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY];
    if ((int) $stored['userID'] !== $userID || time() - (int) $stored['at'] > CUERCODE_SECOND_STEP_SECONDS * 2) {
        unset($_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY]);
        return '';
    }
    try {
        return decryptValue((string) $stored['secret']);
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * ➕ Finish setting up the app: the first code proves it works. An app the
 *    account had before is replaced.
 *
 * @param int    $userID
 * @param string $typed
 * @param mixed  $name
 * @return array{ok: bool, reason: string, message: string, codes?: array<int, string>}
 */
function secondStepAddApp(int $userID, #[\SensitiveParameter] string $typed, mixed $name): array
{
    $secret = secondStepAppSetUp($userID, false);
    if ($secret === '') {
        return secondStepAnswer('expired', 'That took too long. Start setting up the app again.');
    }
    $code   = totpCleanCode($typed);
    $period = -1;
    if ($code !== '') {
        $period = totpMatchingPeriod($secret, $code, time());
    }
    if ($period < 0) {
        return secondStepAnswer('wrong', 'That code does not fit. Type the 6 digits the app shows now, and check that the time on your device is set automatically.');
    }

    $answer = secondStepChange($userID, static function () use ($userID, $secret, $period, $name): array {
        secondStepEndApps($userID, 'replaced', $userID);
        $stmt = dbQuery(
            'INSERT INTO `tblSecondStepApps` (`userID`, `secretEncrypted`, `nickname`, `lastUsedStep`, `createdAt`) VALUES (?, ?, ?, ?, NOW())',
            'issi',
            [$userID, encryptValue($secret), secondStepName($name, 'Authenticator app'), $period]
        );
        $stmt->close();

        return secondStepAnswer('') + ['codes' => secondStepTurnOn($userID, 'app')];
    });

    if ($answer['ok']) {
        unset($_SESSION[CUERCODE_SECOND_STEP_SETUP_KEY]);
        secondStepTellOfChange($userID, 'second_step_app_added', 'An authenticator app was added to your account for the second sign-in step.');
    }

    return $answer;
}

/**
 * ➕ Add a passkey.
 *
 * @param int                  $userID
 * @param array<string, mixed> $post passkey_client_data, passkey_attestation, passkey_transports, nickname
 * @return array{ok: bool, reason: string, message: string, codes?: array<int, string>}
 */
function secondStepAddPasskey(int $userID, array $post): array
{
    $challenge = secondStepChallengeTake('new', $userID);
    if ($challenge === '') {
        return secondStepAnswer('expired', 'That took too long, or the page was opened twice. Please try again.');
    }
    $clientData  = null;
    $attestation = null;
    if (isset($post['passkey_client_data'], $post['passkey_attestation']) && is_string($post['passkey_client_data']) && is_string($post['passkey_attestation'])) {
        $clientData  = passkeyBase64UrlDecode($post['passkey_client_data']);
        $attestation = passkeyBase64UrlDecode($post['passkey_attestation']);
    }
    $site = secondStepPasskeySite();
    if ($clientData === null || $attestation === null || $site['id'] === '') {
        return secondStepAnswer('wrong', 'The passkey could not be checked, so it was not added. Please try again.');
    }

    $new = passkeyCheckNew($clientData, $attestation, $challenge, $site['id'], $site['origins']);
    if (!$new['ok']) {
        $words = 'The passkey could not be checked, so it was not added. Please try again.';
        if ($new['reason'] !== 'invalid') {
            $words = 'That kind of passkey cannot be used here. Please use another device or security key.';
        }
        return secondStepAnswer('wrong', $words);
    }

    $transports = [];
    if (isset($post['passkey_transports']) && is_string($post['passkey_transports'])) {
        $transports = array_intersect(['usb', 'nfc', 'ble', 'hybrid', 'internal', 'smart-card'], explode(',', $post['passkey_transports']));
    }

    $name = null;
    if (isset($post['nickname'])) {
        $name = $post['nickname'];
    }

    $answer = secondStepChange($userID, static function () use ($userID, $new, $site, $transports, $name): array {
        if (count(secondStepPasskeyRows($userID)) >= CUERCODE_PASSKEYS_PER_ACCOUNT) {
            return secondStepAnswer('refused', 'You have ' . CUERCODE_PASSKEYS_PER_ACCOUNT . ' passkeys already. Remove one first.');
        }
        $id   = passkeyBase64UrlEncode($new['id']);
        $stmt = dbQuery('SELECT * FROM `tblWebAuthnCredentials` WHERE `credentialID` = ? LIMIT 1', 's', [$id]);
        $used = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($used !== null) {
            return secondStepAnswer('refused', 'That passkey is in use already.');
        }
        $stmt = dbQuery(
            'INSERT INTO `tblWebAuthnCredentials` (`userID`, `credentialID`, `publicKey`, `signCount`, `transports`, `nickname`, `relyingPartyID`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'ississs',
            [$userID, $id, base64_encode($new['publicKey']), $new['count'], implode(',', $transports), secondStepName($name, 'Passkey'), $site['id']]
        );
        $stmt->close();

        return secondStepAnswer('') + ['codes' => secondStepTurnOn($userID, 'passkey')];
    });

    if ($answer['ok']) {
        secondStepTellOfChange($userID, 'second_step_passkey_added', 'A passkey was added to your account for the second sign-in step.');
    }

    return $answer;
}

/**
 * 🚫 End the authenticator apps of an account (inside a transaction). The records
 *    stay, without the secret (decision 0120).
 *
 * @param int      $userID
 * @param string   $reason
 * @param int|null $byUserID
 * @return void
 */
function secondStepEndApps(int $userID, string $reason, ?int $byUserID = null): void
{
    $stmt = dbQuery(
        'UPDATE `tblSecondStepApps` SET `endedAt` = NOW(), `endedReason` = ?, `endedByUserID` = ?, `secretEncrypted` = NULL WHERE `userID` = ? AND `endedAt` IS NULL',
        'sii',
        [$reason, $byUserID, $userID]
    );
    $stmt->close();
}

/**
 * 🚫 Turn the step off and end every app, passkey and recovery code, inside the
 *    caller's transaction. A database error is thrown. Does nothing before
 *    upgrade 0072.
 *
 * Used by "turn off", the emergency recovery file, the command line, a Global
 * Admin helping a member, and an account that is erased or ran out.
 *
 * @param int      $userID
 * @param string   $reason   One of CUERCODE_SIGN_IN_END_REASONS
 * @param int|null $byUserID The account that did it (null = the system)
 * @return bool Was the step on?
 */
function secondStepEndEverything(int $userID, string $reason, ?int $byUserID = null): bool
{
    if (!secondStepReady()) {
        return false;
    }
    $stmt = dbQuery(
        'UPDATE `tblUsers` SET `secondStepOnAt` = NULL, `secondStepFailedCount` = 0, `secondStepLockedUntil` = NULL WHERE `userID` = ? AND `secondStepOnAt` IS NOT NULL',
        'i',
        [$userID]
    );
    $wasOn = ($stmt->affected_rows === 1);
    $stmt->close();

    secondStepEndApps($userID, $reason, $byUserID);
    secondStepEndRecoveryCodes($userID, $reason);
    $stmt = dbQuery(recordEndSignInsSql('tblWebAuthnCredentials', $reason, $byUserID), 'i', [$userID]);
    $stmt->close();

    return $wasOn;
}

/**
 * 👑 Is this a Global Admin who must keep the step?
 *
 * @param int $userID
 * @return bool
 */
function secondStepMustKeep(int $userID): bool
{
    if (!secondStepRequiredForAdmins()) {
        return false;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_admin.php';

    return adminUserHoldsGlobalAdminRole($userID);
}

/**
 * ➖ Remove the app or one passkey. Removing the last one turns the step off.
 *
 * @param int    $userID
 * @param string $method 'app' or 'passkey'
 * @param int    $id     The record's number
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepRemove(int $userID, string $method, int $id): array
{
    $mustKeep = secondStepMustKeep($userID);
    $answer   = secondStepChange($userID, static function () use ($userID, $method, $id, $mustKeep): array {
        $methods = secondStepMethods($userID);
        if ($methods === null) {
            throw new \RuntimeException('the methods could not be read');
        }
        $found = false;
        if ($method === 'app') {
            $found = in_array($id, array_map('intval', array_column($methods['apps'], 'secondStepAppID')), true);
        } elseif ($method === 'passkey') {
            $found = in_array($id, array_map('intval', array_column($methods['passkeys'], 'webauthnID')), true);
        }
        if (!$found) {
            return secondStepAnswer('refused', 'That one was removed already. Nothing was changed.');
        }

        if (count($methods['apps']) + count($methods['passkeys']) === 1) {
            if ($mustKeep) {
                return secondStepAnswer('refused', secondStepMustKeepMessage());
            }
            secondStepEndEverything($userID, 'turned_off', $userID);
        } elseif ($method === 'app') {
            secondStepEndApps($userID, 'unlinked', $userID);
        } else {
            $stmt = dbQuery(recordEndSignInsSql('tblWebAuthnCredentials', 'unlinked', $userID) . ' AND `webauthnID` = ?', 'ii', [$userID, $id]);
            $stmt->close();
        }

        return secondStepAnswer('');
    });

    if ($answer['ok']) {
        $words = 'A passkey was removed from your account.';
        if ($method === 'app') {
            $words = 'The authenticator app was removed from your account.';
        }
        if (secondStepIsOn($userID) === false) {
            $words .= ' It was the last one, so the second sign-in step is now OFF.';
        }
        secondStepTellOfChange($userID, 'second_step_' . $method . '_removed', $words);
    }

    return $answer;
}

/**
 * 🗣️ Why a Global Admin cannot turn it off. PURE.
 *
 * @return string
 */
function secondStepMustKeepMessage(): string
{
    return 'Global Admins must have the second sign-in step, so it cannot be turned off. To change your app or passkey, add the new one first. Nothing was changed.';
}

/**
 * 📴 Turn the step off altogether.
 *
 * @param int $userID
 * @return array{ok: bool, reason: string, message: string}
 */
function secondStepTurnOff(int $userID): array
{
    if (secondStepMustKeep($userID)) {
        return secondStepAnswer('refused', secondStepMustKeepMessage());
    }
    $answer = secondStepChange($userID, static function () use ($userID): array {
        if (!secondStepEndEverything($userID, 'turned_off', $userID)) {
            return secondStepAnswer('refused', 'The second step was off already. Nothing was changed.');
        }
        return secondStepAnswer('');
    });
    if ($answer['ok']) {
        secondStepTellOfChange($userID, 'second_step_off', 'The second sign-in step of your account was turned OFF. Your apps, passkeys and recovery codes no longer work.');
    }

    return $answer;
}

/**
 * 🛟 A new set of recovery codes; the old ones stop working.
 *
 * @param int $userID
 * @return array{ok: bool, reason: string, message: string, codes?: array<int, string>}
 */
function secondStepReplaceRecoveryCodes(int $userID): array
{
    $answer = secondStepChange($userID, static function () use ($userID): array {
        if (secondStepIsOn($userID) !== true) {
            return secondStepAnswer('refused', 'Turn the second step on first.');
        }
        return secondStepAnswer('') + ['codes' => secondStepNewRecoveryCodes($userID)];
    });
    if ($answer['ok']) {
        secondStepTellOfChange($userID, 'second_step_codes_replaced', 'New recovery codes were made for your account. The old ones no longer work.');
    }

    return $answer;
}

// ==============================================================================
// 📤 "Download my data"
// ==============================================================================

/**
 * 📤 The second step of an account, for its owner's data download. Never a
 *    secret, a key or a code.
 *
 * @param int $userID
 * @return array<string, mixed>|null Null when it could not be read (the download
 *                                   then says it is not complete)
 */
function secondStepExport(int $userID): ?array
{
    $methods = secondStepMethods($userID);
    if ($methods === null) {
        return null;
    }
    $since = null;
    if (secondStepReady()) {
        try {
            $stmt  = dbQuery('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ? LIMIT 1', 'i', [$userID]);
            $row   = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($row)) {
                $since = $row['secondStepOnAt'];
            }
        } catch (\Throwable $e) {
            readFailureNote($e);
            return null;
        }
    }

    $export = ['on' => ($since !== null), 'on_since' => apiDateTime($since), 'authenticator_apps' => [], 'passkeys' => [], 'recovery_codes_left' => $methods['codesLeft']];
    foreach ($methods['apps'] as $app) {
        $export['authenticator_apps'][] = ['name' => $app['nickname'], 'added_at' => apiDateTime($app['createdAt']), 'last_used_at' => apiDateTime($app['lastUsedAt'])];
    }
    foreach ($methods['passkeys'] as $passkey) {
        $export['passkeys'][] = [
            'name'         => $passkey['nickname'],
            'website'      => $passkey['relyingPartyID'],
            'added_at'     => apiDateTime($passkey['createdAt']),
            'last_used_at' => apiDateTime($passkey['lastUsedAt']),
        ];
    }

    return $export;
}

// ==============================================================================
// 📧 Telling the owner of the account
// ==============================================================================

/**
 * 📧 Email the owner of the account. Never throws and never stops anything.
 *
 * @param int                $userID
 * @param string             $subject
 * @param array<int, string> $lines
 * @return void
 */
function secondStepNotify(int $userID, string $subject, array $lines): void
{
    if (!function_exists('queueEmail')) {
        return;
    }
    try {
        $stmt = dbQuery("SELECT `email` FROM `tblUsers` WHERE `userID` = ? AND `status` = 'active' LIMIT 1", 'i', [$userID]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row)) {
            // 📄 The site's general notice template (its name is older than this use).
            queueEmail((string) $row['email'], 'dynamic_qr_notice', ['subject' => $subject, 'heading' => $subject, 'lines' => $lines]);
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'A notice about the second sign-in step could not be queued', get_class($e));
        }
    }
}

/**
 * 🧾 After a change: a line in the activity log, and an email to the owner.
 *
 * @param int    $userID
 * @param string $type  For the activity log
 * @param string $words
 * @return void
 */
function secondStepTellOfChange(int $userID, string $type, string $words): void
{
    if (function_exists('logActivity')) {
        logActivity($type, $words, 'user', $userID, []);
    }
    secondStepNotify($userID, 'Your CueRCode sign-in was changed', [
        $words,
        'If that was you, there is nothing to do.',
        'If it was not you, change your password now with "Forgot password" on the sign-in page, then look at "Second sign-in step" on your account page.',
    ]);
}
