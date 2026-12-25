<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Suspended addresses, reports and stopped links: review fixes (#225)
 * ==============================================================================
 *
 * Path: tests/integration/link_review_fixes_real_mysql.php
 *
 * The findings of the second review of the short links (2026-12-25):
 *   M1  a dynamic code of anybody may not lead to the very address of a
 *       suspended code (new, changed, undone, switched on, or waiting);
 *   M2  calls to Go2My.Link kept for links a person has stopped, and longer
 *       waits after a day of clear refusals;
 *   M3  a report keeps the address as it was reported;
 *   L1  a code stopped while its suspension is being lifted;
 *   L2  a stop counts only when the "not in use" page is shown;
 *   L3  the suspension emails about an ended code say only what is true;
 *   L4  other spellings of one address; L5  no address of an ended link in the
 *       API; L6  one line a day about an address that cannot be opened.
 * And from the third review: a suspension blocks the address that was REPORTED,
 * not a harmless one its owner has put there since (upgrade 0071).
 * And decision 0137 (C3): while a suspension stands, the reported addresses are
 * kept for an appeal, and an address Google has just listed is blocked as well.
 * Go2My.Link and Google are pretend ones (tests/lib/link_services_in_process.php).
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

$lrFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_link_review_fixes_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($lrFolder, 0700);
$lrName = ldName('lr');
ldCreate($lrName);
define('CUERCODE_UPLOADS_DIR', $lrFolder);
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
ldStartSite($lrName, bin2hex(random_bytes(16)), ['first' => bin2hex(random_bytes(32))]);
foreach (['fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_generate.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_web_links.php', 'fn_dynamic_qr_takedown.php', 'fn_dynamic_qr_monitor.php', 'fn_dynamic_qr_member.php', 'fn_abuse_reports.php', 'fn_link_checks.php', 'fn_admin.php', 'fn_human_check.php', 'fn_api_account.php'] as $lrFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $lrFile;
}

/**
 * 🔗 One code's row, as stored.
 *
 * @param int $lrId
 * @return array<string, mixed>
 */
function lrRow(int $lrId): array
{
    return ldRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$lrId])[0];
}

/**
 * 🔗 Where Go2My.Link sends a code now.
 *
 * @param int $lrId
 * @return string
 */
function lrLeadsTo(int $lrId): string
{
    return LinkServices::$links[strtolower((string) lrRow($lrId)['shortCode'])]['destination'];
}

/**
 * 🖼️ A visitor's new web-link code.
 *
 * @param string $lrAddress
 * @return array{id: int, qr: int, stop: string, answer: array<string, mixed>}
 */
function lrVisitorLink(string $lrAddress): array
{
    $lrMade = generateQRCode('url', ['url' => $lrAddress], ['format' => 'png', 'size' => 300], true, null, null, true);
    $lrStop = '';
    if (isset($lrMade['shortLink']['stop_code'])) {
        $lrStop = (string) $lrMade['shortLink']['stop_code'];
    }
    return [
        'id'     => (int) ldValue('SELECT MAX(`redirectID`) FROM `tblQRRedirects`'),
        'qr'     => (int) ldValue('SELECT MAX(`qrID`) FROM `tblQRCodes`'),
        'stop'   => $lrStop,
        'answer' => $lrMade['shortLink'],
    ];
}

/**
 * ✉️ The emails queued since the last call, as a person reads them.
 *
 * @return array<int, string>
 */
function lrEmails(): array
{
    static $lrSeen = 0;
    $lrMails = [];
    foreach (ldRows('SELECT * FROM `tblEmailQueue` WHERE `emailID` > ? ORDER BY `emailID`', 'i', [$lrSeen]) as $lrMail) {
        $lrSeen    = (int) $lrMail['emailID'];
        $lrMails[] = $lrMail['toAddress'] . ': ' . $lrMail['subject'] . ' ' . html_entity_decode(strip_tags(renderEmailTemplate((string) $lrMail['templateKey'], json_decode((string) $lrMail['paramsJSON'], true))[1]));
    }
    return $lrMails;
}

/**
 * 📣 A report about this code, from somebody on another network each time.
 *
 * @param int $lrId
 * @return int The report's number
 */
function lrReport(int $lrId): int
{
    static $lrPerson = 0;
    $lrPerson++;
    return abuseReportSubmit(['code' => (string) lrRow($lrId)['shortCode'], 'category' => 'phishing', 'details' => 'It asks for my bank login.', 'email' => ''], ['ip' => '198.51.' . $lrPerson . '.9', 'counted' => true, 'settings' => ['autoSuspendReports' => 50]])['reportID'];
}

$lrOptions = LinkServices::options();
webLinkTestOptions($lrOptions);
$lrNeutral = 'https://cuercode.net/unavailable/';

// ==============================================================================
echo PHP_EOL . 'A. Before the upgrades: as before' . PHP_EOL;
ldCheck(ldUpgrade('0067_') === 'ok', 'every upgrade before 0067 is applied');
foreach (['site_url' => 'https://cuercode.net', 'dynamic_redirect_base_url' => 'https://QRmy.Link', 'dynamic_qr_enabled' => '1', 'go2mylink_calls_per_minute' => '1000', 'email_enabled' => '1', 'abuse_mailbox' => 'abuse@cuercode.invalid', CUERCODE_SETTING_CONTENT_ENCRYPT => '1', CUERCODE_SETTING_WEB_LINKS => '1', 'link_check_allowance_visitor_per_day' => '1000', 'dynamic_code_changes_per_day' => '50', 'dynamic_code_undos_per_day' => '20', 'dynamic_code_undos_before_cooling_off' => '20'] as $lrSetting => $lrValue) {
    ldSetting($lrSetting, $lrValue);
}
$lrAnn   = ldUser('ann');
$lrBen   = ldUser('ben');
$lrBoss  = ldUser('boss', 1);
$lrAdmin = ['userID' => $lrBoss, 'email' => 'ld-boss@ld.cuercode.invalid', 'roleID' => 1];
$lrActor = ['type' => 'admin', 'admin' => $lrAdmin];

/**
 * 🎯 A new dynamic code of this account.
 *
 * @param int    $lrUser
 * @param string $lrAddress
 * @return array<string, mixed>
 */
$lrNew = static function (int $lrUser, string $lrAddress) use (&$lrOptions): array {
    return createDynamicRedirectForOwner($lrUser, $lrAddress, $lrOptions);
};

$lrOut = $lrNew($lrAnn, 'https://old.example/trap');
$lrAnnOld = (int) $lrOut['row']['redirectID'];
dynamicQrSuspend($lrAnnOld, $lrActor, 'Phishing.', $lrOptions);
$lrOut    = $lrNew($lrBen, 'https://old.example/trap');
$lrBenOld = (int) $lrOut['row']['redirectID'];
ldCheck($lrOut['ok'] === true, 'without upgrade 0067 the question is not asked, and nobody is refused');
ldCheck(ldUpgrade('0068_') === 'ok', 'upgrade 0067 is applied');
recordColumnReady('', '', true);
lrEmails();
$lrEarly = lrReport($lrBenOld);
$lrMails = lrEmails();
ldCheck($lrEarly > 0 && str_contains(implode($lrMails), 'old[.]example/trap') && array_key_exists('reportedAddress', abuseReportList(true, 10)[0]) && abuseReportList(true, 10)[0]['reportedAddress'] === null, 'without upgrade 0068 a report is taken and shows where the code leads now');
ldCheck(abuseReportSetStatus($lrAdmin, $lrEarly, 'dismissed')['ok'] === true && abuseReportForgetSettledAddresses() === 0, '...and can be dealt with');
$lrLink = lrVisitorLink('https://early.example/');
LinkServices::$modes = ['changeRefused'];
webLinkStopByCode($lrLink['stop']);
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endAppliedAt'] === null && lrRow($lrLink['id'])['lastSyncError'] === 'forbidden', '...and a refused stop is noted and tried again');
LinkServices::calm();
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE) WHERE `redirectID` = ?', 'i', [$lrLink['id']]);
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endAppliedAt'] !== null, '...after ten minutes');
ldCheck(ldUpgrade('0071_') === 'ok', 'upgrade 0068 is applied');
recordColumnReady('', '', true);
$lrOut    = $lrNew($lrAnn, 'https://before71.example/');
$lrEarly  = (int) $lrOut['row']['redirectID'];
ldCheck(dynamicQrSuspend($lrEarly, $lrActor, 'Phishing.', $lrOptions)['outcome'] === 'suspended' && webLinkAddressSuspended('https://before71.example/'), 'without upgrade 0071 a suspension blocks the address the code leads to, as before');
ldCheck(ldUpgrade() === 'ok', 'upgrade 0071 is applied');
recordColumnReady('', '', true);
ldCheck(webLinkAddressSuspended('https://before71.example/'), '...and that stays so');
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = NULL WHERE `redirectID` = ?', 'i', [$lrEarly]);
ldCheck(webLinkAddressSuspended('https://before71.example/'), '...also when its fingerprint is made again');
ldCheck(dynamicQrRestore($lrEarly, $lrAdmin, 'Harmless.', $lrOptions)['ok'] === true && !webLinkAddressSuspended('https://before71.example/'), '...until it is lifted');

// ==============================================================================
echo PHP_EOL . 'B. M1 and L4: a suspended address, for another account' . PHP_EOL;
$lrRefused = static function (array $lrAnswer): bool {
    return $lrAnswer['ok'] === false && $lrAnswer['httpCode'] === 422 && $lrAnswer['errorCode'] === 'DESTINATION_NOT_ALLOWED' && preg_match('/suspend|report|another/i', (string) $lrAnswer['message']) === 0;
};
$lrBenCode = (int) $lrNew($lrBen, 'https://trap.example/login')['row']['redirectID'];
$lrBenUuid = (string) lrRow($lrBenCode)['redirectUUID'];
ldCheck(dynamicQrChangeForOwner($lrBen, $lrBenUuid, ['destination_url' => 'https://ben.example/shop'], $lrOptions)['ok'] === true, 'Ben\'s code led to the address before and leads elsewhere now');
$lrBenOff  = (int) $lrNew($lrBen, 'https://trap.example/login')['row']['redirectID'];
dynamicQrChangeForOwner($lrBen, (string) lrRow($lrBenOff)['redirectUUID'], ['active' => false], $lrOptions);
LinkServices::$googleDown = true;
$lrOut      = $lrNew($lrBen, 'https://trap.example/login');
$lrBenWaits = (int) $lrOut['row']['redirectID'];
$lrOut      = dynamicQrChangeForOwner($lrBen, (string) lrRow($lrBenOld)['redirectUUID'], ['destination_url' => 'https://trap.example/login'], $lrOptions);
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblLinkCheckQueue` WHERE `status` = 'waiting'") === 2, 'a new code and a change to it wait for their safety check');
LinkServices::calm();

$lrAnnCode = (int) $lrNew($lrAnn, 'https://trap.example/login')['row']['redirectID'];
ldCheck(dynamicQrSuspend($lrAnnCode, $lrActor, 'Phishing.', $lrOptions)['outcome'] === 'suspended', 'Ann\'s code with that address is suspended');
$lrSpellings = [
    'https://trap.example/login', 'http://www.trap.example/login#x', 'https://TRAP.example:443/%6Cogin', 'https://trap.example/a/../login', 'https://trap.example/./login',
    'https://trap.example/%2e%2e/login', 'https://trap.example//login/', 'https://trap.example/login?',
];
$lrPassed = [];
foreach ($lrSpellings as $lrSpelling) {
    // 📌 Asked directly: the address checks refuse some spellings before this question.
    if (webLinkAddressSuspended($lrSpelling) !== true) {
        $lrPassed[] = $lrSpelling;
    }
}
ldCheck($lrPassed === [], 'every spelling of it is recognised ' . json_encode($lrPassed));
ldCheck(webLinkAddressSuspended('https://trap.example/login?id=2') === false && webLinkAddressSuspended('https://trap.example/login2') === false && webLinkAddressSuspended('https://trap.example/') === false, 'other pages of that website are not');
$lrAsked = count(LinkServices::$asked);
ldCheck($lrRefused($lrNew($lrBen, 'https://trap.example/login')) && $lrRefused($lrNew($lrBen, 'https://trap.example/%6Cogin')), 'Ben gets no new code for it, and is not told why');
ldCheck(count(LinkServices::$asked) === $lrAsked, '...and Google is not asked');
ldCheck($lrRefused(dynamicQrChangeForOwner($lrBen, $lrBenUuid, ['destination_url' => 'https://trap.example/login'], $lrOptions)) && lrLeadsTo($lrBenCode) === 'https://ben.example/shop', '...nor may he undo his change back to it');
ldCheck($lrRefused(dynamicQrChangeForOwner($lrBen, (string) lrRow($lrBenOff)['redirectUUID'], ['active' => true], $lrOptions)) && (int) lrRow($lrBenOff)['isActive'] === 0, '...nor switch a code for it on again');
ldCheck(dynamicQrChangeForOwner($lrBen, $lrBenUuid, ['destination_url' => 'https://trap.example/other'], $lrOptions)['ok'] === true, 'another page of the website is allowed for him');
lrEmails();
linkCheckProcessQueue($lrOptions);
$lrMails = implode(PHP_EOL, lrEmails());
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblLinkCheckQueue` WHERE `status` = 'waiting'") === 0 && lrRow($lrBenWaits)['syncState'] === 'failed' && lrLeadsTo($lrBenOld) === 'https://old.example/trap', 'what was waiting is not made when its check passes');
ldCheck(substr_count($lrMails, 'This web address cannot be used for a dynamic code.') + substr_count($lrMails, 'this web address cannot be used for a dynamic code.') === 2 && !str_contains(strtolower($lrMails), 'suspended'), '...and he is told so, neutrally');
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = CONCAT(\'00000000:\', REPEAT(\'0\', 64)) WHERE `redirectID` = ?', 'i', [$lrAnnCode]);
ldCheck($lrRefused($lrNew($lrBen, 'https://trap.example/login')) && !str_starts_with((string) lrRow($lrAnnCode)['suspendedAddressHash'], '00000000'), 'a fingerprint made the older way is made again');
ldCheck(dynamicQrRestore($lrAnnCode, $lrAdmin, 'Harmless.', $lrOptions)['ok'] === true && $lrNew($lrBen, 'https://trap.example/login')['ok'] === true, 'once the suspension is lifted, the address may be used');

// ==============================================================================
echo PHP_EOL . 'C. M3: the address as it was reported' . PHP_EOL;
$lrShop = (int) $lrNew($lrAnn, 'https://bait.example/real')['row']['redirectID'];
lrEmails();
$lrFirst = lrReport($lrShop);
ldCheck((string) ldValue('SELECT `reportedAddress` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$lrFirst]) !== '' && preg_grep('/tblLinkAddresses|tblAbuseReports|tblEmailQueue/', ldWhere('bait.example')) === [], 'kept encrypted; the waiting email holds no address');
dynamicQrChangeForOwner($lrAnn, (string) lrRow($lrShop)['redirectUUID'], ['destination_url' => 'https://innocent.example/'], $lrOptions);
$lrListed = abuseReportList(true, 10)[0];
ldCheck($lrListed['reportedAddress'] === 'https://bait.example/real' && $lrListed['destinationURL'] === 'https://innocent.example/', 'after its owner changed it, the admin screen shows both addresses');
$lrMails = preg_grep('/^abuse@/', lrEmails());
ldCheck(count($lrMails) === 1 && str_contains(implode($lrMails), 'when it was reported') && str_contains(implode($lrMails), 'bait[.]example/real') && !str_contains(implode($lrMails), 'innocent'), 'the email sent later shows the reported one');
$lrHeld = static function (int $lrReportId): bool {
    $lrStored = ldValue('SELECT `reportedAddress` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$lrReportId]);
    return $lrStored !== null && ldValue('SELECT `addressText` FROM `tblLinkAddresses` WHERE `addressRef` = ?', 's', [substr((string) $lrStored, 4)]) !== null;
};
linkAddressForgetForUser($lrAnn);
ldRun('UPDATE `tblLinkAddresses` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 3 DAY)');
linkAddressTidy();
ldCheck($lrHeld($lrFirst), 'erasing the account, and the daily clean-up, leave it while the report is open (decision 0135)');
$lrSecond = lrReport($lrShop);
abuseReportSetStatus($lrAdmin, $lrFirst, 'reviewing');
ldCheck($lrHeld($lrFirst) && $lrHeld($lrSecond), 'also while somebody is looking at it');
abuseReportSetStatus($lrAdmin, $lrFirst, 'actioned');
$lrOpenTexts = static function () use ($lrShop): int {
    return (int) ldValue("SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `purpose` = 'report' AND `addressText` IS NOT NULL", 'i', [$lrShop]);
};
ldCheck(!$lrHeld($lrFirst) && $lrOpenTexts() === 1 && $lrHeld($lrSecond), 'dealing with one report empties its copy, not another report\'s');
dynamicQrSuspend($lrShop, $lrActor, 'Phishing.', $lrOptions);
ldCheck($lrHeld($lrSecond) && $lrOpenTexts() === 1 && (string) ldValue('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$lrSecond]) === 'actioned', 'suspending the code deals with its reports, but their addresses are kept (decision 0137)');
$lrThird = lrReport($lrShop);
dynamicQrRestore($lrShop, $lrAdmin, 'Looked at it.', $lrOptions);
ldCheck((string) ldValue('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$lrThird]) === 'dismissed' && $lrOpenTexts() === 0, 'lifting the suspension deals with the later ones and empties them all');
$lrFourth = lrReport($lrShop);
ldRun("UPDATE `tblAbuseReports` SET `status` = 'dismissed' WHERE `reportID` = ?", 'i', [$lrFourth]);
ldCheck(abuseReportForgetSettledAddresses() === 1 && $lrOpenTexts() === 0 && abuseReportForgetSettledAddresses() === 0, 'one that was missed is emptied by the daily job; a second run changes nothing');

// ==============================================================================
echo PHP_EOL . 'C2. Third review: reported, changed, then suspended' . PHP_EOL;
/**
 * 🔁 A new code of Ann's that led to one address, was reported there (unless
 *    $lrTimes is 0), and leads to another one now.
 */
$lrSwapped = static function (string $lrName, int $lrTimes = 1) use ($lrNew, $lrAnn, $lrOptions): int {
    $lrId = (int) $lrNew($lrAnn, 'https://bad-' . $lrName . '.example/login')['row']['redirectID'];
    for ($lrTurn = 0; $lrTurn < $lrTimes; $lrTurn++) {
        lrReport($lrId);
    }
    dynamicQrChangeForOwner($lrAnn, (string) lrRow($lrId)['redirectUUID'], ['destination_url' => 'https://nice-' . $lrName . '.example/'], $lrOptions);
    return $lrId;
};
$lrBlocked = static function (string $lrName): array {
    return [webLinkAddressSuspendedState('https://bad-' . $lrName . '.example/login'), webLinkAddressSuspendedState('https://nice-' . $lrName . '.example/')];
};
$lrCount = static function (int $lrId, string $lrWhere) : int {
    return (int) ldValue('SELECT COUNT(*) FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND ' . $lrWhere, 'i', [$lrId]);
};
$lrPlain = $lrSwapped('plain', 2);
lrEmails();
$lrOut   = dynamicQrSuspend($lrPlain, $lrActor, 'Phishing.', $lrOptions);
$lrMails = implode(PHP_EOL, lrEmails());
ldCheck($lrOut['outcome'] === 'suspended' && $lrBlocked('plain') === [true, false], 'the reported address is blocked, the harmless one it leads to now is not');
ldCheck(str_contains($lrOut['message'], 'is not blocked') && str_contains($lrMails, 'not the address that was reported'), '...and the admin and the abuse mailbox are told so');
ldCheck($lrRefused($lrNew($lrBen, 'https://bad-plain.example/login')) && $lrNew($lrBen, 'https://nice-plain.example/')['ok'] === true, '...for a new dynamic code of somebody else');
ldCheck(lrVisitorLink('https://bad-plain.example/login')['answer']['reason'] === 'address_suspended' && lrVisitorLink('https://nice-plain.example/')['stop'] !== '', '...and for a visitor\'s web-link code');
ldCheck($lrCount($lrPlain, "`addressKind` = 'reported'") === 1 && $lrCount($lrPlain, "`addressKind` = 'current'") === 0 && (int) ldValue("SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `purpose` = 'report' AND `addressText` IS NOT NULL", 'i', [$lrPlain]) === 2, 'two reports of one address are one record; the reports\' own copies are kept, encrypted');
ldCheck(ldWhere('bad-plain') === [] && str_contains((string) ldValue("SELECT `changesJSON` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.suspend' ORDER BY `auditID` DESC LIMIT 1"), 'currentAddressBlocked'), 'the address stands nowhere as text; the change log says what was blocked');
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = CONCAT(\'00000000:\', REPEAT(\'0\', 64)) WHERE `redirectID` = ?', 'i', [$lrPlain]);
webLinkFingerprintSuspended();
ldCheck($lrBlocked('plain') === [true, false], 'the every-minute job does not block the harmless one later');
ldCheck(dynamicQrRestore($lrPlain, $lrAdmin, 'Looked at it.', $lrOptions)['ok'] === true && $lrBlocked('plain') === [false, false], 'lifting the suspension unblocks it');
ldCheck($lrCount($lrPlain, '`liftedAt` IS NOT NULL AND `blockedAddressHash` IS NULL') === 1 && $lrCount($lrPlain, '1 = 1') === 1, '...the record stays, dated, without the fingerprint');
ldCheck(dynamicQrSuspend($lrPlain, $lrActor, 'Again.', $lrOptions)['outcome'] === 'suspended' && $lrBlocked('plain') === [false, true], 'suspended again with no open report: the address it leads to is blocked');

$lrTicked = $lrSwapped('ticked');
dynamicQrSuspend($lrTicked, $lrActor, 'Both.', $lrOptions + ['blockCurrent' => true]);
ldCheck($lrBlocked('ticked') === [true, true], 'an admin who says that the current one is harmful too blocks both');
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = NULL WHERE `redirectID` = ?', 'i', [$lrTicked]);
ldCheck($lrBlocked('ticked') === [true, true] && strlen((string) lrRow($lrTicked)['suspendedAddressHash']) === 73, '...also when its fingerprint is made again');
dynamicQrRestore($lrTicked, $lrAdmin, 'Looked at it.', $lrOptions);
ldCheck($lrBlocked('ticked') === [false, false], '...and lifting unblocks both');

$lrBoth = $lrSwapped('both');
lrReport($lrBoth);
dynamicQrSuspend($lrBoth, $lrActor, 'Both were reported.', $lrOptions);
ldCheck($lrBlocked('both') === [true, true] && $lrCount($lrBoth, "`addressKind` = 'reported'") === 2, 'two addresses reported one after the other are both blocked');

$lrAuto = $lrSwapped('auto');
$lrOut  = dynamicQrSuspend($lrAuto, ['type' => 'system', 'label' => 'abuse reports'], 'Reports.', $lrOptions + ['source' => 'reports', 'blockCurrent' => true]);
ldCheck($lrOut['outcome'] === 'suspended' && $lrBlocked('auto') === [true, false], 'an automatic suspension blocks only the reported one');
abuseReportSetStatus($lrAdmin, (int) ldValue('SELECT MAX(`reportID`) FROM `tblAbuseReports` WHERE `redirectID` = ?', 'i', [$lrAuto]), 'actioned');
ldCheck($lrBlocked('auto') === [true, false], '...also after its report has been dealt with');
$lrNone = $lrSwapped('none', 0);
dynamicQrSuspend($lrNone, ['type' => 'system', 'label' => 'link-safety check'], 'Listed.', $lrOptions + ['source' => 'link_safety']);
ldCheck($lrBlocked('none') === [false, true], 'one that nobody reported blocks the address it leads to');

$lrFailed = $lrSwapped('failed');
ldRun('RENAME TABLE `tblAdminAuditLog` TO `tblAdminAuditLogAway`');
ldRun('CREATE TABLE `tblAdminAuditLog` (`auditID` INT)');
$lrOut = dynamicQrSuspend($lrFailed, $lrActor, 'Phishing.', $lrOptions);
ldRun('DROP TABLE `tblAdminAuditLog`');
ldRun('RENAME TABLE `tblAdminAuditLogAway` TO `tblAdminAuditLog`');
ldCheck($lrOut['ok'] === false && $lrBlocked('failed') === [false, false] && $lrCount($lrFailed, '1 = 1') === 0, 'a suspension that could not be saved blocks nothing');

// ==============================================================================
echo PHP_EOL . 'C3. Decision 0137: kept for an appeal until the suspension is lifted' . PHP_EOL;
/**
 * 🔢 How many addresses kept with this code's reports can still be read.
 */
$lrKept = static function (int $lrId): int {
    return (int) ldValue("SELECT COUNT(*) FROM `tblLinkAddresses` WHERE `redirectID` = ? AND `purpose` = 'report' AND `addressText` IS NOT NULL", 'i', [$lrId]);
};
/**
 * 🖥️ What the admin screen gets about this suspended code's reported addresses.
 */
$lrShown = static function (int $lrId): ?array {
    foreach (abuseSuspendedList(200) as $lrListedRow) {
        if ((int) $lrListedRow['redirectID'] === $lrId) {
            return $lrListedRow['reportedAddresses'];
        }
    }
    return null;
};
/**
 * 🕰️ The daily clean-up, for addresses that are no longer new.
 */
$lrDaily = static function (): void {
    ldRun('UPDATE `tblLinkAddresses` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 3 DAY)');
    abuseReportForgetSettledAddresses();
    linkAddressTidy();
};
$lrNewest = static function (int $lrId): int {
    return (int) ldValue('SELECT MAX(`reportID`) FROM `tblAbuseReports` WHERE `redirectID` = ?', 'i', [$lrId]);
};

$lrCara   = ldUser('cara');
$lrAppeal = (int) $lrNew($lrCara, 'https://bad-appeal.example/login')['row']['redirectID'];
lrReport($lrAppeal);
lrReport($lrAppeal);
dynamicQrChangeForOwner($lrCara, (string) lrRow($lrAppeal)['redirectUUID'], ['destination_url' => 'https://nice-appeal.example/'], $lrOptions);
lrReport($lrAppeal);
$lrPeople = 0;
foreach ([1, 2, 3] as $lrTurn) {
    // 🤖 The real automatic suspension: three different people.
    $lrOut = abuseReportSubmit(['code' => (string) lrRow($lrAppeal)['shortCode'], 'category' => 'phishing', 'details' => '', 'email' => ''], ['ip' => '198.18.' . $lrTurn . '.9', 'counted' => true, 'settings' => ['autoSuspendReports' => 6]]);
    if ($lrOut['suspended']) {
        $lrPeople = $lrTurn;
    }
}
ldCheck($lrPeople === 3 && lrRow($lrAppeal)['suspendedByUserID'] === null && $lrKept($lrAppeal) === 6, 'suspended automatically by its reports: every address is kept');
foreach (array_column(ldRows('SELECT `reportID` FROM `tblAbuseReports` WHERE `redirectID` = ? ORDER BY `reportID`', 'i', [$lrAppeal]), 'reportID') as $lrTurn => $lrOne) {
    abuseReportSetStatus($lrAdmin, (int) $lrOne, ($lrTurn % 2 === 0) ? 'actioned' : 'dismissed');
}
$lrDaily();
ldCheck($lrKept($lrAppeal) === 6, '...also when an admin has dealt with all of them, and after the daily clean-up');
ldRun('UPDATE `tblAbuseReports` SET `handledAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY) WHERE `redirectID` = ?', 'i', [$lrAppeal]);
clearOldAbuseReportDetails(365, 100);
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblAbuseReports` WHERE `redirectID` = ? AND `personalDetailsRemovedAt` IS NOT NULL', 'i', [$lrAppeal]) === 6 && $lrKept($lrAppeal) === 6, '...and after the personal details of the reporters have gone');
$lrSeen = $lrShown($lrAppeal);
ldCheck(array_column($lrSeen['list'], 'reports', 'address') === ['https://bad-appeal.example/login' => 2, 'https://nice-appeal.example/' => 4] && $lrSeen['notLookedAt'] === 0, 'the admin screen gets each address once, the first reported first: ' . json_encode($lrSeen));
ldCheck(ldWhere('bad-appeal') === [], '...and the database holds no readable copy');
$lrErased = eraseUserAccount($lrCara, 'Ld-pass-cara', true, 'switch_off', $lrOptions);
$lrDaily();
ldCheck($lrErased['success'] === true && $lrKept($lrAppeal) === 6 && count($lrShown($lrAppeal)['list']) === 2, 'erasing the owner\'s account does not remove them');
ldRun("UPDATE `tblLinkAddresses` SET `addressText` = CONCAT(LEFT(`addressText`, CHAR_LENGTH(`addressText`) - 8), 'AAAAAAAA') WHERE `addressRef` = ?", 's', [substr((string) ldValue('SELECT `reportedAddress` FROM `tblAbuseReports` WHERE `redirectID` = ? ORDER BY `reportID` LIMIT 1', 'i', [$lrAppeal]), 4)]);
linkAddressRemembered(null, true);
$lrSeen = $lrShown($lrAppeal);
ldCheck(count($lrSeen['list']) === 3 && $lrSeen['list'][0]['unreadable'] === true && $lrSeen['list'][0]['address'] === '', 'one that cannot be opened is shown as such');
ldCheck(dynamicQrRestore($lrAppeal, $lrAdmin, 'Appeal granted.', $lrOptions)['ok'] === true && $lrKept($lrAppeal) === 0, 'lifting the suspension empties them all');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblAbuseReports` WHERE `redirectID` = ? AND `reportedAddress` IS NULL AND `handledAt` IS NOT NULL', 'i', [$lrAppeal]) === 6, '...the records of the reports stay, with their dates');

$lrLate = $lrSwapped('late');
dynamicQrSuspend($lrLate, $lrActor, 'Phishing.', $lrOptions);
$lrShownUpTo = $lrNewest($lrLate);
lrReport($lrLate);
dynamicQrRestore($lrLate, $lrAdmin, 'Harmless.', $lrOptions + ['seenReportID' => $lrShownUpTo]);
ldCheck($lrKept($lrLate) === 1 && $lrHeld($lrNewest($lrLate)), 'a report the admin had not seen when lifting stays open and keeps its address');
abuseReportSetStatus($lrAdmin, $lrNewest($lrLate), 'dismissed');
ldCheck($lrKept($lrLate) === 0, '...until it is dealt with: no suspension stands, so it goes at once');

// 🛡️ Google lists the address the code leads to now; the open report names another.
$lrListedNow = $lrSwapped('listed');
$lrMoved     = $lrSwapped('moved');
$lrDue       = static function (int $lrId): void {
    ldRun('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = UTC_TIMESTAMP()');
    ldRun('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY) WHERE `redirectID` = ?', 'i', [$lrId]);
};
$lrDue($lrListedNow);
LinkServices::$harmful = ['https://nice-listed.example/'];
$lrChecked = dynamicQrRecheckSafety($lrOptions);
LinkServices::$harmful = [];
ldCheck($lrChecked['suspended'] === 1 && $lrBlocked('listed') === [true, true], 'the daily check lists the current address: it is blocked, and so is the reported one');
ldCheck($lrCount($lrListedNow, "`addressKind` = 'current'") === 1 && $lrCount($lrListedNow, "`addressKind` = 'reported'") === 1 && $lrKept($lrListedNow) === 1, '...one record for each, and the reported address is kept');
dynamicQrSuspend($lrMoved, ['type' => 'system', 'label' => 'link-safety check'], 'Listed.', $lrOptions + ['source' => 'link_safety', 'listedAddress' => 'https://bad-moved.example/login']);
ldCheck($lrBlocked('moved') === [true, false], 'when what was listed is not where the code leads now, the current one is not blocked');
$lrSpelt = $lrSwapped('spelt');
dynamicQrSuspend($lrSpelt, ['type' => 'system', 'label' => 'link-safety check'], 'Listed.', $lrOptions + ['source' => 'link_safety', 'listedAddress' => 'http://www.NICE-spelt.example/#top']);
ldCheck($lrBlocked('spelt') === [true, true], 'another way of writing it counts as the same address');
$lrOther = $lrSwapped('other');
dynamicQrSuspend($lrOther, ['type' => 'system', 'label' => 'abuse reports'], 'Reports.', $lrOptions + ['source' => 'reports', 'listedAddress' => 'https://nice-other.example/']);
ldCheck($lrBlocked('other') === [true, false], 'a suspension because of reports still blocks only the reported ones');
// ⏳ The same from the waiting list: the link went live before its check.
$lrDora   = ldUser('dora');
$lrQueued = (int) $lrNew($lrDora, 'https://bad-queued.example/login')['row']['redirectID'];
lrReport($lrQueued);
dynamicQrChangeForOwner($lrDora, (string) lrRow($lrQueued)['redirectUUID'], ['destination_url' => 'https://nice-queued.example/'], $lrOptions);
linkCheckEnqueue($lrQueued, 'https://nice-queued.example/', 'change', null, true, $lrDora);
LinkServices::$harmful = ['https://nice-queued.example/'];
linkCheckProcessQueue($lrOptions);
LinkServices::$harmful = [];
ldCheck(lrRow($lrQueued)['suspendedAt'] !== null && $lrBlocked('queued') === [true, true], 'an address checked only after it went live is blocked too when it is listed');

// ==============================================================================
echo PHP_EOL . 'D. M2 and L2: telling Go2My.Link' . PHP_EOL;
$lrPaced = static function (array $lrLimits) use ($lrOptions): array {
    $lrMore = $lrOptions;
    $lrMore['go2mylink']['pace']         = true;
    $lrMore['go2mylink']['paceSettings'] = $lrLimits;
    return $lrMore;
};
$lrFill = static function (int $lrCalls): void {
    ldRun('UPDATE `tblGo2MyLinkCalls` SET `calledAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR)');
    for ($lrTurn = 0; $lrTurn < $lrCalls; $lrTurn++) {
        ldRun('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`) VALUES (UTC_TIMESTAMP(), 1)');
    }
};
$lrStops = [];
for ($lrTurn = 0; $lrTurn < 4; $lrTurn++) {
    $lrStops[] = lrVisitorLink('https://stop.example/' . $lrTurn);
}
$lrUnused = lrVisitorLink('https://unused.example/');
foreach ($lrStops as $lrStop) {
    webLinkStopByCode($lrStop['stop']);
}
webLinkEnd($lrUnused['id'], 'unused');
$lrDone = static function () use ($lrStops): int {
    $lrCount = 0;
    foreach ($lrStops as $lrStop) {
        if (lrRow($lrStop['id'])['endAppliedAt'] !== null) {
            $lrCount++;
        }
    }
    return $lrCount;
};
// 🔢 20 a minute: 3 for takedowns, 2 for stopped links, so members stop at 15.
$lrLimits = ['perMinute' => 20, 'priorityReserve' => 3, 'stopReserve' => 2, 'memberReserve' => 10, 'perDay' => 4500, 'priorityPerDay' => 250, 'stopPerDay' => 50];
$lrFill(15);
ldCheck(go2mylinkPaceTake('member', ['paceSettings' => $lrLimits])['reason'] === 'full' && go2mylinkPaceTake('background', ['paceSettings' => $lrLimits])['reason'] === 'full', 'a full minute: members and the jobs wait');
webLinkTidy($lrPaced($lrLimits));
ldCheck($lrDone() === 2 && lrRow($lrStops[2]['id'])['endTriedAt'] === null, 'two stopped links still get through, the rest wait without a lost try');
ldCheck(go2mylinkPaceTake('priority', ['paceSettings' => $lrLimits])['ok'] === true, '...and the takedowns\' calls are untouched');
$lrFill(15);
webLinkTidy($lrPaced(array_merge($lrLimits, ['stopReserve' => 0])));
ldCheck($lrDone() === 2, 'without the reserve they would wait');
// 📅 The day.
$lrFill(0);
$lrDay = ['perMinute' => 100, 'priorityReserve' => 5, 'stopReserve' => 2, 'memberReserve' => 10, 'perDay' => 1000, 'priorityPerDay' => 100, 'stopPerDay' => 20];
ldRun('DELETE FROM `tblGo2MyLinkCallHours`');
ldRun('INSERT INTO `tblGo2MyLinkCallHours` (`callHour`, `calls`, `priorityCalls`) VALUES (DATE_FORMAT(UTC_TIMESTAMP(), \'%Y-%m-%d %H:00:00\'), 880, 0)');
ldCheck(go2mylinkPaceTake('member', ['paceSettings' => $lrDay])['reason'] === 'day', 'the day\'s calls are used up for members');
webLinkTidy($lrPaced($lrDay));
ldCheck($lrDone() === 4 && lrRow($lrUnused['id'])['endAppliedAt'] === null, 'stopped links still get through; one that was never used waits');
ldRun('UPDATE `tblGo2MyLinkCallHours` SET `calls` = 900');
ldCheck(go2mylinkPaceTake('stop', ['paceSettings' => $lrDay])['reason'] === 'day' && go2mylinkPaceTake('priority', ['paceSettings' => $lrDay])['ok'] === true, 'they stop where the takedowns\' share begins');
ldRun('DELETE FROM `tblGo2MyLinkCallHours`');
webLinkTidy($lrOptions);

$lrLink = lrVisitorLink('https://refused.example/');
webLinkStopByCode($lrLink['stop']);
$lrSet = static function (string $lrSince, string $lrTried) use ($lrLink): void {
    ldRun('UPDATE `tblQRRedirects` SET `endRefusedSince` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $lrSince . '), `endTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $lrTried . ') WHERE `redirectID` = ?', 'i', [$lrLink['id']]);
    LinkServices::$requests = [];
};
$lrAskedNow = static function () use ($lrOptions): bool {
    webLinkTidy($lrOptions);
    return LinkServices::$requests !== [];
};
LinkServices::$modes = ['changeRefused'];
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endRefusedSince'] !== null, 'a clear refusal is noted');
$lrSet('20 HOUR', '11 MINUTE');
ldCheck($lrAskedNow(), 'in the first day it is asked again after ten minutes');
$lrSet('30 HOUR', '61 MINUTE');
ldCheck(!$lrAskedNow(), 'after a day of refusals the waits grow');
$lrSet('9 DAY', '361 MINUTE');
ldCheck($lrAskedNow() && lrRow($lrLink['id'])['endAppliedAt'] === null, '...to six hours at most');
$lrSet('9 DAY', '361 MINUTE');
LinkServices::$modes = ['tooMany'];
ldCheck($lrAskedNow() && lrRow($lrLink['id'])['endRefusedSince'] !== null, 'being told to wait changes nothing about that');
$lrSet('9 DAY', '361 MINUTE');
LinkServices::$modes = ['down'];
ldCheck($lrAskedNow() && lrRow($lrLink['id'])['endRefusedSince'] === null, 'when it is only out of reach, the ten minutes come back');
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE) WHERE `redirectID` = ?', 'i', [$lrLink['id']]);
LinkServices::$modes = ['changeIgnored'];
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endAppliedAt'] === null && lrRow($lrLink['id'])['lastSyncError'] === 'not_confirmed' && lrLeadsTo($lrLink['id']) === 'https://refused.example/', 'L2: "done" without our "not in use" page is not believed');
LinkServices::calm();
ldRun('UPDATE `tblQRRedirects` SET `endTriedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE) WHERE `redirectID` = ?', 'i', [$lrLink['id']]);
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endAppliedAt'] !== null && lrRow($lrLink['id'])['endRefusedSince'] === null && str_starts_with(lrLeadsTo($lrLink['id']), $lrNeutral), '...and it is settled once the page is shown');

// ==============================================================================
echo PHP_EOL . 'E. L1: stopped while its suspension is being lifted' . PHP_EOL;
$lrLink = lrVisitorLink('https://race.example/');
dynamicQrSuspend($lrLink['id'], $lrActor, 'A look.', $lrOptions);
LinkServices::$beforeChange = static function () use ($lrLink): void {
    webLinkStopByCode($lrLink['stop']);
    ldRun('UPDATE `tblQRRedirects` SET `endAppliedAt` = UTC_TIMESTAMP(), `endTriedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?', 'i', [$lrLink['id']]);
};
$lrLifted = dynamicQrRestore($lrLink['id'], $lrAdmin, 'Harmless.', $lrOptions);
$lrNow    = lrRow($lrLink['id']);
ldCheck($lrLifted['ok'] === true && str_contains($lrLifted['message'], 'at the same moment') && $lrNow['suspendedAt'] === null && $lrNow['endAppliedAt'] === null && $lrNow['endTriedAt'] === null, 'the lift notices, and the stop is to be sent again');
ldCheck($lrNow['destinationURL'] === '' && lrLeadsTo($lrLink['id']) === 'https://race.example/', '...its address is emptied here');
webLinkTidy($lrOptions);
ldCheck(lrRow($lrLink['id'])['endAppliedAt'] !== null && str_starts_with(lrLeadsTo($lrLink['id']), $lrNeutral), '...and the next minute\'s job leads it away for good');

// ==============================================================================
echo PHP_EOL . 'F. L3, L5 and L6' . PHP_EOL;
$lrSaid = static function (array $lrChange) use ($lrLink): string {
    $lrRow = array_merge(dynamicQrLoadTakedownRow($lrLink['id']), ['ownerUserID' => 1], $lrChange);
    $lrOut = dynamicQrSuspensionNotices($lrRow, 'https://QRmy.Link/x', 'why', 'by us', '', 'abuse@cuercode.invalid');
    return implode(' ', $lrOut['owner']['lines']) . ' | ' . implode(' ', array_filter($lrOut['abuse']['lines'], 'is_string'));
};
$lrText = $lrSaid(['destinationURL' => '']);
ldCheck(!str_contains($lrText, 'We keep') && !str_contains($lrText, 'a new code for the same website') && str_contains($lrText, 'had been removed by then'), 'L3: nothing is promised about an address that is gone');
$lrText = $lrSaid(['destinationURL' => 'https://race.example/']);
ldCheck(str_contains($lrText, 'We keep its web address') && str_contains($lrText, 'gets no new short link') && str_contains($lrText, 'a new code for the same website'), '...and it is said when it is held');
$lrText = $lrSaid(['destinationURL' => '', 'addressUnreadable' => true]);
ldCheck(str_contains($lrText, 'We keep its web address') && str_contains($lrText, 'not recognised yet') && !str_contains($lrText, 'gets no new short link'), '...or held but not readable');

requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyUserId' => $lrBen]);
$lrLink = lrVisitorLink('https://mine.example/');
ldCheck(webLinkAnswerForCode($lrLink['qr'])['destination'] === 'https://mine.example/', 'L5: the API shows where a working link leads');
lrReport($lrLink['id']);
webLinkEnd($lrLink['id'], 'owner_stopped');
$lrAnswer = webLinkAnswerForCode($lrLink['qr']);
ldCheck(lrRow($lrLink['id'])['destinationURL'] !== '' && $lrAnswer['destination'] === null && $lrAnswer['works'] === false, '...but not of an ended one, also while our team still holds it');
$lrExport = [];
foreach (webLinkMemberExportEach($lrBen) as $lrOne) {
    $lrExport[(string) $lrOne['uuid']] = $lrOne['destination'];
}
ldCheck($lrExport[(string) lrRow($lrLink['id'])['redirectUUID']] === 'https://mine.example/', '..."Download my data" gives it for as long as it is held');

$lrLink = (int) $lrNew($lrAnn, 'https://lost.example/')['row']['redirectID'];
dynamicQrSuspend($lrLink, $lrActor, 'A look.', $lrOptions);
ldRun('UPDATE `tblQRRedirects` SET `suspendedAddressHash` = NULL WHERE `redirectID` = ?', 'i', [$lrLink]);
ldRun('UPDATE `tblLinkAddresses` SET `addressText` = CONCAT(LEFT(`addressText`, CHAR_LENGTH(`addressText`) - 6), \'AAAAAA\') WHERE `redirectID` = ?', 'i', [$lrLink]);
linkAddressRemembered(null, true);
$lrLines = static function (): int {
    return (int) ldValue("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` LIKE '%could not be opened%'");
};
$lrBefore = $lrLines();
for ($lrTurn = 0; $lrTurn < 4; $lrTurn++) {
    webLinkFingerprintSuspended();
}
ldCheck($lrLines() - $lrBefore === 1, 'L6: four turns of the job write one line about an address that cannot be opened (' . ($lrLines() - $lrBefore) . ')');

foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lrFolder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $lrPath) {
    if ($lrPath->isDir()) {
        rmdir((string) $lrPath);
    } else {
        unlink((string) $lrPath);
    }
}
rmdir($lrFolder);
ldFinish($lrName);
