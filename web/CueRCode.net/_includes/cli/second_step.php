<?php
/**
 * ==============================================================================
 * 🔐 CueRCode - Second sign-in step (command line only, #238, decision 0139)
 * ==============================================================================
 *
 * Path: _includes/cli/second_step.php
 *
 * A way back in when somebody lost their phone, passkeys and recovery codes:
 *
 *     php .../CueRCode.net/_includes/cli/second_step.php
 *         which Global Admins have the step, and whether it is required
 *     php .../_includes/cli/second_step.php reset <email>
 *         turn the step off for one account (also a Global Admin's) and sign it
 *         out everywhere; the password stays
 *     php .../_includes/cli/second_step.php not-required
 *         Global Admins need not have the step any more
 *
 * Without command-line access: the emergency recovery file (docs/INSTALL.md,
 * section 5c) resets the password and the step of a Global Admin.
 *
 * Every change and its row in the admin change log are written in ONE
 * transaction. Exit codes: 0 done | 1 failed, nothing changed | 2 a bad option.
 *
 * 🔒 COMMAND LINE ONLY: outside public_html/, refused by _includes/.htaccess,
 *    and the first statement refuses anything else.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#238)
 * @see         ../../_functions/fn_admin_second_step.php
 */

// ==============================================================================
// 🚫 Command line only - the FIRST statement
// ==============================================================================
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_second_step.php';

$stepCliArguments = [];
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    $stepCliArguments = array_slice($_SERVER['argv'], 1);
}
$stepCliAsked = adminSecondStepCliParse($stepCliArguments);

if ($stepCliAsked['error'] !== '' || $stepCliAsked['action'] === 'help') {
    $stepCliUsage = implode(PHP_EOL, [
        'Usage:',
        '  php _includes/cli/second_step.php                 who has the second sign-in step, and is it required',
        '  php _includes/cli/second_step.php reset <email>   turn it off for one account and sign it out everywhere',
        '  php _includes/cli/second_step.php not-required    Global Admins need not have it any more',
    ]) . PHP_EOL;
    if ($stepCliAsked['error'] !== '') {
        fwrite(STDERR, $stepCliAsked['error'] . PHP_EOL . $stepCliUsage);
        exit(2);
    }
    fwrite(STDOUT, $stepCliUsage);
    exit(0);
}

if ($stepCliAsked['action'] !== 'status') {
    if ($stepCliAsked['action'] === 'reset') {
        $stepCliResult = adminSecondStepCliReset($stepCliAsked['email'], adminCliActorLabel());
    } else {
        $stepCliResult = adminSecondStepCliNotRequired(adminCliActorLabel());
    }
    if (!$stepCliResult['ok']) {
        fwrite(STDERR, $stepCliResult['message'] . PHP_EOL);
        exit(1);
    }
    fwrite(STDOUT, $stepCliResult['message'] . PHP_EOL);
    exit(0);
}

$stepCliAdmins = adminSecondStepAdmins();
if ($stepCliAdmins === null) {
    fwrite(STDERR, 'This could not be read: the database is not reachable, or upgrade 0072 is waiting.' . PHP_EOL);
    exit(1);
}
$stepCliRequired = 'no';
if (secondStepRequiredForAdmins()) {
    $stepCliRequired = 'yes';
}
fwrite(STDOUT, 'Global Admins must have the second sign-in step: ' . $stepCliRequired . PHP_EOL);
foreach ($stepCliAdmins as $stepCliAdmin) {
    $stepCliState = 'off';
    if ($stepCliAdmin['onSince'] !== null) {
        $stepCliState = 'on';
    }
    fwrite(STDOUT, '  ' . $stepCliAdmin['email'] . ' (' . $stepCliAdmin['status'] . '): ' . $stepCliState . PHP_EOL);
}
exit(0);
