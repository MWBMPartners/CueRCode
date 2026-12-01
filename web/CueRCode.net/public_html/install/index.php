<?php
/**
 * ==============================================================================
 * 🧭 CueRCode - The step-by-step set-up wizard
 * ==============================================================================
 *
 * Path: public_html/install/index.php
 *
 * Sets up a brand-new CueRCode in eight steps (#216, decisions 0092-0094):
 *   1 check the server, 2 create the database tables, 3 create the first
 *   Global Admin, 4 the website address, 5 email (with a real test email),
 *   6 the human check (with a real test), 7 the scheduled-job lines to copy,
 *   8 a final checklist, then the wizard closes itself.
 * It replaces the single-page installer. The server command `first-admin`
 * stays as the fallback for step 3 (decision 0094).
 *
 * 🛡️ Who can use it (all checked again on EVERY request, in this order):
 *   1. Not on a finished set-up: the install lock file closes the page.
 *   2. Only on a copy that knows which copy it is (decision 0085).
 *   3. Only over HTTPS (a test server may allow HTTP in its credentials file).
 *   4. Only with the one-time setup key, which the page writes to
 *      _auth_keys/setup-key.txt and never shows (proof of server access);
 *      failed tries are limited.
 *   5. Only on an empty database, or one THIS wizard started setting up.
 *   6. Once a Global Admin exists, steps 4-8 also need that admin's password
 *      in this browser.
 *   On alpha the folder is also behind the copy's lock and this folder's
 *   own .htaccess, opened only to the owner's address (docs/INSTALL.md
 *   section 3); the upload sends install/ only until the set-up is finished
 *   (decision 0082).
 *
 * Works without JavaScript (every step is a plain form; the human-check test
 * alone needs it, and says so). No inline script or style, so the strict
 * content security policy holds.
 *
 * @package     CueRCode
 * @subpackage  Installation
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     2.0.0
 * @since       Phase 1 (single-page installer)
 * @since       2026-12-01 (#216) - the step-by-step set-up wizard
 * @see         ../../_functions/fn_setup_wizard.php - the rules behind every step
 * @see         ../../_functions/fn_migrations.php - the database upgrade engine
 * @see         docs/INSTALL.md - section 3
 */

// 🧰 Tells _includes/bootstrap.php that the wizard keeps its own session and
//    access rules (no site session, no test-site gate, no page-end email).
define('CUERCODE_SETUP_WIZARD', true);

// ==============================================================================
// ⚙️ Paths (PHP's own constants, so it works on any server)
// ==============================================================================
$ds         = DIRECTORY_SEPARATOR;
$installDir = __DIR__ . $ds;
$siteRoot   = dirname($installDir, 2) . $ds;
$serverRoot = dirname($siteRoot) . $ds;

require_once $siteRoot . '_functions' . $ds . 'fn_install_checks.php';
require_once $siteRoot . '_functions' . $ds . 'fn_site_copy.php';
require_once $siteRoot . '_functions' . $ds . 'fn_setup_wizard.php';

$setupCopy      = siteCopyCurrent();
$setupPaths     = setupWizardPaths($siteRoot);
$setupLockPaths = installLockFilePaths($siteRoot, $installDir);
$setupInstallSql = $siteRoot . '_includes' . $ds . 'sql' . $ds . 'install.sql';
$setupSeedSql    = $siteRoot . '_includes' . $ds . 'sql' . $ds . 'seed_data.sql';
$setupCredsSite   = $siteRoot . '_auth_keys' . $ds . 'auth_creds.php';
$setupCredsServer = $serverRoot . '_auth_keys' . $ds . 'auth_creds.php';
$setupRoleAdmin   = 1; // CUERCODE_ROLE_GLOBAL_ADMIN (fn_admin.php), before the application is loaded

// ==============================================================================
// 🧱 Response headers: never cached, never indexed, never framed, no address
//    sent to other sites, and the wizard's own content security policy
//    (no inline script or style; the human-check providers only on step 6).
// ==============================================================================
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
// 🔗 same-origin, not no-referrer: with no-referrer a browser sends
//    "Origin: null" on the wizard's own forms, which the same-site check
//    (setupWizardPostIsGenuine()) rightly refuses. Other sites still get nothing.
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

// ==============================================================================
// 📦 The human-check script, served from this folder (on alpha the rest of
//    the site, /assets/ included, is closed while the wizard is there).
//    One fixed file; nothing from the request picks a path.
// ==============================================================================
if (isset($_GET['asset']) && $_GET['asset'] === 'human-check') {
    header('Content-Type: application/javascript; charset=utf-8');
    readfile($siteRoot . 'public_html' . $ds . 'assets' . $ds . 'js' . $ds . 'cuercode-human-check.js');
    exit;
}

// 🛡️ On Apache the site's own policy ("Header set" in public_html/.htaccess)
//    replaces this one; the wizard uses nothing outside either policy (no
//    inline script or style), so both hold.
header('Content-Security-Policy: ' . setupWizardCsp(false));

// ==============================================================================
// 🎨 Page parts
// ==============================================================================

/**
 * 🔤 Escape text for HTML.
 *
 * @param mixed $text
 * @return string
 */
function setupEscape(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * 💬 Messages as alerts: text plus a word, never colour alone.
 *
 * @param array<int, array{status: string, message: string}> $messages
 * @return string
 */
function setupMessagesHtml(array $messages): string
{
    $html = '';
    $words = ['success' => 'Done', 'error' => 'Problem', 'warning' => 'Note', 'info' => 'Note'];
    $classes = ['success' => 'alert-success', 'error' => 'alert-danger', 'warning' => 'alert-warning', 'info' => 'alert-info'];
    foreach ($messages as $message) {
        $status = (string) setupWizardPick($message, 'status', 'info');
        if (!isset($classes[$status])) {
            $status = 'info';
        }
        $role = setupWizardTextIf($status === 'error', 'alert', 'status');
        $html .= '<div class="alert ' . $classes[$status] . '" role="' . $role . '"><strong>' . $words[$status] . ':</strong> '
            . setupEscape(setupWizardPick($message, 'message', '')) . '</div>';
    }

    return $html;
}

/**
 * 🖼️ The whole page around a step's content, then stop.
 *
 * @param string $title      The heading (and the window title)
 * @param string $body       The step's HTML (already escaped)
 * @param array  $states     setupWizardStepStates() ([] = no step list)
 * @param string $current    The step shown
 * @param int    $httpStatus The answer's status code
 * @param array  $options    'humanCheck' => true for step 6 (its policy and script)
 * @return never
 */
function setupRenderPage(string $title, string $body, array $states = [], string $current = '', int $httpStatus = 200, array $options = []): never
{
    global $setupCopy;

    http_response_code($httpStatus);
    $humanCheck = isset($options['humanCheck']) && $options['humanCheck'] === true;
    if ($humanCheck) {
        header('Content-Security-Policy: ' . setupWizardCsp(true));
    }

    $copyText = '';
    if (function_exists('siteCopyIsKnown') && siteCopyIsKnown($setupCopy)) {
        $copyText = setupWizardTextIf(siteCopyIsTest($setupCopy), siteCopyLabel($setupCopy) . ' test site', 'Live site');
    }

    echo '<!DOCTYPE html>' . PHP_EOL
        . '<html lang="en-GB">' . PHP_EOL
        . '<head>' . PHP_EOL
        . '<meta charset="UTF-8">' . PHP_EOL
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . PHP_EOL
        . '<meta name="robots" content="noindex, nofollow">' . PHP_EOL
        . '<meta name="color-scheme" content="light dark">' . PHP_EOL
        // 🖼️ No site icon here: on alpha the rest of the site is closed, so
        //    the browser's own request for /favicon.ico would only be refused.
        . '<link rel="icon" href="data:,">' . PHP_EOL
        . '<title>' . setupEscape($title) . ' | CueRCode set-up</title>' . PHP_EOL
        // 🎨 The site's Bootstrap (same pinned file and integrity hash as
        //    _includes/header.php), then the wizard's own styles, which also
        //    keep the page readable if the CDN cannot be reached.
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">' . PHP_EOL
        . '<link href="/install/setup.css?v=1" rel="stylesheet">' . PHP_EOL
        . '<script src="/install/setup.js?v=1" defer></script>' . PHP_EOL;
    if ($humanCheck) {
        echo '<script src="/install/?asset=human-check" defer></script>' . PHP_EOL;
    }
    echo '</head>' . PHP_EOL
        . '<body class="setup-page">' . PHP_EOL
        . '<a class="visually-hidden-focusable setup-skip" href="#setup-main">Skip to the step</a>' . PHP_EOL
        . '<header class="setup-header"><div class="container setup-header-inner">'
        . '<p class="setup-brand mb-0">CueRCode</p><p class="setup-tagline mb-0">Set-up wizard';
    if ($copyText !== '') {
        echo ' <span class="setup-copy">' . setupEscape($copyText) . '</span>';
    }
    echo '</p></div></header>' . PHP_EOL
        . '<div class="container setup-layout' . setupWizardTextIf($states === [], ' setup-layout-single') . '">' . PHP_EOL;

    if ($states !== []) {
        $words = ['done' => 'Done', 'skipped' => 'Left for later', 'todo' => 'To do', 'locked' => 'Not yet'];
        echo '<nav class="setup-steps-nav" aria-label="Set-up steps"><ol class="setup-steps">';
        foreach ($states as $step => $state) {
            $isCurrent = ($step === $current);
            $label = '<span class="setup-step-number" aria-hidden="true">' . (int) $state['number'] . '</span>'
                . '<span class="setup-step-text"><span class="setup-step-title">' . setupEscape($state['title']) . '</span>'
                . '<span class="setup-step-status">' . $words[$state['status']] . '</span></span>';
            echo '<li class="setup-step setup-step-' . setupEscape($state['status']) . setupWizardTextIf($isCurrent, ' setup-step-current') . '">';
            if ($state['status'] === 'locked') {
                echo '<span class="setup-step-link">' . $label . '</span>';
            } else {
                echo '<a class="setup-step-link" href="/install/?step=' . rawurlencode($step) . '"' . setupWizardTextIf($isCurrent, ' aria-current="step"') . '>' . $label . '</a>';
            }
            echo '</li>';
        }
        echo '</ol></nav>' . PHP_EOL;
    }

    echo '<main id="setup-main" class="setup-main" tabindex="-1">' . PHP_EOL
        . '<h1 class="h3 mb-3">' . setupEscape($title) . '</h1>' . PHP_EOL
        . $body . PHP_EOL
        . '</main></div>' . PHP_EOL
        . '<footer class="setup-footer"><div class="container">&copy; 2025&ndash;' . date('Y') . ' MWBM Partners Ltd</div></footer>' . PHP_EOL
        . '</body></html>' . PHP_EOL;
    exit;
}

/**
 * 🧾 The hidden form token.
 *
 * @return string
 */
function setupCsrfField(): string
{
    return '<input type="hidden" name="setup_csrf" value="' . setupEscape(setupWizardCsrfToken()) . '">';
}

/**
 * ↪️ Keep messages for the next page, then go there (so reloading a page
 *    never sends a form again).
 *
 * @param string $step     Step to show next
 * @param array  $messages Messages to show there
 * @return never
 */
function setupRedirect(string $step, array $messages): never
{
    $_SESSION['setup_flash'] = $messages;
    header('Location: /install/?step=' . rawurlencode($step), true, 303);
    exit;
}

// ==============================================================================
// 1️⃣ Closed for good once the set-up has finished (the lock file).
// ==============================================================================
if (installIsLocked($setupLockPaths)) {
    setupRenderPage('This site is already set up', '<p>The set-up wizard is closed because this site has been set up. Sign in to the admin area to change settings.</p>', [], '', 403);
}

// ==============================================================================
// 2️⃣ Only a copy that knows which copy it is (decision 0085).
// ==============================================================================
if (!siteCopyIsKnown($setupCopy)) {
    setupRenderPage('The wizard cannot run on this copy', '<p>This copy of the site cannot tell whether it is the live site or a test site (alpha, beta or rc), so the set-up wizard changes nothing. '
        . 'Its folder on the server must be named live, alpha, beta or rc (docs/INSTALL.md, section 1).</p>', [], '', 403);
}

// ==============================================================================
// 3️⃣ The credentials file (database details), and HTTPS.
// ==============================================================================
$setupCredsFound = is_file($setupCredsSite) || is_file($setupCredsServer);
if (is_file($setupCredsSite)) {
    require_once $setupCredsSite;
}
if (is_file($setupCredsServer)) {
    require_once $setupCredsServer;
}

$setupHttps = setupWizardRequestIsHttps($_SERVER);
$setupHttpSetting = null;
if (defined('CUERCODE_SETUP_ALLOW_HTTP')) {
    $setupHttpSetting = constant('CUERCODE_SETUP_ALLOW_HTTP');
}
$setupHttpAllowed = setupWizardHttpAllowed($setupHttpSetting);
if (!$setupHttps && !$setupHttpAllowed) {
    setupRenderPage('Please use the secure address', '<p>The set-up wizard asks for a key and a password, so it only works over a secure connection. '
        . 'Open this page with an address starting <strong>https://</strong>. If the site has no security certificate yet, add one in the DreamHost panel first (it is free).</p>', [], '', 403);
}

setupWizardStartSession($setupHttps);

// 🧯 Last-resort safety net (as the single-page installer had, Codex C1
//    finding 5): anything unexpected shows a plain page, never the
//    database's own words; the detail goes to the server error log. Nothing
//    is half-done by it: every step is safe to repeat.
set_exception_handler(static function (\Throwable $unexpected): void {
    error_log('CueRCode set-up wizard: stopped by an unexpected error: ' . get_class($unexpected) . ': ' . $unexpected->getMessage());
    setupRenderPage('The wizard stopped', '<p>Something unexpected went wrong, so the wizard stopped. The detail is in the server error log. Every step is safe to repeat: <a href="/install/">go back to the set-up wizard</a> and try again.</p>', [], '', 500);
});

// ==============================================================================
// 4️⃣ The setup key: made on the first visit, never shown.
// ==============================================================================
$setupKey = setupWizardEnsureKey($setupPaths);
if ($setupKey['state'] !== 'ready') {
    $setupKeyHelp = '<p>The wizard needs to write a one-time setup key to a file on the server, so that only someone who can open the server\'s files can use it.</p>';
    if ($setupKey['state'] === 'unwritable') {
        $setupKeyHelp .= '<p>It could not write the file, because this copy\'s <code>CueRCode.net/_auth_keys</code> folder cannot be written by the website. '
            . 'Make that folder writable (permissions 755, owned by your DreamHost user) and reload this page. The wizard also keeps its progress and, at the end, its "set-up finished" lock there.</p>';
    } else {
        $setupKeyHelp .= '<p>The file <code>CueRCode.net/_auth_keys/setup-key.txt</code> is there but holds no usable key (one line of at least 24 letters and digits). Delete the file and reload this page: a new key is written.</p>';
    }
    setupRenderPage('The setup key could not be made', $setupKeyHelp, [], '', 503);
}
setupWizardCurrentKey($setupKey['key']);

$setupMessages = [];
if (isset($_SESSION['setup_flash']) && is_array($_SESSION['setup_flash'])) {
    $setupMessages = $_SESSION['setup_flash'];
}
unset($_SESSION['setup_flash']);

$setupIsPost = (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST');
$setupAction = '';
if ($setupIsPost) {
    if (isset($_POST['action']) && is_string($_POST['action'])) {
        $setupAction = $_POST['action'];
    }
    if (!setupWizardPostIsGenuine($_POST, $_SERVER)) {
        setupRenderPage('Please try again', '<p>That form had expired or did not come from this page, so nothing was changed. <a href="/install/">Go back to the set-up wizard</a>.</p>', [], '', 403);
    }
}

// ==============================================================================
// 5️⃣ Proof of server access: the key form.
// ==============================================================================
if (!setupWizardIsProven()) {
    if ($setupIsPost && $setupAction === 'prove_key') {
        $setupAllowed = setupWizardAttempts($setupPaths, false);
        $setupTyped = setupWizardInputText($_POST, 'setup_key');
        if (!$setupAllowed['allowed']) {
            $setupMessages[] = ['status' => 'error', 'message' => 'Too many wrong keys were typed recently, so no key is being checked for about ' . (int) ceil($setupAllowed['waitSeconds'] / 60) . ' minute(s). '
                . 'If that was not you, someone else can reach this page: close it (docs/INSTALL.md, section 3).'];
        } elseif (setupWizardKeyMatches($setupTyped, $setupKey['key'])) {
            setupWizardMarkProven($setupKey['key']);
            setupRedirect('requirements', [['status' => 'success', 'message' => 'Key accepted. You can now set up the site.']]);
        } else {
            setupWizardAttempts($setupPaths, true);
            error_log('CueRCode set-up wizard: a wrong setup key was typed (the key itself is never logged).');
            $setupMessages[] = ['status' => 'error', 'message' => 'That key does not match. Copy the key line from the file again (spaces and dashes do not matter).'];
        }
        unset($setupTyped);
    }

    $setupKeyBody = setupMessagesHtml($setupMessages)
        . '<p>To prove this is you, the wizard has written a one-time <strong>setup key</strong> to a file on the server. It is never shown on this page.</p>'
        . '<ol class="setup-instructions">'
        . '<li>Connect to the server with your SFTP program (for example FileZilla or Cyberduck).</li>'
        . '<li>Open this copy\'s folder, then <code>CueRCode.net/_auth_keys/</code>, and open the file <code>setup-key.txt</code>.</li>'
        . '<li>Copy the line that does not start with <code>#</code>, and paste it below.</li>'
        . '</ol>'
        . '<form method="post" action="/install/" class="setup-form" novalidate>' . setupCsrfField()
        . '<input type="hidden" name="action" value="prove_key">'
        . '<div class="mb-3"><label class="form-label" for="setup-key">Setup key</label>'
        . '<input class="form-control setup-key-input" type="password" id="setup-key" name="setup_key" autocomplete="off" autocapitalize="characters" spellcheck="false" required aria-describedby="setup-key-help">'
        . '<p class="form-text" id="setup-key-help">Hidden as you type, like a password. Spaces and dashes do not matter.</p></div>'
        . '<button type="submit" class="btn btn-primary">Continue</button></form>';
    setupRenderPage('Prove you can reach the server', $setupKeyBody);
}

// ==============================================================================
// 6️⃣ Proven: gather the facts every step is decided from.
// ==============================================================================
$setupRequirements = [];

/**
 * ➕ One row of the server check: what was found when it passes, and what to
 *    do when it does not ('fail' stops the set-up; 'warn' is a note only).
 *
 * @param string $name       What is checked
 * @param bool   $ok         It passes
 * @param string $okDetail   What was found
 * @param string $failDetail What is wrong, and what to do
 * @param string $failStatus 'fail' or 'warn'
 * @return void
 */
function setupAddRequirement(string $name, bool $ok, string $okDetail, string $failDetail, string $failStatus = 'fail'): void
{
    global $setupRequirements;
    if ($ok) {
        $setupRequirements[] = ['name' => $name, 'status' => 'pass', 'detail' => $okDetail];
    } else {
        $setupRequirements[] = ['name' => $name, 'status' => $failStatus, 'detail' => $failDetail];
    }
}

setupAddRequirement('PHP version', version_compare(PHP_VERSION, '8.4.0', '>='), 'PHP ' . PHP_VERSION . '.', 'PHP ' . PHP_VERSION . ': 8.4, 8.5 or 8.6 is needed (choose it for this domain in the DreamHost panel).');
foreach (installExtensionChecks(get_loaded_extensions()) as $setupExt) {
    setupAddRequirement('PHP extension: ' . $setupExt['name'], $setupExt['ok'] === true, 'Switched on (' . $setupExt['purpose'] . ').', (string) $setupExt['message']);
}
foreach (installRecommendedExtensionChecks(get_loaded_extensions()) as $setupExt) {
    setupAddRequirement('PHP extension (recommended): ' . $setupExt['name'], $setupExt['ok'] === true, 'Switched on (' . $setupExt['purpose'] . ').', $setupExt['message'] . ' This does not stop the set-up.', 'warn');
}
foreach (installStorageFolders($siteRoot) as $setupFolderName => $setupFolder) {
    $setupFolderCheck = installCheckWritableFolder($setupFolder['path'], $setupFolderName, $setupFolder['purpose']);
    setupAddRequirement('Folder: ' . $setupFolderName, $setupFolderCheck['ok'] === true, 'There, and the website can write to it.', (string) $setupFolderCheck['message']);
}
$setupLockCheck = installLockFolderCheck($setupLockPaths);
setupAddRequirement('Folder for the "set-up finished" lock', $setupLockCheck['ok'] === true, 'The website can write it (in _auth_keys).', (string) $setupLockCheck['message']);
setupAddRequirement('Database files (install.sql, seed_data.sql)', is_file($setupInstallSql) && is_file($setupSeedSql), 'Both there.', 'Missing: upload the program again.');
setupAddRequirement('Secure connection (HTTPS)', $setupHttps, 'This page arrived over HTTPS.', 'Plain HTTP, allowed only because the credentials file says CUERCODE_SETUP_ALLOW_HTTP (a test server). Never use that on the real site.', 'warn');

$setupDb = null;
$setupDbOk = false;
$setupDbCharset = 'utf8mb4';
if (defined('DB_CHARSET')) {
    $setupDbCharset = (string) constant('DB_CHARSET');
}
$setupDbPort = 3306;
if (defined('DB_PORT')) {
    $setupDbPort = (int) constant('DB_PORT');
}
if (!$setupCredsFound) {
    setupAddRequirement('Credentials file', false, '', 'Not found. Copy CueRCode.net/_auth_keys/auth_creds.example.php.dist to auth_creds.php in the same folder, fill in the database name, user, password and server and the encryption key (docs/INSTALL.md, section 2), then reload this page.');
} elseif (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER') || !defined('DB_PASS') || !defined('ENCRYPTION_KEY')) {
    setupAddRequirement('Credentials file', false, '', 'Found, but it does not set all of DB_HOST, DB_NAME, DB_USER, DB_PASS and ENCRYPTION_KEY. Fill them in (docs/INSTALL.md, section 2), then reload.');
} else {
    setupAddRequirement('Credentials file', true, 'Found, with the database details and the encryption key.', '');
    $setupConnection = installOpenDatabase((string) DB_HOST, (string) DB_USER, (string) DB_PASS, (string) DB_NAME, $setupDbPort);
    if ($setupConnection['ok'] !== true) {
        error_log('CueRCode set-up wizard: database connection failed: ' . $setupConnection['error']);
        setupAddRequirement('Database connection', false, '', 'The database could not be reached with the details in the credentials file. Check the server, database name, user and password there (the detail is in the server error log), then reload.');
    } else {
        $setupDb = $setupConnection['db'];
        $setupVersion = installCheckDatabaseVersion((string) $setupDb->server_info);
        if ($setupVersion['ok'] !== true) {
            setupAddRequirement('Database version', false, '', (string) $setupVersion['message']);
        } else {
            $setupDb->set_charset($setupDbCharset);
            $setupDb->query("SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            setupAddRequirement('Database connection and version', true, 'Connected; MySQL 8.0.13 or newer, or MariaDB 10.6 or newer.', '');
            $setupDbOk = true;
        }
    }
}

$setupRequirementsOk = true;
foreach ($setupRequirements as $setupRow) {
    if ($setupRow['status'] === 'fail') {
        $setupRequirementsOk = false;
    }
}

$setupState      = setupWizardReadState($setupPaths);
$setupTableCount = null;
$setupStateOurs  = false;
$setupDbDone     = false;
$setupHolders    = -1;
$setupIdentity   = '';
if ($setupDbOk && $setupDb instanceof \mysqli) {
    require_once $siteRoot . '_functions' . $ds . 'fn_migrations.php';
    $setupIdentity   = setupWizardDatabaseIdentity((string) DB_HOST, $setupDbPort, (string) DB_NAME);
    $setupTableCount = installCountDatabaseTables($setupDb);
    $setupStateOurs  = ($setupState['database'] !== '' && hash_equals($setupState['database'], $setupIdentity));
    $setupHolders    = setupWizardCountRoleHolders($setupDb, $setupRoleAdmin);
    if ($setupStateOurs && $setupTableCount !== null && $setupTableCount > 0) {
        $setupDbDone = setupWizardDatabaseComplete($setupDb);
    }
}

// 🛑 A database this wizard did not start: already set up elsewhere.
if ($setupDbOk && $setupTableCount !== 0 && !$setupStateOurs) {
    setupRenderPage('This database is already in use', '<p>The database named in the credentials file already holds tables that this set-up wizard did not create, so the wizard changes nothing (decision 0082: a site is set up once, on an empty database).</p>'
        . '<ul><li>If this site is already running, the wizard is not needed: bring it up to date in the admin area (Database upgrades), and close this folder again (docs/INSTALL.md, section 3).</li>'
        . '<li>If you meant to start afresh, point the credentials file at a new, empty database.</li></ul>', [], '', 409);
}

// ==============================================================================
// 7️⃣ Once the tables exist: the application (for the account, the settings
//    and the tests), and who is signed in to the wizard.
// ==============================================================================
$setupAdmin = null;
if ($setupDbDone) {
    require_once $siteRoot . '_includes' . $ds . 'bootstrap.php';
    require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';
    require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';

    $setupSignedIn = setupWizardSignedInAdmin();
    if ($setupSignedIn > 0) {
        $setupAccessRow = adminLoadAccessRow($setupSignedIn);
        if (adminAccessDecision(['userID' => $setupSignedIn], $setupAccessRow) === 'admin') {
            $setupAdmin = [
                'userID'      => (int) $setupAccessRow['userID'],
                'email'       => (string) $setupAccessRow['email'],
                'displayName' => (string) setupWizardPick($setupAccessRow, 'displayName', ''),
                'sessionHash' => '',
                'hasPassword' => ((int) $setupAccessRow['hasPassword'] === 1),
            ];
        } else {
            unset($_SESSION[CUERCODE_SETUP_SESSION_ADMIN]);
        }
    }
}

$setupFacts = setupWizardFacts([
    'requirementsOk' => $setupRequirementsOk,
    'databaseOk'     => $setupDbOk,
    'tableCount'     => $setupTableCount,
    'stateOurs'      => $setupStateOurs,
    'databaseDone'   => $setupDbDone,
    'roleHolders'    => $setupHolders,
    'adminSignedIn'  => ($setupAdmin !== null),
    'steps'          => $setupState['steps'],
    'addressSet'     => ($setupDbDone && setupWizardPick($setupState['steps'], 'address', '') === 'done' && function_exists('adminSettingHasValue') && adminSettingHasValue('site_url')),
]);

/**
 * 🚦 Refuse a form for a step that may not be acted on now (with the reason).
 *
 * @param string $step
 * @return void
 */
function setupRequireStep(string $step): void
{
    global $setupFacts;
    $refusal = setupWizardStepRefusal($step, $setupFacts);
    if ($refusal !== '') {
        setupRedirect($step, [['status' => 'error', 'message' => $refusal]]);
    }
}

/**
 * ✍️ Record a step as done or left for later in the state file.
 *
 * @param string $step   address, email, human_check or jobs
 * @param string $status done or skipped
 * @return bool
 */
function setupMarkStep(string $step, string $status): bool
{
    global $setupPaths;
    return setupWizardUpdateState($setupPaths, static function (array $state) use ($step, $status): array {
        $state['steps'][$step] = $status;
        return $state;
    });
}

$setupSectionFor = ['address' => 'website', 'email' => 'email', 'human_check' => 'bot'];
$setupFieldErrors = [];
$setupFieldPosted = [];
$setupErrorStep = '';

// ==============================================================================
// 8️⃣ The forms. Every one is checked again here, on the server.
// ==============================================================================
if ($setupIsPost) {
    if ($setupAction === 'sign_out') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: /install/', true, 303);
        exit;
    }

    if ($setupAction === 'create_database') {
        setupRequireStep('database');
        $setupLock = migrationDbAcquireInstallerLock($setupDb);
        if ($setupLock !== 'got') {
            setupRedirect('database', [['status' => 'error', 'message' => 'Another set-up is working on this database at this moment, so nothing was started. Wait a minute, then try again.']]);
        }
        // 🔁 Decided again under the lock: still empty, or still ours.
        $setupTablesNow = installCountDatabaseTables($setupDb);
        $setupStateNow  = setupWizardReadState($setupPaths);
        $setupOursNow   = ($setupStateNow['database'] !== '' && hash_equals($setupStateNow['database'], $setupIdentity));
        if ($setupTablesNow !== 0 && !$setupOursNow) {
            migrationDbReleaseInstallerLock($setupDb);
            setupRedirect('database', [['status' => 'error', 'message' => 'The database is no longer empty and this wizard did not fill it, so nothing was changed.']]);
        }
        // ✍️ Say BEFORE the first table that this database is the wizard's,
        //    so an interrupted run can be resumed (and nothing else can).
        $setupMarked = setupWizardUpdateState($setupPaths, static function (array $state) use ($setupIdentity): array {
            if ($state['database'] !== $setupIdentity) {
                $state = setupWizardStateClean([]);
                $state['database'] = $setupIdentity;
                $state['databaseStartedAt'] = gmdate('Y-m-d\TH:i:s\Z');
            }
            return $state;
        });
        if (!$setupMarked) {
            migrationDbReleaseInstallerLock($setupDb);
            setupRedirect('database', [['status' => 'error', 'message' => 'The wizard could not write its progress file in _auth_keys, so nothing was created. Make that folder writable, then try again.']]);
        }
        @set_time_limit(300);
        $setupRun = setupWizardRunDatabase($setupDb, $setupCopy, $setupInstallSql, $setupSeedSql, $setupDbCharset);
        migrationDbReleaseInstallerLock($setupDb);
        if ($setupRun['ok']) {
            setupRedirect('admin', array_merge($setupRun['lines'], [['status' => 'success', 'message' => 'The database is ready. Next, create the first Global Admin.']]));
        }
        setupRedirect('database', $setupRun['lines']);
    }

    if ($setupAction === 'create_admin') {
        setupRequireStep('admin');
        $setupName  = adminCliDisplayNameCheck(setupWizardInputText($_POST, 'display_name'));
        $setupEmail = adminNormaliseEmail(setupWizardInputText($_POST, 'email'));
        $setupEmailAgain = adminNormaliseEmail(setupWizardInputText($_POST, 'email_again'));
        $setupPassword = setupWizardInputText($_POST, 'password');
        $setupPasswordAgain = setupWizardInputText($_POST, 'password_again');
        $setupPolicy = validatePasswordPolicy($setupPassword, (int) getConfig('password_min_length', 8));

        if ($setupName['ok'] !== true) {
            $setupFieldErrors['display_name'] = $setupName['error'];
        }
        if ($setupEmail === '' || filter_var($setupEmail, FILTER_VALIDATE_EMAIL) === false) {
            $setupFieldErrors['email'] = 'Type a full email address, such as you@example.com.';
        } elseif ($setupEmailAgain !== $setupEmail) {
            $setupFieldErrors['email_again'] = 'The two email addresses are not the same.';
        }
        if ($setupPolicy['valid'] !== true) {
            $setupFieldErrors['password'] = (string) $setupPolicy['error'];
        } elseif (!hash_equals($setupPassword, $setupPasswordAgain)) {
            $setupFieldErrors['password_again'] = 'The two passwords are not the same.';
        }

        if ($setupFieldErrors === []) {
            $setupHash = hashPassword($setupPassword);
            $setupMade = adminCreateFirstGlobalAdmin($setupEmail, (string) $setupName['name'], ['actorType' => 'system', 'actorLabel' => 'setup-wizard', 'via' => 'setup-wizard'], $setupHash, $setupCopy);
            unset($setupPassword, $setupPasswordAgain, $setupHash);
            if ($setupMade['exitCode'] === 0 && $setupMade['userID'] > 0) {
                $setupMadeID = (int) $setupMade['userID'];
                setupWizardUpdateState($setupPaths, static function (array $state) use ($setupMadeID): array {
                    $state['adminUserID'] = $setupMadeID;
                    return $state;
                });
                setupWizardSignInAdmin($setupMadeID);
                setupRedirect('address', [['status' => 'success', 'message' => 'Your Global Admin account (' . adminMaskEmail($setupEmail) . ') is ready and you are signed in to the wizard. Its email address is marked as checked; no email was sent.']]);
            }
            setupRedirect('admin', [['status' => 'error', 'message' => $setupMade['message']]]);
        }
        unset($setupPassword, $setupPasswordAgain);
        $setupFieldPosted = ['display_name' => setupWizardInputText($_POST, 'display_name'), 'email' => setupWizardInputText($_POST, 'email'), 'email_again' => setupWizardInputText($_POST, 'email_again')];
        $setupErrorStep = 'admin';
        $setupMessages[] = ['status' => 'error', 'message' => 'Please correct the boxes marked below. Nothing was saved.'];
    }

    if ($setupAction === 'admin_sign_in') {
        if (!$setupDbDone || $setupHolders < 1) {
            setupRedirect('admin', [['status' => 'error', 'message' => 'There is no Global Admin to sign in as yet.']]);
        }
        $setupAllowed = setupWizardAttempts($setupPaths, false);
        if (!$setupAllowed['allowed']) {
            setupRedirect('address', [['status' => 'error', 'message' => 'Too many wrong tries recently. Wait about ' . (int) ceil($setupAllowed['waitSeconds'] / 60) . ' minute(s), then try again.']]);
        }
        $setupSignInID = setupWizardCheckAdminPassword($setupDb, setupWizardInputText($_POST, 'email'), setupWizardInputText($_POST, 'password'), $setupRoleAdmin);
        if ($setupSignInID > 0) {
            setupWizardSignInAdmin($setupSignInID);
            setupRedirect('address', [['status' => 'success', 'message' => 'Signed in to the wizard. Carry on where you left off.']]);
        }
        setupWizardAttempts($setupPaths, true);
        setupRedirect('address', [['status' => 'error', 'message' => 'That email address and password do not match a Global Admin.']]);
    }

    if ($setupAction === 'save_section') {
        $setupStep = setupWizardInputText($_POST, 'step');
        if (!isset($setupSectionFor[$setupStep])) {
            setupRedirect('address', [['status' => 'error', 'message' => 'That form was not recognised, so nothing was saved.']]);
        }
        setupRequireStep($setupStep);
        $setupSection = $setupSectionFor[$setupStep];
        $setupCurrent = adminSettingsLoadRows(array_keys(adminSettingsFieldsForSection($setupSection)));
        if ($setupCurrent === null) {
            setupRedirect($setupStep, [['status' => 'error', 'message' => 'The saved settings could not be read, so nothing was saved. Please try again.']]);
        }
        $setupProcessed = adminSettingsProcessSection($setupSection, $_POST, $setupCurrent, ['planKeys' => []]);
        if ($setupProcessed['errors'] !== []) {
            $setupFieldErrors = $setupProcessed['errors'];
            foreach (adminSettingsFieldsForSection($setupSection) as $setupKeyName => $setupFieldDef) {
                if (!adminSettingsFieldIsSecret($setupFieldDef) && isset($_POST['f'][$setupKeyName]) && is_string($_POST['f'][$setupKeyName])) {
                    $setupFieldPosted[$setupKeyName] = $_POST['f'][$setupKeyName];
                }
            }
            $setupErrorStep = $setupStep;
            $setupMessages[] = ['status' => 'error', 'message' => 'There is a problem with the boxes marked below. Nothing was saved.'];
        } else {
            $setupSaved = ['ok' => true, 'saved' => 0, 'message' => ''];
            if ($setupProcessed['changes'] !== []) {
                $setupSaved = adminSettingsSaveSection($setupAdmin, $setupSection, setupWizardInputText($_POST, 'fp'), $setupProcessed['changes'], 'Set-up wizard (#216)');
            }
            if ($setupSaved['ok'] !== true) {
                setupRedirect($setupStep, [['status' => 'error', 'message' => $setupSaved['message']]]);
            }
            $setupNote = setupWizardTextIf($setupSaved['saved'] > 0, 'Saved (' . (int) $setupSaved['saved'] . ' change(s), recorded in the admin change log).', 'Nothing was different, so nothing needed saving.');
            if ($setupStep === 'address') {
                if (!adminSettingHasValue('site_url')) {
                    setupRedirect('address', [['status' => 'error', 'message' => 'Type this site\'s address, then save.']]);
                }
                setupMarkStep('address', 'done');
                setupRedirect('email', [['status' => 'success', 'message' => $setupNote . ' The website address is set.']]);
            }
            setupRedirect($setupStep, [['status' => 'success', 'message' => $setupNote]]);
        }
    }

    if ($setupAction === 'test_graph' || $setupAction === 'test_email') {
        setupRequireStep('email');
        if ($setupAction === 'test_graph') {
            $setupResult = adminSettingsTestGraph($setupAdmin);
        } else {
            $setupResult = adminSettingsSendTestEmail($setupAdmin);
        }
        if ($setupAction === 'test_email' && $setupResult['ok']) {
            setupMarkStep('email', 'done');
        }
        setupRedirect('email', [['status' => setupWizardTextIf($setupResult['ok'] === true, 'success', 'error'), 'message' => $setupResult['message']]]);
    }

    if ($setupAction === 'test_human_check') {
        setupRequireStep('human_check');
        $setupVerify = humanCheckVerifyRequest($_POST);
        if ($setupVerify['reason'] === 'passed') {
            setupMarkStep('human_check', 'done');
            setupRedirect('jobs', [['status' => 'success', 'message' => 'The human check worked: the provider confirmed you are a person, and this site\'s keys are right.']]);
        }
        $setupWhy = setupWizardTextIf($setupVerify['message'] !== '', (string) $setupVerify['message'], 'The human check is not switched on: save a provider\'s site key and secret key first.');
        setupRedirect('human_check', [['status' => 'error', 'message' => 'The test did not pass. ' . $setupWhy]]);
    }

    if ($setupAction === 'skip' || $setupAction === 'jobs_done') {
        $setupStep = setupWizardInputText($_POST, 'step');
        if ($setupAction === 'jobs_done') {
            $setupStep = 'jobs';
        } elseif (!in_array($setupStep, ['email', 'human_check'], true)) {
            setupRedirect('address', [['status' => 'error', 'message' => 'Only the email and human-check steps can be left for later.']]);
        }
        setupRequireStep($setupStep);
        setupMarkStep($setupStep, setupWizardTextIf($setupAction === 'jobs_done', 'done', 'skipped'));
        $setupNext = ['email' => 'human_check', 'human_check' => 'jobs', 'jobs' => 'finish'][$setupStep];
        setupRedirect($setupNext, [['status' => 'info', 'message' => setupWizardTextIf($setupAction === 'jobs_done', 'Noted: the scheduled jobs are added.', 'Left for later: you can do it in the admin area (Settings).')]]);
    }

    if ($setupAction === 'finish') {
        setupRequireStep('finish');
        // 🔒 The lock first (it is what closes the page for good), then the
        //    wizard's own files, then this folder's deny-all .htaccess.
        $setupLockText = 'Set up by the set-up wizard on: ' . gmdate('Y-m-d H:i:s') . ' UTC' . PHP_EOL . 'PHP Version: ' . PHP_VERSION . PHP_EOL;
        $setupLockedAt = '';
        if (@file_put_contents($setupLockPaths['primary'], $setupLockText, LOCK_EX) !== false) {
            $setupLockedAt = '_auth_keys/.installed.lock';
        } elseif (@file_put_contents($setupLockPaths['legacy'], $setupLockText, LOCK_EX) !== false) {
            $setupLockedAt = 'install/.installed.lock';
        }
        if ($setupLockedAt === '') {
            setupRedirect('finish', [['status' => 'error', 'message' => 'The wizard could not write its "set-up finished" lock file, so it is still open. Make CueRCode.net/_auth_keys writable, then press Finish again.']]);
        }
        $setupLeft = setupWizardRemoveFiles($setupPaths);
        $setupClosed = (@file_put_contents($installDir . '.htaccess', setupWizardClosedHtaccess(), LOCK_EX) !== false);
        $_SESSION = [];
        session_regenerate_id(true);

        $setupDone = '<p>The set-up is finished and this wizard is now closed for good (its lock file is <code>' . setupEscape($setupLockedAt) . '</code>).</p>'
            . '<h2 class="h5">Now</h2><ol class="setup-instructions">';
        if (!$setupClosed) {
            $setupDone .= '<li>Put <code>Require all denied</code> back as the only line of this folder\'s <code>install/.htaccess</code> (the wizard could not write it).</li>';
        }
        if ($setupLeft !== []) {
            $setupDone .= '<li>Delete these files from <code>CueRCode.net/_auth_keys/</code>: ' . setupEscape(implode(', ', $setupLeft)) . '.</li>';
        }
        if (siteCopyIsTest($setupCopy)) {
            $setupDone .= '<li>Upload this test copy again (on alpha: a push to <code>alpha</code>, or a run started by hand with "Dry run" unticked). The upload sees the lock, removes the whole <code>install/</code> folder and opens the site to testers.</li>';
        } else {
            $setupDone .= '<li>Remove the <code>install/</code> folder (the next upload does it for you).</li>';
        }
        $setupDone .= '<li>Sign in at <a href="/login/">/login/</a> with the Global Admin you made, and carry on in the admin area: payments, dynamic codes and sign-in with Microsoft or Google are set up there.</li></ol>';
        setupRenderPage('Set-up finished', $setupDone);
    }

    if (!in_array($setupAction, ['create_admin', 'save_section'], true)) {
        setupRedirect('requirements', [['status' => 'error', 'message' => 'That request was not understood, so nothing was changed.']]);
    }
}

// ==============================================================================
// 9️⃣ Show a step.
// ==============================================================================
$setupStates = setupWizardStepStates($setupFacts);
$setupAsked  = setupWizardInputText($_GET, 'step');
if ($setupErrorStep !== '') {
    $setupAsked = $setupErrorStep;
}
$setupCurrent = setupWizardCurrentStep($setupStates, $setupAsked);
$setupTitle = setupWizardSteps()[$setupCurrent]['title'];
$setupBody = setupMessagesHtml($setupMessages);

/**
 * 🧾 A plain text box with its label, error and hint.
 *
 * @param string $name     Field name
 * @param string $label    Label text
 * @param string $type     text, email or password
 * @param array  $errors   name => message
 * @param array  $posted   name => what was typed (never a password)
 * @param string $hint     Extra help ('' = none)
 * @param string $autocomplete
 * @return string
 */
function setupFieldHtml(string $name, string $label, string $type, array $errors, array $posted, string $hint, string $autocomplete): string
{
    $id = 'setup-' . str_replace('_', '-', $name);
    $describedBy = [];
    $html = '<div class="mb-3"><label class="form-label" for="' . $id . '">' . setupEscape($label) . '</label>';
    if ($hint !== '') {
        $describedBy[] = $id . '-hint';
    }
    if (isset($errors[$name])) {
        $describedBy[] = $id . '-error';
    }
    $value = '';
    if ($type !== 'password' && isset($posted[$name])) {
        $value = ' value="' . setupEscape($posted[$name]) . '"';
    }
    $describedText = '';
    if ($describedBy !== []) {
        $describedText = ' aria-describedby="' . implode(' ', $describedBy) . '"';
    }
    $html .= '<input class="form-control' . setupWizardTextIf(isset($errors[$name]), ' is-invalid') . '" type="' . $type . '" id="' . $id . '" name="' . $name . '"' . $value
        . ' autocomplete="' . $autocomplete . '" required' . setupWizardTextIf(isset($errors[$name]), ' aria-invalid="true"')
        . $describedText . '>';
    if (isset($errors[$name])) {
        $html .= '<p class="invalid-feedback d-block" id="' . $id . '-error">' . setupEscape($errors[$name]) . '</p>';
    }
    if ($hint !== '') {
        $html .= '<p class="form-text" id="' . $id . '-hint">' . setupEscape($hint) . '</p>';
    }

    return $html . '</div>';
}

/**
 * ⚙️ One settings section from the admin settings screen (the same boxes,
 *    checks and saving, written through the per-copy settings layer).
 *
 * @param string $step    address, email or human_check
 * @param string $section website, email or bot
 * @param array  $errors  Field errors
 * @param array  $posted  What was typed (never a secret)
 * @param string $intro   The step's own explanation
 * @return string
 */
function setupSectionFormHtml(string $step, string $section, array $errors, array $posted, string $intro): string
{
    $states = adminSettingsLoadRows(array_keys(adminSettingsFieldsForSection($section)));
    if ($states === null) {
        return setupMessagesHtml([['status' => 'error', 'message' => 'The saved settings could not be read just now. Reload the page.']]);
    }
    $html = '<p>' . $intro . '</p>'
        . '<form method="post" action="/install/?step=' . rawurlencode($step) . '" class="setup-form setup-settings" novalidate>' . setupCsrfField()
        . '<input type="hidden" name="action" value="save_section"><input type="hidden" name="step" value="' . setupEscape($step) . '">'
        . '<input type="hidden" name="fp" value="' . setupEscape(adminSettingsSectionFingerprint($section, $states)) . '">';
    $openGroup = '';
    foreach (adminSettingsFieldsForSection($section) as $key => $field) {
        if ($field['subgroup'] !== $openGroup) {
            if ($openGroup !== '') {
                $html .= '</fieldset>';
            }
            $openGroup = $field['subgroup'];
            if ($openGroup !== '') {
                $html .= '<fieldset class="border rounded p-3 mb-4"><legend class="h6 float-none w-auto px-2">' . setupEscape($openGroup) . '</legend>';
            }
        }
        $view = ['state' => $states[$key], 'error' => (string) setupWizardPick($errors, $key, ''), 'timezone' => 'UTC', 'planChoices' => [], 'confirmed' => false];
        if (isset($posted[$key])) {
            $view['posted'] = $posted[$key];
        }
        $html .= adminSettingsRenderField($field, $view);
    }
    if ($openGroup !== '') {
        $html .= '</fieldset>';
    }

    return $html . '<button type="submit" class="btn btn-primary">' . setupEscape(adminSettingsSections()[$section]['saveLabel']) . '</button></form>';
}

/**
 * ⏭️ A "leave this for later" button.
 *
 * @param string $step
 * @return string
 */
function setupSkipHtml(string $step): string
{
    return '<form method="post" action="/install/" class="setup-form-inline">' . setupCsrfField()
        . '<input type="hidden" name="action" value="skip"><input type="hidden" name="step" value="' . setupEscape($step) . '">'
        . '<button type="submit" class="btn btn-outline-secondary">Leave this for later</button></form>';
}

$setupOptions = [];
// ❌ Field errors belong to the step whose form was sent.
$setupStepErrors = [];
if ($setupErrorStep === $setupCurrent) {
    $setupStepErrors = $setupFieldErrors;
}
$setupNeedsAdmin = in_array($setupCurrent, ['address', 'email', 'human_check', 'jobs', 'finish'], true);

if ($setupNeedsAdmin && $setupDbDone && $setupHolders > 0 && $setupAdmin === null) {
    // 👤 Resuming, or a second browser: the Global Admin's password first.
    $setupTitle = 'Sign in to carry on';
    $setupBody .= '<p>A Global Admin already exists, so the remaining steps need that admin\'s email address and password in this browser.</p>'
        . '<form method="post" action="/install/" class="setup-form" novalidate>' . setupCsrfField() . '<input type="hidden" name="action" value="admin_sign_in">'
        . setupFieldHtml('email', 'Email address', 'email', [], [], '', 'username')
        . setupFieldHtml('password', 'Password', 'password', [], [], '', 'current-password')
        . '<button type="submit" class="btn btn-primary">Sign in</button></form>';
} elseif ($setupCurrent === 'requirements') {
    $setupBody .= '<p>The wizard checks that this server has everything CueRCode needs. Anything marked <strong>Problem</strong> must be fixed first (each line says how); then reload this page.</p>'
        . '<ul class="setup-checks">';
    $setupWords = ['pass' => 'OK', 'fail' => 'Problem', 'warn' => 'Note'];
    foreach ($setupRequirements as $setupRow) {
        $setupBody .= '<li class="setup-check setup-check-' . $setupRow['status'] . '"><span class="setup-check-word">' . $setupWords[$setupRow['status']] . '</span>'
            . '<span class="setup-check-text"><strong>' . setupEscape($setupRow['name']) . '</strong><br>' . setupEscape($setupRow['detail']) . '</span></li>';
    }
    $setupBody .= '</ul>';
    if ($setupRequirementsOk && $setupDbOk) {
        $setupBody .= '<p><a class="btn btn-primary" href="/install/?step=database">Next: create the database tables</a></p>';
    } else {
        $setupBody .= '<p><a class="btn btn-outline-primary" href="/install/?step=requirements">Check again</a></p>';
    }
} elseif ($setupCurrent === 'database') {
    if ($setupDbDone) {
        $setupBody .= '<p>The tables, the starting data and every database upgrade are in place.</p><p><a class="btn btn-primary" href="/install/?step=admin">Next: the first Global Admin</a></p>';
    } else {
        $setupBody .= '<p>This creates CueRCode\'s tables in the empty database, loads the starting data (code types, logos, plans, settings) and applies every database upgrade. '
            . setupWizardTextIf(siteCopyIsTest($setupCopy), 'This test site shares the live site\'s database, so this is done once, from alpha (decision 0082). ')
            . 'It can take a minute. If it is interrupted, come back and press the button again: it carries on safely.</p>'
            . '<form method="post" action="/install/" class="setup-form">' . setupCsrfField() . '<input type="hidden" name="action" value="create_database">'
            . '<button type="submit" class="btn btn-primary">Create the database tables</button></form>';
    }
} elseif ($setupCurrent === 'admin') {
    if ($setupHolders > 0) {
        $setupBody .= '<p>The first Global Admin exists. <a href="/install/?step=address">Next: the website address</a>.</p>';
    } else {
        $setupBody .= '<p>The Global Admin is the owner\'s account: it can change every setting. Use your own email address; it is marked as checked straight away and no email is sent, so check the spelling. '
            . '(If you cannot use this page, the server command <code>first-admin</code> does the same: docs/INSTALL.md, section 5a.)</p>'
            . '<form method="post" action="/install/" class="setup-form" novalidate>' . setupCsrfField() . '<input type="hidden" name="action" value="create_admin">'
            . setupFieldHtml('display_name', 'Your name', 'text', $setupFieldErrors, $setupFieldPosted, 'Shown on the site and in the admin area.', 'name')
            . setupFieldHtml('email', 'Email address', 'email', $setupFieldErrors, $setupFieldPosted, '', 'email')
            . setupFieldHtml('email_again', 'Email address again', 'email', $setupFieldErrors, $setupFieldPosted, '', 'email')
            . setupFieldHtml('password', 'Password', 'password', $setupFieldErrors, [], 'At least 8 characters, not a common password.', 'new-password')
            . setupFieldHtml('password_again', 'Password again', 'password', $setupFieldErrors, [], '', 'new-password')
            . '<button type="submit" class="btn btn-primary">Create the Global Admin</button></form>';
    }
} elseif ($setupCurrent === 'address') {
    $setupBody .= setupSectionFormHtml('address', 'website', $setupStepErrors, $setupFieldPosted,
        'The address people use to reach this site, starting <strong>https://</strong>'
        . setupWizardTextIf(siteCopyIsTest($setupCopy), ' (for this test site, for example <code>https://' . setupEscape($setupCopy) . '.cuercode.net</code>; decision 0079). It is this test site\'s own value: the live site\'s is not changed')
        . '. Links in emails are built from it. Press save even if it is already right.');
} elseif ($setupCurrent === 'email') {
    $setupBody .= setupSectionFormHtml('email', 'email', $setupStepErrors, $setupFieldPosted,
        'The site sends its emails through a Microsoft 365 mailbox. Fill in the details from your Microsoft Entra app registration, tick "Send emails", save, then send yourself a test email. '
        . setupWizardTextIf(siteCopyIsTest($setupCopy), 'A test site emails only the testers listed here (decision 0075). ')
        . 'Secret boxes are always empty: leave one empty to keep what is saved.')
        . '<h2 class="h5 mt-4">Try it</h2><p>Save first. "Check Microsoft connection" asks Microsoft for an access pass with the saved details; "Send me a test email" sends one message to your own address (at most 5 in 10 minutes). The step is done when the test email is sent.</p>'
        . '<div class="setup-actions">'
        . '<form method="post" action="/install/" class="setup-form-inline">' . setupCsrfField() . '<input type="hidden" name="action" value="test_graph"><button type="submit" class="btn btn-outline-primary">Check Microsoft connection</button></form>'
        . '<form method="post" action="/install/" class="setup-form-inline">' . setupCsrfField() . '<input type="hidden" name="action" value="test_email"><button type="submit" class="btn btn-outline-primary">Send me a test email</button></form>'
        . setupSkipHtml('email') . '</div>';
} elseif ($setupCurrent === 'human_check') {
    $setupOptions['humanCheck'] = true;
    $setupWidget = humanCheckWidgetHtml(null, '');
    $setupBody .= setupSectionFormHtml('human_check', 'bot', $setupStepErrors, $setupFieldPosted,
        'A short check that a visitor is a person, on the sign-up, sign-in and password forms. Get a site key and a secret key from Cloudflare Turnstile, Google reCAPTCHA or hCaptcha (their own dashboards), add this site\'s address there, enter them here and save. '
        . setupWizardTextIf(siteCopyIsTest($setupCopy), 'Until this test site has its own keys, only Global Admins can sign in here (decision 0083). '))
        . '<h2 class="h5 mt-4">Try it</h2>';
    if ($setupWidget === '') {
        $setupBody .= '<p>Once a provider\'s keys are saved, the check appears here to try.</p>';
    } else {
        $setupBody .= '<p>Complete the check below, then press the button. It needs JavaScript.</p>'
            . '<form method="post" action="/install/" class="setup-form">' . setupCsrfField() . '<input type="hidden" name="action" value="test_human_check">'
            . $setupWidget . '<button type="submit" class="btn btn-outline-primary">Test the human check</button></form>';
    }
    $setupBody .= '<div class="setup-actions">' . setupSkipHtml('human_check') . '</div>';
} elseif ($setupCurrent === 'jobs') {
    $setupBody .= '<p>Add these scheduled jobs ("cron jobs") in the DreamHost panel (Advanced, then Cron Jobs). Each line is exact for this copy. Set the email output to your own address; a normal run prints nothing. '
        . 'If your command-line PHP is somewhere else, change only the part before the first folder (check it over SSH with <code>ls /usr/local/php*/bin/php</code>).</p>';
    foreach (setupWizardCronLines($setupCopy, setupWizardCliPhpPath(PHP_VERSION_ID), rtrim($siteRoot, '/\\')) as $setupIndex => $setupCron) {
        $setupBody .= '<section class="setup-cron"><h2 class="h6 mb-1">' . setupEscape($setupCron['title']) . ' <span class="text-body-secondary">(' . setupEscape($setupCron['when']) . ')</span></h2>'
            . '<p class="mb-2">' . setupEscape($setupCron['why']) . '</p>'
            . '<label class="form-label visually-hidden" for="setup-cron-' . $setupIndex . '">Cron line: ' . setupEscape($setupCron['title']) . '</label>'
            . '<textarea class="form-control setup-cron-line" id="setup-cron-' . $setupIndex . '" rows="3" readonly spellcheck="false">' . setupEscape($setupCron['line']) . '</textarea>'
            . '<button type="button" class="btn btn-sm btn-outline-secondary mt-2 setup-copy-button" data-copy-from="setup-cron-' . $setupIndex . '" hidden>Copy</button></section>';
    }
    $setupBody .= '<form method="post" action="/install/" class="setup-form">' . setupCsrfField() . '<input type="hidden" name="action" value="jobs_done">'
        . '<button type="submit" class="btn btn-primary">I have added them</button></form>';
} else {
    $setupWords = ['done' => 'Done', 'skipped' => 'Left for later', 'todo' => 'Not done', 'locked' => 'Not done'];
    $setupBody .= '<h2 class="h5">Where things stand</h2><ul class="setup-checks">';
    foreach ($setupStates as $setupStep => $setupState2) {
        if ($setupStep === 'finish') {
            continue;
        }
        $setupClass = 'fail';
        if ($setupState2['status'] === 'done') {
            $setupClass = 'pass';
        } elseif ($setupState2['status'] === 'skipped') {
            $setupClass = 'warn';
        }
        $setupBody .= '<li class="setup-check setup-check-' . $setupClass . '"><span class="setup-check-word">' . $setupWords[$setupState2['status']] . '</span><span class="setup-check-text">'
            . (int) $setupState2['number'] . '. ' . setupEscape($setupState2['title']) . '</span></li>';
    }
    $setupBody .= '</ul><h2 class="h5">Left for the admin area</h2><ul>'
        . '<li><strong>Payments</strong> (PayPal; charging stays off until checkout is built).</li>'
        . '<li><strong>Dynamic codes</strong> (Go2My.Link and the link-safety check, docs/INSTALL.md section 7c).</li>'
        . '<li><strong>Sign in with Microsoft or Google</strong>.</li>'
        . setupWizardTextIf(siteCopyIsTest($setupCopy), '<li><strong>Testers</strong>: tick who may open each test site on live\'s Testers screen (decision 0077).</li>')
        . '</ul><h2 class="h5">Closing the wizard</h2>'
        . '<p>Finishing writes the "set-up finished" lock file, deletes the setup key, closes this folder again and signs you out of the wizard. After that the wizard can never be used on this site.</p>';
    $setupFinishRefusal = setupWizardStepRefusal('finish', $setupFacts);
    if ($setupFinishRefusal === '') {
        $setupBody .= '<form method="post" action="/install/" class="setup-form">' . setupCsrfField() . '<input type="hidden" name="action" value="finish">'
            . '<button type="submit" class="btn btn-primary">Finish and close the wizard</button></form>';
    } else {
        $setupBody .= setupMessagesHtml([['status' => 'info', 'message' => $setupFinishRefusal]]);
    }
}

if ($setupAdmin !== null) {
    $setupBody .= '<form method="post" action="/install/" class="setup-signout">' . setupCsrfField() . '<input type="hidden" name="action" value="sign_out">'
        . '<button type="submit" class="btn btn-link p-0">Sign out of the wizard</button></form>';
}

$setupStatusCode = 200;
if ($setupFieldErrors !== []) {
    $setupStatusCode = 422;
}
setupRenderPage($setupTitle, $setupBody, $setupStates, $setupCurrent, $setupStatusCode, $setupOptions);
