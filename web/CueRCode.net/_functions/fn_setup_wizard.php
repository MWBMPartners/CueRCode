<?php
/**
 * ==============================================================================
 * 🧭 CueRCode - The step-by-step set-up wizard (#216, decisions 0092-0094)
 * ==============================================================================
 *
 * Path: _functions/fn_setup_wizard.php
 *
 * The rules and helpers behind public_html/install/index.php, the web page
 * that sets up a brand-new CueRCode: requirements, database tables, the
 * first Global Admin, the website address, email, the human check, the
 * scheduled jobs and a final checklist.
 *
 * 🛡️ WHY IT IS SAFE (it creates the owner account on the database the live
 *    site will use, so every rule here is about who may do what, and when):
 *
 *   1. Proof of server access: a one-time SETUP KEY is written by the page to
 *      _auth_keys/setup-key.txt (outside the web folder) and NEVER shown by
 *      the page. Only someone who can open that file over SFTP can type it.
 *      Failed tries are limited (setupWizardAttemptsDecision()).
 *   2. Never on an installed site: the install lock file closes the page
 *      completely (as before), and the wizard works only on a database that
 *      is EMPTY, or that THIS wizard started setting up (its own state file
 *      names the same database). Anything else is "already set up elsewhere"
 *      and nothing is offered.
 *   3. Never a takeover of a part-finished set-up: once a Global Admin
 *      exists, every later step also needs that admin's password in this
 *      browser (the admin made in step 3 is signed in at once).
 *   4. Every step is decided again on the server for every request
 *      (setupWizardStepRefusal()), from what the database and files say NOW,
 *      so a form sent by hand, a second browser or an old tab cannot skip
 *      ahead or repeat a step.
 *   5. Two browsers at once: the database step runs under the installer's
 *      database lock, the admin under first-admin's lock with the decision
 *      taken again inside the transaction, settings under the settings
 *      screen's "out of date" check, and the state file under a file lock.
 *   6. Nothing secret is echoed, logged or left in the page: not the key,
 *      not a password, not a saved secret.
 *
 * PURE functions take everything they need as arguments (tests call them
 * directly). FILE functions read and write only the three files named in
 * setupWizardPaths(). The database step reuses the upgrade engine
 * (fn_migrations.php) exactly as the single-page installer did.
 *
 * @package     CueRCode
 * @subpackage  Installation
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#216)
 * @see         public_html/install/index.php - the page
 * @see         docs/decisions/0092-first-version-has-a-core-step-by-step-setup-wizard.md
 * @see         docs/INSTALL.md - section 3, the set-up wizard
 */

// ==============================================================================
// ⚙️ Constants
// ==============================================================================

/** 📄 The three files the wizard keeps in <copy>/CueRCode.net/_auth_keys/ (the upload never sends or removes them). */
if (!defined('CUERCODE_SETUP_KEY_FILE')) {
    define('CUERCODE_SETUP_KEY_FILE', 'setup-key.txt');
}
if (!defined('CUERCODE_SETUP_STATE_FILE')) {
    define('CUERCODE_SETUP_STATE_FILE', 'setup-state.json');
}
if (!defined('CUERCODE_SETUP_ATTEMPTS_FILE')) {
    define('CUERCODE_SETUP_ATTEMPTS_FILE', 'setup-attempts.json');
}

/** 🔢 Failed tries (setup key or admin password) allowed in the window below, for everyone together. */
if (!defined('CUERCODE_SETUP_ATTEMPTS_MAX')) {
    define('CUERCODE_SETUP_ATTEMPTS_MAX', 10);
}
if (!defined('CUERCODE_SETUP_ATTEMPTS_WINDOW')) {
    define('CUERCODE_SETUP_ATTEMPTS_WINDOW', 900);
}

/** ⏱️ A wizard session ends after 30 minutes without a request, and after 4 hours at most. */
if (!defined('CUERCODE_SETUP_SESSION_IDLE')) {
    define('CUERCODE_SETUP_SESSION_IDLE', 1800);
}
if (!defined('CUERCODE_SETUP_SESSION_MAX')) {
    define('CUERCODE_SETUP_SESSION_MAX', 14400);
}

/** 🔤 The letters a setup key is made of: no 0/O or 1/I/L, so it is easy to copy. */
if (!defined('CUERCODE_SETUP_KEY_ALPHABET')) {
    define('CUERCODE_SETUP_KEY_ALPHABET', 'ABCDEFGHJKMNPQRSTUVWXYZ23456789');
}

/** 📏 A generated key has 28 letters (about 138 bits); a key the owner made by hand needs at least 24. */
if (!defined('CUERCODE_SETUP_KEY_LENGTH')) {
    define('CUERCODE_SETUP_KEY_LENGTH', 28);
}
if (!defined('CUERCODE_SETUP_KEY_MIN_LENGTH')) {
    define('CUERCODE_SETUP_KEY_MIN_LENGTH', 24);
}

/** 🍪 Session keys (only ever in the wizard's own session). */
if (!defined('CUERCODE_SETUP_SESSION_PROOF')) {
    define('CUERCODE_SETUP_SESSION_PROOF', 'setup_key_proof');
}
if (!defined('CUERCODE_SETUP_SESSION_ADMIN')) {
    define('CUERCODE_SETUP_SESSION_ADMIN', 'setup_admin_user');
}

// ==============================================================================
// 🧰 PURE: a small helper
// ==============================================================================

/**
 * 🔎 One value from an array, or $default when it is missing or null (the
 *    house rule writes this out rather than using the ?? shorthand). PURE.
 *
 * @param array<mixed> $from
 * @param string|int   $key
 * @param mixed        $default
 * @return mixed
 */
function setupWizardPick(array $from, string|int $key, mixed $default): mixed
{
    if (array_key_exists($key, $from) && $from[$key] !== null) {
        return $from[$key];
    }

    return $default;
}

/**
 * 🧩 $text when $condition holds, otherwise $otherwise (for building page
 *    text one optional piece at a time, written out in full). PURE.
 *
 * @param bool   $condition
 * @param string $text
 * @param string $otherwise
 * @return string
 */
function setupWizardTextIf(bool $condition, string $text, string $otherwise = ''): string
{
    if ($condition) {
        return $text;
    }

    return $otherwise;
}

/**
 * 📥 A text field from a form or the address ('' when missing or not text). PURE.
 *
 * @param array<mixed> $source $_POST or $_GET
 * @param string       $name
 * @return string
 */
function setupWizardInputText(array $source, string $name): string
{
    if (isset($source[$name]) && is_string($source[$name])) {
        return $source[$name];
    }

    return '';
}

// ==============================================================================
// 🧱 PURE: the steps
// ==============================================================================

/**
 * 📋 The eight steps, in order, with their plain titles. PURE.
 *
 * @return array<string, array{number: int, title: string}>
 */
function setupWizardSteps(): array
{
    return [
        'requirements' => ['number' => 1, 'title' => 'Check the server'],
        'database'     => ['number' => 2, 'title' => 'Create the database tables'],
        'admin'        => ['number' => 3, 'title' => 'Create the first Global Admin'],
        'address'      => ['number' => 4, 'title' => 'Website address'],
        'email'        => ['number' => 5, 'title' => 'Email'],
        'human_check'  => ['number' => 6, 'title' => 'Human check'],
        'jobs'         => ['number' => 7, 'title' => 'Scheduled jobs'],
        'finish'       => ['number' => 8, 'title' => 'Final checklist'],
    ];
}

/**
 * 🧮 The facts every decision is made from, with safe defaults (anything
 *    not known yet counts as "not done" / "not allowed"). PURE.
 *
 * @param array<string, mixed> $facts What the page found
 * @return array<string, mixed>
 */
function setupWizardFacts(array $facts): array
{
    $defaults = [
        'requirementsOk' => false,   // every blocking requirement passes
        'databaseOk'     => false,   // connected, and a supported version
        'tableCount'     => null,    // tables in the database (null = unknown)
        'stateOurs'      => false,   // this wizard started setting up THIS database
        'databaseDone'   => false,   // tables, starting data and every upgrade are in
        'roleHolders'    => -1,      // accounts holding the Global Admin role (-1 = unknown)
        'adminSignedIn'  => false,   // a Global Admin's password was given in this browser
        'steps'          => [],      // from the state file: address/email/human_check/jobs => 'done' or 'skipped'
        'addressSet'     => false,   // this copy has a website address saved
    ];

    return array_merge($defaults, $facts);
}

/**
 * 🚦 Why a step may NOT be acted on now ('' = it may). Decided from the
 *    facts of THIS request, never from what an earlier page showed. PURE.
 *
 * @param string               $step  A key of setupWizardSteps()
 * @param array<string, mixed> $facts From setupWizardFacts()
 * @return string Plain reason, or ''
 */
function setupWizardStepRefusal(string $step, array $facts): string
{
    $facts = setupWizardFacts($facts);

    if (!array_key_exists($step, setupWizardSteps())) {
        return 'That step was not recognised, so nothing was changed.';
    }

    if ($step === 'requirements') {
        return '';
    }

    if ($facts['requirementsOk'] !== true || $facts['databaseOk'] !== true) {
        return 'The server check (step 1) must pass first. Nothing was changed.';
    }

    if ($facts['tableCount'] !== 0 && $facts['stateOurs'] !== true) {
        return 'This database already holds tables that this set-up wizard did not create, so the wizard changes nothing (decision 0082). Nothing was changed.';
    }

    if ($step === 'database') {
        if ($facts['databaseDone'] === true) {
            return 'The database tables are already in place. Nothing was changed.';
        }
        if ($facts['roleHolders'] !== 0 && $facts['tableCount'] !== 0) {
            return 'A Global Admin already exists, so the database step cannot run again here. Nothing was changed.';
        }
        return '';
    }

    if ($facts['databaseDone'] !== true) {
        return 'The database tables (step 2) must be created first. Nothing was changed.';
    }

    if ($step === 'admin') {
        if ($facts['roleHolders'] === 0) {
            return '';
        }
        if ($facts['roleHolders'] < 0) {
            return 'The database could not say whether a Global Admin already exists. Nothing was changed; reload the page to try again.';
        }
        return 'A Global Admin already exists, and the wizard only ever makes the very first one. Nothing was changed.';
    }

    // 👤 Steps 4 to 8 change settings: a Global Admin must exist AND have
    //    given their password in this browser.
    if ($facts['roleHolders'] < 1) {
        return 'The first Global Admin (step 3) must be created first. Nothing was changed.';
    }
    if ($facts['adminSignedIn'] !== true) {
        return 'Sign in to the wizard as the Global Admin first. Nothing was changed.';
    }

    if ($step === 'finish' && $facts['addressSet'] !== true) {
        return 'Save this site\'s website address (step 4) before finishing. Nothing was changed.';
    }

    return '';
}

/**
 * 📊 Each step's state for the step list: 'done', 'skipped', 'todo' (may
 *    be done now) or 'locked' (an earlier step comes first). PURE.
 *
 * @param array<string, mixed> $facts From setupWizardFacts()
 * @return array<string, array{number: int, title: string, status: string}>
 */
function setupWizardStepStates(array $facts): array
{
    $facts  = setupWizardFacts($facts);
    $states = [];

    foreach (setupWizardSteps() as $step => $info) {
        $status = 'todo';
        if (setupWizardStepRefusal($step, $facts) !== '' && $step !== 'requirements') {
            $status = 'locked';
        }

        if ($step === 'requirements' && $facts['requirementsOk'] === true && $facts['databaseOk'] === true) {
            $status = 'done';
        } elseif ($step === 'database' && $facts['databaseDone'] === true) {
            $status = 'done';
        } elseif ($step === 'admin' && $facts['roleHolders'] > 0 && $facts['databaseDone'] === true) {
            $status = 'done';
        } elseif (isset($facts['steps'][$step]) && in_array($facts['steps'][$step], ['done', 'skipped'], true) && $status !== 'locked') {
            $status = (string) $facts['steps'][$step];
        }

        $states[$step] = ['number' => $info['number'], 'title' => $info['title'], 'status' => $status];
    }

    return $states;
}

/**
 * 👉 The step to show when none was asked for (or the one asked for cannot
 *    be shown yet): the first that is neither done nor skipped. PURE.
 *
 * @param array<string, array{status: string}> $states From setupWizardStepStates()
 * @param string                                $asked  The step in the address ('' = none)
 * @return string
 */
function setupWizardCurrentStep(array $states, string $asked): string
{
    if ($asked !== '' && isset($states[$asked]) && $states[$asked]['status'] !== 'locked') {
        return $asked;
    }

    foreach ($states as $step => $state) {
        if ($state['status'] === 'todo') {
            return $step;
        }
    }

    return 'finish';
}

// ==============================================================================
// 🔑 PURE: the setup key
// ==============================================================================

/**
 * 🎲 A new setup key: CUERCODE_SETUP_KEY_LENGTH letters from an alphabet
 *    with no look-alike characters, in groups of four. Cryptographically
 *    random (random_int()).
 *
 * @return string For example "ABCD-EFGH-..."
 * @see https://www.php.net/manual/en/function.random-int.php
 */
function setupWizardGenerateKey(): string
{
    $alphabet = CUERCODE_SETUP_KEY_ALPHABET;
    $last     = strlen($alphabet) - 1;
    $letters  = '';

    for ($i = 0; $i < CUERCODE_SETUP_KEY_LENGTH; $i++) {
        $letters .= $alphabet[random_int(0, $last)];
    }

    return implode('-', str_split($letters, 4));
}

/**
 * 🧹 A key as typed, made comparable: spaces and dashes removed, capitals. PURE.
 *
 * @param string $typed
 * @return string
 */
function setupWizardNormaliseKey(#[\SensitiveParameter] string $typed): string
{
    return strtoupper((string) preg_replace('/[\s\-]+/', '', $typed));
}

/**
 * 📄 The key file's text: a short note for the owner, then the key on a line
 *    of its own. PURE.
 *
 * @param string $key From setupWizardGenerateKey()
 * @return string
 */
function setupWizardKeyFileText(#[\SensitiveParameter] string $key): string
{
    return '# CueRCode set-up key (#216). Copy the line below into the set-up wizard.' . PHP_EOL
        . '# The page never shows this key. Delete this file to get a new key; the' . PHP_EOL
        . '# wizard deletes it itself when the set-up is finished.' . PHP_EOL
        . $key . PHP_EOL;
}

/**
 * 🔍 The key held in a key file's text ('' = none, or not a usable key):
 *    the first line that is not empty and does not start with "#". A key the
 *    owner wrote by hand counts if it has at least
 *    CUERCODE_SETUP_KEY_MIN_LENGTH letters and digits. PURE.
 *
 * @param string $text The file's contents
 * @return string The normalised key, or ''
 */
function setupWizardKeyFromFileText(#[\SensitiveParameter] string $text): string
{
    $lines = preg_split('/\R/', $text);
    if (!is_array($lines)) {
        $lines = [];
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $key = setupWizardNormaliseKey($line);
        if (preg_match('/^[A-Z0-9]{' . CUERCODE_SETUP_KEY_MIN_LENGTH . ',128}$/D', $key) === 1) {
            return $key;
        }
        return '';
    }

    return '';
}

/**
 * ✅ Does the typed key match the file's key? Timing-safe. PURE.
 *
 * @param string $typed   What was typed
 * @param string $fileKey From setupWizardKeyFromFileText()
 * @return bool
 */
function setupWizardKeyMatches(#[\SensitiveParameter] string $typed, #[\SensitiveParameter] string $fileKey): bool
{
    if ($fileKey === '') {
        return false;
    }

    return hash_equals($fileKey, setupWizardNormaliseKey($typed));
}

/**
 * 🧾 A fingerprint of the key, kept in the session so that deleting or
 *    replacing the key file ends every proven session. Not reversible. PURE.
 *
 * @param string $fileKey From setupWizardKeyFromFileText()
 * @return string
 */
function setupWizardKeyFingerprint(#[\SensitiveParameter] string $fileKey): string
{
    return hash('sha256', 'cuercode-setup-key|' . $fileKey);
}

/**
 * 🚦 May another try be made? The failed tries in the last window are
 *    counted for everyone together (a key has about 138 bits, so this is a
 *    second line of defence, not the first). PURE.
 *
 * @param array<int, mixed> $times Times of earlier failed tries
 * @param int               $now   Now (Unix time)
 * @param int               $max   Tries allowed in the window
 * @param int               $window The window, in seconds
 * @return array{allowed: bool, waitSeconds: int, times: array<int, int>}
 */
function setupWizardAttemptsDecision(array $times, int $now, int $max = CUERCODE_SETUP_ATTEMPTS_MAX, int $window = CUERCODE_SETUP_ATTEMPTS_WINDOW): array
{
    $kept = [];
    foreach ($times as $time) {
        if (is_int($time) && $time > $now - $window && $time <= $now) {
            $kept[] = $time;
        }
    }
    sort($kept);

    if (count($kept) < $max) {
        return ['allowed' => true, 'waitSeconds' => 0, 'times' => $kept];
    }

    $oldestCounted = $kept[count($kept) - $max];

    return ['allowed' => false, 'waitSeconds' => max(1, $oldestCounted + $window - $now), 'times' => $kept];
}

// ==============================================================================
// 🌐 PURE: the request and the server
// ==============================================================================

/**
 * 🔒 Did this request arrive over HTTPS? Only what the web server itself
 *    says is believed ($_SERVER['HTTPS'], or port 443); a forwarded header
 *    from the visitor never is. PURE.
 *
 * @param array<string, mixed> $server $_SERVER
 * @return bool
 */
function setupWizardRequestIsHttps(array $server): bool
{
    if (isset($server['HTTPS']) && is_string($server['HTTPS']) && $server['HTTPS'] !== '' && strtolower($server['HTTPS']) !== 'off') {
        return true;
    }

    return isset($server['SERVER_PORT']) && (string) $server['SERVER_PORT'] === '443';
}

/**
 * 🧪 May the wizard be used over plain HTTP? Only when the credentials file
 *    says so with define('CUERCODE_SETUP_ALLOW_HTTP', true) - for a test
 *    server on your own computer, never the real site. PURE on its argument.
 *
 * @param mixed $constantValue The constant's value (null when not defined)
 * @return bool
 */
function setupWizardHttpAllowed(mixed $constantValue): bool
{
    return $constantValue === true;
}

/**
 * 🧭 The command-line PHP a DreamHost cron line should use, from the PHP
 *    version running this page (DreamHost keeps one folder per version). PURE.
 *
 * @param int $versionId PHP_VERSION_ID
 * @return string
 */
function setupWizardCliPhpPath(int $versionId): string
{
    $major = intdiv($versionId, 10000);
    $minor = intdiv($versionId % 10000, 100);

    return '/usr/local/php' . $major . $minor . '/bin/php';
}

/**
 * ⏰ The exact scheduled-job lines for this copy, from its real folder on
 *    the server (docs/INSTALL.md section 7). PURE.
 *
 * @param string $copy     'live', 'alpha', 'beta' or 'rc'
 * @param string $phpPath  From setupWizardCliPhpPath()
 * @param string $siteRoot This copy's CueRCode.net folder (with or without a trailing separator)
 * @return array<int, array{title: string, when: string, line: string, why: string}>
 */
function setupWizardCronLines(string $copy, string $phpPath, string $siteRoot): array
{
    $site   = rtrim($siteRoot, '/\\');
    $prefix = 'CUERCODE_SITE_COPY=' . $copy . ' ' . $phpPath . ' ';

    return [
        [
            'title' => 'Email queue and clean-up',
            'when'  => 'Every minute',
            'line'  => $prefix . $site . '/_includes/cron/process_email_queue.php --quiet',
            'why'   => 'Sends the emails the site queues (sign-up, password resets) and does the privacy clean-up. Without it nobody gets those emails.',
        ],
        [
            'title' => 'Daily dynamic-code job',
            'when'  => 'Once a day (for example at 06:00)',
            'line'  => $prefix . $site . '/_includes/cron/dynamic_qr_daily.php --quiet',
            'why'   => 'Re-checks dynamic codes for harmful destinations and sends the daily report. Needed once dynamic codes are switched on; safe to add now.',
        ],
    ];
}

/**
 * 🛡️ The wizard's content security policy. PURE. The human-check step also lets in
 *    the three providers' addresses (the same as the site's policy) and the
 *    inline styles their widgets add.
 *
 * @param bool $humanCheck This page shows the human-check widget
 * @return string
 */
function setupWizardCsp(bool $humanCheck): string
{
    $providers = '';
    $styleExtra = '';
    if ($humanCheck) {
        $providers  = ' https://challenges.cloudflare.com https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/ https://recaptcha.google.com/recaptcha/ https://hcaptcha.com https://*.hcaptcha.com';
        $styleExtra = " 'unsafe-inline' https://hcaptcha.com https://*.hcaptcha.com";
    }

    return "default-src 'self'; script-src 'self'" . $providers . '; style-src \'self\' https://cdn.jsdelivr.net' . $styleExtra
        . "; img-src 'self' data:; font-src 'self' https://cdn.jsdelivr.net; connect-src 'self'" . $providers
        . "; frame-src 'self'" . $providers . "; frame-ancestors 'none'; base-uri 'none'; form-action 'self'; object-src 'none'";
}

// ==============================================================================
// 🔐 PURE: database identity and the state file
// ==============================================================================

/**
 * 🪪 Which database the credentials point at, as a fingerprint (the state
 *    file stores this, never the names themselves). PURE.
 *
 * @param string $host
 * @param int    $port
 * @param string $name
 * @return string
 */
function setupWizardDatabaseIdentity(string $host, int $port, string $name): string
{
    return hash('sha256', 'cuercode-setup-db|' . strtolower($host) . '|' . $port . '|' . $name);
}

/**
 * 🧾 A state file's contents, tidied: unknown parts dropped, wrong types
 *    replaced by the defaults. PURE.
 *
 * @param mixed $decoded What json_decode() gave
 * @return array{database: string, databaseStartedAt: string, adminUserID: int, adminEmailHash: string, steps: array<string, string>}
 */
function setupWizardStateClean(mixed $decoded): array
{
    $state = ['database' => '', 'databaseStartedAt' => '', 'adminUserID' => 0, 'adminEmailHash' => '', 'steps' => []];

    if (!is_array($decoded)) {
        return $state;
    }

    foreach (['database', 'databaseStartedAt', 'adminEmailHash'] as $textKey) {
        if (isset($decoded[$textKey]) && is_string($decoded[$textKey]) && strlen($decoded[$textKey]) <= 128) {
            $state[$textKey] = $decoded[$textKey];
        }
    }
    if (isset($decoded['adminUserID']) && is_int($decoded['adminUserID']) && $decoded['adminUserID'] > 0) {
        $state['adminUserID'] = $decoded['adminUserID'];
    }
    if (isset($decoded['steps']) && is_array($decoded['steps'])) {
        foreach (['address', 'email', 'human_check', 'jobs'] as $step) {
            if (isset($decoded['steps'][$step]) && in_array($decoded['steps'][$step], ['done', 'skipped'], true)) {
                $state['steps'][$step] = $decoded['steps'][$step];
            }
        }
    }

    return $state;
}

/**
 * ✉️ A fingerprint of an email address (the state file never holds the
 *    address itself). PURE.
 *
 * @param string $email
 * @return string
 */
function setupWizardEmailHash(string $email): string
{
    return hash('sha256', 'cuercode-setup-email|' . strtolower(trim($email)));
}

// ==============================================================================
// 📁 FILES: paths, the key, the state and the failed tries
// ==============================================================================

/**
 * 📁 Where the wizard keeps its files: this copy's _auth_keys folder, which
 *    is outside the web folder and which the upload never sends or removes
 *    (tools/deploy/sftp-deploy.sh EXCLUDES). PURE.
 *
 * @param string $siteRoot This copy's CueRCode.net folder
 * @return array{dir: string, key: string, state: string, attempts: string}
 */
function setupWizardPaths(string $siteRoot): array
{
    $dir = rtrim($siteRoot, '/\\') . DIRECTORY_SEPARATOR . '_auth_keys';

    return [
        'dir'      => $dir,
        'key'      => $dir . DIRECTORY_SEPARATOR . CUERCODE_SETUP_KEY_FILE,
        'state'    => $dir . DIRECTORY_SEPARATOR . CUERCODE_SETUP_STATE_FILE,
        'attempts' => $dir . DIRECTORY_SEPARATOR . CUERCODE_SETUP_ATTEMPTS_FILE,
    ];
}

/**
 * 🔑 The setup key: read it, or make it if there is no key file yet.
 *    Making uses an exclusive create ('x'), so two first visits at the same
 *    moment cannot write two different keys: the second simply reads the
 *    first one's. Never replaces an existing file.
 *
 * @param array{dir: string, key: string} $paths From setupWizardPaths()
 * @return array{state: string, key: string}
 *         state: 'ready', 'unwritable' (no file and the folder cannot be
 *         written) or 'unusable' (a file that holds no usable key)
 */
function setupWizardEnsureKey(array $paths): array
{
    if (!is_file($paths['key'])) {
        if (!is_dir($paths['dir']) || !is_writable($paths['dir'])) {
            return ['state' => 'unwritable', 'key' => ''];
        }

        $handle = @fopen($paths['key'], 'x');
        if ($handle !== false) {
            $written = fwrite($handle, setupWizardKeyFileText(setupWizardGenerateKey()));
            fflush($handle);
            fclose($handle);
            @chmod($paths['key'], 0600);
            if ($written === false) {
                @unlink($paths['key']);
                return ['state' => 'unwritable', 'key' => ''];
            }
        }
        clearstatcache(true, $paths['key']);
    }

    $text = @file_get_contents($paths['key']);
    if (!is_string($text)) {
        return ['state' => 'unusable', 'key' => ''];
    }

    $key = setupWizardKeyFromFileText($text);
    if ($key === '') {
        return ['state' => 'unusable', 'key' => ''];
    }

    return ['state' => 'ready', 'key' => $key];
}

/**
 * 📖✍️ Read a small JSON file, let $change alter it, and write it back, all
 *    under an exclusive file lock (flock), so two requests never lose each
 *    other's changes. The file is made with owner-only access (0600).
 *
 * @param string        $path   The file
 * @param callable|null $change function (mixed $decoded): mixed - the new
 *                              contents (null = read only, write nothing)
 * @return array{ok: bool, data: mixed}
 * @see https://www.php.net/manual/en/function.flock.php
 */
function setupWizardJsonFile(string $path, ?callable $change): array
{
    if ($change === null && !is_file($path)) {
        return ['ok' => true, 'data' => null];
    }

    $mode = 'c+';
    $lockType = LOCK_EX;
    if ($change === null) {
        $mode = 'r';
        $lockType = LOCK_SH;
    }
    $handle = @fopen($path, $mode);
    if ($handle === false) {
        return ['ok' => false, 'data' => null];
    }

    $ok   = false;
    $data = null;
    if (flock($handle, $lockType)) {
        $text = stream_get_contents($handle);
        $data = null;
        if (is_string($text) && $text !== '') {
            $data = json_decode($text, true);
        }

        $ok = true;
        if ($change !== null) {
            $data    = $change($data);
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $ok      = is_string($encoded)
                && ftruncate($handle, 0)
                && rewind($handle)
                && fwrite($handle, $encoded . PHP_EOL) !== false
                && fflush($handle);
        }
        flock($handle, LOCK_UN);
    }
    fclose($handle);

    if ($change !== null) {
        @chmod($path, 0600);
    }

    return ['ok' => $ok, 'data' => $data];
}

/**
 * 📖 The wizard's state (setupWizardStateClean() shape).
 *
 * @param array{state: string} $paths From setupWizardPaths()
 * @return array<string, mixed>
 */
function setupWizardReadState(array $paths): array
{
    return setupWizardStateClean(setupWizardJsonFile($paths['state'], null)['data']);
}

/**
 * ✍️ Change the wizard's state under the file lock.
 *
 * @param array{state: string} $paths  From setupWizardPaths()
 * @param callable             $change function (array $state): array
 * @return bool
 */
function setupWizardUpdateState(array $paths, callable $change): bool
{
    return setupWizardJsonFile($paths['state'], static function (mixed $decoded) use ($change): array {
        return setupWizardStateClean($change(setupWizardStateClean($decoded)));
    })['ok'];
}

/**
 * 🚦 Record one failed try (setup key or admin password) and say whether
 *    another may be made; or, with $record false, only look.
 *
 * @param array{attempts: string} $paths  From setupWizardPaths()
 * @param bool                    $record Count a failed try now
 * @param int|null                $now    Now (tests)
 * @return array{allowed: bool, waitSeconds: int}
 */
function setupWizardAttempts(array $paths, bool $record, ?int $now = null): array
{
    if ($now === null) {
        $now = time();
    }

    // 👀 Only looking: read (a missing file means no failed tries yet).
    if (!$record) {
        $read = setupWizardJsonFile($paths['attempts'], null);
        if ($read['ok'] !== true) {
            return ['allowed' => false, 'waitSeconds' => CUERCODE_SETUP_ATTEMPTS_WINDOW];
        }
        $times = [];
        if (is_array($read['data'])) {
            $times = $read['data'];
        }
        $looked = setupWizardAttemptsDecision($times, $now);
        return ['allowed' => $looked['allowed'], 'waitSeconds' => $looked['waitSeconds']];
    }

    $decision = ['allowed' => true, 'waitSeconds' => 0, 'times' => []];
    $result = setupWizardJsonFile($paths['attempts'], static function (mixed $decoded) use ($record, $now, &$decision): array {
        $times = [];
        if (is_array($decoded)) {
            $times = $decoded;
        }
        $decision = setupWizardAttemptsDecision($times, $now);
        $kept = $decision['times'];
        if ($record) {
            $kept[]   = $now;
            $decision = setupWizardAttemptsDecision($kept, $now);
        }
        return $kept;
    });

    // 🛑 Fail closed: if the count cannot be kept, no try is allowed.
    if ($result['ok'] !== true) {
        return ['allowed' => false, 'waitSeconds' => CUERCODE_SETUP_ATTEMPTS_WINDOW];
    }

    return ['allowed' => $decision['allowed'], 'waitSeconds' => $decision['waitSeconds']];
}

/**
 * 🧹 When the set-up is finished: the key, the failed-try count and the
 *    state file are deleted (the install lock now closes the page).
 *
 * @param array{key: string, state: string, attempts: string} $paths
 * @return array<int, string> Files that could not be deleted (base names)
 */
function setupWizardRemoveFiles(array $paths): array
{
    $left = [];
    foreach (['key', 'attempts', 'state'] as $which) {
        if (is_file($paths[$which]) && !@unlink($paths[$which])) {
            $left[] = basename($paths[$which]);
        }
    }

    return $left;
}

/**
 * 🚪 The deny-all .htaccess the install folder ships with, written back
 *    when the set-up is finished (the owner had opened it to their own
 *    address). PURE.
 *
 * @return string
 */
function setupWizardClosedHtaccess(): string
{
    return '# CueRCode set-up wizard: closed when the set-up finished (#216).' . PHP_EOL
        . '<IfModule mod_authz_core.c>' . PHP_EOL
        . '    Require all denied' . PHP_EOL
        . '</IfModule>' . PHP_EOL
        . '<IfModule !mod_authz_core.c>' . PHP_EOL
        . '    Order allow,deny' . PHP_EOL
        . '    Deny from all' . PHP_EOL
        . '</IfModule>' . PHP_EOL;
}

// ==============================================================================
// 🍪 SESSION: the wizard's own
// ==============================================================================

/**
 * 🍪 Start the wizard's own session: its own cookie name (never the site's),
 *    sent only to /install/, HttpOnly, SameSite=Strict, Secure over HTTPS,
 *    strict mode and cookies only. Ends after CUERCODE_SETUP_SESSION_IDLE
 *    without a request or CUERCODE_SETUP_SESSION_MAX in all.
 *
 * @param bool $https From setupWizardRequestIsHttps()
 * @return void
 * @see https://www.php.net/manual/en/session.security.ini.php
 */
function setupWizardStartSession(bool $https): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/install/',
        'domain'   => '',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_name('CUERCODE_SETUP');
    session_cache_limiter('nocache');
    session_start();

    $now = time();
    $startedAt = (int) setupWizardPick($_SESSION, 'setup_started_at', 0);
    $seenAt    = (int) setupWizardPick($_SESSION, 'setup_seen_at', 0);
    if ($startedAt > 0 && ($now - $seenAt > CUERCODE_SETUP_SESSION_IDLE || $now - $startedAt > CUERCODE_SETUP_SESSION_MAX)) {
        // ⏱️ Too old: everything it proved is forgotten.
        $_SESSION = [];
        session_regenerate_id(true);
        $startedAt = 0;
    }
    if ($startedAt === 0) {
        $_SESSION['setup_started_at'] = $now;
    }
    $_SESSION['setup_seen_at'] = $now;

    if (!isset($_SESSION['setup_csrf']) || !is_string($_SESSION['setup_csrf'])) {
        $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
    }
}

/**
 * 🛡️ The form token for this session.
 *
 * @return string
 */
function setupWizardCsrfToken(): string
{
    return (string) setupWizardPick($_SESSION, 'setup_csrf', '');
}

/**
 * 🛡️ Is a POST genuine? The session's token (timing-safe), and, when the
 *    browser says where the form came from, this same site.
 *
 * @param array<string, mixed> $post   $_POST
 * @param array<string, mixed> $server $_SERVER
 * @return bool
 */
function setupWizardPostIsGenuine(array $post, array $server): bool
{
    $token = setupWizardCsrfToken();
    if ($token === '' || !isset($post['setup_csrf']) || !is_string($post['setup_csrf']) || !hash_equals($token, $post['setup_csrf'])) {
        return false;
    }

    // 🌐 Origin, when sent, must be this host (adminOriginIsAllowed() is
    //    the admin area's rule; it is used when loaded).
    if (isset($server['HTTP_ORIGIN']) && is_string($server['HTTP_ORIGIN']) && $server['HTTP_ORIGIN'] !== '') {
        $host = (string) setupWizardPick($server, 'HTTP_HOST', '');
        $originHost = parse_url($server['HTTP_ORIGIN'], PHP_URL_HOST);
        $originPort = parse_url($server['HTTP_ORIGIN'], PHP_URL_PORT);
        $originFull = (string) $originHost;
        if (is_int($originPort)) {
            $originFull .= ':' . $originPort;
        }
        if (!is_string($originHost) || strtolower($originFull) !== strtolower($host)) {
            return false;
        }
    }

    return true;
}

/**
 * ✅ Mark this session as having proved access to the server, bound to the
 *    key file's current key (a new session id is issued, so a session id
 *    seen before the proof is worth nothing after it).
 *
 * @param string $fileKey From setupWizardEnsureKey()
 * @return void
 */
function setupWizardMarkProven(#[\SensitiveParameter] string $fileKey): void
{
    session_regenerate_id(true);
    $_SESSION[CUERCODE_SETUP_SESSION_PROOF] = setupWizardKeyFingerprint($fileKey);
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}

/**
 * 🔎 Has this session proved access, with the key that is in the file NOW?
 *    The key in force is remembered for this request by
 *    setupWizardCurrentKey(); without it nothing is proven.
 *
 * @return bool
 */
function setupWizardIsProven(): bool
{
    $fileKey = setupWizardCurrentKey(null);
    if ($fileKey === '' || session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }

    $proof = setupWizardPick($_SESSION, CUERCODE_SETUP_SESSION_PROOF, '');

    return is_string($proof) && $proof !== '' && hash_equals(setupWizardKeyFingerprint($fileKey), $proof);
}

/**
 * 🔑 The key in force for this request: set once by the page after
 *    setupWizardEnsureKey(), read by setupWizardIsProven() (and so by the
 *    first-admin core). Pass null to read.
 *
 * @param string|null $set The key to remember, or null to read
 * @return string
 */
function setupWizardCurrentKey(#[\SensitiveParameter] ?string $set): string
{
    static $current = '';

    if ($set !== null && $current === '') {
        $current = $set;
    }

    return $current;
}

/**
 * 👤 The Global Admin signed in to the wizard in this browser (0 = none).
 *
 * @return int
 */
function setupWizardSignedInAdmin(): int
{
    $userID = setupWizardPick($_SESSION, CUERCODE_SETUP_SESSION_ADMIN, 0);
    if (!is_int($userID)) {
        return 0;
    }

    return $userID;
}

/**
 * 👤 Sign a Global Admin in to the wizard (a new session id is issued).
 *
 * @param int $userID
 * @return void
 */
function setupWizardSignInAdmin(int $userID): void
{
    session_regenerate_id(true);
    $_SESSION[CUERCODE_SETUP_SESSION_ADMIN] = $userID;
}

// ==============================================================================
// 🗄️ DATABASE: step 2, the tables, the starting data and every upgrade
// ==============================================================================

/**
 * 🗄️ Create the tables (install.sql), load the starting data (seed_data.sql)
 *    and apply every numbered upgrade - the single-page installer's work,
 *    unchanged in substance, without the lock file (the wizard writes that
 *    when the whole set-up is finished). The caller holds the installer's
 *    database lock and has checked that the database is empty or this
 *    wizard's own. Safe to run again after an interruption: every part
 *    checks what is already there first.
 *
 * Raw database text never reaches the page: it goes to the server error log.
 *
 * @param \mysqli $db             Open connection, site database selected
 * @param string  $copy           From siteCopyCurrent()
 * @param string  $installSqlPath _includes/sql/install.sql
 * @param string  $seedSqlPath    _includes/sql/seed_data.sql
 * @param string  $charset        The connection's character set
 * @return array{ok: bool, lines: array<int, array{status: string, message: string}>}
 */
function setupWizardRunDatabase(\mysqli $db, string $copy, string $installSqlPath, string $seedSqlPath, string $charset): array
{
    $lines = [];
    $strictMode = "SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";

    // 🛑 Upgrade files changed since this database applied them (decision
    //    0036), or recorded as applied but missing: stop before changing
    //    anything (the single-page installer's step 3c).
    $upgradeFileCheck = migrationDbChangedAppliedUpgrades($db, migrationDefaultDirectory());
    if ($upgradeFileCheck['ok'] !== true) {
        error_log('CueRCode set-up wizard: could not check the applied database upgrades: ' . $upgradeFileCheck['error']);
        return ['ok' => false, 'lines' => [['status' => 'error', 'message' => 'The wizard could not check which database upgrades this database already has, so nothing was changed. Check the server error log, then try again.']]];
    }
    if ($upgradeFileCheck['changed'] !== []) {
        return ['ok' => false, 'lines' => [['status' => 'error', 'message' => migrationChangedUpgradesRefusal($upgradeFileCheck['changed'])]]];
    }
    if ($upgradeFileCheck['unusable'] !== []) {
        return ['ok' => false, 'lines' => [['status' => 'error', 'message' => migrationUnusableUpgradesRefusal($upgradeFileCheck['unusable'])]]];
    }

    // 🧱 1. The tables (CREATE TABLE IF NOT EXISTS, so a repeat is harmless).
    $installSql = false;
    if (is_file($installSqlPath)) {
        $installSql = file_get_contents($installSqlPath);
    }
    if (!is_string($installSql)) {
        return ['ok' => false, 'lines' => [['status' => 'error', 'message' => 'The table file (install.sql) is missing or cannot be read, so nothing was created. Upload the program again.']]];
    }
    $installRun = migrationDbRunInstallSql($db, $installSql);
    if ($installRun['ok'] !== true) {
        error_log('CueRCode set-up wizard: install.sql error: ' . $installRun['error']);
        return ['ok' => false, 'lines' => [['status' => 'error', 'message' => 'The tables could not be created. The detail is in the server error log; it is safe to try again.']]];
    }
    $lines[] = ['status' => 'success', 'message' => 'Database tables created.'];

    // 🌱 2. The starting data: loaded all-or-nothing, never twice (decision
    //    0018: a present marker means it is already loaded).
    $seedState = migrationDbSeedDataState($db);
    if ($seedState['ok'] !== true) {
        error_log('CueRCode set-up wizard: could not check for existing starting data: ' . $seedState['error']);
        return ['ok' => false, 'lines' => array_merge($lines, [['status' => 'error', 'message' => 'The wizard could not check whether the starting data is already loaded. Check the server error log, then try again.']])];
    }
    if ($seedState['state'] === 'partial') {
        return ['ok' => false, 'lines' => array_merge($lines, [['status' => 'error', 'message' => 'This database holds only part of the starting data (' . $seedState['summary'] . '), which a normal set-up never leaves. Start again with an empty database.']])];
    }
    if ($seedState['state'] === 'complete') {
        $lines[] = ['status' => 'info', 'message' => 'The starting data was already loaded, so it was not loaded again.'];
    } else {
        $seedSql = false;
        if (is_file($seedSqlPath)) {
            $seedSql = file_get_contents($seedSqlPath);
        }
        if (!is_string($seedSql)) {
            return ['ok' => false, 'lines' => array_merge($lines, [['status' => 'error', 'message' => 'The starting-data file (seed_data.sql) is missing or cannot be read. Upload the program again.']])];
        }
        $seedRun = migrationDbRunSeedSql($db, $seedSql, migrationDefaultDirectory());
        if ($seedRun['ok'] !== true) {
            error_log('CueRCode set-up wizard: ' . $seedRun['error']);
            $message = 'The starting data could not be loaded. Nothing from it was kept, so it is safe to try again. The detail is in the server error log.';
            if ($seedRun['refusal'] !== '') {
                $message = $seedRun['refusal'];
            }
            return ['ok' => false, 'lines' => array_merge($lines, [['status' => 'error', 'message' => $message]])];
        }
        $lines[] = ['status' => 'success', 'message' => 'Starting data loaded (code types, logos, plans and settings).'];
    }

    // 🔌 install.sql and seed_data.sql set their own character set and mode;
    //    put the connection back as the page set it before the upgrades run.
    $db->set_charset($charset);
    $db->query($strictMode);

    // ⬆️ 3. Every numbered upgrade. On a test copy this is the first set-up
    //    of an EMPTY shared database (decision 0082), so nothing needs a
    //    backup and add-only does not apply; the ledger says "installer".
    $upgradeOptions = [];
    if ($copy !== 'live') {
        $upgradeOptions = ['freshInstall' => true];
    }
    $migrationResult = migrationApplyPending($db, 'installer', false, $upgradeOptions);
    if ($migrationResult['status'] !== 'ok') {
        error_log('CueRCode set-up wizard: database upgrades did not finish - full detail: ' . implode(' | ', migrationFormatReport('apply', $migrationResult, true)));
        foreach (migrationFormatReport('apply', $migrationResult, false) as $line) {
            $lines[] = ['status' => migrationReportLineSeverity($line), 'message' => $line];
        }
        $lines[] = ['status' => 'error', 'message' => 'The database upgrades did not finish. Every upgrade step is safe to repeat: fix the problem shown above, then try again.'];
        return ['ok' => false, 'lines' => $lines];
    }
    $appliedNow = 0;
    foreach ((array) setupWizardPick($migrationResult, 'migrations', []) as $migrationRow) {
        if (is_array($migrationRow) && setupWizardPick($migrationRow, 'outcome', '') === 'applied') {
            $appliedNow++;
        }
    }
    $lines[] = ['status' => 'success', 'message' => 'Database upgrades applied (' . $appliedNow . ' just now; the rest were already in place).'];

    // 🔎 4. Check: the starting data really is all there.
    $finalSeed = migrationDbSeedDataState($db);
    if ($finalSeed['ok'] !== true || $finalSeed['state'] !== 'complete') {
        error_log('CueRCode set-up wizard: final starting-data check: ' . (string) setupWizardPick($finalSeed, 'error', '') . ' ' . (string) setupWizardPick($finalSeed, 'summary', ''));
        return ['ok' => false, 'lines' => array_merge($lines, [['status' => 'error', 'message' => 'The final check found starting data missing. Try again; if it keeps happening, start again with an empty database.']])];
    }

    return ['ok' => true, 'lines' => $lines];
}

/**
 * 🔎 Is the database set up completely (tables, starting data, and no
 *    upgrade waiting)? Reads only.
 *
 * @param \mysqli $db
 * @return bool
 */
function setupWizardDatabaseComplete(\mysqli $db): bool
{
    try {
        $seed = migrationDbSeedDataState($db);
        if ($seed['ok'] !== true || $seed['state'] !== 'complete') {
            return false;
        }
        $status = migrationStatus($db);
    } catch (\Throwable $e) {
        return false;
    }

    if (setupWizardPick($status, 'status', '') !== 'ok') {
        return false;
    }

    $baseline = setupWizardPick($status, 'baseline', []);
    $missing  = [];
    if (is_array($baseline)) {
        $missing = setupWizardPick($baseline, 'missingTables', []);
    }

    return setupWizardPick($status, 'pending', ['unknown']) === [] && $missing === [];
}

/**
 * 👥 How many accounts hold the Global Admin role, through the page's own
 *    connection (-1 = could not be read; 0 when there is no account table
 *    yet). Prepared statement; reads only.
 *
 * @param \mysqli $db
 * @param int     $globalAdminRole The role's number (CUERCODE_ROLE_GLOBAL_ADMIN)
 * @return int
 */
function setupWizardCountRoleHolders(\mysqli $db, int $globalAdminRole): int
{
    try {
        $exists = migrationDbTableExistsState($db, 'tblUsers');
        if ($exists['ok'] !== true) {
            return -1;
        }
        if ($exists['exists'] !== true) {
            return 0;
        }
        $stmt = $db->prepare('SELECT COUNT(*) AS `holders` FROM `tblUsers` WHERE `roleID` = ?');
        if ($stmt === false) {
            return -1;
        }
        $stmt->bind_param('i', $globalAdminRole);
        if (!$stmt->execute()) {
            $stmt->close();
            return -1;
        }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return -1;
    }

    if (!is_array($row)) {
        return -1;
    }

    return (int) $row['holders'];
}

/**
 * 🔐 Check a Global Admin's email address and password for signing in to
 *    the wizard. Any account holding the role counts (one made here, or by
 *    the first-admin command, decision 0094), if it is active. The same
 *    answer for a wrong address and a wrong password.
 *
 * @param \mysqli $db
 * @param string  $email
 * @param string  $password
 * @param int     $globalAdminRole CUERCODE_ROLE_GLOBAL_ADMIN
 * @return int The account's number, or 0
 */
function setupWizardCheckAdminPassword(\mysqli $db, string $email, #[\SensitiveParameter] string $password, int $globalAdminRole): int
{
    $email = strtolower(trim($email));
    if ($email === '' || $password === '' || strlen($password) > 1024) {
        return 0;
    }

    try {
        // 📧 Exact match only (emailExactMatchSql(), fn_email_match.php): the
        //    database's own comparison ignores accents and case, which must
        //    never let a look-alike address in.
        if (!function_exists('emailExactMatchSql')) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_email_match.php';
        }
        $stmt = $db->prepare('SELECT `userID`, `passwordHash` FROM `tblUsers` WHERE ' . emailExactMatchSql('email') . " AND `roleID` = ? AND `status` = 'active' LIMIT 1");
        if ($stmt === false) {
            return 0;
        }
        [$emailFirst, $emailSecond] = emailExactMatchParams($email);
        $stmt->bind_param('ssi', $emailFirst, $emailSecond, $globalAdminRole);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        return 0;
    }

    if (!is_array($row) || !is_string($row['passwordHash']) || $row['passwordHash'] === '') {
        // ⏱️ A password is still hashed once, so a wrong address takes about
        //    as long as a wrong password and the page does not tell them apart.
        password_hash($password, PASSWORD_DEFAULT);
        return 0;
    }

    // @see https://www.php.net/manual/en/function.password-verify.php (verifyPassword(), fn_password.php)
    if (!password_verify($password, $row['passwordHash'])) {
        return 0;
    }

    return (int) $row['userID'];
}
