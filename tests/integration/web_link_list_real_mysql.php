<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The list of short links on the account page (#27, decision 0134)
 * ==============================================================================
 *
 * Path: tests/integration/web_link_list_real_mysql.php
 *
 * A member sees every short link of theirs, also when its code was deleted or
 * its keeping time was up, and can stop any of them: only their own, only on the
 * copy of the site that made it, only after ticking the box, and also while
 * short links are switched off, Go2My.Link is down, the link is suspended or its
 * address cannot be opened. The page itself is asked over real HTTP, signed in,
 * without JavaScript. Go2My.Link and Google are pretend ones
 * (tests/lib/link_services_in_process.php).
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
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

$waFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_web_link_list_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($waFolder, 0700);
mkdir($waFolder . 'qrcodes', 0700);
$waName = ldName('wa');
$waKey  = bin2hex(random_bytes(16));
$waKeys = ['first' => bin2hex(random_bytes(32))];
putenv('CUERCODE_DEV_SITE_COPY=live');
ldCreate($waName);
define('CUERCODE_UPLOADS_DIR', $waFolder);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
ldStartSite($waName, $waKey, $waKeys);
foreach (['fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_generate.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_web_links.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_member.php', 'fn_response.php', 'fn_api_qrcodes.php', 'fn_api_retry.php', 'fn_email.php', 'fn_code_retention.php'] as $waFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $waFile;
}

/**
 * 🖼️ Make one web-link code for an account; its uuid and its link's row.
 *
 * @param int    $waUser
 * @param string $waAddress
 * @param bool   $waStore
 * @return array{uuid: string, link: array<string, mixed>}
 */
function waMake(int $waUser, string $waAddress, bool $waStore = true): array
{
    requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyUserId' => $waUser]);
    $waMade = generateQRCode('url', ['url' => $waAddress], ['format' => 'png', 'size' => 300], $waStore, null, null, true);

    return ['uuid' => (string) $waMade['uuid'], 'link' => ldRows('SELECT * FROM `tblQRRedirects` ORDER BY `redirectID` DESC LIMIT 1')[0]];
}

/**
 * 🔗 One link's row now, as stored.
 *
 * @param array<string, mixed> $waLink
 * @return array<string, mixed>
 */
function waNow(array $waLink): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $waLink['redirectID']])[0];
}

/**
 * 📋 What the list says about one link (null: it is not listed).
 *
 * @param int                  $waUser
 * @param array<string, mixed> $waLink
 * @return array<string, mixed>|null
 */
function waListed(int $waUser, array $waLink): ?array
{
    linkAddressRemembered(null, true);
    foreach (webLinkMemberList($waUser, 1)['rows'] as $waRow) {
        if ((int) $waRow['redirectID'] === (int) $waLink['redirectID']) {
            return webLinkMemberFacts($waRow, 'abuse@cuercode.invalid');
        }
    }
    return null;
}

/**
 * 🌐 One request to the site; cookies are kept in the jar.
 *
 * @param string                     $waPath
 * @param array<string, string>|null $waPost Null: GET
 * @param array<string, string>      $waJar
 * @param array<int, string>         $waHeaders
 * @return array{status: int, body: string}
 */
function waAsk(string $waPath, ?array $waPost, array &$waJar, array $waHeaders = []): array
{
    $waHttp = ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($waPost !== null) {
        $waHttp['method']  = 'POST';
        $waHttp['content'] = http_build_query($waPost);
        if ($waHeaders !== []) {
            $waHttp['content'] = (string) json_encode($waPost);
        }
        if ($waHeaders === []) {
            $waHeaders[] = 'Content-Type: application/x-www-form-urlencoded';
        }
    }
    $waPairs = [];
    foreach ($waJar as $waCookie => $waValue) {
        $waPairs[] = $waCookie . '=' . $waValue;
    }
    $waHeaders[]      = 'Cookie: ' . implode('; ', $waPairs);
    $waHttp['header'] = implode("\r\n", $waHeaders);
    $waBody   = (string) file_get_contents('http://' . $GLOBALS['waAddress'] . $waPath, false, stream_context_create(['http' => $waHttp]));
    $waStatus = 0;
    foreach ($http_response_header as $waLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $waLine, $waMatch) === 1) {
            $waStatus = (int) $waMatch[1];
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $waLine, $waMatch) === 1) {
            $waJar[$waMatch[1]] = $waMatch[2];
        }
    }
    return ['status' => $waStatus, 'body' => $waBody];
}

/**
 * 🔤 The page's token for forms.
 *
 * @param string $waBody
 * @return string
 */
function waToken(string $waBody): string
{
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $waBody, $waMatch) === 1) {
        return $waMatch[1];
    }
    return '';
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;
$waOptions = LinkServices::options();
webLinkTestOptions($waOptions);
ldCheck(webLinkMemberList(1, 1) === ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1], 'before the upgrade the list is empty, not an error');
ldCheck(ldUpgrade() === 'ok', 'every upgrade is applied');
linkAddressReady(true);
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'go2mylink_calls_per_minute' => '1000', 'email_enabled' => '1', 'abuse_mailbox' => 'abuse@cuercode.invalid', 'link_check_allowance_member_per_day' => '100', CUERCODE_SETTING_CONTENT_ENCRYPT => '1', CUERCODE_SETTING_WEB_LINKS => '1'] as $waSetting => $waValue) {
    ldSetting($waSetting, $waValue);
}
$waAda = ldUser('ada');
$waBob = ldUser('bob');

// ==============================================================================
echo PHP_EOL . 'A. What is listed' . PHP_EOL;
$waSaved   = waMake($waAda, 'https://saved.example/menu');
saveQrCodeForUser($waAda, $waSaved['uuid'], ['labelProvided' => true, 'label' => 'Window <poster>', 'isPublic' => null, 'keepDays' => null]);
$waPlain   = waMake($waAda, 'https://plain.example/');
$waDeleted = waMake($waAda, 'https://deleted.example/');
codeRetentionDeleteUnsaved((int) ldValue('SELECT `qrID` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$waDeleted['uuid']]), $waAda);
$waNotKept = waMake($waAda, 'https://notkept.example/', false);
$waBobs    = waMake($waBob, 'https://bobs.example/');
LinkServices::$modes = ['down'];
$waFailed  = waMake($waAda, 'https://failed.example/');
LinkServices::calm();

$waList = webLinkMemberList($waAda, 1);
ldCheck($waList['total'] === 4 && array_map('intval', array_column($waList['rows'], 'redirectID')) === array_map(static fn (array $waOne): int => (int) $waOne['link']['redirectID'], [$waNotKept, $waDeleted, $waPlain, $waSaved]), 'every link of theirs, newest first; not somebody else\'s, and not one that never came into use');
ldCheck(waListed($waAda, $waSaved['link'])['address'] === 'https://saved.example/menu' && waListed($waAda, $waSaved['link'])['code'] === 'Its code is your saved code "Window <poster>".', 'a saved code: where it leads and its name');
ldCheck(waListed($waAda, $waPlain['link'])['code'] === 'Its code is in your list of codes you have not saved.', 'an unsaved code');
ldCheck(waListed($waAda, $waDeleted['link'])['mayStop'] === true && str_contains(waListed($waAda, $waDeleted['link'])['code'], 'not in your lists any more') && waListed($waAda, $waDeleted['link'])['address'] === 'https://deleted.example/', 'a deleted code: still listed and can be stopped');
ldCheck(waListed($waAda, $waNotKept['link'])['mayStop'] === true, 'so is one made with "store": false');
ldRun('UPDATE `tblQRCodes` SET `userID` = ?, `qrLabel` = ? WHERE `qrUUID` = ?', 'iss', [$waBob, 'Bob\'s secret name', $waPlain['uuid']]);
ldCheck(!str_contains(waListed($waAda, $waPlain['link'])['code'], 'secret'), 'the name somebody else gave a code is never shown');

// ==============================================================================
echo PHP_EOL . 'B. Stopping one' . PHP_EOL;
$waUuid = (string) $waDeleted['link']['redirectUUID'];
ldCheck(webLinkStopForOwner($waBob, $waUuid, true)['text'] === 'That short link could not be found.' && webLinkStopForOwner($waAda, 'x', true)['text'] === 'That short link could not be found.' && waNow($waDeleted['link'])['endedAt'] === null, 'somebody else\'s and an unknown one get the same answer, and nothing happens');
$waSaid = webLinkStopForOwner($waAda, $waUuid, false);
ldCheck($waSaid['success'] === false && str_contains($waSaid['text'], 'tick the box') && waNow($waDeleted['link'])['endedAt'] === null, 'without the tick nothing is stopped');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '0');
LinkServices::$modes = ['down'];
$waSaid = webLinkStopForOwner($waAda, $waUuid, true);
$waRow  = waNow($waDeleted['link']);
ldCheck($waSaid['success'] === true && $waRow['endedReason'] === 'owner_stopped' && $waRow['endedAt'] !== null && $waRow['deactivatedAt'] !== null && $waRow['destinationURL'] === '', 'stopped while short links are switched off and Go2My.Link is down: flagged with when and why, its address emptied');
webLinkTidy($waOptions);
$waFacts = waListed($waAda, $waDeleted['link']);
ldCheck($waFacts['state'] === 'stopping' && str_contains($waFacts['explanation'], 'not confirmed') && $waFacts['mayStop'] === false, 'until Go2My.Link confirms it, the list says so');
LinkServices::calm();
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = NULL WHERE `redirectID` = ?', 'i', [(int) $waDeleted['link']['redirectID']]);
webLinkTidy($waOptions);
ldCheck(waListed($waAda, $waDeleted['link'])['state'] === 'stopped' && str_starts_with(LinkServices::$links[strtolower((string) $waDeleted['link']['shortCode'])]['destination'], 'https://cuercode.net/unavailable/'), '...and then that it is stopped: scans lead to the "not in use" page');
ldCheck(str_contains(webLinkStopForOwner($waAda, $waUuid, true)['text'], 'already been stopped'), 'stopping it twice says so');
$waOrder = array_map('intval', array_column(webLinkMemberList($waAda, 1)['rows'], 'redirectID'));
ldCheck(end($waOrder) === (int) $waDeleted['link']['redirectID'], 'stopped links come last');
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = 'web_link_stopped' AND `entityID` = ?", 'i', [(int) $waDeleted['link']['redirectID']]) === 1, 'and it is in the activity log');

// ==============================================================================
echo PHP_EOL . 'C. Suspended, unreadable, and made on another copy of the site' . PHP_EOL;
$waID = (int) $waNotKept['link']['redirectID'];
dynamicQrSuspend($waID, ['type' => 'system', 'label' => 'test'], 'integration test', $waOptions);
$waFacts = waListed($waAda, $waNotKept['link']);
ldCheck($waFacts['state'] === 'suspended' && $waFacts['address'] === '' && $waFacts['mayStop'] === true, 'a suspended link says so, without its address, and can still be stopped');
$waSaid = webLinkStopForOwner($waAda, (string) $waNotKept['link']['redirectUUID'], true);
$waRow  = waNow($waNotKept['link']);
ldCheck($waSaid['success'] === true && $waRow['suspendedAt'] !== null && $waRow['endedAt'] !== null && linkAddressIsReference($waRow['destinationURL']), 'stopping it does not lift the suspension, and the evidence is kept');

ldRun("UPDATE `tblLinkAddresses` SET `addressText` = CONCAT(LEFT(`addressText`, CHAR_LENGTH(`addressText`) - 8), 'AAAAAAAA') WHERE `redirectID` = ?", 'i', [(int) $waPlain['link']['redirectID']]);
$waFacts = waListed($waAda, $waPlain['link']);
ldCheck($waFacts['address'] === 'Cannot be shown at the moment.' && $waFacts['mayStop'] === true && waListed($waAda, $waSaved['link']) !== null, 'an address that cannot be opened is shown as such; the rest of the list is there');
ldRun("UPDATE `tblQRRedirects` SET `siteCopy` = 'alpha' WHERE `redirectID` = ?", 'i', [(int) $waPlain['link']['redirectID']]);
$waFacts = waListed($waAda, $waPlain['link']);
$waSaid  = webLinkStopForOwner($waAda, (string) $waPlain['link']['redirectUUID'], true);
ldCheck($waFacts['mayStop'] === false && str_contains($waFacts['elsewhere'], 'test site') && $waSaid['success'] === false && str_contains($waSaid['text'], 'only be stopped there') && waNow($waPlain['link'])['endedAt'] === null, 'one made on a test site is listed, but can only be stopped there');
ldRun("UPDATE `tblQRRedirects` SET `siteCopy` = 'live' WHERE `redirectID` = ?", 'i', [(int) $waPlain['link']['redirectID']]);
ldCheck(webLinkStopForOwner($waAda, (string) $waPlain['link']['redirectUUID'], true)['success'] === true && waNow($waPlain['link'])['endedAt'] !== null, 'the unreadable one can be stopped');

// ==============================================================================
echo PHP_EOL . 'D. The account page, over HTTP and without JavaScript' . PHP_EOL;
$waSocket  = stream_socket_server('tcp://127.0.0.1:0');
$waAddress = (string) stream_socket_get_name($waSocket, false);
fclose($waSocket);
$waLog    = $waFolder . 'server.log';
$waServer = itWebServerStart(['-S', $waAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $waLog, array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $waName,
    'CUERCODE_IT_ENCRYPTION_KEY' => $waKey,
    'CUERCODE_IT_CONTENT_KEYS'   => (string) json_encode($waKeys),
    'CUERCODE_IT_UPLOADS_DIR'    => rtrim($waFolder, DIRECTORY_SEPARATOR),
    'CUERCODE_DEV_SITE_COPY'     => 'live',
]));
$waUntil = microtime(true) + 20;
while (!itWebServerAnswers($waAddress) && microtime(true) < $waUntil) {
    usleep(50000);
}
$waJar  = [];
$waPage = waAsk('/login/', null, $waJar);
waAsk('/api/v1/auth/login', ['email' => 'ld-ada@ld.cuercode.invalid', 'password' => 'Ld-pass-ada'], $waJar, ['Content-Type: application/json', 'X-CSRF-Token: ' . waToken($waPage['body'])]);
$waPage = waAsk('/account/', null, $waJar);
$waUrl  = 'https://QRmy.Link/' . $waSaved['link']['shortCode'];
ldCheck($waPage['status'] === 200 && str_contains($waPage['body'], 'id="short-links-section"') && str_contains($waPage['body'], $waUrl) && str_contains($waPage['body'], 'https://saved.example/menu'), 'the page lists them');
$waNoJar = [];
$waStyle = waAsk('/assets/css/cuercode.css', null, $waNoJar);
ldCheck($waStyle['status'] === 200 && str_contains($waStyle['body'], '.cuercode-wrap-anywhere code') && str_contains($waPage['body'], '<div class="cuercode-wrap-anywhere">'), 'the test server hands out the page\'s styles, and long session names may break anywhere (#235), so the page never scrolls sideways');
ldCheck(str_contains($waPage['body'], 'Window &lt;poster&gt;') && !str_contains($waPage['body'], '<poster>'), '...with names shown as text');
ldCheck(str_contains($waPage['body'], 'id="short-links-off"'), '...also while no new ones are made, and says that');
ldCheck(!str_contains($waPage['body'], (string) $waBobs['link']['shortCode']), '...and nobody else\'s');
$waForm = ['stop_short_link_submit' => '1', 'uuid' => (string) $waSaved['link']['redirectUUID'], 'sure' => '1'];
$waPage = waAsk('/account/?links_page=1', $waForm + ['csrf_token' => 'wrong'], $waJar);
ldCheck(str_contains($waPage['body'], 'Your session has expired') && waNow($waSaved['link'])['endedAt'] === null, 'a form without the right token does nothing');
$waPage = waAsk('/account/?links_page=1', $waForm + ['csrf_token' => waToken($waPage['body'])], $waJar);
ldCheck(preg_match('/role="status" id="short-link-message">.*?has been stopped for good/s', $waPage['body']) === 1 && waNow($waSaved['link'])['endedReason'] === 'owner_stopped', 'the form stops the link and the page says so');
ldCheck(!str_contains($waPage['body'], 'name="stop_short_link_submit"'), '...and nothing is left to stop');

// 📄 Pages, and a member without links while the switch is off.
ldSetting(CUERCODE_SETTING_WEB_LINKS, '1');
for ($waNumber = 0; $waNumber < 18; $waNumber++) {
    $waLast = waMake($waAda, 'https://many.example/' . $waNumber);
}
$waList = webLinkMemberList($waAda, 99);
ldCheck([$waList['total'], $waList['page'], $waList['pages'], count($waList['rows'])] === [22, 2, 2, 2], 'twenty at a time; past the end is the last page');
$waPage = waAsk('/account/?links_page=2', null, $waJar);
ldCheck(str_contains($waPage['body'], 'Page 2 of 2') && !str_contains($waPage['body'], (string) $waLast['link']['shortCode']), 'the second page');
ldCheck(waAsk('/account/?links_page[]=x', null, $waJar)['status'] === 200, 'a nonsense page number is page 1');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '0');
ldRun('UPDATE `tblQRRedirects` SET `ownerUserID` = ? WHERE `ownerUserID` = ?', 'ii', [$waBob, $waAda]);
ldCheck(!str_contains(waAsk('/account/', null, $waJar)['body'], 'short-links-section'), 'switched off and none of their own: no such section');
$waWritten = (string) file_get_contents($waLog);
ldCheck(preg_match('/PHP (?:Warning|Notice|Fatal|Deprecated)/', $waWritten) !== 1, 'the pages gave no PHP warning');
itWebServerStop($waServer);

/**
 * 🧹 Remove this script's folder.
 *
 * @param string $waPath
 * @return void
 */
function waRemove(string $waPath): void
{
    foreach ((array) glob($waPath . '{,.}[!.,!..]*', GLOB_BRACE | GLOB_MARK) as $waInside) {
        if (str_ends_with((string) $waInside, DIRECTORY_SEPARATOR)) {
            waRemove((string) $waInside);
        } else {
            unlink((string) $waInside);
        }
    }
    rmdir($waPath);
}
waRemove($waFolder);
ldFinish($waName);
