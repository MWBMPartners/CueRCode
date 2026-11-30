<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The member screens for dynamic codes (WP4d, #167)
 * ==============================================================================
 *
 * Path: tests/test_dynamic_qr_member.php
 *
 * Covers, without a database:
 *   1. Each state in plain words (working, switched off, suspended, being set
 *      up, waiting for our team, not made) and what each one allows.
 *   2. The scan total in plain words (decision 0033: the total only).
 *   3. The page's form dispatcher refuses bad input before anything is asked.
 *   4. The one picture step draws only a working code.
 *   5. Source checks for what cannot run here: the order of the protections
 *      (owner first, the CSRF token before any action, the picture gate before
 *      any file is read), and that every change goes through the API's own
 *      flows, so the page can never do what the API refuses.
 *   6. Upgrade 0010's shape.
 * The real-database behaviour is in tests/integration/dynamic_qr_real_mysql.php
 * section O (the real pages rendered in child processes).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (WP4d, #167)
 * @see         web/CueRCode.net/_functions/fn_dynamic_qr_member.php
 * @see         web/CueRCode.net/public_html/account/dynamic-codes/index.php
 */

requireFn('fn_auth.php'); // siteFormatDatabaseTime(), loaded by the site's start-up
requireFn('fn_dynamic_qr_member.php');

$dmSite = CUERCODE_SITE_ROOT;
$dmRead = static function (string $dmPath) use ($dmSite): string {
    return (string) file_get_contents($dmSite . str_replace('/', DIRECTORY_SEPARATOR, $dmPath));
};

/**
 * 🧱 A code row with sensible values, changed by $dmChanges.
 *
 * @param array<string, mixed> $dmChanges
 * @return array<string, mixed>
 */
function dmRow(array $dmChanges = []): array
{
    return array_merge([
        'redirectID' => 7, 'redirectUUID' => '6f1c2a54-3b9e-4c1d-8e2f-0a1b2c3d4e5f', 'shortCode' => 'Ab3dE9x', 'syncState' => 'active',
        'lastSyncError' => null, 'qrID' => null, 'ownerUserID' => 3, 'ownerOrgID' => null, 'destinationURL' => 'https://example.com/',
        'previousDestinationURL' => null, 'destinationUpdatedAt' => null, 'updatedByUserID' => null, 'isActive' => 1,
        'disabledReason' => null, 'suspendedAt' => null, 'suspendedByUserID' => null, 'scheduledStartAt' => null, 'expiresAt' => null,
        'isDualFunction' => 0, 'hitCount' => 0, 'createdAt' => '2026-11-29 10:00:00', 'updatedAt' => '2026-11-29 10:00:00',
    ], $dmChanges);
}

// ==============================================================================
// 1. Each state in plain words
// ==============================================================================
$dmPromise = 'We act on reports within one working day.';
$dmFacts = dynamicQrMemberStateFacts(dmRow(), $dmPromise, 'abuse@cuercode.net');
assertTrue($dmFacts['state'] === 'active' && $dmFacts['label'] === 'Working' && $dmFacts['mayChange'] && $dmFacts['mayPicture'], 'working: "Working", may be changed and its picture shown');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['isActive' => 0, 'disabledReason' => 'owner']), $dmPromise, 'abuse@cuercode.net');
assertTrue($dmFacts['state'] === 'switched_off' && $dmFacts['label'] === 'Switched off' && $dmFacts['mayChange'] && !$dmFacts['mayPicture'], 'switched off: may be switched back on or changed, but no picture is given out');
assertContains('still counts towards your limit', $dmFacts['explanation'], 'switched off: the member is told it still counts');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['suspendedAt' => '2026-11-29 11:00:00']), $dmPromise, 'abuse@cuercode.net');
assertTrue($dmFacts['state'] === 'suspended' && $dmFacts['label'] === 'Suspended' && !$dmFacts['mayChange'] && !$dmFacts['mayPicture'], 'suspended: nothing may be changed or drawn');
assertContains('email abuse@cuercode.net', $dmFacts['explanation'], 'suspended: says where to write');
assertContains($dmPromise, $dmFacts['explanation'], 'suspended: gives the takedown promise (decision 0034)');
assertContains('does not show the destination', $dmFacts['explanation'], 'suspended: says the neutral page hides the destination');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['disabledReason' => 'abuse', 'isActive' => 0]), $dmPromise, '');
assertTrue($dmFacts['state'] === 'suspended' && str_contains($dmFacts['explanation'], 'contact us'), 'switched off for abuse in the older way also reads as suspended; with no mailbox set it says "contact us"');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['syncState' => 'pending']), $dmPromise, '');
assertTrue($dmFacts['state'] === 'not_ready' && $dmFacts['label'] === 'Being set up' && !$dmFacts['mayChange'] && !$dmFacts['mayPicture'], 'waiting for the tidy step: "Being set up", nothing offered yet');
assertContains('make its picture here', $dmFacts['explanation'], 'being set up: says the picture can be made here once it works');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['syncState' => 'unconfirmed']), $dmPromise, '');
assertTrue($dmFacts['state'] === 'held' && $dmFacts['label'] === 'Waiting for our team' && !$dmFacts['mayChange'] && !$dmFacts['mayPicture'], 'held: "Waiting for our team", nothing offered');
$dmFacts = dynamicQrMemberStateFacts(dmRow(['syncState' => 'failed']), $dmPromise, '');
assertTrue($dmFacts['label'] === 'Not made' && !$dmFacts['mayChange'], 'failed: "Not made"');
foreach (['active', 'pending', 'unconfirmed', 'failed'] as $dmState) {
    $dmFacts = dynamicQrMemberStateFacts(dmRow(['syncState' => $dmState]), $dmPromise, '');
    assertTrue($dmFacts['label'] !== '' && $dmFacts['explanation'] !== '' && str_starts_with($dmFacts['badge'], 'text-bg-'), 'every state has a label (colour is never the only sign) and an explanation: ' . $dmState);
}

// ==============================================================================
// 2. The scan total (decision 0033)
// ==============================================================================
assertContains('Not counted yet', dynamicQrMemberScanText(dmRow()), 'no total yet: "Not counted yet"');
assertEquals('1 scan in total, counted 29 Nov 2026, 14:05.', dynamicQrMemberScanText(dmRow(['scanTotal' => '1', 'scanTotalAt' => '2026-11-29 14:05:00']), 'UTC'), 'one scan, with the time it was counted');
assertEquals('1,234 scans in total, counted 30 Nov 2026, 03:05.', dynamicQrMemberScanText(dmRow(['scanTotal' => 1234, 'scanTotalAt' => '2026-11-29 14:05:00']), 'Pacific/Auckland'), 'many scans, the stored UTC time shown in the site\'s zone');
assertEquals('0 scans in total.', dynamicQrMemberScanText(dmRow(['scanTotal' => 0, 'scanTotalAt' => 'yesterday']), 'UTC'), 'a time that is not a stored date is never guessed');

// ==============================================================================
// 3. The form dispatcher refuses bad input before asking anything
// ==============================================================================
$dmDid = dynamicQrMemberAction(3, ['action' => 'delete_everything']);
assertTrue($dmDid['success'] === false && $dmDid['errorCode'] === 'INVALID_REQUEST', 'an unknown action is refused');
$dmDid = dynamicQrMemberAction(3, ['action' => 'create', 'destination_url' => '   ']);
assertTrue($dmDid['success'] === false && $dmDid['errorCode'] === 'MISSING_FIELD', 'create with no address typed is refused before any flow runs');
$dmDid = dynamicQrMemberAction(3, ['action' => 'create', 'destination_url' => 'https://example.com/', 'picture_format' => 'exe']);
assertTrue($dmDid['success'] === false && $dmDid['errorCode'] === 'INVALID_FORMAT', 'create with a picture format not offered is refused before any flow runs');
$dmDid = dynamicQrMemberAction(3, ['action' => 'destination', 'uuid' => dmRow()['redirectUUID'], 'destination_url' => '']);
assertTrue($dmDid['success'] === false && $dmDid['errorCode'] === 'MISSING_FIELD', 'a change with no new address is refused');
$dmDid = dynamicQrMemberAction(3, ['action' => 'switch_off', 'uuid' => 'not-a-code']);
assertTrue($dmDid['success'] === false && $dmDid['text'] === 'That dynamic code could not be found.', 'a malformed code id reads exactly like an unknown code');
$dmDid = dynamicQrDrawPictureForOwner(3, 'not-a-code', 'png');
assertTrue($dmDid['ok'] === false && $dmDid['errorCode'] === 'NOT_FOUND', 'a picture for a malformed code id: not found');

// ==============================================================================
// 4. The one picture step draws only a working code
// ==============================================================================
foreach ([['isActive' => 0, 'disabledReason' => 'owner'], ['suspendedAt' => '2026-11-29 11:00:00'], ['syncState' => 'pending'], ['syncState' => 'unconfirmed'], ['shortCode' => 'api']] as $dmChange) {
    $dmDrawn = dynamicQrDrawPicture(dmRow($dmChange), ['format' => 'png']);
    assertFalse($dmDrawn['success'], 'dynamicQrDrawPicture() draws nothing for a code that is not working: ' . json_encode($dmChange));
}

// ==============================================================================
// 5. Source checks: the order of the protections
// ==============================================================================
$dmMember = $dmRead('_functions/fn_dynamic_qr_member.php');
$dmOwner  = substr($dmMember, (int) strpos($dmMember, 'function dynamicQrDrawPictureForOwner('));
$dmOwner  = substr($dmOwner, 0, (int) strpos($dmOwner, "\n}\n"));
$dmOwnerAt   = strpos($dmOwner, 'redirectIsWritableBy(');
$dmEmailAt   = strpos($dmOwner, 'dynamicQrAccountMayChangeCodes(');
$dmSwitchAt  = strpos($dmOwner, 'dynamicQrMasterSwitchOn()');
$dmPrintAt   = strpos($dmOwner, 'dynamicQrRowIsPrintable(');
$dmDrawAt    = strpos($dmOwner, 'dynamicQrDrawPicture(');
assertTrue($dmOwnerAt !== false && $dmEmailAt !== false && $dmSwitchAt !== false && $dmPrintAt !== false && $dmDrawAt !== false, 'the picture step checks the owner, the email, the switch and the state');
assertTrue($dmOwnerAt < $dmEmailAt && $dmEmailAt < $dmSwitchAt && $dmSwitchAt < $dmPrintAt && $dmPrintAt < $dmDrawAt, 'the picture step: owner first, then email, switch and working state, and only then the drawing');

$dmAction = substr($dmMember, (int) strpos($dmMember, 'function dynamicQrMemberAction('));
$dmAction = substr($dmAction, 0, (int) strpos($dmAction, "\n}\n"));
assertContains('createDynamicRedirectForOwner($userId, $destination, $options)', $dmAction, 'the page makes codes through the API\'s own create flow');
assertContains('dynamicQrChangeForOwner($userId, $uuid, $body, $options)', $dmAction, 'the page changes and switches codes through the API\'s own change flow');
assertFalse(str_contains($dmAction, 'UPDATE `tblQRRedirects`') || str_contains($dmAction, 'INSERT INTO'), 'the dispatcher never writes a code itself (so it can never skip a check the API makes)');
assertEquals(5, substr_count($dmMember, 'UPDATE `tblQRRedirects`'), 'the only writes to codes in this file are the scan total (two forms: with its window after upgrade 0025, #209 M2, and without before it) and, for decision 0050, the deletion mark, the switch-off mark and the switch-off try time (#190)');
$dmMemberCode = '';
foreach (token_get_all($dmMember) as $dmToken) {
    if (is_array($dmToken) && in_array($dmToken[0], [T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
    }
    if (is_array($dmToken)) {
        $dmMemberCode .= $dmToken[1];
    } else {
        $dmMemberCode .= $dmToken;
    }
}
assertFalse(str_contains($dmMemberCode, 'errorResponse(') || str_contains($dmMemberCode, 'successResponse('), 'nothing here calls a function that exits (comments aside)');

$dmApi = $dmRead('_functions/fn_api_redirects.php');
$dmOuter = substr($dmApi, (int) strpos($dmApi, 'function dynamicQrDrawPicture('));
$dmOuter = substr($dmOuter, 0, (int) strpos($dmOuter, "\n}\n"));
$dmDraw = substr($dmApi, (int) strpos($dmApi, 'function dynamicQrDrawPictureLocked('));
$dmDraw = substr($dmDraw, 0, (int) strpos($dmDraw, "\n}\n"));
$dmGrant  = strpos($dmDraw, "dynamicQrPayloadPermit('grant'");
$dmMake   = strpos($dmDraw, "generateQRCode('dynamic_url'");
$dmRevoke = strpos($dmDraw, "dynamicQrPayloadPermit('revoke'");
// 🔒 #190 Medium 1: the owner's lock first, then the code and the account
//    read again and found working, then the drawing, and the lock let go.
$dmLockAt      = strpos($dmOuter, 'acquireDynamicCodeLimitLock($ownerId)');
$dmPrintableAt = strpos($dmOuter, '!dynamicQrRowIsPrintable($fresh)');
$dmAccountAt   = strpos($dmOuter, '!dynamicQrOwnerMayActNow($ownerId)');
$dmLockedAt    = strpos($dmOuter, 'dynamicQrDrawPictureLocked($fresh, $customization)');
$dmReleaseAt   = strpos($dmOuter, 'releaseDynamicCodeLimitLock($ownerId)');
assertTrue($dmLockAt !== false && $dmPrintableAt !== false && $dmAccountAt !== false && $dmLockedAt !== false && $dmReleaseAt !== false
    && $dmLockAt < $dmPrintableAt && $dmPrintableAt < $dmLockedAt && $dmAccountAt < $dmLockedAt && $dmLockedAt < $dmReleaseAt && str_contains($dmOuter, 'finally'),
    'the picture step: the owner\'s lock, then the code and the account read again, then the drawing, and the lock let go in a finally (#190)');
assertTrue($dmGrant !== false && $dmMake !== false && $dmRevoke !== false && $dmGrant < $dmMake && $dmMake < $dmRevoke && str_contains($dmDraw, 'finally'), 'the drawing: permission granted, drawn, and taken back in a finally');
$dmGenerate = $dmRead('_functions/fn_api_generate.php');
$dmGenerateDynamic = substr($dmGenerate, (int) strpos($dmGenerate, 'function handleGenerateDynamic('));
$dmGenerateDynamic = substr($dmGenerateDynamic, 0, (int) strpos($dmGenerateDynamic, "\n}\n"));
assertTrue(str_contains($dmGenerateDynamic, "dynamicQrDrawPicture(\$codeRow, \$styleCheck['customization'])") && !str_contains($dmGenerateDynamic, "generateQRCode('dynamic_url'"), 'POST /generate draws through the same one picture step (from the checked style, decision 0054)');

$dmPreview = $dmRead('public_html/account/qr-preview/index.php');
$dmNeedsAt = strpos($dmPreview, 'if (dynamicQrPictureNeedsGate($row)) {');
$dmGateAt  = strpos($dmPreview, 'dynamicQrImageGate((int) $row[\'qrID\'], $callerUserId)');
$dmReadAt  = strpos($dmPreview, 'readfile(');
assertTrue($dmNeedsAt !== false && $dmGateAt !== false && $dmReadAt !== false && $dmNeedsAt < $dmGateAt && $dmGateAt < $dmReadAt, '/account/qr-preview/: a dynamic code\'s picture passes the same gate as /download before any file is read');
assertContains("if (!function_exists('dynamicQrPictureNeedsGate')) {\n    qrPreviewNotFound();", $dmPreview, '/account/qr-preview/: without the gate, nothing is given out');

$dmPage = $dmRead('public_html/account/dynamic-codes/index.php');
$dmCsrfAt   = strpos($dmPage, 'validateCSRFToken($dynamicPageToken)');
$dmActionAt = strpos($dmPage, 'dynamicQrMemberAction($dynamicPageUserId, $_POST)');
assertTrue($dmCsrfAt !== false && $dmActionAt !== false && $dmCsrfAt < $dmActionAt, 'the page checks the form token before any action');
assertContains("if (!function_exists('validateCSRFToken') || !validateCSRFToken(\$dynamicPageToken)) {", $dmPage, 'the page fails closed when the token check is missing');
assertContains('$dynamicPageUserId = (int) $dynamicPageUser[\'userID\'];', $dmPage, 'the page acts for the signed-in account only');
assertTrue(strpos($dmPage, "header('Location: /login/") < $dmCsrfAt, 'a visitor who is not signed in is sent to sign in before anything');
assertFalse(preg_match('/\$_(POST|GET|REQUEST)\[\'(user|owner)/i', $dmPage) === 1, 'no account number is ever read from the request');
assertFalse(str_contains($dmPage, '<table'), 'no tables');
assertEquals(substr_count($dmPage, '<form method="POST" action='), substr_count($dmPage, 'csrfField()'), 'every form posts with the form token');
assertEquals(0, preg_match_all('/<form(?![^>]*method="POST")/', $dmPage), 'every form is a POST form');
assertFalse(str_contains($dmPage, '<script'), 'the page needs no JavaScript');

$dmGenerator = $dmRead('public_html/index.php');
$dmCardAt = strpos($dmGenerator, 'id="qr-dynamic-card"');
assertTrue($dmCardAt !== false && strrpos(substr($dmGenerator, 0, $dmCardAt), '<?php if ($generatorDynamic !== null) { ?>') !== false, 'the generator\'s dynamic option is drawn only when $generatorDynamic is set');
assertContains("if (\$generatorUser !== null) {\n    require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';\n    if (dynamicQrMasterSwitchOn()) {", $dmGenerator, '...which is only for a signed-in member while the feature is on');
$dmAccount = $dmRead('public_html/account/index.php');
assertContains('if (dynamicQrMasterSwitchOn() || ($dynamicCodesHeld !== null && $dynamicCodesHeld > 0)) {', $dmAccount, 'the account page links to the codes only when switched on or the member has some');
$dmMonitor = $dmRead('_functions/fn_dynamic_qr_monitor.php');
assertContains("dynamicQrNoteScanTotal((int) \$row['redirectID'], (int) \$lookup['data']['clickCount'], (string) \$lookup['data']['clickCountSince']);", $dmMonitor, 'the daily comparison keeps each total it reads, with the window it counts (#209 M2)');

// ==============================================================================
// 6. Upgrade 0010
// ==============================================================================
$dmUpgrade = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0010_dynamic_code_scan_totals.php';
assertEquals('0010_dynamic_code_scan_totals', $dmUpgrade['key'], 'upgrade 0010 has its key');
$dmNames = [];
foreach ($dmUpgrade['steps'] as $dmStep) {
    $dmNames[] = $dmStep['type'] . ':' . $dmStep['name'];
    assertContains('`tblQRRedirects`', $dmStep['sql'], 'upgrade 0010 only adds to tblQRRedirects, names in back-quotes');
}
assertEquals(['add_column:scanTotal', 'add_column:scanTotalAt'], $dmNames, 'upgrade 0010 adds the two scan columns, nothing else');
