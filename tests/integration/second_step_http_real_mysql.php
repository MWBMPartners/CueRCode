<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The second sign-in step over real HTTP (#238, 0139)
 * ==============================================================================
 *
 * Path: tests/integration/second_step_http_real_mysql.php
 *
 * The real pages, served by PHP's built-in server (human_check_http_router.php)
 * against a real MySQL or MariaDB server:
 *   A. signing in on the page and through the website's API: no page of the
 *      account or admin area opens before the second step, then the page that
 *      was asked for does;
 *   B. "Start again", a page without the security token, wrong codes;
 *   C. the account page: turning it on with an app, codes shown once, the data
 *      download, removing the last app;
 *   D. the admin area: every admin page and form waits until a Global Admin has
 *      the step, once it is required; the setting's guard; helping a member;
 *      the command line.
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
 * @since       2026-12-26 (#238)
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied.');
}
putenv('CUERCODE_DEV_SITE_COPY=live');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

$shName = ldName('second_step_http');

// 👶 Child mode: the real command-line script against the test database.
if (isset($argv[1]) && $argv[1] === '--run-cli') {
    ldStartSite($shName, (string) getenv('CUERCODE_IT_ENCRYPTION_KEY'), []);
    $_SERVER['argv'] = array_merge(['second_step.php'], array_slice($argv, 2));
    require dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'second_step.php';
    exit(0);
}

$shKey = bin2hex(random_bytes(16));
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

// ==============================================================================
echo 'C. The account page' . PHP_EOL;
$shOther = ldUser('other');
$shJar   = [];
ldCheck(str_contains(shAsk('/account/second-step/', $shJar)['to'], '/login/?next='), 'only for somebody who is signed in');
shPassword('other', $shJar);
ldCheck(str_contains(shAsk('/account/', $shJar)['body'], 'href="/account/second-step/">Turn it on'), 'the account page leads to it');
$shPage = shAsk('/account/second-step/', $shJar);
ldCheck($shPage['status'] === 200 && str_contains($shPage['body'], 'The second step is off') && !str_contains($shPage['body'], 'value="app_start"') && stripos($shPage['headers'], 'Cache-Control: no-store') !== false, 'it says the step is off, and asks who you are first');
$shSend = static function (array $shFields) use (&$shJar, &$shPage): array {
    $shPage = shAsk('/account/second-step/', $shJar, ['csrf_token' => shToken($shPage['body'])] + $shFields);
    return $shPage;
};
foreach (['app_start', 'app_finish', 'passkey_add', 'codes_replace', 'turn_off'] as $shAction) {
    $shSend(['action' => $shAction, 'second_step_code' => '123456']);
    ldCheck(str_contains($shPage['body'], 'alert-danger') && !str_contains($shPage['body'], 'second-step-key'), $shAction . ' does nothing before that');
}
ldCheck(str_contains($shSend(['action' => 'confirm', 'current_password' => 'x'])['body'], 'password is not right'), 'a wrong password is refused');
ldCheck(str_contains($shSend(['action' => 'confirm', 'current_password' => 'Ld-pass-other'])['body'], 'value="app_start"'), 'the right one shows the choices');
$shSend(['action' => 'app_start']);
preg_match('/id="second-step-key">([A-Z2-7 ]+)</', $shPage['body'], $shKeyShown);
$shSecret = (string) totpBase32Decode($shKeyShown[1] ?? '');
ldCheck(strlen($shSecret) === CUERCODE_TOTP_SECRET_BYTES && str_contains($shPage['body'], 'src="data:image/svg+xml;base64,') && !str_contains($shPage['body'], 'api.qrserver') && !str_contains($shPage['body'], 'chart.googleapis'), 'the picture is drawn in the page itself, with the key beside it');
ldCheck(str_contains($shSend(['action' => 'app_finish', 'second_step_code' => '000000'])['body'], 'does not fit') && str_contains($shPage['body'], $shKeyShown[1]), 'a wrong code keeps the same key');
$shSend(['action' => 'app_finish', 'second_step_code' => totpCodeForCounter($shSecret, intdiv(time(), CUERCODE_TOTP_PERIOD)), 'nickname' => '<b>Phone</b>']);
preg_match_all('/<li>([0-9A-Z]{4}(?:-[0-9A-Z]{4}){3})<\/li>/', $shPage['body'], $shCodes);
ldCheck(count($shCodes[1]) === 10 && str_contains($shPage['body'], 'The second step is on') && str_contains($shPage['body'], '&lt;b&gt;Phone&lt;/b&gt;') && !str_contains($shPage['body'], $shKeyShown[1]), 'the right one turns it on and shows ten recovery codes');
$shPage = shAsk('/account/second-step/', $shJar);
ldCheck(!str_contains($shPage['body'], $shCodes[1][0]) && str_contains($shPage['body'], 'Recovery codes left: <strong>10'), '...only once');
$shExport = shAsk('/account/export/', $shJar, ['csrf_token' => shToken($shPage['body']), 'export_account_submit' => '1'])['body'];
$shStep   = json_decode($shExport, true)['data']['second_sign_in_step'] ?? json_decode($shExport, true)['second_sign_in_step'] ?? null;
ldCheck(($shStep['on'] ?? null) === true && $shStep['authenticator_apps'][0]['name'] === '<b>Phone</b>' && $shStep['recovery_codes_left'] === 10 && !str_contains($shExport, 'secretEncrypted'), 'the data download names it, without secrets');

$shJar = [];
shPassword('other', $shJar);
$shPage   = shAsk('/login/second-step/', $shJar);
$shAnswer = shAsk('/login/second-step/', $shJar, ['csrf_token' => shToken($shPage['body']), 'second_step_method' => 'recovery', 'second_step_code' => $shCodes[1][3]]);
ldCheck($shAnswer['to'] === '/account/' && shAsk('/account/', $shJar)['status'] === 200, 'a recovery code from the page signs in');
$shPage = shAsk('/account/second-step/', $shJar);
$shSend(['action' => 'confirm', 'current_password' => 'Ld-pass-other']);
preg_match('/value="app_remove">\s*<input type="hidden" name="number" value="(\d+)"/', $shPage['body'], $shNumber);
ldCheck(str_contains($shSend(['action' => 'app_remove', 'number' => $shNumber[1] ?? ''])['body'], 'The second step is off') && secondStepIsOn($shOther) === false, 'removing the only app turns it off');

// ==============================================================================
echo 'D. The admin area' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_second_step.php';
$shBoss      = ldUser('boss', 1);
$shAdminRow  = ['userID' => $shAdmin, 'email' => 'ld-admin@ld.cuercode.invalid', 'displayName' => '', 'sessionHash' => '', 'hasPassword' => true];
$shBossRow   = ['userID' => $shBoss, 'email' => 'ld-boss@ld.cuercode.invalid'] + $shAdminRow;
$shAdminJar  = [];
shPassword('admin', $shAdminJar);
$shPage = shAsk('/login/second-step/', $shAdminJar);
shAsk('/login/second-step/', $shAdminJar, ['csrf_token' => shToken($shPage['body']), 'second_step_method' => 'app', 'second_step_code' => shCode($shAdminSecret)]);
$shBossJar = [];
shPassword('boss', $shBossJar);
$shAdminPages = [];
$shFolder     = $shRoot . DIRECTORY_SEPARATOR . 'admin';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($shFolder, FilesystemIterator::SKIP_DOTS)) as $shFile) {
    if ($shFile->getFilename() === 'index.php') {
        $shAdminPages[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($shFile->getPath(), strlen($shRoot))) . '/';
    }
}
sort($shAdminPages);
$shOpen = 0;
foreach ($shAdminPages as $shPath) {
    $shAnswer = shAsk($shPath, $shBossJar);
    if (in_array($shAnswer['status'], [200, 302, 404], true) && !str_contains($shAnswer['to'], 'second-step/?next') && !str_contains($shAnswer['to'], '/login/')) {
        $shOpen++;
    } else {
        echo '    not open: ' . $shPath . ' ' . $shAnswer['status'] . ' ' . $shAnswer['to'] . PHP_EOL;
    }
}
ldCheck(count($shAdminPages) >= 17 && $shOpen === count($shAdminPages) && shAsk('/admin/', $shBossJar)['status'] === 200, 'not required: the ' . count($shAdminPages) . ' admin pages open for a Global Admin without the step, as before');
ldCheck(str_contains(adminSaveSetting(['key' => 'admin_second_step_required'], '1', $shBossRow, null)['message'], 'for your own account first'), 'an admin without the step cannot require it');
ldCheck(str_contains(adminSaveSetting(['key' => 'admin_second_step_required'], '1', $shAdminRow, null)['message'], 'no recovery codes left'), 'nor one without recovery codes');
ldRun('INSERT INTO `tblSecondStepRecoveryCodes` (`userID`, `codeHash`, `createdAt`) VALUES (?, ?, NOW())', 'is', [$shAdmin, recoveryCodeHash($shAdmin, 'ABCDEFGHJKMNPQRS')]);
ldCheck(adminSaveSetting(['key' => 'admin_second_step_required'], '1', $shAdminRow, null)['ok'], 'one who has both can');
clearConfigCache();
$shStopped = 0;
$shForms   = 0;
$shToken   = shToken(shAsk('/account/', $shBossJar)['body']);
foreach ($shAdminPages as $shPath) {
    $shAnswer = shAsk($shPath, $shBossJar);
    if ($shAnswer['status'] === 303 && str_starts_with($shAnswer['to'], '/account/second-step/?next=') && $shAnswer['body'] === '') {
        $shStopped++;
    }
    if (shAsk($shPath, $shBossJar, ['csrf_token' => $shToken])['status'] === 303) {
        $shForms++;
    }
}
ldCheck($shStopped === count($shAdminPages) && $shForms === count($shAdminPages), 'required: every one of them, and every form sent to one, leads to setting the step up instead');
ldCheck(shAsk('/admin/', $shAdminJar)['status'] === 200, '...but the admin who has it goes on');
ldCheck(shAsk('/account/', $shBossJar)['status'] === 200, '...and the other one can still use the account page');
$shPage = shAsk('/account/second-step/?next=%2Fadmin%2Fplans%2F', $shBossJar);
ldCheck(str_contains($shPage['body'], 'id="second-step-required"'), 'which says why');
$shJar = $shBossJar;
$shSend(['action' => 'confirm', 'current_password' => 'Ld-pass-boss']);
$shSend(['action' => 'app_start']);
preg_match('/id="second-step-key">([A-Z2-7 ]+)</', $shPage['body'], $shKeyShown);
$shPage = shAsk('/account/second-step/?next=%2Fadmin%2Fplans%2F', $shJar, ['csrf_token' => shToken($shPage['body']), 'action' => 'app_finish', 'second_step_code' => totpCodeForCounter((string) totpBase32Decode($shKeyShown[1]), intdiv(time(), CUERCODE_TOTP_PERIOD))]);
ldCheck(str_contains($shPage['body'], 'href="/admin/plans/">Go on') && str_contains($shPage['body'], 'cannot be turned off') && shAsk('/admin/plans/', $shJar)['status'] === 200, 'once set up, the page leads on, and the admin area opens');
ldCheck(str_contains($shSend(['action' => 'turn_off'])['body'], 'must have the second sign-in step') && secondStepIsOn($shBoss) === true, 'and it cannot be turned off again');

$shBefore = ldRows('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$shMember]);
ldCheck(!adminSecondStepHelpMember($shAdminRow, $shMember, 'Called back', false)['ok'] && !adminSecondStepHelpMember($shAdminRow, $shMember, '', true)['ok'] && !adminSecondStepHelpMember(['userID' => $shOther] + $shAdminRow, $shMember, 'x', true)['ok'] && ldRows('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$shMember]) === $shBefore, 'helping a member needs the tick, a reason, and a Global Admin');
ldCheck(!adminSecondStepHelpMember($shAdminRow, $shBoss, 'Called back', true)['ok'] && secondStepIsOn($shBoss) === true, 'another Global Admin cannot be "helped" here');
$shPage   = shAsk('/admin/second-step/', $shAdminJar);
$shAnswer = shAsk('/admin/second-step/', $shAdminJar, ['csrf_token' => shToken($shPage['body']), 'email' => 'ld-member@ld.cuercode.invalid', 'reason' => 'x', 'checked' => '1']);
ldCheck($shPage['status'] === 200 && str_contains($shPage['body'], 'ld-boss@') && !str_contains($shPage['body'], 'id="step-email"') && secondStepIsOn($shMember) === true, 'the page lists the admins, and does nothing without a fresh password');
$shReauth = shAsk('/admin/reauth/', $shAdminJar);
preg_match('/<input[^>]*type="password"[^>]*name="([a-z_]+)"/', $shReauth['body'], $shField);
preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)"/', $shReauth['body'], $shHidden);
shAsk('/admin/reauth/', $shAdminJar, [($shField[1] ?? 'password') => 'Ld-pass-admin'] + array_combine($shHidden[1], $shHidden[2]));
$shPage   = shAsk('/admin/second-step/', $shAdminJar);
$shAnswer = shAsk('/admin/second-step/', $shAdminJar, ['csrf_token' => shToken($shPage['body']), 'email' => 'ld-member@ld.cuercode.invalid', 'reason' => 'Called back', 'checked' => '1']);
ldCheck($shAnswer['to'] === '/admin/second-step/' && secondStepIsOn($shMember) === false && (int) ldValue('SELECT COUNT(*) FROM `tblUserSessions` WHERE `userID` = ? AND `revokedAt` IS NULL', 'i', [$shMember]) === 0, 'with one, a member\'s step is turned off and they are signed out');
ldCheck(ldValue("SELECT `reason` FROM `tblAdminAuditLog` WHERE `action` = 'account.second_step_off'") === 'Called back' && (int) ldValue("SELECT COUNT(*) FROM `tblEmailQueue` WHERE `toAddress` = 'ld-member@ld.cuercode.invalid' AND `subject` LIKE '%turned off%'") === 1, 'it is in the change log, and they are told');

ldCheck(adminSecondStepCliParse(['reset', 'a@b.example'])['action'] === 'reset' && adminSecondStepCliParse(['reset'])['error'] !== '' && adminSecondStepCliParse(['x'])['error'] !== '' && adminSecondStepCliParse([])['action'] === 'status', 'the command line: what is asked');
ldCheck(adminSecondStepCliReset('nobody@ld.cuercode.invalid', 'cli:test')['ok'] === false && adminSecondStepCliReset('ld-boss@ld.cuercode.invalid', 'cli:test')['ok'] && secondStepIsOn($shBoss) === false, 'the command line turns a Global Admin\'s step off');
ldCheck(siteCopySettingSaveRefusal('admin_second_step_required', '0', 'alpha') !== '' && siteCopySettingSaveRefusal('admin_second_step_required', '0', 'live') === '', 'a test site cannot loosen the setting');
$shCli = static function (array $shWords) use ($shKey): array {
    $shPipes = [];
    $shRun   = proc_open(array_merge([PHP_BINARY, __FILE__, '--run-cli'], $shWords), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $shPipes, null, ['CUERCODE_IT_ENCRYPTION_KEY' => $shKey] + getenv());
    fclose($shPipes[0]);
    $shSaid  = (string) stream_get_contents($shPipes[1]) . (string) stream_get_contents($shPipes[2]);
    return ['said' => $shSaid, 'exit' => proc_close($shRun)];
};
$shSaid = $shCli([]);
ldCheck($shSaid['exit'] === 0 && str_contains($shSaid['said'], 'second sign-in step: yes') && str_contains($shSaid['said'], 'ld-admin@ld.cuercode.invalid (active): on') && str_contains($shSaid['said'], 'ld-boss@ld.cuercode.invalid (active): off'), 'the real script says who has it');
ldCheck($shCli(['nonsense'])['exit'] === 2 && $shCli(['reset', 'nobody@ld.cuercode.invalid'])['exit'] === 1, '...refuses what it does not know');
$shSaid = $shCli(['reset', 'ld-admin@ld.cuercode.invalid']);
ldCheck($shSaid['exit'] === 0 && secondStepIsOn($shAdmin) === false && shAsk('/admin/', $shAdminJar)['status'] === 302, '...turns one off, and that account is signed out');
$shSaid = $shCli(['not-required']);
clearConfigCache();
ldCheck($shSaid['exit'] === 0 && secondStepRequiredForAdmins() === false, '...and ends the requirement');

ldCheck(preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', (string) file_get_contents($shOutput)) !== 1, 'no PHP warning anywhere');
ldFinish($shName);
