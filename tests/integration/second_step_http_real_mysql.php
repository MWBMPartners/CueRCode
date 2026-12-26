<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The second sign-in step over real HTTP (#218, 0139)
 * ==============================================================================
 *
 * Path: tests/integration/second_step_http_real_mysql.php
 *
 * The real pages, served by PHP's built-in server (human_check_http_router.php)
 * against a real MySQL or MariaDB server:
 *   A. signing in on the page and through the website's API: no page of the
 *      account or admin area opens before the second step, then the page that
 *      was asked for does;
 *   B. "Start again", a page without the security token, wrong codes.
 * The rules themselves are tested by second_step_real_mysql.php. Google and
 * Microsoft cannot be reached from here; their page calls the same gate.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run as second_step_real_mysql.php (see tests/README.md).
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied.');
}
putenv('CUERCODE_DEV_SITE_COPY=live');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

$shName = ldName('second_step_http');
$shKey  = bin2hex(random_bytes(16));
ldCreate($shName);
ldStartSite($shName, $shKey, []);
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin.php';
echo 'Server: ' . ldValue('SELECT VERSION()') . PHP_EOL;
ldCheck(ldUpgrade() === 'ok', 'every upgrade applies');
recordColumnReady('', '', true);

$shSocket  = stream_socket_server('tcp://127.0.0.1:0');
$shAddress = (string) stream_socket_get_name($shSocket, false);
fclose($shSocket);
$shBase   = 'http://localhost:' . substr($shAddress, strrpos($shAddress, ':') + 1);
$shOutput = (string) tempnam(sys_get_temp_dir(), 'cuercode_it_ss_');
$shRoot   = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . 'public_html';
ldSetting('site_url', $shBase);
$shServer = itWebServerStart(
    ['-S', $shAddress, '-t', $shRoot, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'],
    $shOutput,
    ['CUERCODE_IT_HC_DB' => $shName, 'CUERCODE_IT_ENCRYPTION_KEY' => $shKey, 'CUERCODE_DEV_SITE_COPY' => 'live'] + getenv()
);
if ($shServer === null) {
    fwrite(STDERR, 'The test web server did not start.' . PHP_EOL);
    exit(1);
}
register_shutdown_function(static function () use ($shServer, $shOutput): void {
    itWebServerStop($shServer);
    @unlink($shOutput);
});

/**
 * 🌐 One request; the cookies of one browser are kept in the jar.
 *
 * @param array<string, string>            $shJar
 * @param array<string, mixed>|string|null $shPost Null = GET, text = JSON
 * @param array<int, string>               $shHeaders
 * @return array{status: int, body: string, to: string, headers: string}
 */
function shAsk(string $shPath, array &$shJar, array|string|null $shPost = null, array $shHeaders = []): array
{
    $shPairs = [];
    foreach ($shJar as $shCookie => $shValue) {
        $shPairs[] = $shCookie . '=' . $shValue;
    }
    $shHeaders[] = 'Cookie: ' . implode('; ', $shPairs);
    $shHttp      = ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($shPost !== null) {
        $shHttp['method'] = 'POST';
        if (is_array($shPost)) {
            $shHttp['content'] = http_build_query($shPost);
            $shHeaders[]       = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            $shHttp['content'] = $shPost;
            $shHeaders[]       = 'Content-Type: application/json';
        }
    }
    $shHttp['header'] = implode("\r\n", $shHeaders);
    $shBody   = (string) file_get_contents($GLOBALS['shBase'] . $shPath, false, stream_context_create(['http' => $shHttp]));
    $shTo     = '';
    preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $shMatch);
    foreach ($http_response_header as $shLine) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $shLine, $shCookie) === 1) {
            $shJar[$shCookie[1]] = $shCookie[2];
        }
        if (preg_match('/^Location: (.*)$/i', $shLine, $shPlace) === 1) {
            $shTo = trim($shPlace[1]);
        }
    }

    return ['status' => (int) $shMatch[1], 'body' => $shBody, 'to' => $shTo, 'headers' => implode("\n", $http_response_header)];
}

/**
 * 🔑 The security token printed in a page.
 */
function shToken(string $shHtml): string
{
    if (preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $shHtml, $shMatch) === 1) {
        return $shMatch[1];
    }
    return '';
}

/**
 * 🔑 The first half on the sign-in page. Gives back where it leads.
 */
function shPassword(string $shWho, array &$shJar, string $shNext = ''): string
{
    $shPath = '/login/' . $shNext;
    $shPage = shAsk($shPath, $shJar);
    return shAsk($shPath, $shJar, ['csrf_token' => shToken($shPage['body']), 'login_submit' => '1', 'email' => 'ld-' . $shWho . '@ld.cuercode.invalid', 'password' => 'Ld-pass-' . $shWho])['to'];
}

/**
 * 🔢 Give an account the step with an app, straight in the database, and tell
 *    its secret.
 */
function shGiveApp(int $shUserID): string
{
    $shSecret = random_bytes(20);
    ldRun('INSERT INTO `tblSecondStepApps` (`userID`, `secretEncrypted`, `nickname`, `lastUsedStep`, `createdAt`) VALUES (?, ?, ?, 0, NOW())', 'iss', [$shUserID, encryptValue($shSecret), 'Test app']);
    ldRun('UPDATE `tblUsers` SET `secondStepOnAt` = NOW() WHERE `userID` = ?', 'i', [$shUserID]);
    return $shSecret;
}

/**
 * 🔢 The code shown now (the mark of the last used one is taken back).
 */
function shCode(string $shSecret): string
{
    ldRun('UPDATE `tblSecondStepApps` SET `lastUsedStep` = 0');
    return totpCodeForCounter($shSecret, intdiv(time(), CUERCODE_TOTP_PERIOD));
}

$shMember = ldUser('member');
$shAdmin  = ldUser('admin', 1);

// ==============================================================================
echo 'A. Signing in' . PHP_EOL;
$shJar = [];
ldCheck(shPassword('member', $shJar, '?next=%2Fmy-codes%2F') === '/my-codes/' && shAsk('/account/', $shJar)['status'] === 200, 'without the step: as before');
$shMemberSecret = shGiveApp($shMember);
$shAdminSecret  = shGiveApp($shAdmin);
ldCheck(shAsk('/account/', $shJar)['status'] === 302, 'turned on: the sign-in from before no longer opens anything');

$shJar = [];
ldCheck(shPassword('admin', $shJar, '?next=%2Fadmin%2Fsettings%2F') === '/login/second-step/', 'the password leads to the second step');
foreach (['/account/', '/account/export/', '/admin/', '/admin/settings/', '/admin/abuse/'] as $shPath) {
    $shAnswer = shAsk($shPath, $shJar);
    ldCheck($shAnswer['status'] >= 300 && !str_contains($shAnswer['body'], 'ld-admin@'), 'before the second step ' . $shPath . ' does not open (' . $shAnswer['status'] . ')');
}
foreach (['account/sessions', 'me'] as $shRoute) {
    $shAnswer = shAsk('/api/v1/' . $shRoute, $shJar);
    ldCheck($shAnswer['status'] >= 400 && !str_contains($shAnswer['body'], 'ld-admin@'), '...nor /api/v1/' . $shRoute . ' (' . $shAnswer['status'] . ')');
}
$shPage = shAsk('/login/second-step/', $shJar);
ldCheck($shPage['status'] === 200 && str_contains($shPage['body'], 'One more step') && !str_contains($shPage['body'], 'ld-admin@') && stripos($shPage['headers'], 'Cache-Control: no-store') !== false, 'the page asks for a code, does not say whose account it is, and is not kept');
ldCheck(shAsk('/login/', $shJar)['to'] === '/login/second-step/', 'the sign-in page leads there too');
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shPage['body']), 'second_step_method' => 'app', 'second_step_code' => shCode($shAdminSecret)]);
ldCheck($shAnswer['status'] === 303 && $shAnswer['to'] === '/admin/settings/' && shAsk('/admin/settings/', $shJar)['status'] === 200, 'the right code opens the page that was asked for');

$shJar    = [];
$shPage   = shAsk('/login/?next=%2Fmy-codes%2F', $shJar);
$shAnswer = shAsk('/api/v1/auth/login', $shJar, (string) json_encode(['email' => 'ld-member@ld.cuercode.invalid', 'password' => 'Ld-pass-member']), ['X-CSRF-Token: ' . shToken($shPage['body'])]);
$shJson   = json_decode($shAnswer['body'], true);
ldCheck($shAnswer['status'] === 200 && $shJson['data'] === ['second_step_required' => true, 'second_step_url' => '/login/second-step/'] && !str_contains($shAnswer['body'], 'LD member'), 'the website\'s API says only that a step is missing');
ldCheck(shAsk('/account/', $shJar)['status'] !== 200, '...and signs nobody in');
$shPage   = shAsk('/login/second-step/?next=%2Fmy-codes%2F', $shJar);
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shPage['body']), 'second_step_method' => 'app', 'second_step_code' => shCode($shMemberSecret)]);
ldCheck($shAnswer['to'] === '/my-codes/' && shAsk('/account/', $shJar)['status'] === 200, 'the page then goes on to where the script was going');

// ==============================================================================
echo 'B. Start again, and mistakes' . PHP_EOL;
$shJar = [];
ldCheck(shAsk('/login/second-step/', $shJar)['to'] === '/login/', 'nobody waiting: to the sign-in page');
shPassword('member', $shJar);
$shPage = shAsk('/login/second-step/?next=https://evil.example/', $shJar);
$shAnswer = shAsk('/login/second-step/', $shJar, ['second_step_method' => 'app', 'second_step_code' => shCode($shMemberSecret)]);
ldCheck($shAnswer['status'] === 200 && str_contains($shAnswer['body'], 'session has expired') && shAsk('/account/', $shJar)['status'] !== 200, 'without the security token nothing happens');
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shPage['body']), 'second_step_method' => 'app', 'second_step_code' => '000000']);
ldCheck(str_contains($shAnswer['body'], 'That code is not right') && str_contains($shAnswer['body'], 'aria-describedby="second-step-problem second-step-code-help"'), 'a wrong code is explained');
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shAnswer['body']), 'second_step_method' => ['x'], 'second_step_code' => ['y'], 'passkey_id' => ['z']]);
ldCheck($shAnswer['status'] === 200 && str_contains($shAnswer['body'], 'Choose how'), 'nonsense is refused calmly');
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shAnswer['body']), 'second_step_method' => 'app', 'second_step_code' => shCode($shMemberSecret)]);
ldCheck($shAnswer['to'] === '/account/', 'an address of another website was not taken as the way on');
$shJar = [];
shPassword('member', $shJar);
$shPage = shAsk('/login/second-step/', $shJar);
ldCheck(shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shPage['body']), 'start_again' => '1'])['to'] === '/login/' && shAsk('/login/', $shJar)['status'] === 200, '"Start again" does');

ldCheck(preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', (string) file_get_contents($shOutput)) !== 1, 'no PHP warning anywhere');
ldFinish($shName);
