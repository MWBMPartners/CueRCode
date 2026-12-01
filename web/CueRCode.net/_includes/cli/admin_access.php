<?php
/**
 * ==============================================================================
 * 🛡️ CueRCode - Global Admin access tool (command line only)
 * ==============================================================================
 *
 * Path: _includes/cli/admin_access.php
 *
 * The safe way to make the FIRST Global Admin (plan §6.2). No web page can do
 * that - a "first visitor becomes admin" page would let a stranger claim a
 * fresh site before the owner does.
 *
 *     php /home/<user>/<path>/CueRCode.net/_includes/cli/admin_access.php grant owner@example.com --activate
 *     php /home/<user>/<path>/CueRCode.net/_includes/cli/admin_access.php list
 *     php /home/<user>/<path>/CueRCode.net/_includes/cli/admin_access.php revoke someone@example.com
 *     php /home/<user>/<path>/CueRCode.net/_includes/cli/admin_access.php first-admin owner@example.com
 *
 * 🆕 `first-admin` (#210): on a brand-new shared database (set up once from
 * alpha, decision 0082) nobody can register on a test site and the live copy
 * is not uploaded yet, so `grant` has no account to work on. `first-admin`
 * makes a NEW account for that address and makes it the first Global Admin:
 * only while NO account holds the Global Admin role (any status), on any
 * copy that knows which copy it is, in a real terminal. The owner types the
 * name, the email address again and the password (hidden, twice, the site's
 * own rules); the address is marked as checked, so no email is needed. One
 * run at a time (a database lock), and the account, role and audit row are
 * written in one transaction (adminCliCreateFirstAdmin(), fn_admin.php).
 *
 * (On DreamHost the command-line PHP is typically /usr/local/php84/bin/php -
 * the same pattern as the email queue runner; not yet checked against the
 * live server.) Use the command-line `php`, not `./admin_access.php`: the
 * deploy does not keep execute permissions.
 *
 * What `grant` checks before changing anything:
 *   - exactly ONE account has that email, and it is 'pending' or 'active'
 *     (never 'suspended' or 'deleted');
 *   - the account has a password (a Global Admin re-types it before every
 *     change, so a Microsoft/Google-only account cannot be one yet);
 *   - you type the email address again (skipped with --yes).
 * --activate also marks the account active with a checked email address.
 * That is allowed here because whoever can run commands on the server
 * already controls the site - and it solves the chicken-and-egg problem of
 * the first admin, who cannot receive a verification email before email
 * sending has been set up in the admin area.
 *
 * 🔐 Decision 0010 (docs/decisions/0010-first-admin-activation-sets-a-new-password.md):
 * a stranger could register with the owner's email address first. So when
 * --activate vouches for an email address nobody has proved (a 'pending'
 * account), the tool:
 *   1. shows the account's email, display name and registration time, with
 *      "if you did not register this account at that time, stop";
 *   2. refuses straight away unless it is running in a real terminal that
 *      can hide typing (never from a pipe, file, option or environment);
 *   3. after the typed-email confirmation, asks for a NEW password twice,
 *      hidden, checked with the site's own password rules and hashed with
 *      the site's own hashPassword();
 *   4. in the SAME transaction as the role change and the audit row, stores
 *      that password and removes every earlier way in: signed-in sessions,
 *      API keys, unused password-reset links, linked Microsoft/Google
 *      sign-ins and passkeys. The audit row says password_reset: true and
 *      how many of each were removed - never the password.
 * An account that is already active with a checked email is not reset.
 *
 * The role change and its audit row (tblAdminAuditLog, action admin.grant /
 * admin.revoke, actor "cli:<operating-system user>") are written in ONE
 * transaction. `revoke` refuses to remove the last working Global Admin.
 * `list` shows email addresses partly hidden.
 *
 * Exit codes: 0 done (or nothing needed doing) | 1 failed (database problem;
 * nothing was half-done - run it again) | 2 refused (see the message; nothing
 * was changed).
 *
 * The logic and its tests live in _functions/fn_admin.php (adminCliParseArgs(),
 * adminGrantDecision(), adminGrantPreviewLines(), adminRevokeDecision(),
 * adminCliHiddenInputProblem(), adminCliAskNewPasswordHash(), adminCliGrant(),
 * adminCliRevoke()) - this file is only the wrapper.
 *
 * 🔒 COMMAND LINE ONLY, three layers (same as migrate.php and the email
 *    queue runner): it lives in _includes/, outside public_html/, so it has
 *    no web address; _includes/.htaccess denies all web access (that covers
 *    this cli/ folder too); and the FIRST statement below refuses anything
 *    that is not the command-line PHP.
 *
 * 🗄️ It loads the normal site start-up code (bootstrap.php), like the email
 *    queue runner, because it needs the settings, the error log and the
 *    same database connection rules as the site.
 *
 * @package     CueRCode
 * @subpackage  Admin
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.1.0 (2026-11-25: decision 0010 - a pending account gets a new password)
 * @since       2026-11-24 (task 7n Phase 1B, #31)
 * @see         ../../_functions/fn_admin.php - every decision this tool makes
 * @see         ../cron/process_email_queue.php - the command-line guard and start-up pattern copied here
 * @see         DEV_NOTES.md - "First Global Admin"
 * @see         .claude/plans/7n-admin-commerce-plan.md §6.2
 */

// ==============================================================================
// 🚫 Step 0: command line only - the FIRST statement, before loading anything
// ==============================================================================
// php-cgi (which a web server would use) also counts as "not the command
// line", on purpose.
// @see https://www.php.net/manual/en/reserved.constants.php (PHP_SAPI)
// ==============================================================================
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// ==============================================================================
// 📦 Step 1: load ONLY the admin functions for now
// ==============================================================================
// So --help and a bad option are answered on a machine with no database.
// Loading fn_admin.php defines functions and constants only.
// ==============================================================================
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin.php';

// ==============================================================================
// 🧾 Step 2: read the options ($_SERVER['argv'], so a wrapper can supply them)
// ==============================================================================
$adminCliArguments = [];

if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    $adminCliArguments = $_SERVER['argv'];
}

$adminCliParsed = adminCliParseArgs($adminCliArguments);

// ==============================================================================
// 📖 Step 3: a bad option, or --help, is answered here and nothing else runs
// ==============================================================================
if ($adminCliParsed['ok'] !== true) {
    fwrite(STDERR, $adminCliParsed['error'] . PHP_EOL . PHP_EOL . implode(PHP_EOL, adminCliUsage()) . PHP_EOL);
    exit(CUERCODE_ADMIN_CLI_EXIT_REFUSED);
}

if ($adminCliParsed['command'] === 'help') {
    fwrite(STDOUT, implode(PHP_EOL, adminCliUsage()) . PHP_EOL);
    exit(CUERCODE_ADMIN_CLI_EXIT_OK);
}

// ==============================================================================
// 🧪 Step 3b (#210 P7): the copy rules - grant and revoke on live only
// ==============================================================================
// Which copy this is comes from the copy's folder or marker file, and a
// "CUERCODE_SITE_COPY=" at the start of the command must agree with it.
// first-admin works on any copy that knows which copy it is (#210).
// ==============================================================================
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_site_copy.php';
$adminCliCopyRefusal = adminCliCopyRefusal((string) $adminCliParsed['command'], siteCopyCurrent());
if ($adminCliCopyRefusal !== '') {
    fwrite(STDERR, $adminCliCopyRefusal . PHP_EOL);
    exit(CUERCODE_ADMIN_CLI_EXIT_REFUSED);
}

// ==============================================================================
// 🆘 Step 4: a helpful message if the start-up code stops before we are ready
// ==============================================================================
// db_connect.php calls exit(1) when the credentials file is missing; nothing
// can catch that, so a shutdown function says something useful instead.
// ==============================================================================
register_shutdown_function(static function (): void {
    if (!defined('CUERCODE_ADMIN_CLI_READY')) {
        fwrite(
            STDERR,
            'CueRCode admin access: could not start - the site start-up code stopped first'
            . ' (usually a missing or unreadable _auth_keys/auth_creds.php). Check the PHP error log.' . PHP_EOL
        );
    } elseif (!defined('CUERCODE_ADMIN_CLI_FINISHED')) {
        fwrite(
            STDERR,
            'CueRCode admin access: stopped part-way by a PHP fatal error - check the PHP error log.'
            . ' Changes are made in one transaction, so nothing was half-done.' . PHP_EOL
        );
    }
});

// ==============================================================================
// ⏱️ Step 5: sensible database timeouts, set BEFORE connecting
// ==============================================================================
ini_set('mysqlnd.net_read_timeout', '60');
ini_set('default_socket_timeout', '15');

// ==============================================================================
// 🚀 Step 6: the normal site start-up code (database, settings, logging)
// ==============================================================================
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

// 🧯 Plain-text crash handler (the web one prints an HTML error page).
set_exception_handler(static function (\Throwable $exception): void {
    fwrite(STDERR, 'CueRCode admin access: stopped by an unexpected error (' . get_class($exception) . ') - see the error log.' . PHP_EOL);

    if (function_exists('logError')) {
        logError('critical', 'Admin access command crashed', get_class($exception));
    }

    if (!defined('CUERCODE_ADMIN_CLI_FINISHED')) {
        define('CUERCODE_ADMIN_CLI_FINISHED', true);
    }

    exit(CUERCODE_ADMIN_CLI_EXIT_FAILED);
});

define('CUERCODE_ADMIN_CLI_READY', true);

/**
 * 🏁 Print the outcome and exit with its code.
 *
 * @param array{exitCode: int, message: string, warnings: array<int, string>} $adminCliOutcome
 * @return never
 */
function adminCliFinish(array $adminCliOutcome): never
{
    foreach ($adminCliOutcome['warnings'] as $adminCliWarning) {
        fwrite(STDERR, 'Note: ' . $adminCliWarning . PHP_EOL);
    }

    if ($adminCliOutcome['exitCode'] === CUERCODE_ADMIN_CLI_EXIT_OK) {
        fwrite(STDOUT, $adminCliOutcome['message'] . PHP_EOL);
    } else {
        fwrite(STDERR, $adminCliOutcome['message'] . PHP_EOL);
    }

    define('CUERCODE_ADMIN_CLI_FINISHED', true);
    exit($adminCliOutcome['exitCode']);
}

// ==============================================================================
// 🗄️ Step 7: the database must have its admin change log (migration 0002)
// ==============================================================================
// Every grant and revoke writes an audit row in the same transaction. Without
// the table that is impossible, so the tool refuses rather than change a role
// with no record of it.
// ==============================================================================
if (!function_exists('dbQuery')) {
    adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'The database could not be reached.', 'warnings' => []]);
}

if (!adminTableExists('tblAdminAuditLog')) {
    adminCliFinish([
        'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
        'message'  => 'The database is missing its admin change log (tblAdminAuditLog). Run "php _includes/cli/migrate.php --apply" first, then run this again.',
        'warnings' => [],
    ]);
}

// ==============================================================================
// 📋 Step 8: list
// ==============================================================================
if ($adminCliParsed['command'] === 'list') {
    $adminCliRows = adminCliListAdmins();

    if ($adminCliRows === null) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'The list could not be read from the database.', 'warnings' => []]);
    }

    if ($adminCliRows === []) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK, 'message' => 'There are no Global Admins yet. Use "grant" to make one.', 'warnings' => []]);
    }

    $adminCliLines = ['Global Admins:'];
    $adminCliWorking = 0;
    foreach ($adminCliRows as $adminCliRow) {
        $adminCliVerified = ($adminCliRow['emailVerifiedAt'] !== null);
        $adminCliState = 'working';
        if ((string) $adminCliRow['status'] !== 'active' || !$adminCliVerified) {
            $adminCliState = 'cannot use the admin area (account ' . (string) $adminCliRow['status'];
            if (!$adminCliVerified) {
                $adminCliState .= ', email not checked';
            }
            $adminCliState .= ')';
        } else {
            $adminCliWorking++;
        }
        $adminCliLines[] = '  #' . (int) $adminCliRow['userID'] . '  ' . adminMaskEmail((string) $adminCliRow['email']) . '  ' . $adminCliState;
    }
    $adminCliLines[] = $adminCliWorking . ' working Global Admin(s).';

    adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK, 'message' => implode(PHP_EOL, $adminCliLines), 'warnings' => []]);
}

// ==============================================================================
// 🆕 Step 8b (#210): first-admin - the very first Global Admin, on any copy
// ==============================================================================
// Only while NO account holds the Global Admin role. The order matters:
//   1. look, and refuse straight away if a Global Admin (or an account with
//      that address) already exists - nothing is asked;
//   2. make sure the password can be typed hidden, before anything is asked;
//   3. the name (shown), the email address again, the password (hidden,
//      twice, the site's own rules) - only its HASH goes further;
//   4. the account, its role and its audit row in ONE transaction, decided
//      again under a lock (adminCliCreateFirstAdmin(), fn_admin.php).
// ==============================================================================
if ($adminCliParsed['command'] === 'first-admin') {
    $adminCliEmail = $adminCliParsed['email'];
    $adminCliCopy  = siteCopyCurrent();

    $adminCliFirstRows = adminCliFindAccounts($adminCliEmail, false);
    if ($adminCliFirstRows === null) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'Nothing was changed: the account could not be looked up.', 'warnings' => []]);
    }

    $adminCliFirstDecision = adminFirstAdminDecision(adminCountGlobalAdminRoleHolders(false), $adminCliFirstRows);
    if ($adminCliFirstDecision['ok'] !== true) {
        $adminCliFirstExit = CUERCODE_ADMIN_CLI_EXIT_REFUSED;
        if ($adminCliFirstDecision['code'] === 'count_failed') {
            $adminCliFirstExit = CUERCODE_ADMIN_CLI_EXIT_FAILED;
        }
        adminCliFinish(['exitCode' => $adminCliFirstExit, 'message' => $adminCliFirstDecision['message'], 'warnings' => []]);
    }

    // ⌨️ The password is never read from a pipe, a file, an option or the
    //    environment (the same rule as decision 0010).
    $adminCliInputProblem = adminCliHiddenInputProblem();
    if ($adminCliInputProblem !== '') {
        adminCliFinish([
            'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
            'message'  => 'Nothing was changed. The first Global Admin\'s password must be typed at a keyboard, hidden - but ' . $adminCliInputProblem
                . '. Run the command yourself in an SSH terminal, not from a script, a pipe or a scheduled job.',
            'warnings' => [],
        ]);
    }

    fwrite(
        STDOUT,
        'No Global Admin exists yet. This makes a NEW account for ' . adminCliSafeDisplay($adminCliEmail, 255)
        . ' and makes it the first Global Admin, from the ' . siteCopyLabel($adminCliCopy) . ' copy (every copy shares one database).' . PHP_EOL
        . 'Its email address is marked as checked and no email is sent, so make sure the address is yours and spelt correctly.' . PHP_EOL
    );

    // 🪪 The name is shown as it is typed (it is not secret).
    $adminCliName = null;
    for ($adminCliNameTry = 1; $adminCliNameTry <= CUERCODE_ADMIN_CLI_PASSWORD_TRIES; $adminCliNameTry++) {
        fwrite(STDOUT, 'Your name (shown on the site and in the admin area): ');
        $adminCliNameCheck = adminCliDisplayNameCheck(fgets(STDIN));
        if ($adminCliNameCheck['ok'] === true) {
            $adminCliName = $adminCliNameCheck['name'];
            break;
        }
        fwrite(STDOUT, $adminCliNameCheck['error'] . PHP_EOL);
    }

    if ($adminCliName === null) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'Nothing was changed: no acceptable name was typed.', 'warnings' => []]);
    }

    fwrite(STDOUT, 'Type the email address again to confirm: ');
    if (!adminCliConfirmationMatches(fgets(STDIN), $adminCliEmail)) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'The email address did not match, so nothing was changed.', 'warnings' => []]);
    }

    // 🔑 Typed hidden twice, checked with the site's own rules and hashed
    //    here; the plain password never leaves adminCliAskNewPasswordHash().
    $adminCliAsked = adminCliAskNewPasswordHash();
    if ($adminCliAsked['ok'] !== true) {
        adminCliFinish(['exitCode' => $adminCliAsked['exitCode'], 'message' => $adminCliAsked['message'], 'warnings' => []]);
    }
    $adminCliFirstHash = (string) $adminCliAsked['hash'];
    unset($adminCliAsked);

    adminCliFinish(adminCliCreateFirstAdmin($adminCliEmail, (string) $adminCliName, adminCliActorLabel(), $adminCliFirstHash, $adminCliCopy));
}

// ==============================================================================
// 🔎 Step 9: grant / revoke - look first, say what will happen, ask to confirm
// ==============================================================================
$adminCliEmail = $adminCliParsed['email'];
$adminCliRows  = adminCliFindAccounts($adminCliEmail, false);

if ($adminCliRows === null) {
    adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_FAILED, 'message' => 'The account could not be looked up.', 'warnings' => []]);
}

if ($adminCliParsed['command'] === 'grant') {
    $adminCliPreview = adminGrantDecision($adminCliRows, $adminCliParsed['activate']);
} else {
    $adminCliPreview = adminRevokeDecision($adminCliRows, adminCountGlobalAdmins());
}

if ($adminCliPreview['outcome'] === 'refuse') {
    adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => $adminCliPreview['message'], 'warnings' => []]);
}

if ($adminCliPreview['outcome'] === 'nothing') {
    $adminCliPreviewWarnings = [];
    if (isset($adminCliPreview['warnings'])) {
        $adminCliPreviewWarnings = $adminCliPreview['warnings'];
    }
    adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_OK, 'message' => $adminCliPreview['message'], 'warnings' => $adminCliPreviewWarnings]);
}

$adminCliShownUserID = (int) $adminCliRows[0]['userID'];

fwrite(STDOUT, 'Account #' . $adminCliShownUserID . ' (' . $adminCliEmail . '): ' . $adminCliPreview['message'] . PHP_EOL);

// 🪪 Decision 0010: show WHO this account is - its email, display name and
//    when it was registered - before anything is confirmed. When the grant
//    will set a new password, this ends with the "if you did not register
//    this account at that time, stop" warning.
if ($adminCliParsed['command'] === 'grant') {
    foreach (adminGrantPreviewLines($adminCliRows[0], $adminCliPreview) as $adminCliPreviewLine) {
        fwrite(STDOUT, $adminCliPreviewLine . PHP_EOL);
    }
}

// ⚠️ Show any warnings BEFORE asking the operator to retype the email, so
//    they can read them and still say no.
if (isset($adminCliPreview['warnings']) && is_array($adminCliPreview['warnings'])) {
    foreach ($adminCliPreview['warnings'] as $adminCliPreviewWarning) {
        fwrite(STDOUT, 'WARNING: ' . (string) $adminCliPreviewWarning . PHP_EOL);
    }
}

// 🔐 Decision 0010: will this grant set a new password?
$adminCliResetsPassword = false;
if ($adminCliParsed['command'] === 'grant' && isset($adminCliPreview['resetsPassword']) && $adminCliPreview['resetsPassword'] === true) {
    $adminCliResetsPassword = true;
}

// ⌨️ If so, make sure the password CAN be typed hidden BEFORE asking anything
//    else: a real terminal, and a way to switch its echo off. A password is
//    never read from a pipe, a file, an option or the environment.
if ($adminCliResetsPassword) {
    $adminCliInputProblem = adminCliHiddenInputProblem();

    if ($adminCliInputProblem !== '') {
        adminCliFinish([
            'exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED,
            'message'  => 'Nothing was changed. This account has not proved its email address, so a NEW password must be typed for it at a keyboard,'
                . ' hidden (decision 0010) - but ' . $adminCliInputProblem . '. Run the command yourself in an SSH terminal,'
                . ' not from a script, a pipe or a scheduled job.',
            'warnings' => [],
        ]);
    }
}

if ($adminCliParsed['yes'] !== true) {
    fwrite(STDOUT, 'Type the email address again to confirm: ');
    $adminCliTyped = fgets(STDIN);

    if (!adminCliConfirmationMatches($adminCliTyped, $adminCliEmail)) {
        adminCliFinish(['exitCode' => CUERCODE_ADMIN_CLI_EXIT_REFUSED, 'message' => 'The email address did not match, so nothing was changed.', 'warnings' => []]);
    }
}

// 🔑 Decision 0010: the new password, typed hidden twice and hashed here,
//    before the database transaction starts. Only the HASH goes further.
$adminCliNewPasswordHash = null;

if ($adminCliResetsPassword) {
    $adminCliAsked = adminCliAskNewPasswordHash();

    if ($adminCliAsked['ok'] !== true) {
        adminCliFinish(['exitCode' => $adminCliAsked['exitCode'], 'message' => $adminCliAsked['message'], 'warnings' => []]);
    }

    $adminCliNewPasswordHash = $adminCliAsked['hash'];
    unset($adminCliAsked);
}

// ==============================================================================
// ✍️ Step 10: make the change (the decision is re-made inside the transaction)
// ==============================================================================
if ($adminCliParsed['command'] === 'grant') {
    adminCliFinish(adminCliGrant($adminCliEmail, $adminCliParsed['activate'], adminCliActorLabel(), $adminCliShownUserID, $adminCliNewPasswordHash));
}

adminCliFinish(adminCliRevoke($adminCliEmail, adminCliActorLabel()));
