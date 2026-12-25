<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: the addresses links lead to are encrypted
 * ==============================================================================
 *
 * Path: tests/integration/link_address_real_mysql.php
 *
 * Web-link short links, stage 1 (decision 0132), against a real MySQL or
 * MariaDB server:
 *   A before upgrade 0065 a dynamic code works as it always did;
 *   B after it, with encryption off, nothing changes either;
 *   C with encryption on, the every-minute job moves every older address
 *     (current, previous, waiting check, review flag, harmful address, log
 *     line) into the encrypted table;
 *   D making, changing, checking, suspending and lifting a code leave its
 *     address readable nowhere, and all still work;
 *   E an address that cannot be opened stops lifting, never suspending;
 *   F a new key: everything is moved to it, and the old one is not needed;
 *   G automatic links use no editable place and are in no member's list;
 *   H erasing the account leaves no address behind.
 * Nothing is sent to Google or Go2My.Link (tests/lib/link_services_in_process.php).
 *
 * Run (see tests/README.md):
 *     CUERCODE_DEV_SITE_COPY=live CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_address CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/link_address_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_database.php';

$laName = ldName('address');
$laKeys = ['second' => bin2hex(random_bytes(32)), 'first' => bin2hex(random_bytes(32))];
$laStep = 'first';
if (isset($argv[1], $argv[2]) && $argv[1] === '--second') {
    // 👶 The same database after the key change: "second" is the newest key,
    //    and the old one is there only when asked for.
    $laStep = (string) $argv[2];
}
if ($laStep === 'first') {
    $laSecret = bin2hex(random_bytes(16));
    ldCreate($laName);
    ldStartSite($laName, $laSecret, ['first' => $laKeys['first']]);
} else {
    $laGiven = json_decode((string) stream_get_contents(STDIN), true);
    $laSecret = (string) $laGiven['secret'];
    ldStartSite($laName, $laSecret, $laGiven['keys']);
}
// 📂 A fresh copy of the repository has no picture folder yet (it is not in
//    git), and the key change rightly refuses to run without one.
if (!is_dir(CUERCODE_UPLOADS_DIR . 'qrcodes')) {
    mkdir(CUERCODE_UPLOADS_DIR . 'qrcodes', 0755, true);
}
require_once CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';

/**
 * 🔁 Run the every-minute encryption job until it has nothing left.
 *
 * @return array<string, mixed>
 */
function laReseal(): array
{
    $laResult = [];
    for ($laTurn = 0; $laTurn < 10; $laTurn++) {
        $laResult = contentResealRun('live');
        if ($laResult['ok'] !== true || $laResult['skipped'] !== '' || ($laResult['left'] === 0 && $laResult['addresses'] === 0)) {
            break;
        }
    }
    return $laResult;
}

/**
 * 🔢 How many stored addresses a key opens.
 *
 * @param string $laKey
 * @return int
 */
function laUnder(string $laKey): int
{
    return (int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `contentKeyID` = ?', 's', [$laKey]);
}

// ==============================================================================
// 👶 F's second half: a process with other keys
// ==============================================================================
if ($laStep !== 'first') {
    $laAnswer = ['run' => laReseal(), 'first' => laUnder('first'), 'second' => laUnder('second'), 'inUse' => contentStoreKeyNamesInUse(), 'address' => ''];
    $laRow    = fetchRedirectRowById((int) $laGiven['link']);
    if ($laRow !== null) {
        $laAnswer['address'] = $laRow['destinationURL'];
    }
    echo json_encode($laAnswer);
    exit(0);
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;

// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0065' . PHP_EOL;
ldCheck(ldUpgrade('0065_') === 'ok', 'every upgrade before 0065 is applied');
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'dynamic_qr_enabled' => '1', 'email_enabled' => '1', 'go2mylink_calls_per_minute' => '1000', 'link_check_allowance_member_per_day' => '1000'] as $laKeyName => $laValue) {
    ldSetting($laKeyName, $laValue);
}
ldCheck(linkAddressReady() === false, 'the site can tell that it is not');
$laAmy = ldUser('amy');
$laOut = createDynamicRedirectForOwner($laAmy, 'https://amy-old.example/one', LinkServices::options());
ldCheck($laOut['ok'] === true && $laOut['row']['linkKind'] === 'editable', 'a dynamic code is made as before');
$laOldId = (int) $laOut['row']['redirectID'];
$laOut   = dynamicQrChangeForOwner($laAmy, (string) $laOut['row']['redirectUUID'], ['destination_url' => 'https://amy-old.example/two'], LinkServices::options());
ldCheck($laOut['ok'] === true && ldRows('SELECT `destinationURL`, `previousDestinationURL` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laOldId])[0] === ['destinationURL' => 'https://amy-old.example/two', 'previousDestinationURL' => 'https://amy-old.example/one'], 'and changed, with both addresses in their own columns');
linkCheckEnqueue($laOldId, 'https://amy-old.example/two', 'recheck', null, true, $laAmy);
ldRun("INSERT INTO `tblLinkReviewFlags` (`userID`, `redirectID`, `destinationURL`, `threatTypes`, `raisedAt`) VALUES (?, ?, 'https://amy-old.example/flagged', 'MALWARE', UTC_TIMESTAMP())", 'ii', [$laAmy, $laOldId]);
LinkServices::$harmful = ['https://amy-old.example/harmful'];
$laOut = createDynamicRedirectForOwner($laAmy, 'https://amy-old.example/harmful', LinkServices::options());
ldCheck($laOut['ok'] === false && (int) ldValue("SELECT COUNT(*) FROM `tblLinkSafetyHits` WHERE `destinationURL` = 'https://amy-old.example/harmful'") === 1, 'a harmful address is refused and recorded');

// ==============================================================================
echo PHP_EOL . 'B. After it, with encryption off' . PHP_EOL;
ldCheck(ldUpgrade() === 'ok' && linkAddressReady(), 'upgrade 0065 is applied');
$laOut = createDynamicRedirectForOwner($laAmy, 'https://amy-old.example/plain', LinkServices::options());
ldCheck($laOut['ok'] === true && ldValue('SELECT `destinationURL` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $laOut['row']['redirectID']]) === 'https://amy-old.example/plain', 'an address is still kept in its column');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses`') === 0 && (int) ldValue("SELECT COUNT(*) FROM `tblQRRedirects` WHERE `linkKind` <> 'editable'") === 0, 'the new table is empty, and every link is editable');
ldCheck(contentResealRun('live')['addresses'] === 0, 'the job moves nothing while encryption is off');

// ==============================================================================
echo PHP_EOL . 'C. Encryption on: older addresses are moved' . PHP_EOL;
$laSwitched = contentStoreSwitchOnProblem('live', true);
ldCheck($laSwitched === '', 'encryption can be switched on ' . $laSwitched);
ldSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '1');
$laFound = ldWhere('amy-old.example');
ldCheck(in_array('tblQRRedirects.destinationURL', $laFound, true) && in_array('tblActivityLog.additionalData', $laFound, true), 'before the job runs, they can be read (' . implode(', ', $laFound) . ')');
$laRun = laReseal();
ldCheck($laRun['ok'] === true && $laRun['left'] === 0 && $laRun['stuck'] === 0, 'the job finishes ' . json_encode($laRun));
$laFound = array_values(array_diff(ldWhere('amy-old.example'), ['tblEmailQueue.paramsJSON']));
ldCheck($laFound === [], 'afterwards the address is readable in no table ' . json_encode($laFound));
ldCheck(contentResealStatus('live')['addresses'] === 0, '...and the admin page says none is left');
$laRow = fetchRedirectRowById($laOldId);
ldCheck($laRow !== null && $laRow['destinationURL'] === 'https://amy-old.example/two' && $laRow['previousDestinationURL'] === 'https://amy-old.example/one', 'the site still reads both addresses');
ldCheck(linkReviewFlagsForExport($laAmy)[0]['destination_url'] === 'https://amy-old.example/flagged', '...and the flagged one, for the member\'s own download');
$laAsked = LinkServices::$asked;
$laOut   = createDynamicRedirectForOwner($laAmy, 'https://amy-old.example/harmful', LinkServices::options());
ldCheck($laOut['ok'] === false && LinkServices::$asked === $laAsked, 'the harmful one is still known, without asking Google again');
$laRow = ldRows('SELECT `updatedAt`, `createdAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laOldId])[0];
$laPrinted = dynamicQrMemberExportCodes($laAmy);
ldCheck(in_array('https://amy-old.example/two', array_column($laPrinted, 'destination_url'), true), 'the member\'s download shows the address');

// ==============================================================================
echo PHP_EOL . 'D. A code\'s whole life, encrypted' . PHP_EOL;
LinkServices::calm();
$laOut = createDynamicRedirectForOwner($laAmy, 'https://amy-new.example/one', LinkServices::options());
$laNew = $laOut['row'];
ldCheck($laOut['ok'] === true && $laNew['destinationURL'] === 'https://amy-new.example/one', 'made');
$laNewId = (int) $laNew['redirectID'];
ldCheck(linkAddressIsReference(ldValue('SELECT `destinationURL` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laNewId])), 'its column holds a reference');
ldCheck((string) ldValue('SELECT `safetyVerdict` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laNewId]) === 'safe', 'its safety check is noted');
foreach (['two', 'three'] as $laWord) {
    $laOut = dynamicQrChangeForOwner($laAmy, (string) $laNew['redirectUUID'], ['destination_url' => 'https://amy-new.example/' . $laWord], LinkServices::options());
    ldCheck($laOut['ok'] === true && $laOut['row']['destinationURL'] === 'https://amy-new.example/' . $laWord, 'changed to "' . $laWord . '"');
}
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `purpose` = 'link' AND `emptiedAt` IS NOT NULL AND `addressText` IS NULL", 'i', [$laNewId]) === 1, 'the address before last is emptied, and its record kept with the date');
ldCheck((string) LinkServices::$links[strtolower((string) $laNew['shortCode'])]['destination'] === 'https://amy-new.example/three', 'Go2My.Link was sent the address itself');
$laAdmin    = ldUser('admin', 1);
$laAdminRow = ['userID' => $laAdmin, 'email' => 'ld-admin@ld.cuercode.invalid', 'displayName' => 'LD admin', 'sessionHash' => '', 'hasPassword' => true];
$laOut = dynamicQrSuspend($laNewId, ['type' => 'admin', 'admin' => $laAdminRow], 'Test: reported', LinkServices::options(['notify' => false]));
ldCheck($laOut['outcome'] === 'suspended' && str_contains(LinkServices::$links[strtolower((string) $laNew['shortCode'])]['destination'], 'cuercode.net'), 'suspended: the printed code no longer leads there');
$laOut = dynamicQrRestore($laNewId, $laAdminRow, 'Test: it was fine', LinkServices::options(['notify' => false]));
ldCheck($laOut['outcome'] === 'restored' && LinkServices::$links[strtolower((string) $laNew['shortCode'])]['destination'] === 'https://amy-new.example/three', 'lifted: it leads there again');
ldRun("UPDATE `tblQRRedirects` SET `safetyCheckedAt` = '2026-01-01 00:00:00'");
$laOut = dynamicQrRecheckSafety(LinkServices::options(['notify' => false]));
ldCheck($laOut['ok'] === true && $laOut['safe'] === $laOut['checked'] && in_array('https://amy-new.example/three', LinkServices::$asked, true), 'the daily re-check asks about the address itself');
LinkServices::$links[strtolower((string) $laNew['shortCode'])]['destination'] = 'https://elsewhere.example/x';
$laOut = dynamicQrCompareWithGo2MyLink(LinkServices::options());
ldCheck(linkAddressIsReference(ldValue('SELECT `monitorRemoteURL` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laNewId])), 'a difference on Go2My.Link is noted, encrypted too');
LinkServices::$links[strtolower((string) $laNew['shortCode'])]['destination'] = 'https://amy-new.example/three';
$laFound = array_values(array_diff(array_merge(ldWhere('amy-new.example'), ldWhere('elsewhere.example')), ['tblEmailQueue.paramsJSON']));
ldCheck($laFound === [], 'after all that, no table holds a readable address ' . json_encode($laFound));

// ==============================================================================
echo PHP_EOL . 'E. An address that cannot be opened' . PHP_EOL;
$laReference = substr((string) ldValue('SELECT `destinationURL` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$laNewId]), 4);
$laGood      = (string) ldValue('SELECT `addressText` FROM `tblLinkAddresses` WHERE `addressRef` = ?', 's', [$laReference]);
$laOther     = (string) ldValue("SELECT `addressText` FROM `tblLinkAddresses` WHERE `addressRef` <> ? AND `addressText` IS NOT NULL LIMIT 1", 's', [$laReference]);
ldRun('UPDATE `tblLinkAddresses` SET `addressText` = ? WHERE `addressRef` = ?', 'ss', [$laOther, $laReference]);
linkAddressRemembered(null, true);
ldCheck(fetchRedirectRowById($laNewId) === null, 'another link\'s encrypted address copied over it is refused, not shown');
$laOut = dynamicQrSuspend($laNewId, ['type' => 'admin', 'admin' => $laAdminRow], 'Test: unreadable', LinkServices::options(['notify' => false]));
ldCheck($laOut['outcome'] === 'suspended', 'it can still be suspended');
$laOut = dynamicQrRestore($laNewId, $laAdminRow, 'Test: lift', LinkServices::options(['notify' => false]));
ldCheck($laOut['ok'] === false && str_contains($laOut['message'], 'could not be opened'), 'but not lifted, and the admin is told why');
ldRun('UPDATE `tblLinkAddresses` SET `addressText` = ? WHERE `addressRef` = ?', 'ss', [$laGood, $laReference]);
linkAddressRemembered(null, true);
$laOut = dynamicQrRestore($laNewId, $laAdminRow, 'Test: lift', LinkServices::options(['notify' => false]));
ldCheck($laOut['outcome'] === 'restored', 'once it can be opened again, it can be lifted');

// ==============================================================================
echo PHP_EOL . 'F. A new key' . PHP_EOL;
$laChild = static function (array $laChildKeys) use ($laSecret, $laNewId): array {
    $laPipes = [];
    $laProc  = proc_open([PHP_BINARY, __FILE__, '--second', 'child'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $laPipes, null, getenv());
    fwrite($laPipes[0], (string) json_encode(['secret' => $laSecret, 'keys' => $laChildKeys, 'link' => $laNewId]));
    fclose($laPipes[0]);
    $laText = (string) stream_get_contents($laPipes[1]);
    fclose($laPipes[1]);
    proc_close($laProc);
    $laAnswer = json_decode($laText, true);
    if (!is_array($laAnswer)) {
        return ['error' => substr($laText, 0, 500)];
    }
    return $laAnswer;
};
ldCheck(in_array('first', contentStoreKeyNamesInUse(), true), 'the key counts as in use because of the addresses');
$laAfter = $laChild(['second' => $laKeys['second'], 'first' => $laKeys['first']]);
ldCheck(($laAfter['first'] ?? -1) === 0 && ($laAfter['second'] ?? 0) > 5, 'with a new first key, every address is encrypted again with it ' . json_encode($laAfter));
$laAfter = $laChild(['second' => $laKeys['second']]);
ldCheck(($laAfter['address'] ?? '') === 'https://amy-new.example/three' && !in_array('first', $laAfter['inUse'] ?? ['first'], true), 'then the old key can go: the address still opens');
$laAfter = $laChild(['first' => $laKeys['first'], 'second' => $laKeys['second']]);
ldCheck(($laAfter['second'] ?? -1) === 0, '...and back again, for the rest of this script');

// ==============================================================================
echo PHP_EOL . 'G. Automatic links' . PHP_EOL;
$laBefore = dynamicQrCountHeldCodes($laAmy);
$laStored = linkAddressStore('https://amy-auto.example/', 'link', null, $laAmy);
ldRun("INSERT INTO `tblQRRedirects` (`siteCopy`, `redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `linkKind`) VALUES ('live', '7b1f0e6a-1111-4a2b-8c3d-0123456789ab', 'laAuto1', 'active', ?, ?, 1, 'automatic')", 'is', [$laAmy, $laStored]);
$laAutoId = (int) ldValue("SELECT `redirectID` FROM `tblQRRedirects` WHERE `shortCode` = 'laAuto1'");
linkAddressBelongsTo($laStored, $laAutoId);
ldCheck(dynamicQrCountHeldCodes($laAmy) === $laBefore, 'one uses none of the member\'s editable codes');
ldCheck(!in_array('7b1f0e6a-1111-4a2b-8c3d-0123456789ab', array_column((array) dynamicQrMemberListCodes($laAmy, 100, 0), 'redirectUUID'), true), 'it is not on "My dynamic codes"');
ldCheck(fetchRedirectRowByUuid('7b1f0e6a-1111-4a2b-8c3d-0123456789ab') === null, 'and cannot be changed through the dynamic-code API');
$laAutoRow = fetchRedirectRowById($laAutoId);
ldCheck($laAutoRow !== null && linkRowIsAutomatic($laAutoRow), 'the jobs and the abuse team still find it');

// ==============================================================================
echo PHP_EOL . 'H. The account is erased' . PHP_EOL;
$laOut = eraseUserAccount($laAmy, 'Ld-pass-amy', true, 'keep_30_days', LinkServices::options());
ldCheck($laOut['success'] === true, 'erased, with "keep them working for 30 days" ' . json_encode($laOut['message']));
$laRow = fetchRedirectRowById($laNewId);
ldCheck($laRow !== null && $laRow['destinationURL'] === 'https://amy-new.example/three' && $laRow['previousDestinationURL'] === null, 'the code keeps the address it needs, and no earlier one');
$laKept = ldRows("SELECT `purpose`, COUNT(*) AS `c` FROM `tblLinkAddresses` WHERE (`userID` = ? OR `redirectID` IN (SELECT `redirectID` FROM `tblQRRedirects` WHERE `ownerUserID` = ?)) AND `emptiedAt` IS NULL GROUP BY `purpose`", 'ii', [$laAmy, $laAmy]);
ldCheck(array_column($laKept, 'purpose') === ['check', 'link'] || array_column($laKept, 'purpose') === ['link'], 'nothing else of theirs is left (a live link still waiting for its check keeps it until then) ' . json_encode($laKept));
ldRun("UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = '2026-01-01 00:00:00' WHERE `ownerUserID` = ?", 'i', [$laAmy]);
dynamicQrApplyErasureSwitchOffs(LinkServices::options());
ldRun("UPDATE `tblLinkCheckQueue` SET `status` = 'cancelled', `decidedAt` = UTC_TIMESTAMP() WHERE `status` = 'waiting'");
linkCheckEmptyClosedEntries();
ldRun("UPDATE `tblLinkAddresses` SET `createdAt` = '2026-01-01 00:00:00'");
linkAddressTidy();
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblLinkAddresses` WHERE (`userID` = ? OR `redirectID` IN (SELECT `redirectID` FROM `tblQRRedirects` WHERE `ownerUserID` = ?)) AND `emptiedAt` IS NULL", 'ii', [$laAmy, $laAmy]) === 0, 'once they are switched off, no address of theirs is left');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblLinkAddresses`') > 10, 'the emptied records themselves are kept');

// ==============================================================================
echo PHP_EOL . 'I. A pause after failed calls in a row (stage 2)' . PHP_EOL;
LinkServices::calm();
$laPaced = LinkServices::options(['go2mylink' => ['pace' => true, 'paceTag' => '']]);
$laCall  = static function (string $laMode) use ($laPaced): array {
    LinkServices::$modes = array_values(array_filter([$laMode]));
    return go2mylinkLookupLink('Zz9Yy8X', $laPaced['go2mylink']);
};
ldRun('UPDATE `tblGo2MyLinkCalls` SET `failed` = NULL');
$laCall('down');
$laCall('down');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === false, 'two failures do not pause');
$laCall('down');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === true, 'three do');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` IS NOT NULL') === 0 && $laCall('')['reason'] === 'not_found', 'the other calls (takedowns, dynamic codes, the jobs) are not held back');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === false, 'any proper answer, even a refusal, ends the pause');
foreach ([1, 2, 3] as $laTurn) {
    $laCall('down');
}
ldRun('UPDATE `tblGo2MyLinkCalls` SET `calledAt` = DATE_SUB(`calledAt`, INTERVAL 121 SECOND)');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === false, 'after 2 minutes one more call is tried');
$laCall('down');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === true, '...and a failure pauses again at once');
ldSetting('go2mylink_failures_before_pause', '0');
ldCheck(go2mylinkIsFailing($laPaced['go2mylink']) === false, 'the setting 0 never pauses');
$laStored = (int) ldValue('SELECT COUNT(*) FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` IS NOT NULL');
$laAsk    = go2mylinkSend($laPaced['go2mylink']['settings'], 'POST', 'erasures/Zz9Yy8X', [], array_merge($laPaced['go2mylink'], ['ownAllowance' => true, 'transport' => static function (array $laRequest, int $laTimeout): array {
    return ['ok' => true, 'status' => 429, 'body' => '{}', 'retryAfter' => 80000, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
}]));
ldCheck($laAsk['status'] === 429 && (int) ldValue('SELECT COUNT(*) FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` IS NOT NULL') === $laStored, 'reaching the day\'s number of erasures does not stop every other call');

ldFinish($laName);
