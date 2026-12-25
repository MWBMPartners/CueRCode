<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Which codes get a short link (#27, #225)
 * ==============================================================================
 *
 * Path: tests/test_web_links.php
 *
 * The table in section 3 of .claude/plans/web-link-short-links-plan.md, row by
 * row, on the contents the real builders make (fn_qr_payloads.php). Nothing is
 * asked of Go2My.Link, Google or a database. Making, keeping, repeating and
 * ending links is tested by tests/integration/web_links_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

if (PHP_SAPI !== 'cli') {
    exit('Tests only.');
}

require_once CUERCODE_SITE_ROOT . '_functions' . DIRECTORY_SEPARATOR . 'fn_qr_payloads.php';
require_once CUERCODE_SITE_ROOT . '_functions' . DIRECTORY_SEPARATOR . 'fn_web_links.php';

/**
 * 🧭 Why a code made from this form holds no link ('' = it does get one).
 *
 * @param string               $wlType
 * @param array<string, mixed> $wlInput
 * @return string
 */
function wlReason(string $wlType, array $wlInput): string
{
    $wlPlan = webLinkPlan($wlType, buildQRPayload($wlType, $wlInput), 7);
    assertEquals($wlPlan['link'], $wlPlan['reason'] === '', $wlType . ': a reason is given exactly when there is no link');
    assertEquals($wlPlan['link'], $wlPlan['address'] !== '', $wlType . ': an address to send is given exactly when there is a link');
    return $wlPlan['reason'];
}

// ==============================================================================
// ✅ Codes that get a link
// ==============================================================================
foreach ([
    'url'                => ['url' => 'https://example.com/menu'],
    'pdf'                => ['url' => 'https://example.com/a.pdf'],
    'video'              => ['url' => 'https://example.com/a.mp4'],
    'mp3'                => ['url' => 'https://example.com/a.mp3'],
    'image'              => ['url' => 'https://example.com/a.png'],
    'youtube'            => ['url' => 'https://www.youtube.com/watch?v=abc'],
] as $wlType => $wlInput) {
    assertEquals('', wlReason($wlType, $wlInput), 'a "' . $wlType . '" code with a web address gets a link');
}
foreach (['appstore', 'facebook', 'facebook_messenger', 'linkedin', 'instagram', 'rating', 'paypal', 'deeplink'] as $wlType) {
    assertTrue(webLinkPlan($wlType, 'https://example.com/x', 7)['link'], 'a "' . $wlType . '" code that holds a web address gets a link');
}
assertEquals('', wlReason('url', ['url' => 'http://example.com/old']), 'an http:// address keeps working and gets a link');
assertEquals('', wlReason('text', ['text' => 'https://example.com/only']), 'a text code that is only a web address gets a link');
assertEquals('https://example.com/caf%C3%A9?a=1&b=2', webLinkPlan('url', 'https://EXAMPLE.com/café?a=1&b=2', 7)['address'], 'the address sent is written the way Go2My.Link takes it');

// ==============================================================================
// 🚫 Decision 0131: anything that is not an ordinary web address stays direct
// ==============================================================================
foreach ([
    'gs1_product', 'whatsapp', 'zoom', 'vcard', 'mecard', 'wifi', 'calendar', 'email', 'sms', 'phone', 'geo', 'bitcoin', 'dynamic_url', 'a_type_of_the_future', '',
] as $wlType) {
    assertEquals('not_a_web_address', webLinkPlan($wlType, 'https://example.com/x', 7)['reason'], 'a "' . $wlType . '" code is never shortened, whatever it holds');
}
foreach ([
    'two lines https://example.com/', "https://example.com/\nmore", 'https://example.com/ and more', 'mailto:a@example.com', 'tel:+441234', 'myapp://open/1',
    'ftp://example.com/', 'javascript:alert(1)', 'example.com', '',
] as $wlText) {
    foreach (['text', 'deeplink', 'url'] as $wlType) {
        assertEquals('not_a_web_address', webLinkPlan($wlType, $wlText, 7)['reason'], 'not a web address on its own, so it stays as it is: ' . $wlType . ' ' . json_encode($wlText));
    }
}
foreach ([
    'https://wa.me/441234567890?text=Hi', 'https://api.whatsapp.com/send?phone=44123', 'https://us02web.zoom.us/j/123?pwd=abc', 'https://zoom.us/j/123', 'https://ZOOM.US./j/123',
    'https://id.gs1.org/01/09506000134352', 'https://example.com/01/09506000134352/10/ABC', 'https://example.com/gtin/9506000134352',
    'https://acme.zoomgov.com/j/123?pwd=abc', 'https://zoom.us/wc/join/123?pwd=abc', 'https://zoom.us/wc/123/join', 'https://web.whatsapp.com/send?phone=44123',
    'https://example.com/00/106141412345678908', 'https://example.com/x/414/9506000134352', 'https://example.com/8018/106141412345678908', 'https://example.com/8003/09506000134352ABC-1',
    'https://example.com/253/9506000134352SER.1', 'https://example.com/01/96385074', 'https://id.gs1.org/8004/9506000134352ANYTHING',
] as $wlText) {
    assertEquals('not_a_web_address', webLinkPlan('url', $wlText, 7)['reason'], 'a WhatsApp, Zoom or product address typed as a web link stays direct: ' . $wlText);
}
foreach (['https://zoom.us/pricing', 'https://notzoom.us/j/123', 'https://example.com/01/menu', 'https://example.com/2026/01/123', 'https://zoomgov.com/pricing', 'https://notzoomgov.com/j/1', 'https://www.whatsapp.com/download',
    'https://news.example/2026/01/20260115', 'https://news.example/01/20261224/story', 'https://example.com/01/09506000134353', 'https://example.com/01/950600013', 'https://example.com/00/2026', 'https://example.com/414/seats', 'https://example.com/8004/room',
] as $wlText) {
    assertTrue(webLinkPlan('url', $wlText, 7)['link'], 'an ordinary page is not mistaken for one of those: ' . $wlText);
}

// ==============================================================================
// ↪️ Web addresses that stay direct, each with its own reason
// ==============================================================================
$wlDirect = [
    'https://example.com/' . str_repeat('a', 2100)          => 'address_too_long',
    'https://example.com/' . str_repeat('é', 900)           => 'address_too_long',
    'https://user:secret@example.com/'                      => 'address_has_sign_in',
    'https://192.168.1.10/printer'                          => 'address_not_public',
    'http://localhost/x'                                    => 'address_not_public',
    'http://printer.local/x'                                => 'address_not_public',
    'https://qrmy.link/Ab3dE9x'                             => 'already_short',
    'https://QRmy.Link/Ab3dE9x'                             => 'already_short',
    'https://go2my.link/abc'                                => 'already_short',
    'https://bit.ly/abc'                                    => 'other_short_link',
];
foreach ($wlDirect as $wlText => $wlWhy) {
    $wlPlan = webLinkPlan('url', $wlText, 7);
    assertEquals($wlWhy, $wlPlan['reason'], substr($wlText, 0, 50) . ' stays direct');
    assertTrue(webLinkReasonNote($wlPlan['reason']) !== '', '...and the person is told why (' . $wlWhy . ')');
    assertFalse(str_contains(json_encode($wlPlan) . webLinkReasonNote($wlPlan['reason']), 'secret'), '...without repeating the address');
}
assertEquals('', webLinkReasonNote('not_a_web_address'), 'nothing is said about a code that never held a web address');

// ==============================================================================
// 🧾 The answer, the sample and the switch
// ==============================================================================
assertEquals(['used' => true, 'url' => 'https://QRmy.Link/Ab', 'destination' => 'https://example.com/', 'reason' => null], webLinkAnswer('https://QRmy.Link/Ab', '', 'https://example.com/'), 'the answer for a code with a link');
assertEquals(['used' => false, 'url' => null, 'destination' => null, 'reason' => 'allowance_used'], webLinkAnswer('', 'allowance_used'), 'the answer for a direct code');
$wlSample = webLinkSampleAddress();
assertTrue(str_starts_with($wlSample, 'https://') && str_contains($wlSample, '/p/'), 'the preview holds our own "only a preview" page');
assertTrue(is_file(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'p' . DIRECTORY_SEPARATOR . 'index.php'), '...which exists');
assertFalse(webLinksSwitchOn(), 'short links are off until a Global Admin switches them on');
assertEquals(['state' => 'off'], webLinkStart('url', 'https://example.com/'), '...and nothing at all happens while they are off');
assertEquals(['print' => 'https://example.com/', 'answer' => null, 'note' => ''], webLinkPreview('url', 'https://example.com/'), '...in the preview too');
assertEquals([], webLinkBulkOptions([['type' => 'url', 'input' => ['url' => 'https://example.com/']]]), '...and in bulk requests');

// 🎟️ A stop code, however it is typed.
$wlStop = webLinkStopCodeHash('7KQM-2XWT-9BHD-RCFV-4NPS');
assertEquals(64, strlen($wlStop), 'a stop code is stored as a fingerprint');
assertEquals($wlStop, webLinkStopCodeHash(" 7kqm 2xwt9bhd-rcfv\t4nps "), 'small letters, spaces and missing dashes make no difference');
foreach (['', '7KQM-2XWT-9BHD-RCFV-4NP', '7KQM-2XWT-9BHD-RCFV-4NPS2', '0KQM-2XWT-9BHD-RCFV-4NPS', '7KQM-2XWT-9BHD-RCFV-4NP%'] as $wlTyped) {
    assertEquals('', webLinkStopCodeHash($wlTyped), 'not a stop code: "' . $wlTyped . '"');
}
assertTrue(webLinkPlan('url', 'https://example.com/x', null)['link'], 'a visitor without an account gets a short link too');
assertEquals('no account', linkRowOwnerWords(['ownerUserID' => null]), 'a code without an account is never called "account 0"');

// 🗑️ What somebody is told after deleting a code.
assertEquals('', webLinkDeletedNote(null), 'a code without a working short link: nothing about printed copies');
assertEquals('Printed copies keep working.', webLinkDeletedNote(false), 'the link goes on unless they asked to stop it');
assertEquals('Printed copies stop working within a few minutes.', webLinkDeletedNote(true), 'and says so when it was stopped');
// ☑️ The question is never ticked beforehand, on the page or in the API.
$wlAccountPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'account' . DIRECTORY_SEPARATOR . 'index.php');
assertEquals(2, substr_count($wlAccountPage, 'type="checkbox" name="stop_link" value="1"'), 'saved and unsaved codes both ask "also stop the printed code working?"');
assertTrue(preg_match('/name="stop_link"[^\n]*checked/', $wlAccountPage) !== 1, '...not ticked by default');

// 🚪 The test services can only be put in place from the command line.
$wlSource = (string) file_get_contents(CUERCODE_SITE_ROOT . '_functions' . DIRECTORY_SEPARATOR . 'fn_web_links.php');
assertContains("if (PHP_SAPI !== 'cli') {\n        return [];", $wlSource, 'a web request can never be given pretend services');
