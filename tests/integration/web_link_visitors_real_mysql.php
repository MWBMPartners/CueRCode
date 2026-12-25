<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Short links for visitors, and looking after them (#27, #225)
 * ==============================================================================
 *
 * Path: tests/integration/web_link_visitors_real_mysql.php
 *
 * A code made without an account: the number a day, the stop code, reports,
 * the suspension and its emails, lifting it, the daily safety re-check, the
 * comparison with Go2My.Link and the daily email. Also an account's own number
 * of links a day. Go2My.Link and Google are pretend ones
 * (tests/lib/link_services_in_process.php). Making codes with an account is
 * tested by web_links_real_mysql.php.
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

$wvFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_web_link_visitors_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($wvFolder, 0700);
$wvName = ldName('wv');
ldCreate($wvName);
define('CUERCODE_UPLOADS_DIR', $wvFolder);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
ldStartSite($wvName, bin2hex(random_bytes(16)), ['first' => bin2hex(random_bytes(32))]);
foreach (['fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_generate.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_web_links.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_monitor.php', 'fn_abuse_reports.php', 'fn_admin_limits.php', 'fn_email.php', 'fn_api_qrcodes.php', 'fn_code_retention.php'] as $wvFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $wvFile;
}

/**
 * 🙋 Who is asking: this account, or a visitor at this internet address.
 *
 * @param int|null $wvUser
 * @param string   $wvIp
 * @return void
 */
function wvActAs(?int $wvUser, string $wvIp = '203.0.113.7'): void
{
    $_SERVER['REMOTE_ADDR'] = $wvIp;
    if ($wvUser === null) {
        requestActorApiAuth(null, true);
        return;
    }
    requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyUserId' => $wvUser]);
}

/**
 * 🖼️ Make one code, as the website's form does.
 *
 * @param string $wvAddress
 * @param bool   $wvStore
 * @return array<string, mixed>
 */
function wvMake(string $wvAddress, bool $wvStore = true): array
{
    return generateQRCode('url', ['url' => $wvAddress], ['format' => 'png', 'size' => 300], $wvStore, null, null, true);
}

/**
 * 🔗 The newest link's row, as stored.
 *
 * @return array<string, mixed>
 */
function wvNewest(): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` ORDER BY `redirectID` DESC LIMIT 1')[0] ?? [];
}

/**
 * 🔗 One link's row, as stored.
 *
 * @param array<string, mixed> $wvRow
 * @return array<string, mixed>
 */
function wvAgain(array $wvRow): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $wvRow['redirectID']])[0] ?? [];
}

/**
 * ✉️ The emails queued since the last call: "to: subject + text".
 *
 * @return array<int, string>
 */
function wvEmails(): array
{
    static $wvSeen = 0;
    $wvMails = [];
    foreach (ldRows('SELECT * FROM `tblEmailQueue` WHERE `emailID` > ? ORDER BY `emailID`', 'i', [$wvSeen]) as $wvMail) {
        // 📮 #225: no waiting report or suspension email holds a web address of a code.
        if (preg_match('/trick\[?\.\]?example/', (string) $wvMail['paramsJSON']) === 1) {
            ldCheck(false, 'a waiting email holds an address: ' . $wvMail['subject']);
        }
        $wvMail['paramsJSON'] .= html_entity_decode(strip_tags(renderEmailTemplate((string) $wvMail['templateKey'], json_decode((string) $wvMail['paramsJSON'], true))[1]));
        $wvSeen    = (int) $wvMail['emailID'];
        $wvMails[] = implode(' ', array_map('strval', $wvMail));
    }
    return $wvMails;
}

/**
 * 📣 A report about this code, from somebody on another network each time.
 *
 * @param string $wvCode
 * @return array<string, mixed>
 */
function wvReport(string $wvCode): array
{
    static $wvPerson = 0;
    $wvPerson++;
    return abuseReportSubmit(['code' => $wvCode, 'category' => 'phishing', 'details' => 'It asks for my bank login.', 'email' => ''], ['ip' => '198.51.' . $wvPerson . '.9', 'counted' => true]);
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;
$wvOptions = LinkServices::options();
webLinkTestOptions($wvOptions);

// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0066' . PHP_EOL;
ldCheck(ldUpgrade('0066_') === 'ok', 'every upgrade before 0066 is applied');
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'go2mylink_calls_per_minute' => '1000', 'email_enabled' => '1', 'abuse_mailbox' => 'abuse@cuercode.invalid', CUERCODE_SETTING_CONTENT_ENCRYPT => '1', CUERCODE_SETTING_WEB_LINKS => '1'] as $wvSetting => $wvValue) {
    ldSetting($wvSetting, $wvValue);
}
wvActAs(null);
$wvMade = wvMake('https://early.example/');
ldCheck($wvMade['success'] === true && $wvMade['shortLink']['reason'] === 'service_unavailable' && LinkServices::$asked === [], 'a code holds its address itself');
ldCheck(ldUpgrade() === 'ok', 'upgrade 0066 is applied');
recordColumnReady('', '', true);

// ==============================================================================
echo PHP_EOL . 'B. A visitor\'s number of links a day' . PHP_EOL;
$wvStops = [];
for ($wvTurn = 1; $wvTurn <= 10; $wvTurn++) {
    $wvMade    = wvMake('https://visitor.example/' . $wvTurn, $wvTurn !== 2);
    $wvStops[] = (string) ($wvMade['shortLink']['stop_code'] ?? '');
    if (($wvMade['shortLink']['used'] ?? false) !== true) {
        ldCheck(false, 'link ' . $wvTurn . ' of the day: ' . json_encode($wvMade['shortLink']) . $wvMade['error']);
    }
}
$wvRow = wvNewest();
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects`') === 10 && $wvRow['ownerUserID'] === null && $wvRow['syncState'] === 'active', 'ten codes, ten links, of no account');
ldCheck(count(array_unique($wvStops)) === 10 && count(preg_grep('/^([2-9A-Z]{4}-){4}[2-9A-Z]{4}$/', $wvStops)) === 10, 'each has a stop code of its own, also one that is not kept (' . $wvStops[0] . ')');
$wvMade = wvMake('https://visitor.example/11');
ldCheck($wvMade['success'] === true && $wvMade['shortLink']['reason'] === 'allowance_used' && !isset($wvMade['shortLink']['stop_code']) && (int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects`') === 10, 'the eleventh holds its address itself, and says why');
ldCheck(!in_array('https://visitor.example/11', LinkServices::$asked, true), '...and Google is not asked about it');
wvActAs(null, '203.0.113.8');
ldCheck(wvMake('https://neighbour.example/')['shortLink']['used'] === true, 'another visitor still gets links');
wvActAs(null, '2001:db8:1:1::5');
wvMake('https://six.example/1');
wvActAs(null, '2001:db8:1:1:ffff::9');
wvMake('https://six.example/2');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkCheckVisitorUsage`') === 3 && (int) ldValue('SELECT `checks` FROM `tblLinkCheckVisitorUsage` ORDER BY `createdAt` DESC, `usageID` DESC LIMIT 1') === 2, 'one home\'s IPv6 addresses count together');
$wvPlain = array_merge(ldWhere('203.0.113.7'), ldWhere('2001:db8:1:1'));
ldCheck(preg_grep('/tblLinkCheckVisitorUsage|tblQRRedirects/', $wvPlain) === [], 'the internet address itself is not kept with the count or the link');
LinkServices::$googleDown = true;
wvActAs(null, '203.0.113.9');
wvMake('https://later.example/');
ldCheck((int) ldValue('SELECT MIN(`checks`) FROM `tblLinkCheckVisitorUsage`') === 0, 'a check that got no answer is given back');
LinkServices::calm();
webLinkTidy($wvOptions);
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkCheckVisitorUsage` WHERE `visitorHash` IS NULL') === 0, 'today\'s fingerprints are still needed');
ldRun('UPDATE `tblLinkCheckVisitorUsage` SET `usageDate` = DATE_SUB(`usageDate`, INTERVAL 2 DAY)');
webLinkTidy($wvOptions);
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkCheckVisitorUsage` WHERE `visitorHash` IS NULL AND `emptiedAt` IS NOT NULL AND `createdAt` IS NOT NULL') === 4, 'after two days they are emptied; the rows stay');

// ==============================================================================
echo PHP_EOL . 'C. The stop code' . PHP_EOL;
$wvFirst = ldRows('SELECT * FROM `tblQRRedirects` ORDER BY `redirectID` LIMIT 1')[0];
$wvBare  = str_replace('-', '', $wvStops[0]);
ldCheck(ldWhere($wvStops[0]) === [] && ldWhere($wvBare) === [] && strlen((string) $wvFirst['stopCodeHash']) === 64, 'only a fingerprint of it is stored');
ldCheck(webLinkStopByCode('7KQM-2XWT-9BHD-RCFV-4NPS') === 'unknown' && webLinkStopByCode('') === 'unknown' && webLinkStopByCode('x') === 'unknown', 'a wrong one does nothing');
ldCheck(webLinkStopByCode(' ' . strtolower(str_replace('-', ' ', $wvStops[0])) . ' ') === 'stopped', 'however it is typed, it ends its link');
$wvNow = wvAgain($wvFirst);
ldCheck($wvNow['endedReason'] === 'stop_code' && $wvNow['endedAt'] !== null && $wvNow['destinationURL'] === '' && $wvNow['stopCodeHash'] === null && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `addressText` IS NOT NULL', 'i', [(int) $wvFirst['redirectID']]) === 0, 'the record is flagged with when and why, and our copy of the address is emptied');
ldCheck(webLinkStopByCode($wvStops[0]) === 'unknown', 'it works once');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects` WHERE `endedAt` IS NOT NULL') === 1, 'no other link is touched');
webLinkTidy($wvOptions);
ldCheck(str_starts_with(LinkServices::$links[strtolower((string) $wvFirst['shortCode'])]['destination'], 'https://cuercode.net/unavailable/'), 'the every-minute job then points it at our "not in use" page');
$wvAda = ldUser('ada', 1);
wvActAs($wvAda);
$wvMade = wvMake('https://account.example/');
ldCheck($wvMade['shortLink']['used'] === true && !isset($wvMade['shortLink']['stop_code']) && wvNewest()['stopCodeHash'] === null, 'a code made with an account has no stop code');

// ==============================================================================
echo PHP_EOL . 'D. Reports and the suspension of a visitor\'s code' . PHP_EOL;
wvActAs(null, '203.0.113.20');
$wvBad     = wvMake('https://trick.example/login');
$wvRow     = wvNewest();
$wvBadStop = (string) $wvBad['shortLink']['stop_code'];
wvEmails();
ldCheck(abuseReportPageAvailable(true), 'the report page is there');
$wvFirstReport = wvReport((string) $wvRow['shortCode']);
$wvMails       = wvEmails();
ldCheck($wvFirstReport['known'] === true && $wvFirstReport['suspended'] === false && count($wvMails) === 1 && str_contains($wvMails[0], 'abuse@cuercode.invalid') && str_contains($wvMails[0], 'web-link code') && str_contains($wvMails[0], 'no account'), 'a report reaches our team, and says there is no account');
wvReport((string) $wvRow['shortCode']);
$wvLast  = wvReport((string) $wvRow['shortCode']);
$wvMails = wvEmails();
$wvText  = implode(PHP_EOL, $wvMails);
$wvNow   = wvAgain($wvRow);
ldCheck($wvLast['suspended'] === true && $wvNow['suspendedAt'] !== null, 'three people\'s reports suspend it');
ldCheck(preg_match('/account \d/', $wvText) === 0 && str_contains($wvText, 'nobody to email') && count(preg_grep('/abuse@cuercode\.invalid/', $wvMails)) === count($wvMails), 'no message names an account it does not have, and nobody else is emailed');
dynamicQrApplyPendingSuspensions(array_merge($wvOptions, ['commandLine' => true]));
ldCheck(str_starts_with(LinkServices::$links[strtolower((string) $wvRow['shortCode'])]['destination'], 'https://cuercode.net/unavailable/') && wvAgain($wvRow)['suspensionAppliedAt'] !== null, 'Go2My.Link shows the neutral page');
wvActAs(null, '203.0.113.21');
$wvMade = wvMake('https://trick.example/login');
ldCheck($wvMade['shortLink']['reason'] === 'address_suspended' && wvMake('https://trick.example/other')['shortLink']['used'] === true, 'a visitor gets no new link to that same address; the rest of the website is not blocked');
$wvReasons = [];
foreach (['https://trick.example/login#a', 'http://TRICK.example/login', 'https://www.trick.example:443/login?'] as $wvAddressAgain) {
    $wvReasons[] = wvMake($wvAddressAgain)['shortLink']['reason'];
}
wvActAs($wvAda);
$wvReasons[] = wvMake('https://trick.example/login#b')['shortLink']['reason'];
$wvReasons[] = wvMake('https://trick.example/login')['shortLink']['reason'];
ldCheck($wvReasons === array_fill(0, 5, 'address_suspended'), 'nor with "#a" or another spelling, nor from an account ' . json_encode($wvReasons));
wvActAs(null, '203.0.113.21');
$wvHash = (string) wvAgain($wvRow)['suspendedAddressHash'];
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = NULL WHERE `redirectID` = ?', 'i', [(int) $wvRow['redirectID']]);
ldCheck(strlen($wvHash) === 73 && wvMake('https://trick.example/login')['shortLink']['reason'] === 'address_suspended' && wvAgain($wvRow)['suspendedAddressHash'] === $wvHash, 'a code suspended before upgrade 0067 is recognised too, and gets its fingerprint');
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = CONCAT(\'00000000:\', REPEAT(\'0\', 64)) WHERE `redirectID` = ?', 'i', [(int) $wvRow['redirectID']]);
ldCheck(wvMake('https://trick.example/login')['shortLink']['reason'] === 'address_suspended', '...also one noted under an older key');
$wvListed = abuseSuspendedList(10)[0];
ldCheck($wvListed['ownerUserID'] === null && linkRowOwnerWords($wvListed) === 'no account' && linkRowWord($wvListed) === 'web-link code' && $wvListed['destinationURL'] === 'https://trick.example/login', 'the admin screen can show it');
$wvOpen = abuseReportList(true, 10);
ldCheck(count($wvOpen) === 3 && linkRowWord($wvOpen[0]) === 'web-link code', '...and its reports');

$wvAdmin  = ['userID' => $wvAda, 'email' => 'ld-ada@ld.cuercode.invalid', 'roleID' => 1];
LinkServices::$googleDown = true;
$wvLifted = dynamicQrRestore((int) $wvRow['redirectID'], $wvAdmin, 'Looked at it: harmless.', $wvOptions);
ldCheck($wvLifted['ok'] === false && wvAgain($wvRow)['suspendedAt'] !== null, 'it is not lifted while its address cannot be checked');
LinkServices::calm();
wvEmails();
$wvLifted = dynamicQrRestore((int) $wvRow['redirectID'], $wvAdmin, 'Looked at it: harmless.', $wvOptions);
$wvText   = implode(PHP_EOL, wvEmails());
ldCheck($wvLifted['ok'] === true && wvAgain($wvRow)['suspendedAt'] === null && wvAgain($wvRow)['suspendedAddressHash'] === null && LinkServices::$links[strtolower((string) $wvRow['shortCode'])]['destination'] === 'https://trick.example/login', 'an admin lifts it: it works again ' . $wvLifted['message']);
ldCheck(str_contains($wvText, 'no account') && preg_match('/account \d/', $wvText) === 0, '...and that email names no account either');

// 🛑 Ended by its maker while it is suspended: the address stays for our team.
dynamicQrSuspend((int) $wvRow['redirectID'], ['type' => 'admin', 'admin' => $wvAdmin], 'A second look.', $wvOptions);
ldCheck(webLinkStopByCode($wvBadStop) === 'stopped' && linkAddressIsReference((string) wvAgain($wvRow)['destinationURL']), 'a suspended code can be stopped too; our team keeps the address it needs');
$wvLifted = dynamicQrRestore((int) $wvRow['redirectID'], $wvAdmin, 'Nothing wrong.', $wvOptions);
$wvNow    = wvAgain($wvRow);
ldCheck($wvLifted['ok'] === true && $wvNow['destinationURL'] === '' && (int) $wvNow['isActive'] === 0 && str_starts_with(LinkServices::$links[strtolower((string) $wvRow['shortCode'])]['destination'], 'https://cuercode.net/unavailable/'), 'lifting the suspension does not bring an ended code back, and empties the address');
ldCheck(dynamicQrSuspend((int) $wvRow['redirectID'], ['type' => 'admin', 'admin' => $wvAdmin], 'Again.', $wvOptions)['outcome'] === 'already', 'an ended code without an address is not suspended again');

// 📣 Stopped by its maker while a report about it is open.
$wvAdminActor = ['type' => 'admin', 'admin' => $wvAdmin];
$wvHasAddress = static function (array $wvWhich): bool {
    return linkAddressIsReference((string) wvAgain($wvWhich)['destinationURL']) && (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `purpose` = \'link\' AND `addressText` IS NOT NULL', 'i', [(int) $wvWhich['redirectID']]) === 1;
};
$wvReportedLink = static function (string $wvAddress): array {
    $wvMade = wvMake($wvAddress);
    $wvRow  = wvNewest();
    $wvSent = [wvReport((string) $wvRow['shortCode'])['reportID'], wvReport((string) $wvRow['shortCode'])['reportID']];
    return ['row' => $wvRow, 'stop' => (string) $wvMade['shortLink']['stop_code'], 'reports' => $wvSent];
};
wvActAs(null, '203.0.113.30');
$wvOne = $wvReportedLink('https://escape.example/one');
LinkServices::$modes = ['down'];
ldCheck(webLinkStopByCode($wvOne['stop']) === 'stopped' && $wvHasAddress($wvOne['row']), 'stopping a reported code keeps its encrypted address for our team');
webLinkTidy($wvOptions);
ldCheck($wvHasAddress($wvOne['row']) && wvAgain($wvOne['row'])['endAppliedAt'] === null && wvAgain($wvOne['row'])['endTriedAt'] !== null, '...also after the every-minute job, which cannot reach Go2My.Link');
// ⏱️ Hours of failing never make it wait longer than ten minutes.
ldRun('UPDATE `tblQRRedirects` SET `endedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 14 HOUR), `endTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE `redirectID` = ?', 'i', [(int) $wvOne['row']['redirectID']]);
LinkServices::calm();
webLinkTidy($wvOptions);
ldCheck(wvAgain($wvOne['row'])['endAppliedAt'] === null, 'five minutes after a failed try it is not asked again');
$wvSuspended = dynamicQrSuspend((int) $wvOne['row']['redirectID'], $wvAdminActor, 'Phishing.', $wvOptions);
ldCheck($wvSuspended['outcome'] === 'suspended' && $wvSuspended['applied'] === 'applied' && str_starts_with(LinkServices::$links[strtolower((string) $wvOne['row']['shortCode'])]['destination'], 'https://cuercode.net/unavailable/'), 'suspending it before Go2My.Link confirmed the end is sent at once');
ldCheck($wvHasAddress($wvOne['row']) && wvMake('https://escape.example/one#x')['shortLink']['reason'] === 'address_suspended', '...keeps the address, and that gets no new link');
$wvLifted = dynamicQrRestore((int) $wvOne['row']['redirectID'], $wvAdmin, 'Nothing wrong.', $wvOptions);
ldCheck($wvLifted['ok'] === true && wvAgain($wvOne['row'])['destinationURL'] === '' && !$wvHasAddress($wvOne['row']), 'lifting it empties the address');

$wvTwo = $wvReportedLink('https://escape.example/two');
webLinkStopByCode($wvTwo['stop']);
webLinkTidy($wvOptions);
abuseReportSetStatus($wvAdmin, $wvTwo['reports'][0], 'reviewing');
abuseReportSetStatus($wvAdmin, $wvTwo['reports'][1], 'dismissed');
ldCheck($wvHasAddress($wvTwo['row']) && wvAgain($wvTwo['row'])['endAppliedAt'] !== null, 'the address stays while one report is being looked at');
abuseReportSetStatus($wvAdmin, $wvTwo['reports'][0], 'dismissed');
ldCheck(wvAgain($wvTwo['row'])['destinationURL'] === '' && !$wvHasAddress($wvTwo['row']), '...and is emptied when the last one is dealt with');

$wvThree = $wvReportedLink('https://escape.example/three');
webLinkStopByCode($wvThree['stop']);
webLinkTidy($wvOptions);
LinkServices::$requests = [];
$wvSuspended = dynamicQrSuspend((int) $wvThree['row']['redirectID'], $wvAdminActor, 'Phishing.', $wvOptions);
$wvNow       = wvAgain($wvThree['row']);
ldCheck($wvSuspended['outcome'] === 'suspended' && $wvNow['suspensionAppliedAt'] !== null && LinkServices::$requests === [] && $wvHasAddress($wvThree['row']), 'an ended code that already leads nowhere can be suspended too; Go2My.Link need not be asked');
ldCheck(wvMake('https://escape.example/three')['shortLink']['reason'] === 'address_suspended', '...so its address gets no new link');
wvReport((string) $wvThree['row']['shortCode']);
$wvSeen = (int) ldValue('SELECT MAX(`reportID`) FROM `tblAbuseReports`') - 1;
dynamicQrRestore((int) $wvThree['row']['redirectID'], $wvAdmin, 'Wrong one.', array_merge($wvOptions, ['seenReportID' => $wvSeen]));
ldCheck(wvAgain($wvThree['row'])['suspendedAt'] === null && $wvHasAddress($wvThree['row']), 'a report sent after the admin looked keeps the address when the suspension is lifted');
ldRun("UPDATE `tblAbuseReports` SET `status` = 'dismissed'");
webLinkTidy($wvOptions);
ldCheck(!$wvHasAddress($wvThree['row']), 'one that was missed is emptied by the every-minute job');

// 🥇 The order and the time of the every-minute job.
wvActAs($wvAda);
$wvQueue = [];
for ($wvTurn = 1; $wvTurn <= 14; $wvTurn++) {
    wvMake('https://queue.example/' . $wvTurn);
    $wvQueue[] = wvNewest();
}
foreach ($wvQueue as $wvPlace => $wvRow) {
    $wvWhy = 'unused';
    if ($wvPlace === 12) {
        $wvWhy = 'account_erased';
    } elseif ($wvPlace === 13) {
        $wvWhy = 'owner_stopped';
    }
    webLinkEnd((int) $wvRow['redirectID'], $wvWhy);
}
$wvApplied = static function () use ($wvQueue): array {
    $wvPlaces = [];
    foreach ($wvQueue as $wvPlace => $wvRow) {
        if (wvAgain($wvRow)['endAppliedAt'] !== null) {
            $wvPlaces[] = $wvPlace;
        }
    }
    return $wvPlaces;
};
$wvDid = webLinkTidy(array_merge($wvOptions, ['tidySeconds' => 0]));
ldCheck($wvApplied() === [13] && $wvDid['waiting'] === 13, 'a link a person stopped goes first; when the time is up the rest wait');
webLinkTidy(array_merge($wvOptions, ['tidySeconds' => 0]));
ldCheck($wvApplied() === [12, 13], '...then one of an erased account');
$wvPaced = $wvOptions;
$wvPaced['go2mylink']['pace'] = true;
$wvPaced['go2mylink']['paceSettings'] = ['perMinute' => 3, 'priorityReserve' => 1, 'memberReserve' => 1];
ldRun('DELETE FROM `tblGo2MyLinkCalls`');
webLinkTidy($wvPaced);
ldCheck(count($wvApplied()) === 3 && (int) ldValue('SELECT COUNT(*) FROM `tblQRRedirects` WHERE `endTriedAt` IS NOT NULL AND `endAppliedAt` IS NULL') === 0, 'it keeps to the calls a minute, and one that was not asked about has not been tried');
webLinkTidy($wvOptions);
ldCheck(count($wvApplied()) === 14, 'more than ten can be settled in one run');

// ==============================================================================
echo PHP_EOL . 'E. The daily safety re-check' . PHP_EOL;
LinkServices::calm();
ldRun("UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR), `createdAt` = DATE_SUB(NOW(), INTERVAL 40 DAY)");
$wvTurnRow = static function (int $wvNumber): array {
    return ldRows("SELECT * FROM `tblQRRedirects` WHERE `endedAt` IS NULL AND `suspendedAt` IS NULL ORDER BY `redirectID` LIMIT 1 OFFSET " . $wvNumber)[0];
};
$wvOld      = $wvTurnRow(0);
$wvReported = $wvTurnRow(1);
$wvYoung    = $wvTurnRow(2);
$wvBusy     = $wvTurnRow(3);
ldRun('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 100 HOUR) WHERE `redirectID` = ?', 'i', [(int) $wvOld['redirectID']]);
ldRun('UPDATE `tblQRRedirects` SET `createdAt` = NOW() WHERE `redirectID` = ?', 'i', [(int) $wvYoung['redirectID']]);
ldRun('UPDATE `tblQRRedirects` SET `scanTotal` = 5000 WHERE `redirectID` = ?', 'i', [(int) $wvBusy['redirectID']]);
wvReport((string) $wvReported['shortCode']);
$wvAsk = static function () use ($wvOptions): array {
    LinkServices::$asked = [];
    dynamicQrRecheckSafety(array_merge($wvOptions, ['commandLine' => true, 'batch' => 1]));
    return LinkServices::$asked;
};
$wvAddress = static function (array $wvWhich): array {
    return [(string) fetchRedirectRowById((int) $wvWhich['redirectID'])['destinationURL']];
};
$wvOrder = [$wvAsk(), $wvAsk(), $wvAsk(), $wvAsk()];
ldCheck($wvOrder === [$wvAddress($wvReported), $wvAddress($wvYoung), $wvAddress($wvBusy), $wvAddress($wvOld)], 'reported codes come first, then new and busy ones, then the one that has waited longest ' . json_encode($wvOrder));
$wvHarm = $wvTurnRow(4);
LinkServices::$harmful = $wvAddress($wvHarm);
wvEmails();
$wvDone = dynamicQrRecheckAllDue(array_merge($wvOptions, ['commandLine' => true]));
$wvNow  = wvAgain($wvHarm);
$wvText = implode(PHP_EOL, wvEmails());
ldCheck($wvDone['suspended'] === 1 && $wvNow['suspendedAt'] !== null && $wvNow['suspensionAppliedAt'] !== null && $wvDone['left'] === 0, 'one that has become harmful is suspended at once');
ldCheck($wvHarm['ownerUserID'] === null && str_contains($wvText, 'no account') && preg_match('/account \d/', $wvText) === 0, '...and the email is right for a code without an account');

// ==============================================================================
echo PHP_EOL . 'F. The comparison and the daily email' . PHP_EOL;
LinkServices::calm();
$wvStray = $wvTurnRow(0);
LinkServices::$links[strtolower((string) $wvStray['shortCode'])]['destination'] = 'https://elsewhere.example/';
LinkServices::$links[strtolower((string) $wvBusy['shortCode'])]['clicks'] = 321;
$wvCompared = dynamicQrCompareWithGo2MyLink(array_merge($wvOptions, ['commandLine' => true, 'cap' => 50]));
ldCheck($wvCompared['compared'] > 5 && count($wvCompared['differences']) === 1 && (int) wvAgain($wvBusy)['scanTotal'] === 321 && $wvCompared['notCompared'] === 0, 'web-link codes are compared too, and their scans noted ' . $wvCompared['compared'] . ' ' . $wvCompared['skipped']);
$wvReport = dynamicQrMonitorReport(['recheck' => $wvDone, 'compare' => $wvCompared, 'copy' => '', 'siteCopy' => 'live']);
$wvText   = (string) json_encode($wvReport['sections'], JSON_UNESCAPED_SLASHES);
ldCheck($wvReport['ok'] === true && str_contains($wvText, 'by visitors without an account') && str_contains($wvText, 'https://QRmy.Link/' . $wvStray['shortCode'] . ' (no account)') && preg_match('/account 0\b/', $wvText) === 0, 'the daily email counts them, and never says "account 0"');
if (str_contains($wvText, 'https://QRmy.Link/' . $wvStray['shortCode'] . ' (no account)') === false) {
    echo $wvText . PHP_EOL;
}

// ==============================================================================
echo PHP_EOL . 'G. An account\'s own number of links a day' . PHP_EOL;
$wvApp = ldUser('app');
ldSetting('link_check_allowance_member_per_day', '2');
$wvUsed = static function () use ($wvApp): string {
    static $wvNumber = 0;
    $wvNumber++;
    wvActAs($wvApp);
    $wvLink = wvMake('https://app.example/' . $wvNumber)['shortLink'];
    return ($wvLink['used'] === true) ? 'link' : (string) $wvLink['reason'];
};
ldCheck([$wvUsed(), $wvUsed(), $wvUsed()] === ['link', 'link', 'allowance_used'], 'the usual number, from Settings');
$wvKnown = adminLimitsKnownKeys();
ldCheck(in_array('link_checks_per_day', $wvKnown, true) && adminLimitsFindPerson($wvApp, 'link_checks_per_day')['applies'] === 2, 'the limits screen has it, with the number that applies now');
$wvSaved = adminSetUserLimitOverride($wvAdmin, $wvApp, 'link_checks_per_day', 4, 'It is an app.');
featuresCacheStore('clearAll');
ldCheck($wvSaved['ok'] === true && [$wvUsed(), $wvUsed(), $wvUsed()] === ['link', 'link', 'allowance_used'], 'a Global Admin gives the app a higher one ' . $wvSaved['message']);
adminSetUserLimitOverride($wvAdmin, $wvApp, 'link_checks_per_day', -1, 'No limit for it.');
featuresCacheStore('clearAll');
ldCheck($wvUsed() === 'link' && adminLimitsFindPerson($wvApp, 'link_checks_per_day')['applies'] === -1, '...or none at all');

/**
 * 🧹 Remove this script's folder.
 *
 * @param string $wvPath
 * @return void
 */
function wvRemove(string $wvPath): void
{
    foreach ((array) glob($wvPath . '{,.}[!.,!..]*', GLOB_BRACE | GLOB_MARK) as $wvInside) {
        if (str_ends_with((string) $wvInside, DIRECTORY_SEPARATOR)) {
            wvRemove((string) $wvInside);
        } else {
            unlink((string) $wvInside);
        }
    }
    rmdir($wvPath);
}
wvRemove($wvFolder);
ldFinish($wvName);
