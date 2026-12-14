<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Dynamic codes held for an admin: the parts with no database (#209)
 * ==============================================================================
 *
 * Path: tests/test_held_codes.php
 *
 *   1. go2mylinkFoundLinkProblem(): when a link Go2My.Link's look-up found
 *      may be treated as CueRCode's working link - only with exactly our
 *      code, our QR id (now, or proved by an earlier answer), switched on, on
 *      the short address this site prints. A look-up naming ANOTHER QR id is
 *      never ours, whatever was believed before.
 *   2. When Go2My.Link's look-up gives short_url and qr_code_external_uuid
 *      (its issue #276), a lost create settles by itself (no admin needed).
 *   3. The words: why a code is held, what a look-up found, the member's
 *      explanation, and the reason an admin types.
 *   4. Source checks: the screen is for Global Admins only, every action
 *      needs a fresh password and the form token, "Confirm" is offered only
 *      after a proving look-up and looks again itself, "Mark as not made"
 *      sends a change only to a link proved ours, the audit names exist, the
 *      nav links the screen, and the daily email lists held codes.
 *
 * The database parts are proved by tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 * @see         web/CueRCode.net/_functions/fn_dynamic_qr_held.php
 */

requireFn('fn_dynamic_qr_held.php');
requireFn('fn_dynamic_qr_monitor.php');

// ==============================================================================
// ✅ Section 1: go2mylinkFoundLinkProblem()
// ==============================================================================
$hcUuid = '0b7c4f8e-1a2b-4c3d-8e9f-0a1b2c3d4e5f';
$hcBase = 'https://QRmy.Link';
$hcGood = ['shortCode' => 'Ab3dE9x', 'destinationUrl' => 'https://example.com/', 'isActive' => true, 'clickCount' => 4, 'shortUrl' => 'https://QRmy.Link/Ab3dE9x', 'qrUuid' => $hcUuid];
assertEquals('', go2mylinkFoundLinkProblem($hcGood, 'Ab3dE9x', $hcUuid, $hcBase), 'exactly our code, our QR id, switched on, our short address: usable');
assertEquals('', go2mylinkFoundLinkProblem(array_merge($hcGood, ['qrUuid' => strtoupper($hcUuid)]), 'Ab3dE9x', $hcUuid, $hcBase), 'the QR id is compared without regard to capitals');
assertEquals('code_mismatch', go2mylinkFoundLinkProblem(array_merge($hcGood, ['shortCode' => 'ab3de9x']), 'Ab3dE9x', $hcUuid, $hcBase, true), 'a code differing in capitals is never ours, even when proved before');
assertEquals('link_not_proven', go2mylinkFoundLinkProblem(array_merge($hcGood, ['qrUuid' => '']), 'Ab3dE9x', $hcUuid, $hcBase), 'no QR id in the look-up (today): not proved');
assertEquals('link_not_proven', go2mylinkFoundLinkProblem(array_merge($hcGood, ['qrUuid' => '11111111-2222-4333-8444-555555555555']), 'Ab3dE9x', $hcUuid, $hcBase), 'another QR id: not ours');
assertEquals('link_not_proven', go2mylinkFoundLinkProblem(array_merge($hcGood, ['qrUuid' => '11111111-2222-4333-8444-555555555555']), 'Ab3dE9x', $hcUuid, $hcBase, true), 'another QR id is never ours, whatever was believed before');
assertEquals('', go2mylinkFoundLinkProblem(array_merge($hcGood, ['qrUuid' => '']), 'Ab3dE9x', $hcUuid, $hcBase, true), 'no QR id, but proved by an earlier answer: the QR-id test is passed');
assertEquals('link_switched_off', go2mylinkFoundLinkProblem(array_merge($hcGood, ['isActive' => false]), 'Ab3dE9x', $hcUuid, $hcBase), 'switched off on Go2My.Link');
assertEquals('domain_unconfirmed', go2mylinkFoundLinkProblem(array_merge($hcGood, ['shortUrl' => '']), 'Ab3dE9x', $hcUuid, $hcBase), 'no short address in the look-up: the domain is not confirmed');
assertEquals('wrong_short_domain', go2mylinkFoundLinkProblem(array_merge($hcGood, ['shortUrl' => 'https://g2my.link/Ab3dE9x']), 'Ab3dE9x', $hcUuid, $hcBase), 'another short domain');
assertEquals('wrong_short_domain', go2mylinkFoundLinkProblem(array_merge($hcGood, ['shortUrl' => 'https://QRmy.Link/Ab3dE9x?x=1']), 'Ab3dE9x', $hcUuid, $hcBase), 'a short address with anything extra is not ours');

// ==============================================================================
// ✅ Section 2: with Go2My.Link's #276 done, a lost create settles by itself
// ==============================================================================
$hcSeen = [];
$hcLink = ['code' => 'Kq7pZ2m', 'destination' => 'https://example.com/menu'];
$hcTransport = static function (array $hcRequest, int $hcTimeout) use (&$hcSeen, $hcLink, $hcUuid): array {
    $hcSeen[] = $hcRequest['method'] . ' ' . substr((string) $hcRequest['url'], strlen('https://go2my.test/api/v1/'));
    if ($hcRequest['method'] === 'POST') {
        // ⏱️ The create's answer is lost (it was made).
        return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 28, 'tooLarge' => false, 'sent' => true];
    }
    $hcData = ['short_code' => $hcLink['code'], 'destination_url' => $hcLink['destination'], 'title' => null, 'is_active' => true, 'click_count' => 0,
               'click_count_since' => null, 'short_url' => 'https://QRmy.Link/' . $hcLink['code'], 'qr_code_external_uuid' => $hcUuid];
    return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['status' => 'success', 'data' => $hcData]), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
};
$hcOptions = ['settings' => ['apiBaseUrl' => 'https://go2my.test/api/v1', 'apiKey' => 'g2ml_UnitTest_' . str_repeat('k', 43), 'keyUnreadable' => false, 'timeout' => 2, 'shortLinkBase' => $hcBase, 'problem' => ''],
              'transport' => $hcTransport, 'logger' => static function (string $hcLine): void {
              }];
$hcMade = go2mylinkCreateLinkSafely(['redirectID' => 7, 'redirectUUID' => $hcUuid, 'destinationUrl' => $hcLink['destination'], 'shortCode' => $hcLink['code']], $hcOptions);
assertTrue($hcMade['ok'] === true && $hcMade['data']['recovered'] === true && go2mylinkSyncStateFor($hcMade) === 'active', 'a lost create, looked up with short_url and the QR id: working, not held');
assertEquals(['POST urls', 'GET urls/Kq7pZ2m'], $hcSeen, 'one create and one look-up; nothing changed (the destination already matched)');

// ==============================================================================
// ✅ Section 3: the words
// ==============================================================================
assertContains('cannot prove it made that link', dynamicQrHeldWhyWords('link_not_proven'), 'why held: link_not_proven in plain words');
assertContains('a short code of its own', dynamicQrHeldWhyWords('code_not_kept'), 'why held: code_not_kept in plain words');
assertContains('Look it up again', dynamicQrHeldWhyWords(''), 'why held: no reason recorded');
assertContains('You may confirm it', dynamicQrHeldResultWords('proved'), 'a proving look-up says the admin may confirm');
assertContains('mark it as not made', dynamicQrHeldResultWords('not_found'), 'nothing found: the admin may mark it as not made');
assertTrue(dynamicQrHeldReasonIsUsable('Checked on the dashboard') && !dynamicQrHeldReasonIsUsable('') && !dynamicQrHeldReasonIsUsable("two\nlines") && !dynamicQrHeldReasonIsUsable(str_repeat('x', 501)), 'an admin\'s reason: one line, 1 to 500 characters');
$hcFacts = dynamicQrMemberStateFacts(['syncState' => 'unconfirmed', 'isActive' => 1, 'disabledReason' => null, 'suspendedAt' => null, 'redirectUUID' => $hcUuid, 'shortCode' => 'Ab3dE9x',
    'destinationURL' => 'https://example.com/', 'previousDestinationURL' => null, 'destinationUpdatedAt' => null, 'createdAt' => '2026-11-30 10:00:00', 'updatedAt' => '2026-11-30 10:00:00'], 'We act within one working day.', 'abuse@cuercode.net');
assertTrue($hcFacts['state'] === 'held' && str_contains($hcFacts['explanation'], 'marked as not made') && str_contains($hcFacts['explanation'], 'email you'), 'the member is told what can happen to a held code, and that we will email them');

// ==============================================================================
// ✅ Section 4: source checks
// ==============================================================================
$hcPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'held-codes' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(strpos($hcPage, "requireGlobalAdminPage('/admin/held-codes/')") < strpos($hcPage, "require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_held.php'"), 'the page lets only a Global Admin in, before anything else is loaded');
assertContains('adminCheckPost($adminUser, true)', $hcPage, 'every action needs the form token, the same site and a fresh password');
assertTrue(substr_count($hcPage, 'csrfField()') === 3, 'each of the three forms carries the form token');
assertTrue(strpos($hcPage, '<?php if ($heldProved) { ?>') !== false && strpos($hcPage, '<?php if ($heldProved) { ?>') < strpos($hcPage, 'value="confirm"'), '"Confirm it exists" is offered only after a proving look-up');
assertContains("next=<?php echo rawurlencode('/admin/held-codes/'); ?>", $hcPage, 'unlocking comes back to this screen');
$hcSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_held.php');
$hcConfirm = substr($hcSource, (int) strpos($hcSource, 'function dynamicQrHeldConfirm('), 4000);
assertTrue(strpos($hcConfirm, 'dynamicQrHeldLookUp(') < strpos($hcConfirm, 'go2mylinkSettleFoundLink(') && strpos($hcConfirm, "CUERCODE_HELD_RESULT_PROVED") < strpos($hcConfirm, 'go2mylinkSettleFoundLink('), 'confirm looks up again and needs "proved" before it settles anything');
$hcNotMade = substr($hcSource, (int) strpos($hcSource, 'function dynamicQrHeldMarkNotMade('), 6000);
assertTrue(strpos($hcNotMade, "\$found['oursByQrId']") < strpos($hcNotMade, 'go2mylinkUpdateDestination('), 'mark as not made sends a change only to a link proved ours by its QR id');
foreach (['dynamic_code.held_check', 'dynamic_code.held_confirm', 'dynamic_code.held_not_made'] as $hcAction) {
    assertTrue(in_array($hcAction, adminAuditActionNames(), true) && str_contains($hcSource, "'" . $hcAction . "'"), 'audit action ' . $hcAction . ' is accepted and written');
}
assertContains("'held'     => ['Held dynamic codes', '/admin/held-codes/'", (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'admin_nav.php'), 'the admin menu links the screen');
$hcMonitor = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php');
assertContains('dynamicQrMonitorHeldSection()', substr($hcMonitor, (int) strpos($hcMonitor, 'function dynamicQrMonitorReport(')), 'the daily email has a section for held codes');
assertTrue(is_file(CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0023_held_dynamic_codes_checks.php'), 'upgrade 0023 exists (a new number; pushed upgrades are never edited)');
