<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests for the emergency admin recovery file (#234)
 * ==============================================================================
 *
 * Path: tests/test_admin_recovery.php
 *
 * No database: how the file is judged (form, dates, the one-hour limit), how
 * the code is judged, which account may be reset, the HTTPS rule, reading and
 * removing the file, that the file is never committed or uploaded, that the
 * page asks the gate first, and that tools/admin-recovery-file-maker.html
 * makes a file the site accepts (run under Node.js where it is installed).
 * The rest is in tests/integration/admin_recovery_real_mysql.php.
 *
 * ⚠️ House rule: every variable here starts with $rc.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#234)
 */

requireFn('fn_admin_recovery.php');
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'node_runner.php';

$rcRoot   = dirname(__DIR__) . DIRECTORY_SEPARATOR;
$rcPublic = $rcRoot . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR;
$rcNow    = 1798124400; // 2026-12-24 15:00:00 UTC
$rcCode   = bin2hex(random_bytes(32));
$rcHash   = hash('sha256', $rcCode);

/**
 * 📄 A recovery file's text.
 */
function rcFile(string $rcHash, string $rcExpires, string $rcEmail = 'owner@example.test', string $rcEnd = "\n"): string
{
    return implode($rcEnd, ['CueRCode admin recovery file v1', 'code-sha256: ' . $rcHash, 'email: ' . $rcEmail, 'expires-utc: ' . $rcExpires, '']);
}

/**
 * 🕰️ A time as the file writes it.
 */
function rcTime(int $rcTimestamp): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $rcTimestamp);
}

// ==============================================================================
// 📄 1. The file
// ==============================================================================
$rcGood  = rcFile($rcHash, rcTime($rcNow + 2700), ' Owner@Example.TEST ');
$rcCheck = adminRecoveryFileCheck($rcGood, $rcNow, $rcNow);
assertEquals(['ok' => true, 'reason' => '', 'hash' => $rcHash, 'email' => 'owner@example.test', 'expiresAt' => $rcNow + 2700], $rcCheck, 'a good file is read, the address tidied');
assertTrue(adminRecoveryFileCheck("\xEF\xBB\xBF" . rcFile($rcHash, rcTime($rcNow + 60), 'a@b.co', "\r\n"), $rcNow, $rcNow)['ok'], 'Windows line endings and Notepad\'s mark are accepted');
assertTrue(adminRecoveryFileCheck(rtrim($rcGood), $rcNow, $rcNow)['ok'], 'a missing last line ending is accepted');
assertTrue(adminRecoveryFileCheck(rcFile($rcHash, rcTime($rcNow + 3600)), $rcNow, $rcNow)['ok'], 'exactly one hour ahead is accepted');

foreach ([
    'one second over an hour' => [$rcNow + 3601, $rcNow, 'too_far'],
    'a year ahead'            => [$rcNow + 31536000, $rcNow, 'too_far'],
    'running out this second' => [$rcNow, $rcNow, 'expired'],
    'run out'                 => [$rcNow - 1, $rcNow, 'expired'],
    'near its end now, but put on the server two hours ago' => [$rcNow + 600, $rcNow - 7200, 'too_far'],
] as $rcWhat => $rcCase) {
    $rcResult = adminRecoveryFileCheck(rcFile($rcHash, rcTime($rcCase[0])), $rcCase[1], $rcNow);
    assertEquals([false, $rcCase[2]], [$rcResult['ok'], $rcResult['reason']], 'refused: ' . $rcWhat);
}

foreach ([
    'empty'                    => '',
    'an extra line'            => $rcGood . "note: hello\n",
    'an extra line in front'   => "<?php\n" . $rcGood,
    'a second address'         => str_replace("expires-utc", "email: b@example.test\nexpires-utc", $rcGood),
    'capitals in the hash'     => rcFile(strtoupper(str_repeat('ab', 32)), rcTime($rcNow + 60)),
    'a short hash'             => rcFile(substr($rcHash, 1), rcTime($rcNow + 60)),
    'no email address'         => rcFile($rcHash, rcTime($rcNow + 60), 'not an address'),
    'no time zone letter'      => rcFile($rcHash, rtrim(rcTime($rcNow + 60), 'Z')),
    'another time zone'        => rcFile($rcHash, rtrim(rcTime($rcNow + 60), 'Z') . '+00:00'),
    'a date that is not real'  => rcFile($rcHash, '2026-02-31T10:00:00Z'),
    'an hour that is not real' => rcFile($rcHash, '2026-12-24T25:00:00Z'),
    'words for a date'         => rcFile($rcHash, 'tomorrow'),
    'another version'          => str_replace('file v1', 'file v2', $rcGood),
    'UTF-16 text'              => mb_convert_encoding($rcGood, 'UTF-16LE', 'UTF-8'),
] as $rcWhat => $rcText) {
    $rcResult = adminRecoveryFileCheck($rcText, $rcNow, $rcNow);
    assertEquals([false, 'malformed', ''], [$rcResult['ok'], $rcResult['reason'], $rcResult['hash']], 'malformed: ' . $rcWhat);
}

// ==============================================================================
// 🔑 2. The code, the account, HTTPS
// ==============================================================================
assertTrue(adminRecoveryCodeMatches($rcCode, $rcHash), 'the right code');
assertTrue(adminRecoveryCodeMatches("  " . strtoupper(chunk_split($rcCode, 8, " \n")), $rcHash), 'spaces, line breaks and capitals do not matter');
assertFalse(adminRecoveryCodeMatches(bin2hex(random_bytes(32)), $rcHash), 'another code');
assertFalse(adminRecoveryCodeMatches($rcHash, $rcHash), 'the hash in the file is not the code');
assertFalse(adminRecoveryCodeMatches('', hash('sha256', '')), 'an empty code, even if its hash is in the file');
foreach (['letmein123', str_repeat('0', 64), str_repeat('ab', 32), str_repeat('z', 64)] as $rcWeak) {
    assertFalse(adminRecoveryCodeMatches($rcWeak, hash('sha256', $rcWeak)), 'a weak code is refused although its hash fits: ' . substr($rcWeak, 0, 10));
}

$rcRow = ['userID' => 7, 'roleID' => 1, 'status' => 'active', 'emailVerifiedAt' => '2026-01-01 00:00:00'];
assertTrue(adminRecoveryAccountAllowed([$rcRow]), 'a working Global Admin');
assertFalse(adminRecoveryAccountAllowed([]), 'no account');
assertFalse(adminRecoveryAccountAllowed([$rcRow, $rcRow]), 'two accounts');
foreach ([['roleID' => 2], ['roleID' => 3], ['roleID' => null], ['status' => 'suspended'], ['status' => 'deleted'], ['status' => 'pending'], ['emailVerifiedAt' => null]] as $rcChange) {
    assertFalse(adminRecoveryAccountAllowed([array_merge($rcRow, $rcChange)]), 'refused: ' . json_encode($rcChange));
}

assertTrue(adminRecoveryIsHttps(['HTTPS' => 'on']), 'HTTPS on');
foreach ([[], ['HTTPS' => ''], ['HTTPS' => 'off'], ['HTTPS' => 'OFF'], ['HTTP_X_FORWARDED_PROTO' => 'https'], ['HTTP_CF_VISITOR' => '{"scheme":"https"}']] as $rcServer) {
    assertFalse(adminRecoveryIsHttps($rcServer), 'not HTTPS: ' . json_encode($rcServer));
}

// ==============================================================================
// 📁 3. Reading and removing the file
// ==============================================================================
$rcFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_rc_' . bin2hex(random_bytes(6));
mkdir($rcFolder);
$rcPath = $rcFolder . DIRECTORY_SEPARATOR . 'admin-recovery.txt';

assertEquals('missing', adminRecoveryReadFile($rcPath)['state'], 'no file');
file_put_contents($rcPath, $rcGood);
$rcRead = adminRecoveryReadFile($rcPath);
assertEquals(['read', $rcGood], [$rcRead['state'], $rcRead['contents']], 'the file is read as text');
touch($rcPath, time() - 86400);
assertTrue(abs(adminRecoveryReadFile($rcPath)['changedAt'] - time()) < 60, 'its age is when it arrived, not the date an upload can set');
file_put_contents($rcPath, $rcGood . str_repeat("\n", CUERCODE_ADMIN_RECOVERY_MAX_BYTES));
assertEquals('unreadable', adminRecoveryReadFile($rcPath)['state'], 'a large file is not read');
rename($rcPath, $rcPath . '.other');
symlink($rcPath . '.other', $rcPath);
assertEquals('unreadable', adminRecoveryReadFile($rcPath)['state'], 'a link is not followed');
assertTrue(adminRecoveryRemoveFile($rcPath) && is_file($rcPath . '.other'), 'removing takes the link away, not what it points at');
unlink($rcPath . '.other');
mkdir($rcPath);
assertEquals('unreadable', adminRecoveryReadFile($rcPath)['state'], 'a folder is not read');
assertFalse(adminRecoveryRemoveFile($rcPath), 'something that cannot be removed is reported');
rmdir($rcPath);
rmdir($rcFolder);

// ==============================================================================
// 🧱 4. Where things are, and what the page does first
// ==============================================================================
$rcSource = (string) file_get_contents($rcRoot . 'web/CueRCode.net/_functions/fn_admin_recovery.php');
$rcPage   = (string) file_get_contents($rcPublic . 'admin-recovery/index.php');
assertContains("CUERCODE_SITE_ROOT . '_auth_keys'", $rcSource, 'the file lives in the private folder beside the credentials');
assertFalse((bool) preg_match('/\b(include|require)(_once)?\b[^;]*(adminRecoveryFilePath|RECOVERY_FILE_NAME)/', $rcSource), 'the file is never run as a program');
assertFalse(str_contains($rcSource, 'roleID` ='), 'no role is ever written');
assertTrue(strpos($rcPage, 'adminRecoveryOffer(') < strpos($rcPage, '$_POST') && strpos($rcPage, 'adminRecoveryOffer(') < strpos($rcPage, 'header.php'), 'the page asks the gate before reading the form or printing anything');
assertFalse(str_contains($rcPage, 'humanCheck'), 'the page does not depend on the human check');
assertFalse((bool) preg_match('/<script\b/i', $rcPage), 'the page has no script of its own');

exec('git -C ' . escapeshellarg($rcRoot) . ' check-ignore -q web/CueRCode.net/_auth_keys/admin-recovery.txt 2>/dev/null', $rcIgnored, $rcIgnoredExit);
assertEquals(0, $rcIgnoredExit, 'git never commits the file');
assertContains("'(^|/)admin-recovery[^/]*\\.txt\$'", (string) file_get_contents($rcRoot . 'tools/deploy/sftp-deploy.sh'), 'the upload never sends or removes the file');
foreach (['robots.txt', 'sitemap.xml'] as $rcList) {
    assertFalse(str_contains((string) file_get_contents($rcPublic . $rcList), 'recovery'), $rcList . ' does not mention the page');
}

// 🛡️ The same header rules as the admin area.
$rcRules = [];
foreach (['admin', 'admin-recovery'] as $rcArea) {
    $rcLines = preg_split('/\R/', (string) file_get_contents($rcPublic . $rcArea . '/.htaccess'));
    $rcRules[$rcArea] = array_values(array_filter($rcLines, static function (string $rcLine): bool {
        return trim($rcLine) !== '' && !str_starts_with(trim($rcLine), '#');
    }));
}
assertTrue($rcRules['admin'] !== [] && $rcRules['admin'] === $rcRules['admin-recovery'], 'admin-recovery/.htaccess has the same rules as admin/.htaccess');

// ==============================================================================
// 🟢 5. The offline file maker makes a file the site accepts
// ==============================================================================
$rcMaker = (string) file_get_contents($rcRoot . 'tools/admin-recovery-file-maker.html');
assertFalse((bool) preg_match('/\b(?:src|href)\s*=\s*"|fetch\(|XMLHttpRequest|sendBeacon|WebSocket/i', $rcMaker), 'the file maker loads and sends nothing');
assertContains("default-src 'none'", $rcMaker, 'and its own policy forbids it');

$rcNode = testNodeBinary();
if ($rcNode === '') {
    echo '  NOTE: Node.js not found, so the file maker was not run.' . PHP_EOL;
} else {
    preg_match('#<script>(.*)</script>#s', $rcMaker, $rcScript);
    // 🧪 A stand-in page: just enough for the script to load and the button to work.
    $rcStandIn = 'var items = {}; var handlers = {};'
        . 'var document = { getElementById: function (id) { if (!items[id]) { items[id] = { textContent: "", hidden: false, focus: function () {},'
        . ' addEventListener: function (name, run) { handlers[id] = run; } }; } return items[id]; } };'
        . 'var window = { crypto: require("crypto").webcrypto };';
    $rcEnd = 'items.email = Object.assign(document.getElementById("email"), { value: " owner@example.test " });'
        . 'handlers.form({ preventDefault: function () {} });'
        . 'var sums = []; for (var n = 0; n < 200; n++) { sums.push(sha256("a".repeat(n))); }'
        . 'console.log(JSON.stringify({ code: items.code.textContent, file: items.file.textContent, problem: items.problem.textContent, sums: sums }));';
    $rcRun  = testRunNodeScript($rcNode, $rcStandIn . $rcScript[1] . $rcEnd);
    $rcMade = json_decode($rcRun['out'], true);
    assertTrue(is_array($rcMade) && $rcMade['problem'] === '', 'the file maker runs ' . trim($rcRun['err']));
    if (is_array($rcMade)) {
        $rcSums = [];
        for ($rcLength = 0; $rcLength < 200; $rcLength++) {
            $rcSums[] = hash('sha256', str_repeat('a', $rcLength));
        }
        assertEquals($rcSums, $rcMade['sums'], 'its SHA-256 agrees with PHP\'s for 200 lengths');
        $rcCheck = adminRecoveryFileCheck($rcMade['file'], time(), time());
        assertTrue($rcCheck['ok'] && $rcCheck['email'] === 'owner@example.test', 'the site accepts the file it makes');
        assertTrue(adminRecoveryCodeMatches($rcMade['code'], $rcCheck['hash']), 'and the code it shows');
        assertTrue($rcCheck['expiresAt'] - time() > 2600 && $rcCheck['expiresAt'] - time() <= 2700, 'it lasts 45 minutes');
        assertFalse(str_contains($rcMade['file'], $rcMade['code']), 'the code is not in the file');
    }
}
