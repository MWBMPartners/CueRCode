<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The set-up wizard, end to end, on a real database (#216)
 * ==============================================================================
 *
 * Path: tests/integration/setup_wizard_real_mysql.php
 *
 * WHAT THIS PROVES (plain English), over real HTTP (PHP's own web server,
 * four workers, so two browsers really are at the same time) against a real
 * MySQL or MariaDB server, with throwaway copies of the site:
 *
 *   A. Before the key: the page writes the setup key to _auth_keys and never
 *      shows it; a wrong key is refused; a copy with the install lock, and a
 *      copy that cannot tell which copy it is, are refused and write no key.
 *   B. The whole wizard on an EMPTY database (the alpha copy): the server
 *      check, the tables (starting data and every upgrade), the first Global
 *      Admin (active, email checked, the typed password works, one audit row
 *      by the set-up wizard with no password in it), alpha's own website
 *      address (live's value is unchanged), email and the human check left
 *      for later, the job lines, then Finish: the lock is written, the key,
 *      state and failed-try files are deleted, install/.htaccess denies all,
 *      and the page is closed for good (403).
 *   C. Two browsers: the second proves the key but cannot change any setting
 *      or finish until it signs in as the Global Admin; two "create the
 *      tables" and two "create the admin" pressed at the SAME moment give one
 *      set of starting data and exactly one Global Admin.
 *   D. Never on a database in use: a database with a table the wizard did not
 *      create is refused after the key (nothing changes); and an interrupted
 *      set-up (tables made, starting data not loaded) is carried on safely.
 *   E. Too many wrong keys: further tries are refused even with the right key.
 *   F. Nothing secret in the server's log: not the key, not the password.
 *
 * Not covered here: real Apache and the upload (tools/deploy/test-sftp-deploy.sh),
 * a browser (the headless walk), real email and human-check providers.
 *
 * Run: tools/ci/run-integration-tests.sh, or by hand against a throwaway server:
 *
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=33716 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_setup_wizard CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/setup_wizard_real_mysql.php
 *
 * ⚠️ SAFETY: it creates and DROPS databases whose names start with the one in
 *    CUERCODE_IT_DB_NAME and refuses (exit 2) unless that name starts with
 *    "cuercode_it_". It never reads the real _auth_keys/auth_creds.php; its
 *    site copies live in a throwaway folder, removed at the end.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#216)
 * @see         web/CueRCode.net/public_html/install/index.php
 * @see         web/CueRCode.net/_functions/fn_setup_wizard.php
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$swDs   = DIRECTORY_SEPARATOR;
$swRepo = dirname(__DIR__, 2) . $swDs;

/**
 * 🔧 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $key
 * @return string
 */
function swEnv(string $key): string
{
    $value = getenv('CUERCODE_IT_DB_' . $key);
    return is_string($value) ? $value : '';
}

$swBaseName = swEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $swBaseName) !== 1 || strlen($swBaseName) > 50 || swEnv('HOST') === '' || swEnv('USER') === '') {
    fwrite(STDERR, 'Refused: CUERCODE_IT_DB_HOST, _USER and a _NAME starting "cuercode_it_" (at most 50 characters) are needed.' . PHP_EOL);
    exit(2);
}
$swPort = (int) (swEnv('PORT') !== '' ? swEnv('PORT') : '3306');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $swServer = new \mysqli(swEnv('HOST'), swEnv('USER'), swEnv('PASS'), '', $swPort);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Refused: the database server could not be reached.' . PHP_EOL);
    exit(2);
}

$swFailures = 0;
$swPasses   = 0;

/**
 * ✅ Record one check.
 *
 * @param string $scenario
 * @param bool   $ok
 * @param string $what
 * @return void
 */
function swCheck(string $scenario, bool $ok, string $what): void
{
    global $swFailures, $swPasses;
    if ($ok) {
        $swPasses++;
        echo '  PASS  ' . $scenario . ' ' . $what . PHP_EOL;
    } else {
        $swFailures++;
        echo '  FAIL  ' . $scenario . ' ' . $what . PHP_EOL;
    }
}

/**
 * 🗄️ A fresh, empty throwaway database.
 *
 * @param string $name
 * @return void
 */
function swFreshDatabase(string $name): void
{
    global $swServer;
    $swServer->query('DROP DATABASE IF EXISTS `' . $name . '`');
    $swServer->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

/**
 * 🔢 One value from the database.
 *
 * @param string $db
 * @param string $sql
 * @return string|null
 */
function swValue(string $db, string $sql): ?string
{
    global $swServer;
    $swServer->select_db($db);
    $result = $swServer->query($sql);
    $row = $result->fetch_row();
    return is_array($row) && $row[0] !== null ? (string) $row[0] : null;
}

// ==============================================================================
// 🏗️ Throwaway service folder: one site copy per scenario
// ==============================================================================
$swTmp = sys_get_temp_dir() . $swDs . 'cuercode_it_setup_' . bin2hex(random_bytes(5));
mkdir($swTmp . $swDs . 'svc' . $swDs . '_uploads', 0700, true);
$swEncryptionKey = bin2hex(random_bytes(32));

/**
 * 📁 Copy the program into <tmp>/svc/<folder>/CueRCode.net with its own
 *    credentials file pointing at $db.
 *
 * @param string $folder The copy folder's name (alpha, live, ...)
 * @param string $db     The database for its credentials file
 * @return string The copy's CueRCode.net folder (with a trailing separator)
 */
function swMakeCopy(string $folder, string $db): string
{
    global $swTmp, $swRepo, $swDs, $swPort, $swEncryptionKey;
    $site = $swTmp . $swDs . 'svc' . $swDs . $folder . $swDs . 'CueRCode.net' . $swDs;
    $source = $swRepo . 'web' . $swDs . 'CueRCode.net';
    exec('rm -rf ' . escapeshellarg(rtrim($site, $swDs)) . ' && mkdir -p ' . escapeshellarg(dirname($site)) . ' && cp -R ' . escapeshellarg($source) . ' ' . escapeshellarg(dirname($site) . $swDs));
    @unlink($site . '_auth_keys' . $swDs . 'auth_creds.php');
    foreach (glob($site . '_auth_keys' . $swDs . 'setup-*') ?: [] as $leftover) {
        unlink($leftover);
    }
    @unlink($site . '_auth_keys' . $swDs . '.installed.lock');
    file_put_contents($site . '_auth_keys' . $swDs . 'auth_creds.php', '<?php' . PHP_EOL
        . "define('DB_HOST', " . var_export(swEnv('HOST'), true) . ');' . PHP_EOL
        . "define('DB_PORT', " . $swPort . ');' . PHP_EOL
        . "define('DB_USER', " . var_export(swEnv('USER'), true) . ');' . PHP_EOL
        . "define('DB_PASS', " . var_export(swEnv('PASS'), true) . ');' . PHP_EOL
        . "define('DB_NAME', " . var_export($db, true) . ');' . PHP_EOL
        . "define('ENCRYPTION_KEY', '" . $swEncryptionKey . "');" . PHP_EOL
        . "define('CUERCODE_SETUP_ALLOW_HTTP', true);" . PHP_EOL);
    return $site;
}

// ==============================================================================
// 🌐 One web server per copy (four workers, so two browsers really are at
//    the same time), each serving that copy's public_html at its root, as
//    each real address does. Stopped however this script ends.
// ==============================================================================
require_once $swRepo . 'tests' . $swDs . 'lib' . $swDs . 'web_server.php';
$swServerLog = $swTmp . $swDs . 'server.log';
$swServers = [];

/**
 * 🌐 The address of the web server for one copy folder (started once).
 *
 * @param string $folder
 * @return string For example http://127.0.0.1:54321
 */
function swServe(string $folder): string
{
    global $swServers, $swTmp, $swDs, $swServerLog;
    if (isset($swServers[$folder])) {
        return $swServers[$folder]['base'];
    }
    $port = 0;
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if ($probe !== false) {
        $name = stream_socket_get_name($probe, false);
        $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
        fclose($probe);
    }
    $web = itWebServerStart(
        ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $swServerLog, '-S', '127.0.0.1:' . $port, '-t', $swTmp . $swDs . 'svc' . $swDs . $folder . $swDs . 'CueRCode.net' . $swDs . 'public_html'],
        $swServerLog . '.out',
        // 🏷️ The developer's copy override is left out: each copy must find
        //    out which copy it is from its folder, as on the server.
        ['PHP_CLI_SERVER_WORKERS' => '4'] + array_diff_key(getenv(), ['CUERCODE_DEV_SITE_COPY' => true, 'CUERCODE_SITE_COPY' => true])
    );
    $wait = microtime(true) + 15;
    while (microtime(true) < $wait) {
        $socket = @fsockopen('127.0.0.1', $port, $errNo, $errStr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100000);
    }
    $swServers[$folder] = ['web' => $web, 'base' => 'http://127.0.0.1:' . $port];
    return $swServers[$folder]['base'];
}

/**
 * 🔗 "/<folder>/install/..." becomes that copy's own address.
 *
 * @param string $url
 * @return string
 */
function swUrl(string $url): string
{
    preg_match('#^/([a-z]+)(/.*)$#', $url, $m);
    return swServe($m[1]) . $m[2];
}

// ==============================================================================
// 🌍 A tiny browser: cookies, the form token, and plain requests
// ==============================================================================

/**
 * 🌍 One request. A "browser" is an array holding its cookie file and the
 *    last page; the form token is read from the last page.
 *
 * @param array  $browser By reference: ['jar' => file, 'page' => html]
 * @param string $url     Path after the base (for example /alpha/install/)
 * @param array|null $post Form fields (the token is added), or null for GET
 * @return array{code: int, location: string, body: string}
 */
function swRequest(array &$browser, string $url, ?array $post = null): array
{
    $handle = curl_init(swUrl($url));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $browser['jar'], CURLOPT_COOKIEFILE => $browser['jar'], CURLOPT_TIMEOUT => 120]);
    if ($post !== null) {
        if (!isset($post['setup_csrf']) && preg_match('/name="setup_csrf" value="([^"]+)"/', $browser['page'], $m) === 1) {
            $post['setup_csrf'] = $m[1];
        }
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string) curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $location = '';
    if (preg_match('/^Location: (.+)$/mi', $headers, $m) === 1) {
        $location = trim($m[1]);
    }
    $browser['page'] = $body;
    return ['code' => $code, 'location' => $location, 'body' => $body];
}

/**
 * 🆕 A new browser with no cookies.
 *
 * @return array
 */
function swBrowser(): array
{
    global $swTmp, $swDs;
    return ['jar' => $swTmp . $swDs . 'jar-' . bin2hex(random_bytes(4)), 'page' => ''];
}

/**
 * 🔑 The key in a copy's key file.
 *
 * @param string $site
 * @return string
 */
function swKey(string $site): string
{
    $text = (string) @file_get_contents($site . '_auth_keys' . DIRECTORY_SEPARATOR . 'setup-key.txt');
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        if ($line !== '' && $line[0] !== '#') {
            return trim($line);
        }
    }
    return '';
}

/**
 * 🔓 Prove the key in a browser (GET the page first for the token).
 *
 * @param array  $browser
 * @param string $folder
 * @param string $site
 * @return array
 */
function swProve(array &$browser, string $folder, string $site): array
{
    swRequest($browser, '/' . $folder . '/install/');
    return swRequest($browser, '/' . $folder . '/install/', ['action' => 'prove_key', 'setup_key' => swKey($site)]);
}

/**
 * 📨 Two POSTs at the same moment from two browsers (curl_multi).
 *
 * @param array $browserA
 * @param array $browserB
 * @param string $url
 * @param array $fields
 * @return array<int, int> The two status codes
 */
function swTogether(array &$browserA, array &$browserB, string $url, array $fields): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ([&$browserA, &$browserB] as $index => &$browser) {
        $post = $fields;
        if (preg_match('/name="setup_csrf" value="([^"]+)"/', $browser['page'], $m) === 1) {
            $post['setup_csrf'] = $m[1];
        }
        $handle = curl_init(swUrl($url));
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $browser['jar'], CURLOPT_COOKIEFILE => $browser['jar'], CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_TIMEOUT => 120]);
        curl_multi_add_handle($multi, $handle);
        $handles[$index] = $handle;
    }
    unset($browser);
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);
    $codes = [];
    foreach ($handles as $index => $handle) {
        $codes[$index] = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $handle);
        }
    curl_multi_close($multi);
    return $codes;
}

$swDbMain  = $swBaseName;
$swDbOther = substr($swBaseName . '_b', 0, 64);
$swPassword = 'Wizard-' . bin2hex(random_bytes(8)) . '-Pw';

try {
    // ==========================================================================
    // A. Before the key
    // ==========================================================================
    echo 'A. Before the key' . PHP_EOL;
    swFreshDatabase($swDbMain);
    $swAlpha = swMakeCopy('alpha', $swDbMain);
    $swA = swBrowser();
    $swPage = swRequest($swA, '/alpha/install/');
    $swKeyText = swKey($swAlpha);
    swCheck('A', $swPage['code'] === 200 && str_contains($swPage['body'], 'Prove you can reach the server'), 'the first visit asks for the setup key');
    swCheck('A', strlen(str_replace('-', '', $swKeyText)) === 28, 'the key was written to _auth_keys/setup-key.txt');
    swCheck('A', !str_contains($swPage['body'], $swKeyText) && !str_contains($swPage['body'], str_replace('-', '', $swKeyText)), 'the page never shows the key');
    swCheck('A', substr(sprintf('%o', fileperms($swAlpha . '_auth_keys' . $swDs . 'setup-key.txt')), -3) === '600', 'the key file can be read by its owner only (600)');
    swRequest($swA, '/alpha/install/');
    $swPage = swRequest($swA, '/alpha/install/', ['action' => 'prove_key', 'setup_key' => 'WRONGWRONGWRONGWRONGWRONG']);
    swCheck('A', str_contains($swPage['body'], 'That key does not match'), 'a wrong key is refused');
    $swPage = swRequest($swA, '/alpha/install/?step=database');
    swCheck('A', str_contains($swPage['body'], 'Prove you can reach the server') && swValue($swDbMain, 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()') === '0', '...and nothing past the key is reachable; the database is untouched');
    $swPage = swRequest($swA, '/alpha/install/', ['action' => 'create_database']);
    swCheck('A', str_contains($swPage['body'], 'Prove you can reach the server') && swValue($swDbMain, 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()') === '0', 'a "create the tables" sent without the key does nothing');

    $swOdd = swMakeCopy('weird', $swDbOther);
    $swX = swBrowser();
    $swPage = swRequest($swX, '/weird/install/');
    swCheck('A', $swPage['code'] === 403 && !is_file($swOdd . '_auth_keys' . $swDs . 'setup-key.txt'), 'a copy that cannot tell which copy it is: refused (403), no key written');
    $swLocked = swMakeCopy('beta', $swDbOther);
    file_put_contents($swLocked . '_auth_keys' . $swDs . '.installed.lock', 'x');
    $swPage = swRequest($swX, '/beta/install/');
    swCheck('A', $swPage['code'] === 403 && str_contains($swPage['body'], 'already set up') && !is_file($swLocked . '_auth_keys' . $swDs . 'setup-key.txt'), 'a copy with the install lock: closed (403), no key written');

    // ==========================================================================
    // B and C. The whole wizard, with a second browser at the same time
    // ==========================================================================
    echo 'B/C. The whole wizard on an empty database, two browsers' . PHP_EOL;
    $swPage = swProve($swA, 'alpha', $swAlpha);
    swCheck('B', $swPage['code'] === 303 && str_contains($swPage['location'], 'step=requirements'), 'the right key (as typed in the file) is accepted');
    $swPage = swRequest($swA, '/alpha/install/?step=requirements');
    swCheck('B', str_contains($swPage['body'], 'Database connection and version') && !str_contains($swPage['body'], 'setup-check-fail'), 'the server check passes on this server');
    $swB = swBrowser();
    swProve($swB, 'alpha', $swAlpha);
    swRequest($swA, '/alpha/install/?step=database');
    swRequest($swB, '/alpha/install/?step=database');
    $swCodes = swTogether($swA, $swB, '/alpha/install/', ['action' => 'create_database']);
    swCheck('C', $swCodes === [303, 303], 'two "create the tables" at the same moment both finish (' . implode(', ', $swCodes) . ')');
    swCheck('C', swValue($swDbMain, "SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = 'seed_data_loaded'") === '1' && (int) swValue($swDbMain, 'SELECT COUNT(*) FROM `tblQRCodeTypes`') > 0, '...the starting data was loaded once');
    swCheck('B', (int) swValue($swDbMain, 'SELECT COUNT(*) FROM `tblSchemaMigrations`') >= 30, 'every database upgrade is applied (' . swValue($swDbMain, 'SELECT COUNT(*) FROM `tblSchemaMigrations`') . ')');
    $swState = json_decode((string) file_get_contents($swAlpha . '_auth_keys' . $swDs . 'setup-state.json'), true);
    swCheck('B', is_array($swState) && strlen((string) $swState['database']) === 64 && !str_contains((string) file_get_contents($swAlpha . '_auth_keys' . $swDs . 'setup-state.json'), $swDbMain), 'the state file names the database by fingerprint only');

    swRequest($swA, '/alpha/install/?step=admin');
    swRequest($swB, '/alpha/install/?step=admin');
    $swAdminFields = ['action' => 'create_admin', 'display_name' => 'Owner Person', 'email' => 'owner@example.com', 'email_again' => 'owner@example.com', 'password' => $swPassword, 'password_again' => $swPassword];
    $swCodes = swTogether($swA, $swB, '/alpha/install/', $swAdminFields);
    swCheck('C', swValue($swDbMain, 'SELECT COUNT(*) FROM `tblUsers`') === '1' && swValue($swDbMain, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') === '1', 'two "create the admin" at the same moment make exactly one Global Admin');
    swCheck('B', swValue($swDbMain, "SELECT CONCAT(`status`, '|', `emailVerifiedAt` IS NOT NULL) FROM `tblUsers`") === 'active|1', 'the account is active with its email address checked');
    swCheck('B', password_verify($swPassword, (string) swValue($swDbMain, 'SELECT `passwordHash` FROM `tblUsers`')), 'the typed password works');
    swCheck('B', swValue($swDbMain, "SELECT CONCAT(`actorType`, '|', `actorLabel`) FROM `tblAdminAuditLog` WHERE `action` = 'admin.grant'") === 'system|setup-wizard', 'one admin.grant audit row by the set-up wizard');
    $swServer->select_db($swDbMain);
    $swAudit = (string) json_encode($swServer->query('SELECT * FROM `tblAdminAuditLog`')->fetch_all(MYSQLI_ASSOC));
    swCheck('B', !str_contains($swAudit, $swPassword) && !str_contains($swAudit, '$argon2'), '...with no password or hash in it');

    // Who is signed in: one of the two browsers made the admin; find it.
    $swPageA = swRequest($swA, '/alpha/install/?step=address');
    $swPageB = swRequest($swB, '/alpha/install/?step=address');
    $swMaker = str_contains($swPageA['body'], 'name="f[site_url]"') ? 'A' : 'B';
    $swOther = ($swMaker === 'A') ? 'B' : 'A';
    swCheck('C', (str_contains($swPageA['body'], 'name="f[site_url]"') xor str_contains($swPageB['body'], 'name="f[site_url]"')), 'only the browser that made the admin is signed in to the wizard');
    if ($swOther === 'A') {
        $swLoser = &$swA;
        $swWinner = &$swB;
    } else {
        $swLoser = &$swB;
        $swWinner = &$swA;
    }
    swRequest($swLoser, '/alpha/install/?step=finish');
    $swPage = swRequest($swLoser, '/alpha/install/', ['action' => 'save_section', 'step' => 'address', 'fp' => 'x', 'f' => ['site_url' => 'https://evil.example']]);
    swCheck('C', str_contains((string) $swPage['location'], 'step=address') && swValue($swDbMain, "SELECT COUNT(*) FROM `tblSiteCopyValues` WHERE `rowKey` = 'site_url'") === '0', 'the other browser cannot save a setting before signing in');
    swRequest($swLoser, '/alpha/install/?step=finish');
    swRequest($swLoser, '/alpha/install/', ['action' => 'finish']);
    swCheck('C', !is_file($swAlpha . '_auth_keys' . $swDs . '.installed.lock'), '...nor finish the wizard');
    swRequest($swLoser, '/alpha/install/?step=finish');
    $swPage = swRequest($swLoser, '/alpha/install/', ['action' => 'admin_sign_in', 'email' => 'owner@example.com', 'password' => 'not-the-password']);
    swRequest($swLoser, '/alpha/install/?step=finish');
    swCheck('C', str_contains($swLoser['page'], 'Sign in to carry on'), 'a wrong admin password does not sign it in');

    $swPage = swRequest($swWinner, '/alpha/install/?step=address');
    preg_match('/name="fp" value="([^"]+)"/', $swPage['body'], $swFp);
    $swPage = swRequest($swWinner, '/alpha/install/?step=address', ['action' => 'save_section', 'step' => 'address', 'fp' => $swFp[1] ?? '', 'f' => ['site_url' => 'https://alpha.cuercode.net']]);
    swCheck('B', str_contains($swPage['location'], 'step=email'), 'the website address is saved');
    swCheck('B', swValue($swDbMain, "SELECT `valueText` FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `rowKey` = 'site_url'") === 'https://alpha.cuercode.net', '...as the alpha test site\'s own value');
    swCheck('B', swValue($swDbMain, "SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'site_url'") !== 'https://alpha.cuercode.net', '...and the live value is not changed');
    swRequest($swWinner, '/alpha/install/?step=email');
    swRequest($swWinner, '/alpha/install/', ['action' => 'skip', 'step' => 'email']);
    swRequest($swWinner, '/alpha/install/?step=human_check');
    $swPage = swRequest($swWinner, '/alpha/install/?step=human_check');
    swCheck('B', $swPage['code'] === 200 && str_contains($swPage['body'], 'bot_protection_provider'), 'the human-check step shows the settings screen\'s own boxes');
    swRequest($swWinner, '/alpha/install/', ['action' => 'skip', 'step' => 'human_check']);
    $swPage = swRequest($swWinner, '/alpha/install/?step=jobs');
    swCheck('B', str_contains($swPage['body'], 'CUERCODE_SITE_COPY=alpha ') && str_contains($swPage['body'], 'svc/alpha/CueRCode.net/_includes/cron/process_email_queue.php --quiet'), 'the job lines name this copy and its real folder');
    swRequest($swWinner, '/alpha/install/', ['action' => 'jobs_done']);
    $swPage = swRequest($swWinner, '/alpha/install/?step=finish');
    swCheck('B', str_contains($swPage['body'], 'Finish and close the wizard'), 'the final checklist offers Finish');
    $swPage = swRequest($swWinner, '/alpha/install/', ['action' => 'finish']);
    swCheck('B', $swPage['code'] === 200 && str_contains($swPage['body'], 'Set-up finished'), 'Finish closes the wizard');
    swCheck('B', is_file($swAlpha . '_auth_keys' . $swDs . '.installed.lock'), '...the install lock is written');
    swCheck('B', glob($swAlpha . '_auth_keys' . $swDs . 'setup-*') === [], '...the key, state and failed-try files are deleted');
    swCheck('B', str_contains((string) file_get_contents($swAlpha . 'public_html' . $swDs . 'install' . $swDs . '.htaccess'), 'Require all denied'), '...install/.htaccess denies everyone again');
    $swPage = swRequest($swWinner, '/alpha/install/');
    swCheck('B', $swPage['code'] === 403 && !is_file($swAlpha . '_auth_keys' . $swDs . 'setup-key.txt'), '...and the page is closed for good, writing no new key');
    unset($swLoser, $swWinner);

    // ==========================================================================
    // D. Never on a database in use; an interrupted set-up is carried on
    // ==========================================================================
    echo 'D. A database in use, and an interrupted set-up' . PHP_EOL;
    swFreshDatabase($swDbOther);
    $swServer->select_db($swDbOther);
    $swServer->query('CREATE TABLE `tblSomethingElse` (`id` INT)');
    $swLive = swMakeCopy('live', $swDbOther);
    $swL = swBrowser();
    swProve($swL, 'live', $swLive);
    $swPage = swRequest($swL, '/live/install/?step=database');
    swCheck('D', $swPage['code'] === 409 && str_contains($swPage['body'], 'already holds tables'), 'a database holding a table the wizard did not create: refused after the key (409)');
    swCheck('D', swValue($swDbOther, 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()') === '1', '...and nothing was created');

    swFreshDatabase($swDbOther);
    $swRc = swMakeCopy('rc', $swDbOther);
    $swR = swBrowser();
    swProve($swR, 'rc', $swRc);
    // ✂️ An interruption after the tables: the state names the database,
    //    install.sql ran, the starting data never loaded.
    $swServer->select_db($swDbOther);
    $swServer->multi_query((string) file_get_contents($swRepo . 'web/CueRCode.net/_includes/sql/install.sql'));
    do {
        if ($swResult = $swServer->store_result()) {
            $swResult->free();
        }
    } while ($swServer->more_results() && $swServer->next_result());
    $swIdentity = hash('sha256', 'cuercode-setup-db|' . strtolower(swEnv('HOST')) . '|' . $swPort . '|' . $swDbOther);
    file_put_contents($swRc . '_auth_keys' . $swDs . 'setup-state.json', json_encode(['database' => $swIdentity, 'steps' => []]));
    $swPage = swRequest($swR, '/rc/install/?step=database');
    swCheck('D', $swPage['code'] === 200 && str_contains($swPage['body'], 'Create the database tables</button>'), 'an interrupted set-up of the wizard\'s own database offers to carry on');
    $swPage = swRequest($swR, '/rc/install/', ['action' => 'create_database']);
    swCheck('D', str_contains($swPage['location'], 'step=admin') && swValue($swDbOther, "SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = 'seed_data_loaded'") === '1', '...and finishes it');

    // ==========================================================================
    // E. Too many wrong keys
    // ==========================================================================
    echo 'E. Too many wrong keys' . PHP_EOL;
    $swE = swBrowser();
    swRequest($swE, '/live/install/');
    for ($swTry = 0; $swTry < 10; $swTry++) {
        swRequest($swE, '/live/install/', ['action' => 'prove_key', 'setup_key' => 'WRONG' . $swTry . 'WRONGWRONGWRONGWRONG']);
    }
    $swPage = swRequest($swE, '/live/install/', ['action' => 'prove_key', 'setup_key' => swKey($swLive)]);
    swCheck('E', str_contains($swPage['body'], 'Too many wrong keys') && $swPage['location'] === '', 'after 10 wrong keys even the right one is refused for a while');

    // ==========================================================================
    // F. Nothing secret in the server's log
    // ==========================================================================
    echo 'F. The server log' . PHP_EOL;
    $swLog = (string) @file_get_contents($swServerLog) . (string) @file_get_contents($swServerLog . '.out');
    swCheck('F', !str_contains($swLog, str_replace('-', '', $swKeyText)) && !str_contains($swLog, $swKeyText) && !str_contains($swLog, $swPassword), 'neither the key nor the password is in the server\'s log');
    swCheck('F', !preg_match('/PHP (Fatal|Warning|Deprecated|Notice)/', $swLog), 'no PHP error, warning or notice was logged' . (preg_match('/PHP (Fatal|Warning|Deprecated|Notice)[^\n]*/', $swLog, $swM) ? ': ' . $swM[0] : ''));
} catch (\Throwable $swError) {
    swCheck('!', false, 'crashed: ' . get_class($swError) . ': ' . $swError->getMessage() . ' at line ' . $swError->getLine());
} finally {
    foreach ($swServers as $swRunning) {
        itWebServerStop($swRunning['web']);
    }
    $swServer->query('DROP DATABASE IF EXISTS `' . $swDbOther . '`');
    exec('rm -rf ' . escapeshellarg($swTmp));
}

echo PHP_EOL . 'Setup wizard (real database): ' . $swPasses . ' passed, ' . $swFailures . ' failed' . PHP_EOL;
exit($swFailures === 0 ? 0 : 1);
