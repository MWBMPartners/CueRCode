<?php
/**
 * ==============================================================================
 * 🗓️ CueRCode - Delete codes whose keeping time has passed (command line only)
 * ==============================================================================
 *
 * Path: _includes/cli/code_retention.php
 *
 * The every-minute job does this by itself (Step 16 of process_email_queue.php).
 * This runs one round by hand, or only counts what a round would do:
 *
 *     php _includes/cli/code_retention.php --dry-run   counts only, changes nothing
 *     php _includes/cli/code_retention.php             one round, for real
 *     php _includes/cli/code_retention.php --help
 *
 * It prints counts, never a code, an id or a file name. Any other option is
 * refused and NOTHING is done, so a mistyped --dry-run cannot delete anything.
 * On a test copy it looks only at codes made on that copy.
 *
 * Exit codes: 0 done | 1 this copy may not run it, or it could not start |
 * 2 bad option | 3 a database problem, pictures that could not be removed, or
 * the database's and web server's clocks disagree (nothing is then deleted).
 *
 * 🔒 COMMAND LINE ONLY, as the other tools here: no web address, web access
 *    denied by _includes/.htaccess, and the first statement refuses the rest.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#232)
 * @see         ../../_functions/fn_code_retention.php - all of the logic
 */

// 🚫 Step 0: command line only, before anything is loaded.
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// 🧾 Step 1: the options, before the site is loaded.
$retentionArguments = [];
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    $retentionArguments = array_slice($_SERVER['argv'], 1);
}
$retentionUsage = [
    'Usage:',
    '  php code_retention.php --dry-run   count what would be deleted; change nothing',
    '  php code_retention.php             delete codes whose keeping time has passed (one round)',
    '  php code_retention.php --help      this help',
];
$retentionDryRun = false;
foreach ($retentionArguments as $retentionArgument) {
    if ($retentionArgument === '--help' || $retentionArgument === '-h') {
        fwrite(STDOUT, implode(PHP_EOL, $retentionUsage) . PHP_EOL);
        exit(0);
    }
    if ($retentionArgument !== '--dry-run') {
        fwrite(STDERR, 'Unknown option. Nothing was done.' . PHP_EOL . implode(PHP_EOL, $retentionUsage) . PHP_EOL);
        exit(2);
    }
    $retentionDryRun = true;
}

// 🗄️ Step 2: the normal site start-up.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
restore_error_handler();

// 🧭 Step 3: is this copy allowed to? (The same questions the jobs ask.)
$retentionRefusal = siteCopyJobRefusal(siteCopyCurrent());
if ($retentionRefusal === '') {
    $retentionRefusal = siteCopyJobDatabaseRefusal();
}
if ($retentionRefusal !== '') {
    fwrite(STDERR, $retentionRefusal . PHP_EOL);
    exit(1);
}

// ⏱️ Step 4: one round.
$retentionResult = codeRetentionRun($retentionDryRun);
$retentionWords  = codeRetentionLines($retentionResult, $retentionDryRun);
if ($retentionWords['lines'] === [] && $retentionWords['problems'] === []) {
    $retentionWords['lines'][] = 'CueRCode keeping times: nothing to delete.';
}
foreach ($retentionWords['lines'] as $retentionLine) {
    fwrite(STDOUT, $retentionLine . PHP_EOL);
}
foreach ($retentionWords['problems'] as $retentionLine) {
    fwrite(STDERR, $retentionLine . PHP_EOL);
}
if ($retentionWords['problems'] !== []) {
    exit(3);
}
exit(0);
