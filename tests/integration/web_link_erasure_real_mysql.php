<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Ending short links: deleting a code, erasing an account (#27, #225)
 * ==============================================================================
 *
 * Path: tests/integration/web_link_erasure_real_mysql.php
 *
 * What happens to the short link of a web-link code when its code is deleted
 * ("also stop the printed code working?"), when its account is erased with each
 * choice (decision 0050), and in "Download my data". After an erasure no address
 * of the account is left here, and Go2My.Link has confirmed it erased the link
 * with its scan history. Go2My.Link and Google are pretend ones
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

$wzGiven = [];
if (isset($argv[1])) {
    // 👶 A process this script started (wzDelete()).
    $wzGiven = (array) json_decode((string) base64_decode($argv[1], true), true);
}
if ($wzGiven === []) {
    $wzFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_web_link_erasure_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
    mkdir($wzFolder, 0700);
    $wzSite = ['name' => ldName('wz'), 'folder' => $wzFolder, 'key' => bin2hex(random_bytes(16)), 'keys' => ['first' => bin2hex(random_bytes(32))]];
    ldCreate($wzSite['name']);
} else {
    $wzSite   = $wzGiven['site'];
    $wzFolder = (string) $wzSite['folder'];
}
$wzName = (string) $wzSite['name'];
define('CUERCODE_UPLOADS_DIR', $wzFolder);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
ldStartSite($wzName, (string) $wzSite['key'], (array) $wzSite['keys']);
foreach (['fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_generate.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_web_links.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_member.php', 'fn_response.php', 'fn_api_account.php', 'fn_api_qrcodes.php', 'fn_api_retry.php', 'fn_email.php', 'fn_code_retention.php', 'fn_record_keeping.php'] as $wzFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $wzFile;
}
if ($wzGiven !== []) {
    // 👶 The API ends the process with its answer.
    $_GET = (array) $wzGiven['query'];
    $wzUser = (int) $wzGiven['user'];
    $wzHash = hash('sha256', 'web-link-erasure-' . $wzUser);
    ldRun("INSERT IGNORE INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`) VALUES (?, 'cuercode_wz', ?, '[]')", 'si', [$wzHash, $wzUser]);
    $wzKeyId = (int) ldValue('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE `apiKeyHash` = ?', 's', [$wzHash]);
    handleDeleteQRCode((string) $wzGiven['uuid'], ['authenticated' => true, 'method' => 'api_key', 'apiKeyId' => $wzKeyId, 'apiKeyUserId' => $wzUser, 'permissions' => ['qrcodes:write']]);
    exit(0);
}

/**
 * 🙋 Who is asking: this account, or a visitor at this internet address.
 *
 * @param int|null $wzUser
 * @param string   $wzIp
 * @return void
 */
function wzActAs(?int $wzUser, string $wzIp = '203.0.113.7'): void
{
    $_SERVER['REMOTE_ADDR'] = $wzIp;
    if ($wzUser === null) {
        requestActorApiAuth(null, true);
        return;
    }
    requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyUserId' => $wzUser]);
}

/**
 * 🖼️ Make one code, as the website's form does.
 *
 * @param string $wzAddress
 * @param bool   $wzStore
 * @return array<string, mixed>
 */
function wzMake(string $wzAddress, bool $wzStore = true): array
{
    return generateQRCode('url', ['url' => $wzAddress], ['format' => 'png', 'size' => 300], $wzStore, null, null, true);
}

/**
 * 🔗 The newest link's row, as stored.
 *
 * @return array<string, mixed>
 */
function wzNewest(): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` ORDER BY `redirectID` DESC LIMIT 1')[0] ?? [];
}

/**
 * 🔗 One link's row, as stored.
 *
 * @param array<string, mixed> $wzRow
 * @return array<string, mixed>
 */
function wzAgain(array $wzRow): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $wzRow['redirectID']])[0] ?? [];
}

/**
 * 🌐 Where Go2My.Link sends people who scan this link ('' = it has no such link).
 *
 * @param array<string, mixed> $wzRow
 * @return string
 */
function wzLeadsTo(array $wzRow): string
{
    return (string) (LinkServices::$links[strtolower((string) $wzRow['shortCode'])]['destination'] ?? '');
}

/**
 * 🗑️ DELETE /qrcodes/{uuid}, as the API does it.
 *
 * @param int                   $wzUser
 * @param string                $wzUuid
 * @param array<string, string> $wzQuery
 * @return array<string, mixed>
 */
function wzDelete(int $wzUser, string $wzUuid, array $wzQuery): array
{
    $wzAsked = base64_encode((string) json_encode(['site' => $GLOBALS['wzSite'], 'user' => $wzUser, 'uuid' => $wzUuid, 'query' => $wzQuery]));
    $wzSaid  = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($wzAsked));

    return array_merge(['success' => null, 'message' => $wzSaid, 'data' => null, 'error_code' => null], (array) json_decode($wzSaid, true));
}

/**
 * 🕐 The every-minute job, as often as it needs.
 *
 * @return array<string, int> Added up
 */
function wzJob(): array
{
    $wzSum = ['ended' => 0, 'applied' => 0, 'erased' => 0, 'waiting' => 0];
    for ($wzTurn = 0; $wzTurn < 4; $wzTurn++) {
        dynamicQrApplyErasureSwitchOffs(array_merge($GLOBALS['wzOptions'], ['commandLine' => true]));
        foreach (webLinkTidy($GLOBALS['wzOptions']) as $wzWhat => $wzNumber) {
            $wzSum[$wzWhat] += $wzNumber;
        }
    }
    return $wzSum;
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;
$wzOptions = LinkServices::options();
webLinkTestOptions($wzOptions);
ldCheck(ldUpgrade() === 'ok', 'every upgrade is applied');
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'go2mylink_calls_per_minute' => '1000', 'email_enabled' => '1', 'abuse_mailbox' => 'abuse@cuercode.invalid', 'link_check_allowance_member_per_day' => '100', CUERCODE_SETTING_CONTENT_ENCRYPT => '1', CUERCODE_SETTING_WEB_LINKS => '1'] as $wzSetting => $wzValue) {
    ldSetting($wzSetting, $wzValue);
}
$wzAda = ldUser('ada', 1);
$wzBob = ldUser('bob');
$wzCat = ldUser('cat');
$wzDan = ldUser('dan');

// ==============================================================================
echo PHP_EOL . 'A. Deleting a code: "also stop the printed code working?"' . PHP_EOL;
wzActAs($wzAda);
$wzMade = wzMake('https://kept.example/');
$wzKept = wzNewest();
ldCheck(webLinkCodesWithWorkingLink([$wzMade['uuid']], $wzAda) === [$wzMade['uuid'] => true] && webLinkCodesWithWorkingLink([$wzMade['uuid']], $wzBob) === [], 'the question is asked for a code with a working link, to its owner');
$wzSaid = wzDelete($wzAda, $wzMade['uuid'], ['stop_link' => 'yes']);
ldCheck($wzSaid['success'] === false && $wzSaid['error_code'] === 'INVALID_REQUEST' && fetchQrCodeRowByUuid($wzMade['uuid']) !== null, 'anything but true or false is refused and nothing is deleted');
$wzSaid = wzDelete($wzAda, $wzMade['uuid'], []);
ldCheck($wzSaid['success'] === true && $wzSaid['data'] === ['short_link_stopped' => false] && str_contains($wzSaid['message'], 'keep working') && fetchQrCodeRowByUuid($wzMade['uuid']) === null, 'not asked for: the code is deleted');
wzJob();
ldCheck(wzAgain($wzKept)['endedAt'] === null && wzLeadsTo($wzKept) === 'https://kept.example/', '...and printed copies go on working');

$wzMade  = wzMake('https://stopped.example/');
$wzStop  = wzNewest();
$wzOther = wzMake('https://other.example/');
$wzSaved = saveQrCodeForUser($wzAda, $wzMade['uuid'], ['labelProvided' => false, 'label' => null, 'isPublic' => null, 'keepDays' => null]);
$wzSaid  = wzDelete($wzAda, $wzMade['uuid'], ['stop_link' => 'true']);
$wzNow   = wzAgain($wzStop);
ldCheck($wzSaved['type'] === 'success' && $wzSaid['data'] === ['short_link_stopped' => true] && $wzNow['endedReason'] === 'code_deleted' && $wzNow['endedAt'] !== null && $wzNow['destinationURL'] === '', 'asked for, on a saved code: the link is ended and its address emptied');
wzJob();
ldCheck(str_starts_with(wzLeadsTo($wzStop), 'https://cuercode.net/unavailable/') && LinkServices::$erased === [], 'Go2My.Link shows the "not in use" page');
ldCheck(wzAgain($wzKept)['endedAt'] === null && webLinkCodesWithWorkingLink([$wzOther['uuid']], $wzAda) !== [], 'no other link is touched');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '0');
$wzPlain = wzMake('https://plain.example/');
ldSetting(CUERCODE_SETTING_WEB_LINKS, '1');
$wzSaid  = wzDelete($wzAda, $wzPlain['uuid'], ['stop_link' => 'true']);
ldCheck($wzSaid['success'] === true && $wzSaid['data'] === [] && $wzSaid['message'] === 'QR code deleted successfully.', 'a code without a link: the answer is as it always was');

// ==============================================================================
echo PHP_EOL . 'B. Download my data' . PHP_EOL;
$wzExport = collectAccountExportData($wzAda)['web_link_codes'];
$wzBuffer = accountExportBuffered($wzAda);
$wzStream = (array) json_decode((string) stream_get_contents($wzBuffer), true);
ldCheck(count($wzExport) === 3 && $wzStream['web_link_codes'] === $wzExport, 'every link is listed, the same in both ways of making the file');
ldCheck($wzExport[0]['url'] === 'https://QRmy.Link/' . $wzKept['shortCode'] && $wzExport[0]['destination'] === 'https://kept.example/' && $wzExport[0]['works'] === true, 'also one whose code was deleted: its short address and where it leads');
ldCheck($wzExport[1]['works'] === false && $wzExport[1]['destination'] === null && $wzExport[1]['ended_reason'] === 'code_deleted' && $wzExport[1]['ended_at'] !== null, 'an ended one, with when and why');
ldCheck(collectAccountExportData($wzBob)['web_link_codes'] === [], 'and only the account\'s own');

// ==============================================================================
echo PHP_EOL . 'C. Erasing an account: switched off now' . PHP_EOL;
wzActAs($wzBob);
wzMake('https://bob-one.example/');
$wzOne  = wzNewest();
$wzMade = wzMake('https://bob-two.example/', false);
$wzTwo  = wzNewest();
$wzMade = wzMake('https://bob-ended.example/');
$wzGone = wzNewest();
wzDelete($wzBob, $wzMade['uuid'], ['stop_link' => 'true']);
wzJob();
wzMake('https://bob-harm.example/');
$wzHarm = wzNewest();
dynamicQrSuspend((int) $wzHarm['redirectID'], ['type' => 'admin', 'admin' => ['userID' => $wzAda, 'email' => 'ld-ada@ld.cuercode.invalid', 'roleID' => 1]], 'Phishing.', $wzOptions);
wzMake('https://bob-reported.example/');
$wzReported = wzNewest();
$wzReport   = abuseReportSubmit(['code' => (string) $wzReported['shortCode'], 'category' => 'phishing', 'details' => '', 'email' => ''], ['ip' => '198.51.100.9', 'counted' => true]);
ldCheck($wzReport['stored'] === true && webLinkCountWorking($wzBob) === 4, 'four links are asked about, one of them reported');
$wzErased = eraseUserAccount($wzBob, 'Ld-pass-bob', true, 'switch_off', $wzOptions);
ldCheck($wzErased['success'] === true && $wzErased['data']['web_link_codes']['count'] === 4 && $wzErased['data']['web_link_codes']['choice'] === 'switch_off' && $wzErased['data']['web_link_codes']['switch_off_at'] !== null && $wzErased['data']['dynamic_codes']['count'] === 0, 'the account is erased, and the answer counts them');
$wzNow = [wzAgain($wzOne), wzAgain($wzTwo), wzAgain($wzGone)];
ldCheck([$wzNow[0]['endedReason'], $wzNow[1]['endedReason'], $wzNow[2]['endedReason']] === ['account_erased', 'account_erased', 'code_deleted'] && $wzNow[0]['endedAt'] !== null, 'the links are ended at once; one that had ended keeps its own reason and date');
ldCheck(ldWhere('bob-one.example') === [] && ldWhere('bob-two.example') === [] && ldWhere('bob-ended.example') === [], 'none of their addresses is readable anywhere here');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `userID` = ? AND `addressText` IS NOT NULL AND `redirectID` NOT IN (?, ?)', 'iii', [$wzBob, (int) $wzHarm['redirectID'], (int) $wzReported['redirectID']]) === 0, '...nor kept encrypted, but for the suspended and the reported one');
$wzAdmin = ['userID' => $wzAda, 'email' => 'ld-ada@ld.cuercode.invalid', 'roleID' => 1];
ldCheck(wzAgain($wzReported)['endedAt'] !== null && linkAddressIsReference((string) wzAgain($wzReported)['destinationURL']), 'erasing an account does not remove the evidence of an open report');
abuseReportSetStatus($wzAdmin, (int) $wzReport['reportID'], 'dismissed');
ldCheck(wzAgain($wzReported)['destinationURL'] === '' && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `addressText` IS NOT NULL', 'i', [(int) $wzReported['redirectID']]) === 0, '...which goes when that report is dealt with');
LinkServices::$modes = ['eraseBlocked'];
wzJob();
ldCheck(str_starts_with(wzLeadsTo($wzOne), 'https://cuercode.net/unavailable/') && wzAgain($wzOne)['remoteErasedAt'] === null, 'Go2My.Link refuses to erase: the links are off, and not called erased');
LinkServices::calm();
ldRun('UPDATE `tblQRRedirects` SET `remoteEraseTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), `endAppliedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE `remoteEraseTriedAt` IS NOT NULL');
wzJob();
ldCheck(wzLeadsTo($wzOne) === '' && wzLeadsTo($wzTwo) === '' && wzLeadsTo($wzGone) === '' && wzAgain($wzOne)['remoteErasedAt'] !== null && wzAgain($wzGone)['remoteErasedAt'] !== null, 'then it confirms: the links and their scans are erased there, also the one that had ended before');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `createdAt` IS NOT NULL AND `endedAt` IS NOT NULL', 'i', [$wzBob]) === 5, 'the records stay, flagged, with their dates');
ldCheck(wzLeadsTo($wzKept) === 'https://kept.example/', 'nobody else\'s link is touched');
$wzNow = wzAgain($wzHarm);
ldCheck($wzNow['suspendedAt'] !== null && $wzNow['endedAt'] !== null && linkAddressIsReference((string) $wzNow['destinationURL']), 'a suspended link keeps its address as the record of the abuse');
$wzLifted = dynamicQrRestore((int) $wzHarm['redirectID'], ['userID' => $wzAda, 'email' => 'ld-ada@ld.cuercode.invalid', 'roleID' => 1], 'Settled.', $wzOptions);
ldCheck($wzLifted['ok'] === true && wzAgain($wzHarm)['destinationURL'] === '' && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `addressText` IS NOT NULL', 'i', [(int) $wzHarm['redirectID']]) === 0, '...until our team lifts it; the code stays off ' . $wzLifted['message']);

// ==============================================================================
echo PHP_EOL . 'D. Erasing an account: kept for 30 days, or for ever' . PHP_EOL;
wzActAs($wzCat);
wzMake('https://cat.example/');
$wzCatLink = wzNewest();
wzActAs($wzDan);
wzMake('https://dan.example/');
$wzDanLink = wzNewest();
$wzErased  = eraseUserAccount($wzCat, 'Ld-pass-cat', true, 'keep_30_days', $wzOptions);
$wzForever = eraseUserAccount($wzDan, 'Ld-pass-dan', true, 'keep_forever', $wzOptions);
wzJob();
ldCheck($wzErased['success'] === true && $wzForever['data']['web_link_codes']['switch_off_at'] === null && wzLeadsTo($wzCatLink) === 'https://cat.example/' && wzLeadsTo($wzDanLink) === 'https://dan.example/' && wzAgain($wzCatLink)['endedAt'] === null, 'both go on working');
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblQRCodes` WHERE `webLinkID` IN (?, ?) AND (`deletedAt` IS NULL OR `qrPayload` <> '')", 'ii', [(int) $wzCatLink['redirectID'], (int) $wzDanLink['redirectID']]) === 0, 'their codes are emptied all the same');
ldRun('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `redirectID` = ?', 'i', [(int) $wzCatLink['redirectID']]);
wzJob();
$wzNow = wzAgain($wzCatLink);
ldCheck($wzNow['endedReason'] === 'account_erased' && $wzNow['remoteErasedAt'] !== null && $wzNow['erasureSwitchedOffAt'] !== null && wzLeadsTo($wzCatLink) === '' && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `addressText` IS NOT NULL', 'i', [(int) $wzCatLink['redirectID']]) === 0, 'after the 30 days it is switched off, emptied, and erased on Go2My.Link');
ldCheck(wzAgain($wzDanLink)['endedAt'] === null && wzLeadsTo($wzDanLink) === 'https://dan.example/', '"for ever" goes on');

// ==============================================================================
echo PHP_EOL . 'E. No link for an account that is not active; one that was never confirmed' . PHP_EOL;
$wzLinks = (int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects`');
ldCheck(webLinkReserve('https://late.example/', $wzDan) === null && (int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects`') === $wzLinks, 'a request still running while its account is erased records no link');
ldRun("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `roleID`, `displayName`, `createdAt`) VALUES ('never@ld.cuercode.invalid', 'x', 'pending', 3, 'Never', DATE_SUB(NOW(), INTERVAL 400 DAY))");
$wzNever = (int) ldValue("SELECT `userID` FROM `tblUsers` WHERE `email` = 'never@ld.cuercode.invalid'");
ldCheck(webLinkReserve('https://never.example/', $wzNever) === null, 'nor does one of an account that was never confirmed');
// 🧷 The safety net: should such an account have a link after all.
wzActAs($wzAda);
wzMake('https://never.example/');
$wzNeverLink = wzNewest();
ldRun('UPDATE `tblQRRedirects` SET `ownerUserID` = ? WHERE `redirectID` = ?', 'ii', [$wzNever, (int) $wzNeverLink['redirectID']]);
ldCheck(recordUnconfirmedExpire($wzNever, 30) === true && wzAgain($wzNeverLink)['endedReason'] === 'account_erased' && wzAgain($wzNeverLink)['destinationURL'] === '', 'when such an account is emptied, a link it had would go too');

/**
 * 🧹 Remove this script's folder.
 *
 * @param string $wzPath
 * @return void
 */
function wzRemove(string $wzPath): void
{
    foreach ((array) glob($wzPath . '{,.}[!.,!..]*', GLOB_BRACE | GLOB_MARK) as $wzInside) {
        if (str_ends_with((string) $wzInside, DIRECTORY_SEPARATOR)) {
            wzRemove((string) $wzInside);
        } else {
            unlink((string) $wzInside);
        }
    }
    rmdir($wzPath);
}
wzRemove($wzFolder);
ldFinish($wzName);
