<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Short links for web-link codes, on a real database (#27, #225)
 * ==============================================================================
 *
 * Path: tests/integration/web_links_real_mysql.php
 *
 * Making a code with a short link, from beginning to end: with the switch off,
 * with everything working, and with each thing that can go wrong; the preview;
 * the same request sent many times at once; bulk requests; and the every-minute
 * job. Pictures are read back, so what is checked is what a phone would see.
 * Go2My.Link and Google are pretend ones (tests/lib/link_services_in_process.php);
 * the processes this script starts share one through a file. Which addresses
 * get a link is tested by tests/test_web_links.php.
 *
 * Run by tools/ci/run-integration-tests.sh, with the CUERCODE_IT_DB_* settings.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

if (PHP_SAPI !== 'cli') {
    exit('Tests only.');
}
error_reporting(E_ALL);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_services_in_process.php';

$wlGiven = [];
if (isset($argv[1])) {
    // 👶 A process this script started (wlRequest()).
    $wlGiven = (array) json_decode((string) base64_decode($argv[1], true), true);
}
if ($wlGiven === []) {
    $wlFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_web_links_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
    mkdir($wlFolder, 0700);
    $wlName = ldName('wl');
    $wlKey  = bin2hex(random_bytes(16));
    $wlKeys = ['first' => bin2hex(random_bytes(32))];
    ldCreate($wlName);
} else {
    $wlFolder = (string) $wlGiven['folder'];
    $wlName   = (string) $wlGiven['name'];
    $wlKey    = (string) $wlGiven['key'];
    $wlKeys   = (array) $wlGiven['keys'];
}
define('CUERCODE_UPLOADS_DIR', $wlFolder);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
ldStartSite($wlName, $wlKey, $wlKeys);
foreach (['fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_accessible_pdf.php', 'fn_qr_generate.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_barcode_generate.php', 'fn_web_links.php', 'fn_response.php', 'fn_api_generate.php', 'fn_api_bulk.php', 'fn_api_qrcodes.php', 'fn_api_retry.php', 'fn_admin_settings.php', 'fn_code_retention.php'] as $wlFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $wlFile;
}

/**
 * 🔑 This run is an app's request with this account's key.
 *
 * @param int $wlUser
 * @return array<string, mixed>
 */
function wlActAs(int $wlUser): array
{
    // 🔑 A real key's row, made the first time.
    $wlHash = hash('sha256', 'web-links-' . $wlUser);
    ldRun("INSERT IGNORE INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`) VALUES (?, 'cuercode_wl', ?, '[]')", 'si', [$wlHash, $wlUser]);
    $wlKeyId = (int) ldValue('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE `apiKeyHash` = ?', 's', [$wlHash]);
    $wlAuth  = ['authenticated' => true, 'method' => 'api_key', 'apiKeyId' => $wlKeyId, 'apiKeyUserId' => $wlUser, 'permissions' => ['generate', 'preview', 'bulk', 'download']];
    requestActorApiAuth($wlAuth);
    return $wlAuth;
}

// ==============================================================================
// 👶 One request, in a process of its own
// ==============================================================================
if ($wlGiven !== []) {
    /**
     * 🤝 The pretend Go2My.Link that all processes share, one at a time.
     *
     * @param array<string, mixed> $wlAsked
     * @param int                  $wlTimeout
     * @return array<string, mixed>
     */
    function wlShared(array $wlAsked, int $wlTimeout): array
    {
        $wlFile = fopen($GLOBALS['wlFolder'] . 'services.json', 'c+');
        flock($wlFile, LOCK_EX);
        $wlState = (array) json_decode((string) stream_get_contents($wlFile), true);
        LinkServices::$links    = (array) ($wlState['links'] ?? []);
        LinkServices::$requests = (array) ($wlState['requests'] ?? []);
        $wlAnswer = LinkServices::go2mylink($wlAsked, $wlTimeout);
        ftruncate($wlFile, 0);
        rewind($wlFile);
        fwrite($wlFile, (string) json_encode(['links' => LinkServices::$links, 'requests' => LinkServices::$requests]));
        fclose($wlFile);
        if (isset($GLOBALS['wlGiven']['die']) && $wlAsked['method'] === 'POST') {
            // 💥 The process stops right after Go2My.Link made the link.
            posix_kill(getmypid(), SIGKILL);
        }
        return $wlAnswer;
    }
    webLinkTestOptions(LinkServices::options(['go2mylink' => ['transport' => 'wlShared']]));
    $wlAuth = wlActAs((int) $wlGiven['user']);
    if (isset($wlGiven['label'])) {
        $_SERVER['HTTP_IDEMPOTENCY_KEY'] = (string) $wlGiven['label'];
    }
    if ($wlGiven['route'] === 'bulk') {
        handleBulkGenerate($wlAuth, (array) $wlGiven['body']);
    } elseif ($wlGiven['route'] === 'barcode') {
        handleBarcodeGenerate((array) $wlGiven['body']);
    } elseif ($wlGiven['route'] === 'preview') {
        handlePreview((array) $wlGiven['body']);
    } else {
        handleGenerate((array) $wlGiven['body'], $wlAuth);
    }
    exit(0);
}

/**
 * 🚀 Start one request in a process of its own.
 *
 * @param string               $wlRoute
 * @param array<string, mixed> $wlBody
 * @param array<string, mixed> $wlExtra 'label', 'die', 'user'
 * @return array{process: resource, out: resource}
 */
function wlStart(string $wlRoute, array $wlBody, array $wlExtra = []): array
{
    $wlSend = array_merge(['route' => $wlRoute, 'body' => $wlBody, 'user' => $GLOBALS['wlAda'], 'folder' => $GLOBALS['wlFolder'], 'name' => $GLOBALS['wlName'], 'key' => $GLOBALS['wlKey'], 'keys' => $GLOBALS['wlKeys']], $wlExtra);
    $wlOut  = tmpfile();
    $wlPipes = [];
    $wlProcess = proc_open([PHP_BINARY, __FILE__, base64_encode((string) json_encode($wlSend))], [0 => ['file', '/dev/null', 'r'], 1 => $wlOut, 2 => $wlOut], $wlPipes);
    return ['process' => $wlProcess, 'out' => $wlOut];
}

/**
 * ⏳ Wait for it, and read what it answered.
 *
 * @param array{process: resource, out: resource} $wlStarted
 * @return string
 */
function wlWait(array $wlStarted): string
{
    proc_close($wlStarted['process']);
    rewind($wlStarted['out']);
    return (string) stream_get_contents($wlStarted['out']);
}

/**
 * 📨 One request and its answer.
 *
 * @param string               $wlRoute
 * @param array<string, mixed> $wlBody
 * @param array<string, mixed> $wlExtra
 * @return array<string, mixed>
 */
function wlRequest(string $wlRoute, array $wlBody, array $wlExtra = []): array
{
    $wlText = wlWait(wlStart($wlRoute, $wlBody, $wlExtra));
    return (array) json_decode($wlText, true) + ['text' => $wlText];
}

/**
 * 🌐 What the shared pretend Go2My.Link was asked, or empty it.
 *
 * @param bool $wlForget
 * @return array<int, string>
 */
function wlSharedRequests(bool $wlForget = false): array
{
    $wlFile = $GLOBALS['wlFolder'] . 'services.json';
    if ($wlForget) {
        file_put_contents($wlFile, '{}');
    }
    $wlState = (array) json_decode((string) file_get_contents($wlFile), true);
    return (array) ($wlState['requests'] ?? []);
}

/**
 * 📷 What a phone reads in this picture.
 *
 * @param string $wlImage A data address
 * @return string
 */
function wlScan(string $wlImage): string
{
    try {
        $wlOptions = new \chillerlan\QRCode\QROptions(['readerUseImagickIfAvailable' => false]);
        return (string) (new \chillerlan\QRCode\QRCode($wlOptions))->readFromBlob((string) base64_decode((string) preg_replace('/^data:[^,]*,/', '', $wlImage), true));
    } catch (\Throwable $wlProblem) {
        return 'unreadable: ' . $wlProblem->getMessage();
    }
}

/**
 * 🖼️ Make one code in this process, as the website's form does.
 *
 * @param string $wlAddress
 * @param bool   $wlStore
 * @return array<string, mixed>
 */
function wlMake(string $wlAddress, bool $wlStore = true): array
{
    return generateQRCode('url', ['url' => $wlAddress], ['format' => 'png', 'size' => 400], $wlStore, null, null, true);
}

/**
 * 🔗 The newest link's row, as stored.
 *
 * @return array<string, mixed>
 */
function wlNewest(): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` ORDER BY `redirectID` DESC LIMIT 1')[0] ?? [];
}

/**
 * 🔢 How many links there are.
 *
 * @return int
 */
function wlLinks(): int
{
    return (int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects`');
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;
webLinkTestOptions(LinkServices::options());

// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0065, and with the switch off' . PHP_EOL;
ldCheck(ldUpgrade('0065_') === 'ok', 'every upgrade before 0065 is applied');
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'go2mylink_calls_per_minute' => '1000', 'link_check_allowance_member_per_day' => '1000', 'link_check_allowance_visitor_per_day' => '1000', 'email_enabled' => '0'] as $wlSetting => $wlValue) {
    ldSetting($wlSetting, $wlValue);
}
$wlAda = ldUser('ada', 1);
wlActAs($wlAda);
$wlPlain = wlMake('https://plain.example/one');
ldCheck($wlPlain['success'] === true && $wlPlain['shortLink'] === null && wlScan($wlPlain['data']) === 'https://plain.example/one', 'switched off, a code holds the web address itself');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '1');
$wlMade = wlMake('https://plain.example/two');
ldCheck($wlMade['success'] === true && $wlMade['shortLink']['reason'] === 'service_unavailable' && wlScan($wlMade['data']) === 'https://plain.example/two', 'switched on before the upgrade: a direct code that says so');
ldCheck(LinkServices::$requests === [] && LinkServices::$asked === [] && webLinkTidy()['applied'] === 0, 'nobody was asked anything');
ldCheck(ldUpgrade() === 'ok' && linkAddressReady(), 'upgrade 0065 is applied');
$wlMade = wlMake('https://plain.example/three');
ldCheck($wlMade['shortLink']['reason'] === 'service_unavailable' && wlLinks() === 0 && LinkServices::$asked === [], 'with encryption off there are no links, and no address leaves the site (decision 0132)');
ldSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '1');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '0');
$wlMade = wlMake('https://plain.example/four');
ldCheck($wlMade['shortLink'] === null && $wlMade['notes'] === [] && wlScan($wlMade['data']) === 'https://plain.example/four' && wlLinks() === 0 && LinkServices::$asked === [], 'everything ready but the switch off: exactly as before');
$wlAnswer = wlRequest('generate', ['type' => 'url', 'input' => ['url' => 'https://plain.example/five']]);
ldCheck(($wlAnswer['success'] ?? false) === true && !array_key_exists('short_link', $wlAnswer['data']) && wlScan($wlAnswer['data']['image']) === 'https://plain.example/five', '...and so is the API\'s answer');

// ==============================================================================
echo PHP_EOL . 'B. Everything working' . PHP_EOL;
ldSetting(CUERCODE_SETTING_WEB_LINKS, '1');
LinkServices::calm();
$wlMade = wlMake('https://secret-shop.example/menu?table=4');
$wlRow  = wlNewest();
$wlUrl  = 'https://QRmy.Link/' . $wlRow['shortCode'];
ldCheck($wlMade['success'] === true && wlScan($wlMade['data']) === $wlUrl, 'the picture holds the short address');
ldCheck($wlMade['shortLink'] === ['used' => true, 'url' => $wlUrl, 'destination' => 'https://secret-shop.example/menu?table=4', 'reason' => null], 'the answer says so, and where it leads');
ldCheck(LinkServices::$asked === ['https://secret-shop.example/menu?table=4'] && LinkServices::$requests === ['POST urls'], 'Google was asked once, and Go2My.Link once');
ldCheck(LinkServices::$links[strtolower($wlRow['shortCode'])]['destination'] === 'https://secret-shop.example/menu?table=4', 'Go2My.Link leads to the web address');
ldCheck($wlRow['linkKind'] === 'automatic' && $wlRow['syncState'] === 'active' && (int) $wlRow['ownerUserID'] === $wlAda && $wlRow['endedAt'] === null && $wlRow['qrID'] === null, 'the link\'s record: automatic, in use, of that account');
$wlCode = ldRows('SELECT * FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$wlMade['uuid']])[0];
ldCheck((int) $wlCode['webLinkID'] === (int) $wlRow['redirectID'], 'the code points at its link');
ldCheck(ldWhere('secret-shop') === [], 'the web address is nowhere readable in the database');
$wlHeld = webLinkAnswerForCode((int) $wlCode['qrID']);
ldCheck($wlHeld['url'] === $wlUrl && $wlHeld['destination'] === 'https://secret-shop.example/menu?table=4' && $wlHeld['works'] === true, 'its owner can still be told where it leads');
$wlStored = contentStoreOpenRow($wlCode);
ldCheck(in_array($wlUrl, $wlStored, true), 'what is kept as the code\'s contents is what the picture holds, so a new picture of it stays right');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblQRCodes` WHERE `webLinkID` IS NULL') === 5, 'the codes made before are untouched');
$wlOther = generateQRCode('wifi', ['ssid' => 'Cafe', 'password' => 'x', 'encryption' => 'WPA'], ['format' => 'png'], true, null, null, true);
ldCheck($wlOther['shortLink']['used'] === false && $wlOther['notes'] === [] && count(LinkServices::$requests) === 1, 'a Wi-Fi code is made as ever, and nobody is asked about it');
$wlHttp = wlMake('http://old.example/page');
ldCheck($wlHttp['shortLink']['used'] === true && LinkServices::$links[strtolower(wlNewest()['shortCode'])]['destination'] === 'http://old.example/page', 'an http:// address gets a link too');

// ==============================================================================
echo PHP_EOL . 'C. The preview' . PHP_EOL;
LinkServices::calm();
$wlBefore  = wlLinks();
$wlPreview = generatePreview('url', ['url' => 'https://secret-shop.example/preview'], [], true);
$wlSeen    = wlScan($wlPreview['data']);
ldCheck($wlPreview['success'] === true && str_starts_with($wlSeen, 'https://cuercode.net/p/') && !str_contains($wlSeen, 'secret-shop'), 'the preview holds our "only a preview" page, never the web address');
ldCheck($wlPreview['shortLink']['used'] === true && $wlPreview['shortLink']['sample'] === true && $wlPreview['shortLink']['url'] === null, '...and the answer says it is a sample');
ldCheck(wlLinks() === $wlBefore && LinkServices::$requests === [] && LinkServices::$asked === [], 'no link is made and nobody is asked');
$wlPreview = generatePreview('url', ['url' => 'https://bit.ly/x'], [], true);
ldCheck(wlScan($wlPreview['data']) === 'https://bit.ly/x' && $wlPreview['shortLink']['reason'] === 'other_short_link' && count($wlPreview['notes']) === 1, 'a code that will be direct is previewed as it will be, and says why');

// ==============================================================================
echo PHP_EOL . 'D. A harmful address' . PHP_EOL;
LinkServices::calm();
LinkServices::$harmful = ['https://bad.example/steal'];
$wlCodes = (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`');
$wlMade  = wlMake('https://bad.example/steal');
ldCheck($wlMade['success'] === false && $wlMade['data'] === '' && $wlMade['errorCode'] === 'DESTINATION_UNSAFE' && $wlMade['httpCode'] === 422 && str_contains($wlMade['visitorError'], 'harmful'), 'it gets no code at all, and the person is told');
ldCheck(wlLinks() === $wlBefore && (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`') === $wlCodes && LinkServices::$requests === [], 'nothing is kept and Go2My.Link is not asked');
LinkServices::$modes = ['down'];
$wlMade = wlMake('https://bad.example/steal');
ldCheck($wlMade['success'] === false, 'also while Go2My.Link is out of order: never a direct code for it');

// ==============================================================================
echo PHP_EOL . 'E. When no link can be made, a direct code that says why' . PHP_EOL;
LinkServices::calm();
LinkServices::$googleDown = true;
$wlMade = wlMake('https://fine.example/a');
ldCheck($wlMade['shortLink']['reason'] === 'check_unavailable' && wlScan($wlMade['data']) === 'https://fine.example/a' && wlLinks() === $wlBefore && LinkServices::$requests === [], 'Google cannot be asked');
LinkServices::calm();
LinkServices::$modes = ['linkLimit'];
$wlMade = wlMake('https://fine.example/b');
$wlRow  = wlNewest();
ldCheck($wlMade['success'] === true && $wlMade['shortLink']['reason'] === 'service_unavailable' && wlScan($wlMade['data']) === 'https://fine.example/b', 'Go2My.Link\'s plan has no links left');
ldCheck($wlRow['syncState'] === 'failed' && $wlRow['endedReason'] === 'unused' && $wlRow['endAppliedAt'] !== null && $wlRow['destinationURL'] === '' && $wlRow['lastSyncError'] === 'link_limit', '...the record says what happened, its address is emptied and nothing is left to do');
LinkServices::$modes = ['ownDomain'];
$wlMade = wlMake('https://fine.example/c');
ldCheck($wlMade['shortLink']['reason'] === 'already_short' && wlScan($wlMade['data']) === 'https://fine.example/c', 'Go2My.Link says the address is one of its own short links');
LinkServices::calm();
LinkServices::$modes = ['takenOnce'];
$wlMade = wlMake('https://fine.example/d');
ldCheck($wlMade['shortLink']['used'] === true && LinkServices::$requests === ['POST urls', 'POST urls'] && wlScan($wlMade['data']) === 'https://QRmy.Link/' . wlNewest()['shortCode'], 'a short code that is taken: another is chosen and the picture drawn again');
ldRun('UPDATE `tblUsers` SET `linksAlreadyShort` = 1 WHERE `userID` = ?', 'i', [$wlAda]);
LinkServices::calm();
$wlMade = wlMake('https://fine.example/e');
ldCheck($wlMade['shortLink']['reason'] === 'account_setting' && LinkServices::$requests === [] && LinkServices::$asked === [], 'an account whose addresses are short already: Go2My.Link is not called back');
ldRun('UPDATE `tblUsers` SET `linksAlreadyShort` = 0 WHERE `userID` = ?', 'i', [$wlAda]);
ldSetting('link_check_allowance_member_per_day', '1');
$wlMade = wlMake('https://fine.example/f');
ldCheck($wlMade['shortLink']['reason'] === 'allowance_used' && wlScan($wlMade['data']) === 'https://fine.example/f', 'the day\'s number of links is used up');
ldSetting('link_check_allowance_member_per_day', '1000');

// ⏸️ Three failures in a row, then nobody waits for it.
LinkServices::calm();
LinkServices::$modes = ['down'];
webLinkTestOptions(LinkServices::options(['go2mylink' => ['pace' => true, 'paceTag' => '']]));
for ($wlTurn = 0; $wlTurn < 3; $wlTurn++) {
    $wlMade = wlMake('https://fine.example/down' . $wlTurn);
    ldCheck($wlMade['shortLink']['reason'] === 'service_unavailable' && wlScan($wlMade['data']) === 'https://fine.example/down' . $wlTurn, 'Go2My.Link out of order, code ' . ($wlTurn + 1) . ': a direct code that scans');
}
$wlBefore = wlLinks();
$wlAsked  = count(LinkServices::$requests);
$wlMade   = wlMake('https://fine.example/down4');
ldCheck($wlMade['shortLink']['reason'] === 'service_unavailable' && count(LinkServices::$requests) === $wlAsked && wlLinks() === $wlBefore, 'after three failures it is not asked for a while');
webLinkTestOptions(LinkServices::options());

// ==============================================================================
echo PHP_EOL . 'F. A lost answer, a crash, and the every-minute job' . PHP_EOL;
LinkServices::calm();
LinkServices::$modes = ['lostReply'];
$wlMade = wlMake('https://lost.example/one');
$wlRow  = wlNewest();
$wlLost = strtolower((string) $wlRow['shortCode']);
ldCheck($wlMade['shortLink']['reason'] === 'service_unavailable' && wlScan($wlMade['data']) === 'https://lost.example/one', 'the answer is lost: a direct code');
ldCheck(isset(LinkServices::$links[$wlLost]) && $wlRow['endedReason'] === 'unused' && $wlRow['endAppliedAt'] === null, 'the link exists on Go2My.Link, and the job is to deal with it');
$wlDid = webLinkTidy();
ldCheck($wlDid['waiting'] >= 1 && LinkServices::$links[$wlLost]['destination'] === 'https://lost.example/one', 'while Go2My.Link still does not answer, it waits');
ldCheck(webLinkTidy()['waiting'] === 0, '...and is not asked again every minute');
LinkServices::calm();
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = NULL');
webLinkTidy();
ldCheck(str_starts_with(LinkServices::$links[$wlLost]['destination'], 'https://cuercode.net/unavailable/'), 'then the unused link leads to our "not in use" page');
webLinkTidy();
$wlRow = ldRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $wlRow['redirectID']])[0];
ldCheck(!isset(LinkServices::$links[$wlLost]) && $wlRow['remoteErasedAt'] !== null && $wlRow['endAppliedAt'] !== null && $wlRow['destinationURL'] === '', '...and is erased there; our record stays, flagged, without the address');
LinkServices::calm();
$wlDid = webLinkTidy();
ldCheck(array_sum($wlDid) === 0 && LinkServices::$requests === [] && webLinkTidyLine($wlDid) === '', 'after that there is nothing left to do');

LinkServices::$links = [];
wlSharedRequests(true);
wlRequest('generate', ['type' => 'url', 'input' => ['url' => 'https://crash.example/one']], ['die' => true]);
$wlRow = wlNewest();
ldCheck($wlRow['syncState'] === 'pending' && $wlRow['endedAt'] === null && webLinkTidy()['ended'] === 0, 'a request that stopped half-way leaves a link that was never handed over; a young one is left alone');
ldRun('UPDATE `tblQRRedirects` SET `updatedAt` = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE `redirectID` = ?', 'i', [(int) $wlRow['redirectID']]);
$wlDid = webLinkTidy();
ldCheck($wlDid['ended'] === 1 && wlNewest()['endedReason'] === 'unused', 'after ten minutes it counts as never used');

// 🙅 A short code that belongs to somebody else is never touched.
$wlRow = wlNewest();
LinkServices::$links = [strtolower((string) $wlRow['shortCode']) => ['code' => (string) $wlRow['shortCode'], 'destination' => 'https://stranger.example/', 'uuid' => '11111111-2222-4333-8444-555555555555', 'clicks' => 5]];
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = NULL, `endAppliedAt` = NULL, `remoteErasedAt` = NULL WHERE `redirectID` = ?', 'i', [(int) $wlRow['redirectID']]);
webLinkTidy();
webLinkTidy();
ldCheck(LinkServices::$links[strtolower((string) $wlRow['shortCode'])]['destination'] === 'https://stranger.example/', 'a link that does not carry our id is neither changed nor erased');

// ==============================================================================
echo PHP_EOL . 'G. An account erased in the middle' . PHP_EOL;
LinkServices::calm();
$wlEve = ldUser('eve');
wlActAs($wlEve);
$wlErasing = LinkServices::options(['go2mylink' => ['transport' => static function (array $wlAsked, int $wlTimeout) use ($wlEve): array {
    ldRun("UPDATE `tblUsers` SET `status` = 'deleted' WHERE `userID` = ?", 'i', [$wlEve]);
    return LinkServices::go2mylink($wlAsked, $wlTimeout);
}]]);
webLinkTestOptions($wlErasing);
$wlMade = wlMake('https://eve.example/one');
ldCheck($wlMade['success'] === false && $wlMade['data'] === '' && wlNewest()['endedReason'] === 'unused' && wlNewest()['destinationURL'] === '', 'its code is not handed over, and its link is ended');
webLinkTestOptions(LinkServices::options());
$wlBefore = wlLinks();
$wlMade   = wlMake('https://eve.example/two');
ldCheck(wlLinks() === $wlBefore && $wlMade['shortLink']['used'] === false, 'an account that has gone gets no new link');
wlActAs($wlAda);

// ==============================================================================
echo PHP_EOL . 'H. Nothing kept ("store": false)' . PHP_EOL;
LinkServices::calm();
$wlCodes = (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`');
$wlMade  = wlMake('https://nothing-kept.example/', false);
$wlRow   = wlNewest();
ldCheck($wlMade['shortLink']['used'] === true && $wlMade['uuid'] === '' && (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`') === $wlCodes, 'the link is made, the code is not kept (decision 0130)');
ldCheck($wlRow['syncState'] === 'active' && in_array(CUERCODE_WEB_LINK_ADDRESS_KEPT_NOTE, $wlMade['notes'], true), '...and the answer says the address is');

// ==============================================================================
echo PHP_EOL . 'I. The same request again (Idempotency-Key)' . PHP_EOL;
wlSharedRequests(true);
$wlBody    = ['type' => 'url', 'input' => ['url' => 'https://twenty.example/']];
$wlBefore  = wlLinks();
$wlCodes   = (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`');
$wlStarted = [];
for ($wlTurn = 0; $wlTurn < 20; $wlTurn++) {
    $wlStarted[] = wlStart('generate', $wlBody, ['label' => 'twenty']);
}
$wlSeen = [];
foreach ($wlStarted as $wlOne) {
    $wlAnswer = (array) json_decode(wlWait($wlOne), true);
    $wlSeen[] = ($wlAnswer['data']['uuid'] ?? 'none') . ' ' . ($wlAnswer['data']['short_link']['url'] ?? 'none');
}
$wlSeen = array_values(array_unique($wlSeen));
ldCheck(count($wlSeen) === 1 && !str_contains($wlSeen[0], 'none'), 'sent twenty times at once: every answer is the same code with the same short link (' . implode(' | ', $wlSeen) . ')');
ldCheck(wlLinks() === $wlBefore + 1 && (int) ldValue('SELECT COUNT(*) FROM `tblQRCodes`') === $wlCodes + 1 && wlSharedRequests() === ['POST urls'], 'one link, one code');

wlSharedRequests(true);
$wlBody = ['type' => 'url', 'input' => ['url' => 'https://again.example/']];
wlRequest('generate', $wlBody, ['label' => 'cut short', 'die' => true]);
$wlFirst  = wlNewest();
$wlAnswer = wlRequest('generate', $wlBody, ['label' => 'cut short']);
ldCheck(($wlAnswer['data']['short_link']['url'] ?? '') === 'https://QRmy.Link/' . $wlFirst['shortCode'] && (int) wlNewest()['redirectID'] === (int) $wlFirst['redirectID'], 'cut short after the link was made, then sent again: the same link is used, not a second one');
ldCheck(!in_array('POST urls', array_slice(wlSharedRequests(), 1), true) && wlNewest()['syncState'] === 'active' && wlScan($wlAnswer['data']['image']) === 'https://QRmy.Link/' . $wlFirst['shortCode'], '...Go2My.Link is not asked to make another');

wlSharedRequests(true);
$wlBody  = ['type' => 'url', 'input' => ['url' => 'https://unkept.example/'], 'store' => false];
$wlOne   = wlRequest('generate', $wlBody, ['label' => 'unkept']);
$wlTwo   = wlRequest('generate', $wlBody, ['label' => 'unkept']);
ldCheck(isset($wlOne['data']['short_link']['url'], $wlTwo['data']['short_link']['url']) && $wlOne['data']['short_link']['url'] === $wlTwo['data']['short_link']['url'] && ($wlTwo['data']['repeated'] ?? false) === true && wlSharedRequests() === ['POST urls'], 'with "store": false a label counts too: the same link in a new picture');
$wlOther = wlRequest('generate', ['type' => 'url', 'input' => ['url' => 'https://different.example/'], 'store' => false], ['label' => 'unkept']);
ldCheck(($wlOther['success'] ?? true) === false && !str_contains($wlOther['text'], 'unkept.example'), '...and a different request under that label is refused');
$wlOther = wlRequest('generate', ['type' => 'phone', 'input' => ['phone' => '+441234567890'], 'store' => false], ['label' => 'a phone']);
ldCheck(($wlOther['success'] ?? false) === true && (int) ldValue("SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `labelHash` IS NOT NULL AND `redirectID` IS NULL AND `qrID` IS NULL AND `activeLabel` IS NOT NULL") === 0, 'a label for any other unkept code is ignored, as before');

// ==============================================================================
echo PHP_EOL . 'J. The API\'s other answers' . PHP_EOL;
wlSharedRequests(true);
$wlAnswer = wlRequest('generate', ['type' => 'url', 'input' => ['url' => 'https://bit.ly/x']]);
ldCheck($wlAnswer['data']['short_link'] === ['used' => false, 'url' => null, 'destination' => null, 'reason' => 'other_short_link'] && count($wlAnswer['data']['notes']) === 1, 'a direct code says why, for the app and in words');
$wlAnswer = wlRequest('preview', ['type' => 'url', 'input' => ['url' => 'https://fine.example/p']]);
ldCheck($wlAnswer['data']['short_link']['sample'] === true && wlSharedRequests() === [], 'a preview says it is a sample');
$wlBefore = wlLinks();
$wlAnswer = wlRequest('barcode', ['symbology' => 'code128', 'data' => 'https://a.example/']);
ldCheck(($wlAnswer['success'] ?? false) === true && !isset($wlAnswer['data']['short_link']) && wlLinks() === $wlBefore, 'barcodes never have a link ' . (string) ($wlAnswer['message'] ?? $wlAnswer['text']));

// ==============================================================================
echo PHP_EOL . 'K. Bulk requests' . PHP_EOL;
$wlItems = [];
foreach (['https://b.example/1', 'https://b.example/2'] as $wlAddress) {
    $wlItems[] = ['type' => 'url', 'input' => ['url' => $wlAddress]];
}
$wlItems[] = ['type' => 'phone', 'input' => ['phone' => '+441234567890']];
/**
 * 📄 The list inside the ZIP that a bulk request answers with.
 *
 * @param array<int, array<string, mixed>> $wlItems
 * @return string
 */
function wlManifest(array $wlItems): string
{
    $wlFile = $GLOBALS['wlFolder'] . 'bulk.zip';
    $wlText = wlWait(wlStart('bulk', ['items' => $wlItems]));
    file_put_contents($wlFile, $wlText);
    $wlZip = new \ZipArchive();
    if ($wlZip->open($wlFile) !== true) {
        return 'no ZIP: ' . substr($wlText, 0, 400);
    }
    $wlList = (string) $wlZip->getFromName('manifest.txt');
    $wlZip->close();
    return $wlList;
}
wlSharedRequests(true);
$wlBefore = wlLinks();
$wlList   = wlManifest($wlItems);
ldCheck(substr_count($wlList, 'short link: https://QRmy.Link/') === 2 && str_contains($wlList, 'Succeeded: 3') && wlLinks() === $wlBefore + 2, 'up to the number set, each web link gets its short link, and the list names them');
if (substr_count($wlList, 'short link:') !== 2) {
    echo $wlList;
}
ldSetting(CUERCODE_SETTING_WEB_LINK_BULK_MAX, '1');
wlSharedRequests(true);
$wlList = wlManifest($wlItems);
ldCheck(substr_count($wlList, 'more web links than can be made at once') === 2 && str_contains($wlList, 'Succeeded: 3') && wlSharedRequests() === [], 'above it, all are direct and the list says why');
ldSetting(CUERCODE_SETTING_WEB_LINK_BULK_MAX, '20');
ldRun("UPDATE `tblUsers` SET `roleID` = 1 WHERE `userID` = ?", 'i', [$wlAda]);
$wlSheet = wlWait(wlStart('bulk', ['items' => $wlItems, 'customization' => ['format' => 'pdf', 'pdf_layout' => 'avery_5160']]));
ldCheck(str_starts_with($wlSheet, '%PDF') && count(array_keys(wlSharedRequests(), 'POST urls', true)) === 2 && wlNewest()['syncState'] === 'active', 'a label sheet\'s codes get them too ' . substr($wlSheet, 0, 5));

// ==============================================================================
echo PHP_EOL . 'L. Saving a code, and keeping times' . PHP_EOL;
LinkServices::calm();
$wlMade = wlMake('https://saver.example/');
$wlRow  = wlNewest();
ldRun('UPDATE `tblQRRedirects` SET `ownerUserID` = NULL WHERE `redirectID` = ?', 'i', [(int) $wlRow['redirectID']]);
ldRun('UPDATE `tblLinkAddresses` SET `userID` = NULL WHERE `redirectID` = ?', 'i', [(int) $wlRow['redirectID']]);
ldRun('UPDATE `tblQRCodes` SET `madeByUserID` = NULL, `apiKeyID` = NULL WHERE `qrUUID` = ?', 's', [$wlMade['uuid']]);
$wlSaved = saveQrCodeForUser($wlAda, $wlMade['uuid'], ['labelProvided' => false, 'label' => null, 'isPublic' => null, 'keepDays' => null]);
ldCheck($wlSaved['type'] === 'success' && (int) wlNewest()['ownerUserID'] === $wlAda && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `userID` = ?', 'ii', [(int) $wlRow['redirectID'], $wlAda]) === 1, 'a visitor\'s code that is saved brings its link into the account');

$wlMade = wlMake('https://monthly.example/');
$wlRow  = wlNewest();
ldRun("UPDATE `tblQRCodes` SET `keepUntil` = DATE_SUB(NOW(), INTERVAL 1 DAY), `createdAt` = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE `qrUUID` = ?", 's', [$wlMade['uuid']]);
codeRetentionRun();
$wlCode = ldRows('SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$wlMade['uuid']])[0] ?? ['deletedAt' => 'gone'];
$wlNow  = fetchRedirectRowById((int) $wlRow['redirectID']);
ldCheck($wlCode['deletedAt'] !== null && $wlNow['endedAt'] === null && $wlNow['syncState'] === 'active' && $wlNow['destinationURL'] === 'https://monthly.example/', 'the code is deleted after its keeping time; its link goes on (decision 0129)');

// ==============================================================================
echo PHP_EOL . 'M. The Global Admin\'s switch' . PHP_EOL;
ldSetting(CUERCODE_SETTING_WEB_LINKS, '0');
$wlAdmin = ['userID' => $wlAda, 'email' => 'ld-ada@ld.cuercode.invalid', 'roleID' => 1];
$wlSaved = adminSaveSetting(['key' => CUERCODE_SETTING_WEB_LINKS], '1', $wlAdmin);
ldCheck($wlSaved['ok'] === false && str_contains($wlSaved['message'], 'Test connection') && webLinksSwitchOn() === false, 'it cannot be switched on before a passing connection test');
$wlPassing = static function (): array {
    return ['ok' => true, 'reason' => '', 'lines' => ['Connected.']];
};
foreach (['link_safety_webrisk_api_key' => 'AIzaItTestKey' . str_repeat('w', 26), 'turnstile_site_key' => '0x4AAAAAAAItTestSite', 'turnstile_secret_key' => '0x4AAAAAAAItTestSecret'] as $wlSetting => $wlValue) {
    adminSaveSetting(['key' => $wlSetting], $wlValue, $wlAdmin);
}
adminSettingsTestGo2MyLink($wlAdmin, $wlPassing);
ldSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '0');
foreach (['dynamic_qr_enabled', CUERCODE_SETTING_WEB_LINKS] as $wlSwitch) {
    $wlSaved = adminSaveSetting(['key' => $wlSwitch], '1', $wlAdmin);
    ldCheck($wlSaved['ok'] === false && str_contains($wlSaved['message'], '0132'), $wlSwitch . ' cannot be switched on while encryption is off');
}
ldSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '1');
$wlSaved = adminSaveSetting(['key' => CUERCODE_SETTING_WEB_LINKS], '1', $wlAdmin);
clearConfigCache();
ldCheck($wlSaved['ok'] === true && webLinksSwitchOn() === true, 'then it can ' . $wlSaved['message']);
$wlSaved = adminSaveSetting(['key' => 'link_safety_webrisk_api_key'], '', $wlAdmin);
ldCheck($wlSaved['ok'] === false && str_contains($wlSaved['message'], 'Short links'), 'and the Google key cannot be removed while it is on');
$wlTicked = adminLinksAlreadyShortChange($wlAdmin, $wlAda, true, 'its addresses are Go2My.Link links');
ldCheck($wlTicked['ok'] === true && webLinkAccountSendsShortAddresses($wlAda) && (int) ldValue("SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'web_links.account' AND `outcome` = 'success'") === 1, 'the "already short" tick is saved, with its reason in the change log');
ldCheck(adminLinksAlreadyShortChange($wlAdmin, $wlAda, false, '')['ok'] === false && adminLinksAlreadyShortChange(['userID' => $wlEve], $wlAda, false, 'x')['ok'] === false, '...only with a reason, and only by a Global Admin');

/**
 * 🧹 Remove a folder of this script.
 *
 * @param string $wlPath
 * @return void
 */
function wlRemove(string $wlPath): void
{
    foreach ((array) glob($wlPath . '{,.}[!.,!..]*', GLOB_BRACE | GLOB_MARK) as $wlInside) {
        if (str_ends_with((string) $wlInside, DIRECTORY_SEPARATOR)) {
            wlRemove((string) $wlInside);
        } else {
            unlink((string) $wlInside);
        }
    }
    rmdir($wlPath);
}
wlRemove($wlFolder);
ldFinish($wlName);
