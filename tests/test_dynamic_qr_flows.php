<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Dynamic QR create, change and switch-off rules (WP4c, #166)
 * ==============================================================================
 *
 * Path: tests/test_dynamic_qr_flows.php
 *
 * The parts of the dynamic-code flows that need no database, plus source
 * checks that the protections are wired where they must be. The database
 * flows themselves (the lock, the counting, the stand-in Go2My.Link, the
 * download gate, the admin screens) are proved by
 * tests/integration/dynamic_qr_real_mysql.php.
 *
 *   1. Which rows may ever be drawn as a QR picture ("active" only).
 *   2. Which rows are suspended (owner changes refused).
 *   3. Which accounts may make or change codes (active, confirmed email).
 *   4. Destinations on a short-link address are refused (a code must never
 *      send people on to another short link).
 *   5. The switched-off page address (lead choice L2).
 *   6. The one link-safety hook (#168).
 *   7. The change planner: what a PATCH means, what is sent to Go2My.Link.
 *   8. What the tidy step does with a look-up answer.
 *   9. Go2My.Link failures as plain member answers.
 *  10. The payload builder refuses unless the create flow allowed it.
 *  11. Source checks: the order of the create steps, the router passing the
 *      sign-in details, the download and save gates, the admin switch.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4c, #166)
 * @see         web/CueRCode.net/_functions/fn_redirects.php
 * @see         web/CueRCode.net/_functions/fn_api_redirects.php
 */

requireFn('fn_redirects.php');
requireFn('fn_go2mylink.php');

// ==============================================================================
// 🧰 A row as tblQRRedirects holds it, with one thing changed per case
// ==============================================================================
$dqRow = static function (array $dqChanges = []): array {
    return array_merge([
        'redirectID'             => 7,
        'redirectUUID'           => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890',
        'shortCode'              => 'Ab3dE9x',
        'syncState'              => 'active',
        'lastSyncError'          => null,
        'ownerUserID'            => 11,
        'ownerOrgID'             => null,
        'destinationURL'         => 'https://example.com/menu',
        'previousDestinationURL' => null,
        'isActive'               => 1,
        'disabledReason'         => null,
        'suspendedAt'            => null,
        'suspendedByUserID'      => null,
    ], $dqChanges);
};

// ==============================================================================
// ✅ Section 1: only "active" may ever be drawn
// ==============================================================================
assertTrue(function_exists('dynamicQrRowIsPrintable'), 'dynamicQrRowIsPrintable() exists');
if (function_exists('dynamicQrRowIsPrintable')) {
    assertTrue(dynamicQrRowIsPrintable($dqRow()), 'an active, switched-on, unsuspended row with a code may be drawn');
    foreach (['pending', 'unconfirmed', 'failed', 'unlinked', '', 'ACTIVE'] as $dqState) {
        assertFalse(dynamicQrRowIsPrintable($dqRow(['syncState' => $dqState])), 'a row in state "' . $dqState . '" is never drawn');
    }
    assertFalse(dynamicQrRowIsPrintable($dqRow(['isActive' => 0, 'disabledReason' => 'owner'])), 'a code its owner switched off is not drawn');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['isActive' => 0])), 'a switched-off code is not drawn even when no reason was stored (each check stands on its own)');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['disabledReason' => 'owner'])), 'a stored switched-off reason alone is enough to refuse');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['disabledReason' => 'abuse'])), 'a code suspended for abuse is not drawn');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['disabledReason' => 'admin'])), 'a code an admin switched off is not drawn');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['suspendedAt' => '2026-11-28 10:00:00'])), 'a code with a suspension time is not drawn');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['shortCode' => null])), 'a row with no short code is not drawn');
    assertFalse(dynamicQrRowIsPrintable($dqRow(['shortCode' => 'install'])), 'a row whose code Go2My.Link reserves is not drawn');
    assertTrue(dynamicQrRowIsPrintable($dqRow(['isActive' => '1'])), 'a string "1" from the database counts as switched on');
    assertFalse(dynamicQrRowIsPrintable([]), 'an empty row is not drawn');
}

// ==============================================================================
// ✅ Section 2: suspended
// ==============================================================================
assertTrue(function_exists('dynamicQrRowIsSuspended'), 'dynamicQrRowIsSuspended() exists');
if (function_exists('dynamicQrRowIsSuspended')) {
    assertFalse(dynamicQrRowIsSuspended($dqRow()), 'a normal code is not suspended');
    assertFalse(dynamicQrRowIsSuspended($dqRow(['isActive' => 0, 'disabledReason' => 'owner'])), 'a code its owner switched off is not suspended');
    assertTrue(dynamicQrRowIsSuspended($dqRow(['isActive' => 0, 'disabledReason' => 'abuse'])), 'abuse means suspended');
    assertTrue(dynamicQrRowIsSuspended($dqRow(['isActive' => 0, 'disabledReason' => 'admin'])), 'switched off by an admin means suspended');
    assertTrue(dynamicQrRowIsSuspended($dqRow(['suspendedAt' => '2026-11-28 10:00:00'])), 'a suspension time means suspended, whatever the other columns say');
}

// ==============================================================================
// ✅ Section 3: who may make or change codes
// ==============================================================================
assertTrue(function_exists('dynamicQrAccountMayChangeCodes'), 'dynamicQrAccountMayChangeCodes() exists');
if (function_exists('dynamicQrAccountMayChangeCodes')) {
    assertTrue(dynamicQrAccountMayChangeCodes(['status' => 'active', 'emailVerifiedAt' => '2026-11-01 09:00:00']), 'an active account with a confirmed email may');
    assertFalse(dynamicQrAccountMayChangeCodes(['status' => 'active', 'emailVerifiedAt' => null]), 'an unconfirmed email may not');
    assertFalse(dynamicQrAccountMayChangeCodes(['status' => 'active', 'emailVerifiedAt' => '']), 'an empty confirmation time may not');
    foreach (['pending', 'suspended', 'deleted', ''] as $dqStatus) {
        assertFalse(dynamicQrAccountMayChangeCodes(['status' => $dqStatus, 'emailVerifiedAt' => '2026-11-01 09:00:00']), 'an account that is "' . $dqStatus . '" may not');
    }
    assertFalse(dynamicQrAccountMayChangeCodes(null), 'no account (not signed in) may not');
}

// ==============================================================================
// ✅ Section 4: no destination on a short-link address
// ==============================================================================
foreach ([
    'https://qrmy.link/Ab3dE9x', 'https://QRmy.Link/other', 'https://alpha.qrmy.link/x', 'https://go2my.link/abc',
    'https://g2my.link/abc', 'https://www.g2my.link/abc', 'https://lnks.page/abc', 'https://qrmy.link',
] as $dqShortLink) {
    $dqCheck = validateRedirectDestination($dqShortLink);
    assertFalse($dqCheck['valid'], 'a destination on a short-link address is refused: ' . $dqShortLink);
    if (!$dqCheck['valid']) {
        assertContains('short link', (string) $dqCheck['error'], '...with a plain reason: ' . $dqShortLink);
    }
}
foreach (['https://example.com/menu', 'https://notqrmy.link/x', 'https://qrmy.link.example.com/x', 'https://cuercode.net/pricing/'] as $dqFine) {
    assertTrue(validateRedirectDestination($dqFine)['valid'], 'an ordinary destination is still accepted: ' . $dqFine);
}
assertTrue(validateRedirectDestination('https://short.example/x', ['short_link_hosts' => []])['valid'], 'the short-link list can be replaced by a caller (tests)');
assertFalse(validateRedirectDestination('https://short.example/x', ['short_link_hosts' => ['short.example']])['valid'], '...and a host on the given list is refused');

// 🔒 Round-seven review, Low 1 (#182): a trailing dot is the same website.
foreach (['https://qrmy.link./Ab3dE9x', 'https://alpha.qrmy.link./x', 'https://g2my.link./abc', 'https://QRmy.Link./other', 'https://cuercode.net./r/abc'] as $dqDotted) {
    assertFalse(validateRedirectDestination($dqDotted)['valid'], 'Low 1: a trailing dot does not get past the short-link and /r/ checks: ' . $dqDotted);
}
$dqCheck = validateRedirectDestination('https://example.com./menu');
assertTrue($dqCheck['valid'] && $dqCheck['normalized'] === 'https://example.com/menu', 'Low 1: an ordinary name with a trailing dot is stored without it');
foreach (['https://example..com/', 'https://.example.com/', 'https://example.com../'] as $dqEmptyPart) {
    assertFalse(validateRedirectDestination($dqEmptyPart)['valid'], 'Low 1: a name with an empty part is refused: ' . $dqEmptyPart);
}
assertEquals('qrmy.link', go2mylinkHostOf('https://QRmy.Link./x'), 'Low 1: go2mylinkHostOf() removes a trailing dot (decision 0030\'s live-domain check compares it)');

// 🔒 Round-seven review, Low 2 (#182): number-style and internal names.
foreach ([
    'https://2130706433/', 'https://0x7f000001/', 'https://127.1/', 'https://0177.0.0.1/', 'https://010.0.0.1/',
    'https://localhost/', 'https://localhost./', 'https://intranet/', 'https://metadata.google.internal/', 'https://printer.local/',
    'https://app.localhost/', 'https://router.home.arpa/', 'https://10.0.0.1.nip.io/', 'https://169.254.169.254./latest', 'https://127.0.0.1./',
    'https://ex%41mple.com/', 'https://exa!mple.com/',
] as $dqInternal) {
    assertFalse(validateRedirectDestination($dqInternal)['valid'], 'Low 2: refused: ' . $dqInternal);
}
foreach (['https://8.8.8.8/', 'https://123.example.com/', 'https://example.co.uk/', 'https://localhost.example.com/'] as $dqPublic) {
    assertTrue(validateRedirectDestination($dqPublic)['valid'], 'Low 2: still accepted: ' . $dqPublic);
}
requireFn('fn_admin_settings.php');
assertEquals(CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES, adminSettingsRefusedHostSuffixes(), 'Low 2: the admin address rule and the destination check use ONE list');

// 🔗 Round-seven review, Info 8 (#182): the printed short-link host is refused even when it is not on the built-in list.
assertFalse(validateRedirectDestination('https://links.example.org/x', ['extra_short_link_hosts' => ['links.example.org']])['valid'], 'Info 8: the configured short-link host is refused as a destination');
assertFalse(validateRedirectDestination('https://links.example.org./x', ['extra_short_link_hosts' => ['links.example.org.']])['valid'], 'Info 8: ...with or without a trailing dot');
assertTrue(validateRedirectDestination('https://links.example.org/x')['valid'], 'Info 8: ...and only because the caller added it');

// 🌐 #183 Low 1: "the same website" without a public-suffix list.
foreach ([['https://evil.example/a', 'https://evil.example/b'], ['https://www.evil.example/', 'https://evil.example/x'], ['https://shop.evil.example/', 'https://EVIL.example./'], ['https://evil.example/', 'https://a.b.evil.example/']] as $dqSame) {
    assertTrue(dynamicQrSameWebsite($dqSame[0], $dqSame[1]), 'Low 1: the same website: ' . $dqSame[0] . ' and ' . $dqSame[1]);
}
foreach ([['https://evil.example/', 'https://notevil.example/'], ['https://evil.example/', 'https://evil.example.org/'], ['https://a.example/', 'not a url']] as $dqNotSame) {
    assertFalse(dynamicQrSameWebsite($dqNotSame[0], $dqNotSame[1]), 'Low 1: not the same website: ' . $dqNotSame[0] . ' and ' . $dqNotSame[1]);
}

// 🧑‍🔧 Round-nine review, Medium 1: a change is only ever sent to a link proved ours.
assertTrue(dynamicQrRemoteLinkIsOurs(['syncState' => 'active', 'lastSyncError' => null]), 'an active code\'s link is ours');
foreach (['domain_unconfirmed', 'wrong_short_domain', 'link_switched_off'] as $dqProved) {
    assertTrue(dynamicQrRemoteLinkIsOurs(['syncState' => 'unconfirmed', 'lastSyncError' => $dqProved]), 'a held code whose QR id was checked first is ours: ' . $dqProved);
    assertEquals('', dynamicQrHeldLinkNote(['syncState' => 'unconfirmed', 'lastSyncError' => $dqProved, 'shortCode' => 'Ab3dE9x', 'redirectUUID' => 'u']), '...and needs no dashboard note: ' . $dqProved);
}
foreach (['link_not_proven', 'code_mismatch', 'already_linked', 'code_not_kept', 'timeout', null] as $dqUnproved) {
    assertFalse(dynamicQrRemoteLinkIsOurs(['syncState' => 'unconfirmed', 'lastSyncError' => $dqUnproved]), 'a held code whose link is NOT proved ours is never sent a change: ' . var_export($dqUnproved, true));
    assertContains('Go2My.Link dashboard', dynamicQrHeldLinkNote(['syncState' => 'unconfirmed', 'lastSyncError' => $dqUnproved, 'shortCode' => 'Ab3dE9x', 'redirectUUID' => 'u']), '...and it is flagged for an admin on the dashboard: ' . var_export($dqUnproved, true));
}
assertContains('under another short code', dynamicQrHeldLinkNote(['syncState' => 'unconfirmed', 'lastSyncError' => 'code_not_kept', 'shortCode' => 'Ab3dE9x', 'redirectUUID' => 'u']), 'code_not_kept: the note says the live link may be under another code');
foreach (['pending', 'failed', 'unlinked'] as $dqNone) {
    assertFalse(dynamicQrRemoteLinkIsOurs(['syncState' => $dqNone, 'lastSyncError' => null]), 'no link to send to: ' . $dqNone);
}

// 🔗 Decision 0049 (#183 Low 2): other companies' short-link services and
//    "redirect" addresses are refused, from a list a Global Admin edits.
$dqParsed = dynamicQrParseRefusedHostList("BIT.LY., https://T.co/ , www.Bücher.example\nGoogle.com/URL/, linkedin.com/redir, bit.ly");
assertTrue($dqParsed['ok'] && $dqParsed['entries'] === ['bit.ly', 't.co', 'www.xn--bcher-kva.example', 'google.com/url', 'linkedin.com/redir'], 'the list is read safely: capitals, a trailing dot, a typed https:// and a trailing slash are tidied, an internationalised name becomes its xn-- form, repeats go: ' . json_encode($dqParsed['entries']));
foreach (['bad host', 'a..b', '*.bit.ly', 'localhost', 'bit.ly/x?y=1', 'bit.ly:8080', 'https://', '-bad.example'] as $dqBadEntry) {
    $dqParsed = dynamicQrParseRefusedHostList('bit.ly, ' . $dqBadEntry);
    assertTrue(!$dqParsed['ok'] && $dqParsed['invalid'] !== [], 'a list entry that is not a website name (or name/path) is refused by name: ' . $dqBadEntry);
}
$dqList = dynamicQrParseRefusedHostList(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS);
assertTrue($dqList['ok'] && in_array('bit.ly', $dqList['entries'], true) && in_array('t.co', $dqList['entries'], true) && in_array('google.com/url', $dqList['entries'], true), 'the starting list (seeded by upgrade 0009) reads cleanly and holds the common services and google.com/url');
$dqMigration0009 = require CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0009_abuse_counting_and_monitoring.php';
// 🔗 #186 Low 3: the starting list is the 0009 seed plus the three entries upgrade 0012 appends.
requireFn('fn_migrations.php');
$dqMigration0012 = require CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0012_more_refused_short_link_services.php';
$dqSeeded0009 = substr(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS, 0, (int) strpos(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS, ', j.mp'));
assertContains("'dynamic_refused_link_hosts', '" . $dqSeeded0009 . "', 'string'", (string) $dqMigration0009['steps'][5]['sql'], 'upgrade 0009 seeded the starting list up to j.mp');
$dqAppended = '';
foreach ($dqMigration0012['steps'] as $dqStep0012) {
    assertTrue($dqStep0012['type'] === 'update_if_unchanged' && str_contains($dqStep0012['sql'], "`settingKey` = 'dynamic_refused_link_hosts'") && str_contains($dqStep0012['sql'], 'NOT REGEXP'), '#186 Low 3: each 0012 step only appends to the saved list, and only when the entry is missing: ' . $dqStep0012['label']);
    if (preg_match("/CONCAT\\(`settingValue`, '(, [^']+)'\\)/", $dqStep0012['sql'], $dqAppend) === 1) {
        $dqAppended .= $dqAppend[1];
    }
}
assertEquals(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS, $dqSeeded0009 . $dqAppended, '#186 Low 3: the 0009 seed with the 0012 additions is exactly the list the code falls back to');
assertTrue(migrationValidateDefinition($dqMigration0012, '0012_more_refused_short_link_services') === [], 'upgrade 0012 passes the upgrade checks: ' . json_encode(migrationValidateDefinition($dqMigration0012, '0012_more_refused_short_link_services')));
$dqParsedNew = dynamicQrParseRefusedHostList('Google.*/URL, www.google.*, j.mp');
assertTrue($dqParsedNew['ok'] && $dqParsedNew['entries'] === ['google.*/url', 'www.google.*', 'j.mp'], '#186 Low 3: the "any country" form name.* is read (lower case): ' . json_encode($dqParsedNew['entries']));
foreach (['*', '.*', 'google.*.*', 'goo*gle.com', 'google.*x', '*.google.*'] as $dqBadStar) {
    assertFalse(dynamicQrParseRefusedHostList($dqBadStar)['ok'], '#186 Low 3: a star anywhere but as the whole last part is refused: ' . $dqBadStar);
}
$dqRefusedNew = ['extra_short_link_hosts' => dynamicQrParseRefusedHostList(CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS)['entries']];
foreach (['https://google.co.uk/url?q=https://evil.example', 'https://www.google.de/url?q=x', 'https://www.google.com.au/url?q=x', 'https://images.google.co.jp/url?q=x', 'https://google.com/url;x?q=x', 'https://facebook.com/l.php?u=x', 'https://m.facebook.com/l.php?u=x', 'https://j.mp/abc', 'https://www.google.com/url;jsessionid=1?q=x'] as $dqShortNew) {
    $dqResult = validateRedirectDestination($dqShortNew, $dqRefusedNew);
    assertTrue(!$dqResult['valid'] && str_contains((string) $dqResult['error'], 'short link'), '#186 Low 3: refused with the starting list: ' . $dqShortNew);
}
foreach (['https://google.co.uk/maps', 'https://www.google.de/search?q=x', 'https://mygoogle.co.uk/url', 'https://facebook.com/somepage', 'https://jump.example/x', 'https://notj.mp.example/x'] as $dqFineNew) {
    assertTrue(validateRedirectDestination($dqFineNew, $dqRefusedNew)['valid'], '#186 Low 3: still accepted: ' . $dqFineNew);
}
assertTrue(dynamicQrHostMatchesRefusedName('google.com', 'google.*') && dynamicQrHostMatchesRefusedName('www.google.co.uk', 'google.*') && !dynamicQrHostMatchesRefusedName('google.a.b.c', 'google.*') && !dynamicQrHostMatchesRefusedName('notgoogle.com', 'google.*'), '#186 Low 3: "google.*" is google followed by one or two last parts, and names under those');
$dqRefused = ['extra_short_link_hosts' => ['bit.ly', 't.co', 'xn--bcher-kva.example', 'google.com/url', 'youtube.com/redirect']];
foreach (['https://bit.ly/3xYz', 'https://BIT.LY./3xYz', 'https://www.bit.ly/3xYz', 'https://t.co/abc', 'https://x.t.co/abc', 'https://bücher.example/', 'https://www.google.com/url?q=https://evil.example', 'https://google.com/URL?q=x', 'https://www.google.com/%75rl?q=x', 'https://www.google.com//url?q=x', 'https://www.google.com/x/../url?q=x', 'https://www.google.com/url/?q=x', 'https://youtube.com/redirect?q=x'] as $dqShort) {
    $dqResult = validateRedirectDestination($dqShort, $dqRefused);
    assertTrue(!$dqResult['valid'] && str_contains((string) $dqResult['error'], 'short link'), 'decision 0049: refused: ' . $dqShort);
}
foreach (['https://notbit.ly/x', 'https://bit.ly.example.com/x', 'https://www.google.com/search?q=x', 'https://www.google.com/urlshortener', 'https://google.co.uk/maps', 'https://youtube.com/watch?v=x'] as $dqNotShort) {
    assertTrue(validateRedirectDestination($dqNotShort, $dqRefused)['valid'], 'decision 0049: a look-alike or another page on the same site is still accepted: ' . $dqNotShort);
}

// ==============================================================================
// ✅ Section 5: the switched-off page (L2)
// ==============================================================================
assertTrue(function_exists('dynamicQrUnavailablePageUrl'), 'dynamicQrUnavailablePageUrl() exists');
if (function_exists('dynamicQrUnavailablePageUrl')) {
    assertEquals('https://cuercode.net/unavailable/?code=Ab3dE9x', dynamicQrUnavailablePageUrl('https://cuercode.net', 'Ab3dE9x'), 'the switched-off page is on the site, with the code');
    assertEquals('https://cuercode.net/unavailable/?code=Ab3dE9x', dynamicQrUnavailablePageUrl('https://cuercode.net/', 'Ab3dE9x'), 'a trailing slash on the site address is not doubled');
    assertEquals('', dynamicQrUnavailablePageUrl('', 'Ab3dE9x'), 'no site address: no page (switching off is then refused)');
    assertEquals('', dynamicQrUnavailablePageUrl('http://cuercode.net', 'Ab3dE9x'), 'only an https site address is used');
    assertEquals('', dynamicQrUnavailablePageUrl('https://cuercode.net', 'bad code!'), 'a code outside Go2My.Link\'s pattern gives no page');
}

// ==============================================================================
// ✅ Section 6: the one link-safety hook (#168)
// ==============================================================================
assertTrue(function_exists('dynamicQrCheckDestinationSafety'), 'dynamicQrCheckDestinationSafety() exists (the single hook #168 fills in)');
if (function_exists('dynamicQrCheckDestinationSafety')) {
    // 🛡️ #168, #183 Medium 3: with no Web Risk key saved (as in every test),
    //    the hook REFUSES the destination (decision 0029 rules out dynamic
    //    codes with no automatic check), says why, and sends nothing to
    //    Google. (tests/test_url_reputation.php proves the check itself.)
    $dqSafe = dynamicQrCheckDestinationSafety('https://example.com/menu', 'create');
    assertTrue($dqSafe['allowed'] === false && $dqSafe['verdict'] === 'unchecked' && $dqSafe['reason'] === 'not_configured' && $dqSafe['httpCode'] === 503 && $dqSafe['errorCode'] === 'LINK_SAFETY_UNAVAILABLE', '#183: with no key saved the hook refuses the destination: 503 LINK_SAFETY_UNAVAILABLE (not_configured)');
}

// ==============================================================================
// ✅ Section 7: the change planner
// ==============================================================================
$dqContext = ['allowHttp' => false, 'offPageUrl' => 'https://cuercode.net/unavailable/?code=Ab3dE9x'];
assertTrue(function_exists('dynamicQrPlanChange'), 'dynamicQrPlanChange() exists');
if (function_exists('dynamicQrPlanChange')) {
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'https://example.com/new'], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['remoteTarget'] === 'https://example.com/new' && $dqPlan['destinationChanged'] && !$dqPlan['activeChanged'], 'a new destination on a switched-on code is sent to Go2My.Link');
    assertEquals('https://example.com/new', $dqPlan['checkDestination'], '...and goes through the link-safety hook');

    // 🧭 Round-nine review, Low 1: out of step, the same request is still sent.
    $dqSame = (string) $dqRow()['destinationURL'];
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => $dqSame], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['nothing'] === true && $dqPlan['remoteTarget'] === null, 'in step: asking for the saved destination again is "nothing changed", nothing sent');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => $dqSame], $dqContext + ['forceRemote' => true]);
    assertTrue($dqPlan['ok'] && $dqPlan['nothing'] === false && $dqPlan['remoteTarget'] === $dqSame && $dqPlan['checkDestination'] === $dqSame, 'round-nine Low 1: out of step, the same request is SENT to Go2My.Link (and checked), never "nothing changed"');
    requireFn('fn_api_redirects.php');
    assertTrue(dynamicQrRowIsOutOfStep(['lastSyncError' => 'local_save_failed']) && dynamicQrRowIsOutOfStep(['lastSyncError' => 'change_unconfirmed']) && !dynamicQrRowIsOutOfStep(['lastSyncError' => 'timeout']) && !dynamicQrRowIsOutOfStep([]), '...out of step means a change not saved here, or one whose answer was lost');

    $dqPlan = dynamicQrPlanChange($dqRow(), ['active' => false], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['remoteTarget'] === $dqContext['offPageUrl'] && $dqPlan['newActive'] === false, 'switching off points the link at the switched-off page (L2)');
    assertEquals('', $dqPlan['checkDestination'], '...which needs no link-safety check');

    $dqOff = $dqRow(['isActive' => 0, 'disabledReason' => 'owner']);
    $dqPlan = dynamicQrPlanChange($dqOff, ['active' => true], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['remoteTarget'] === 'https://example.com/menu' && $dqPlan['newActive'] === true, 'switching on points the link back at the saved destination');
    assertEquals('https://example.com/menu', $dqPlan['checkDestination'], '...which is checked again before it goes live');

    $dqPlan = dynamicQrPlanChange($dqOff, ['destination_url' => 'https://example.com/later'], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['remoteTarget'] === null && $dqPlan['destinationChanged'], 'a new destination while switched off is saved here only; the link keeps showing the switched-off page');
    assertEquals('https://example.com/later', $dqPlan['checkDestination'], '...and is still checked (every destination change goes through the hook)');

    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'https://example.com/menu', 'active' => true], $dqContext);
    assertTrue($dqPlan['ok'] && $dqPlan['nothing'] === true && $dqPlan['remoteTarget'] === null, 'sending what is already there changes nothing and calls nobody');

    $dqPlan = dynamicQrPlanChange($dqRow(['disabledReason' => 'abuse', 'isActive' => 0]), ['destination_url' => 'https://example.com/new'], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['httpCode'] === 409 && $dqPlan['errorCode'] === 'REDIRECT_SUSPENDED', 'a suspended code refuses every owner change (409)');
    $dqPlan = dynamicQrPlanChange($dqRow(['suspendedAt' => '2026-11-28 10:00:00']), ['active' => true], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['errorCode'] === 'REDIRECT_SUSPENDED', '...including switching it back on');

    foreach (['pending', 'unconfirmed', 'failed', 'unlinked'] as $dqState) {
        $dqPlan = dynamicQrPlanChange($dqRow(['syncState' => $dqState]), ['destination_url' => 'https://example.com/new'], $dqContext);
        assertTrue(!$dqPlan['ok'] && $dqPlan['httpCode'] === 409 && $dqPlan['errorCode'] === 'REDIRECT_NOT_READY', 'a code in state "' . $dqState . '" cannot be changed (409 REDIRECT_NOT_READY)');
    }

    $dqPlan = dynamicQrPlanChange($dqRow(), [], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['httpCode'] === 400 && $dqPlan['errorCode'] === 'NO_FIELDS', 'nothing to change: 400 NO_FIELDS');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 42], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['errorCode'] === 'INVALID_DESTINATION', 'a destination that is not text: 400 INVALID_DESTINATION');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'https://10.0.0.1/admin'], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['errorCode'] === 'INVALID_DESTINATION', 'a private address: 400 INVALID_DESTINATION');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'https://qrmy.link/Zz9yY8x'], $dqContext);
    assertTrue(!$dqPlan['ok'] && $dqPlan['errorCode'] === 'INVALID_DESTINATION', 'another short link: 400 INVALID_DESTINATION');
    foreach (['false', 0, 1, 'yes', null] as $dqNotBool) {
        $dqPlan = dynamicQrPlanChange($dqRow(), ['active' => $dqNotBool], $dqContext);
        assertTrue(!$dqPlan['ok'] && $dqPlan['httpCode'] === 400 && $dqPlan['errorCode'] === 'INVALID_ACTIVE', '"active" must be true or false, not ' . var_export($dqNotBool, true));
    }
    $dqPlan = dynamicQrPlanChange($dqRow(), ['active' => false], ['allowHttp' => false, 'offPageUrl' => '']);
    assertTrue(!$dqPlan['ok'] && $dqPlan['httpCode'] === 503 && $dqPlan['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE', 'switching off without a site address to point at is refused, nothing is sent');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'http://example.com/'], $dqContext);
    assertFalse($dqPlan['ok'], 'http is refused unless the setting allows it');
    $dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'http://example.com/'], ['allowHttp' => true, 'offPageUrl' => $dqContext['offPageUrl']]);
    assertTrue($dqPlan['ok'], '...and accepted when it does');
}

// ==============================================================================
// ✅ Section 8: the tidy step's decision
// ==============================================================================
assertTrue(function_exists('dynamicQrTidyActionFor'), 'dynamicQrTidyActionFor() exists');
if (function_exists('dynamicQrTidyActionFor')) {
    assertEquals('recover', dynamicQrTidyActionFor(go2mylinkSuccess(['shortCode' => 'Ab3dE9x'], 200)), 'Go2My.Link has the link: settle it with the safe create (never a blind retry)');
    assertEquals('failed', dynamicQrTidyActionFor(go2mylinkFailure('not_found', false)), 'Go2My.Link has no such link: nothing was made, so it stops counting');
    foreach (['timeout', 'unreachable', 'unavailable', 'rate_limited', 'auth_failed', 'bad_reply', 'not_configured'] as $dqReason) {
        assertEquals('wait', dynamicQrTidyActionFor(go2mylinkFailure($dqReason, false)), 'a look-up that could not answer (' . $dqReason . ') leaves it waiting, still counted');
    }
}

// ==============================================================================
// ✅ Section 9: Go2My.Link failures as member answers
// ==============================================================================
assertTrue(function_exists('dynamicQrServiceErrorFacts'), 'dynamicQrServiceErrorFacts() exists');
if (function_exists('dynamicQrServiceErrorFacts')) {
    $dqFacts = dynamicQrServiceErrorFacts(go2mylinkFailure('rate_limited', false, ['retryAfter' => 60]));
    assertTrue($dqFacts['httpCode'] === 429 && $dqFacts['errorCode'] === 'LINK_SERVICE_BUSY' && $dqFacts['retryAfter'] === 60, 'Go2My.Link busy: 429 LINK_SERVICE_BUSY with its wait');
    $dqFacts = dynamicQrServiceErrorFacts(go2mylinkFailure('rejected', false));
    assertTrue($dqFacts['httpCode'] === 422 && $dqFacts['errorCode'] === 'LINK_SERVICE_REJECTED', 'Go2My.Link refused the destination: 422 LINK_SERVICE_REJECTED');
    $dqFacts = dynamicQrServiceErrorFacts(go2mylinkFailure('timeout', true));
    assertTrue($dqFacts['httpCode'] === 503 && $dqFacts['errorCode'] === 'LINK_NOT_CONFIRMED', 'an answer that was lost: 503 LINK_NOT_CONFIRMED');
    foreach (['unreachable', 'unavailable', 'auth_failed', 'integration_off', 'tls_failed', 'not_found', 'already_linked', 'bad_reply', 'code_taken'] as $dqReason) {
        $dqFacts = dynamicQrServiceErrorFacts(go2mylinkFailure($dqReason, false));
        assertTrue($dqFacts['httpCode'] === 503 && $dqFacts['errorCode'] === 'LINK_SERVICE_UNAVAILABLE', $dqReason . ': 503 LINK_SERVICE_UNAVAILABLE ("try again later")');
        assertFalse(str_contains($dqFacts['message'], 'Go2My.Link status'), $dqReason . ': the member never sees the admin wording');
    }
    $dqFacts = dynamicQrServiceErrorFacts(go2mylinkFailure('domain_unconfirmed', false, ['remoteExists' => true]));
    assertTrue($dqFacts['httpCode'] === 503 && $dqFacts['errorCode'] === 'LINK_NOT_CONFIRMED', 'a link that exists but cannot be confirmed: 503 LINK_NOT_CONFIRMED (held for an admin)');
}

// ==============================================================================
// ✅ Section 10: the payload builder only draws what the create flow allowed
// ==============================================================================
requireFn('fn_qr_payloads.php');
assertTrue(function_exists('dynamicQrPayloadPermit'), 'dynamicQrPayloadPermit() exists');
$dqUuid = 'a1b2c3d4-e5f6-4890-abcd-ef1234567890';
assertThrows(
    static function () use ($dqUuid): void {
        buildPayload_dynamic_url(['redirect_uuid' => $dqUuid]);
    },
    'typed-in details can never draw a dynamic code (generate, preview, bulk, the no-JavaScript form)',
    \InvalidArgumentException::class
);
assertThrows(
    static function (): void {
        buildQRPayload('dynamic_url', ['redirect_uuid' => 'a1b2c3d4-e5f6-4890-abcd-ef1234567890']);
    },
    '...the same through buildQRPayload(), which every route uses',
    \InvalidArgumentException::class
);
if (function_exists('dynamicQrPayloadPermit')) {
    assertFalse(dynamicQrPayloadPermit('check', $dqUuid), 'no permission is held at the start');
    assertTrue(dynamicQrPayloadPermit('grant', $dqUuid), 'the create flow can grant one for its own code');
    assertTrue(dynamicQrPayloadPermit('check', $dqUuid), '...which is then held');
    assertFalse(dynamicQrPayloadPermit('check', 'b2c3d4e5-f6a7-4901-bcde-f12345678901'), '...for that code only');
    assertThrows(
        static function () use ($dqUuid): void {
            buildPayload_dynamic_url(['redirect_uuid' => $dqUuid]);
        },
        'with permission but no database, the code is still not drawn (its state cannot be read)',
        \InvalidArgumentException::class
    );
    dynamicQrPayloadPermit('revoke', $dqUuid);
    assertFalse(dynamicQrPayloadPermit('check', $dqUuid), 'the permission is taken back afterwards');
    assertFalse(dynamicQrPayloadPermit('grant', 'not-a-uuid'), 'nothing is granted for something that is not a code id');
}

// ==============================================================================
// ✅ Section 11: source checks - where the protections are wired
// ==============================================================================
$dqApi = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
$dqCode = (string) preg_replace('#//[^\n]*#', '', (string) preg_replace('#/\*.*?\*/#s', '', $dqApi));

// 📌 One function's body: from its signature to the next "function ".
$dqBody = static function (string $dqSource, string $dqName): string {
    $dqStart = strpos($dqSource, 'function ' . $dqName . '(');
    if ($dqStart === false) {
        return '';
    }
    $dqNext = strpos($dqSource, "\nfunction ", $dqStart + 10);
    if ($dqNext === false) {
        $dqNext = strlen($dqSource);
    }
    return substr($dqSource, $dqStart, $dqNext - $dqStart);
};
$dqInOrder = static function (string $dqText, array $dqNeedles, string $dqWhere): void {
    $dqLast = -1;
    foreach ($dqNeedles as $dqStep => $dqNeedle) {
        $dqPos = strpos($dqText, $dqNeedle);
        assertTrue($dqPos !== false && $dqPos > $dqLast, $dqWhere . ', in order: ' . $dqStep);
        if ($dqPos !== false) {
            $dqLast = $dqPos;
        }
    }
};

// 🌐 #185: steps 6-7 (Go2My.Link and the state) are one helper the create
//    flow calls, shared with the queue job for a code that waited for its check.
$dqCreate = $dqBody($dqCode, 'createDynamicRedirectForOwner') . $dqBody($dqCode, 'dynamicQrCreateOnGo2MyLink');
assertTrue($dqCreate !== '', 'the create flow is in fn_api_redirects.php');
assertContains('dynamicQrCreateOnGo2MyLink($row, $destination, $safety, $go2Options)', $dqBody($dqCode, 'createDynamicRedirectForOwner'), '#185: the create flow makes the link through the one shared helper');
$dqCreateOnly = $dqBody($dqCode, 'createDynamicRedirectForOwner');
assertTrue(strpos($dqCreateOnly, 'if ($waitForCheck) {') !== false && strpos($dqCreateOnly, 'if ($waitForCheck) {') < strpos($dqCreateOnly, 'dynamicQrCreateOnGo2MyLink('), '#185: a code waiting for its check returns BEFORE anything is sent to Go2My.Link');
$dqInOrder($dqCreate, [
    'account check'           => 'dynamicQrAccountMayChangeCodes(',
    'master switch'           => 'dynamicQrMasterSwitchOn(',
    'destination check'       => 'validateRedirectDestination(',
    'safety hook'             => 'dynamicQrCheckDestinationSafety(',
    'lock'                    => 'acquireDynamicCodeLimitLock(',
    'feature, limit and row'  => 'dynamicQrReserveRow(',
    'release (in finally)'    => 'releaseDynamicCodeLimitLock(',
    'Go2My.Link'              => 'go2mylinkCreateLinkSafely(',
    'state saved'             => 'go2mylinkSyncStateFor(',
], 'create');
assertTrue(preg_match('/finally\s*\{\s*releaseDynamicCodeLimitLock\(/', $dqCreate) === 1, 'create: the lock is let go in a finally block');
assertContains("\$result['outcomeUnknown'] === true || \$attempt === CUERCODE_DYNAMIC_MAX_CODE_ATTEMPTS", $dqCreate, 'Codex 3: a "code taken" whose outcome is not known never draws a new code');
assertFalse(str_contains($dqCreate, 'errorResponse(') || str_contains($dqCreate, 'successResponse('), 'the create flow never calls a function that exits (its lock is always let go)');

$dqReserve = $dqBody($dqCode, 'dynamicQrReserveRow');
// 🧩 #209 L5: the feature and limit refusals are shared helpers (also used,
//    without the lock, before the link-safety check spends anything).
$dqInOrder($dqReserve, [
    'feature'     => 'dynamicQrFeatureRefusal($ownerUserId)',
    'limit'       => "limitFor('dynamic_codes'",
    'count'       => 'dynamicQrCountHeldCodes(',
    'decision'    => 'dynamicQrLimitRefusal($held, $limit)',
    'pending row' => "\$state = 'pending';",
    'insert'      => 'INSERT INTO `tblQRRedirects`',
], 'reserve (under the lock)');
assertContains("featureEnabled('dynamic_qr'", $dqBody($dqCode, 'dynamicQrFeatureRefusal'), 'the feature refusal asks the plan');
assertContains('evaluateDynamicCodeQuota(', $dqBody($dqCode, 'dynamicQrLimitRefusal'), 'the limit refusal uses the quota rule');
assertFalse(str_contains($dqReserve, 'go2mylink') && !str_contains($dqReserve, 'go2mylinkGenerateShortCode('), 'reserve: Go2My.Link is never called while the lock is held');
assertEquals(1, substr_count($dqCode, 'dynamicQrReserveRow(') - substr_count($dqCode, 'function dynamicQrReserveRow('), 'the reserve step has one caller: the create flow, inside the lock');
assertContains("`syncState` <> 'failed'", $dqBody($dqCode, 'dynamicQrCountHeldCodes'), 'count: every code counts except one Go2My.Link made nothing for');

$dqChange = $dqBody($dqCode, 'dynamicQrChangeForOwner') . $dqBody($dqCode, 'dynamicQrApplyChange');
assertTrue($dqChange !== '', 'the change flow is in fn_api_redirects.php');
if ($dqChange !== '') {
    $dqOwner  = strpos($dqChange, 'redirectIsWritableBy(');
    $dqPlanAt = strpos($dqChange, 'dynamicQrPlanChange(');
    $dqHook   = strpos($dqChange, 'dynamicQrCheckDestinationSafety(');
    $dqRemote = strpos($dqChange, 'go2mylinkUpdateDestination(');
    // 🏷️ The body is read without comments, and so without the kind of link.
    $dqLocal  = false;
    if (preg_match('/UPDATE `tblQRRedirects`\s+SET/', $dqChange, $dqLocalAt, PREG_OFFSET_CAPTURE) === 1) {
        $dqLocal = $dqLocalAt[0][1];
    }
    assertTrue($dqOwner !== false && $dqPlanAt !== false && $dqOwner < $dqPlanAt, 'change: ownership is checked before anything in the request is read');
    assertTrue($dqHook !== false && $dqRemote !== false && $dqHook < $dqRemote, 'change: the link-safety hook runs before Go2My.Link is called');
    assertTrue($dqRemote !== false && $dqLocal !== false && $dqRemote < $dqLocal, 'change: Go2My.Link is changed FIRST, then the row here');
    assertTrue(str_contains($dqChange, 'acquireDynamicCodeLimitLock(') && str_contains($dqChange, 'releaseDynamicCodeLimitLock('), 'change: runs under the same per-person lock (two changes at once cannot cross)');
    assertFalse(str_contains($dqChange, 'errorResponse(') || str_contains($dqChange, 'successResponse('), 'the change flow never calls a function that exits');
}
assertEquals(2, substr_count($dqCode, 'dynamicQrCheckDestinationSafety('), 'the link-safety hook is called in exactly two places: create and change');
assertContains("'extra_short_link_hosts' => dynamicQrRefusedDestinationHosts()", $dqCreate, 'Info 8, decision 0049: the create check refuses the printed short-link host and the refused services');
assertContains("'shortLinkHosts' => dynamicQrRefusedDestinationHosts()", $dqChange, 'Info 8, decision 0049: the change check refuses them too');
assertTrue(substr_count($dqCode, "'httpCode' => 404, 'errorCode' => 'NOT_FOUND'") >= 3, 'other people\'s codes answer 404 NOT_FOUND (change flow, its re-read under the lock, and the image gate)');

$dqGenerate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
assertContains('function handleGenerate(array $requestData, array $auth = []): void', $dqGenerate, 'handleGenerate() receives the sign-in details');
assertContains('createDynamicRedirectForOwner(', $dqGenerate, 'handleGenerate() makes dynamic codes through the one create flow');
$dqRouter = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php');
assertContains('handleGenerate($requestBody, $auth);', $dqRouter, 'the router passes the sign-in details to handleGenerate()');

$dqDownload = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_download.php');
$dqGatePos  = strpos($dqDownload, 'dynamicQrImageGate(');
// 🖼️ #210 (decision 0080): the file is found by the one resolver, uploadsResolve().
$dqFilePos  = strpos($dqDownload, 'uploadsResolve(');
assertTrue($dqGatePos !== false && $dqFilePos !== false && $dqGatePos < $dqFilePos, 'download: a dynamic code\'s picture passes the gate before any file is opened');

$dqSave = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php');
// 🖼️ Round-seven review, Info 5 (#182): the gates go by the type OR a linked code.
assertTrue(dynamicQrPictureNeedsGate(['typeName' => 'dynamic_url']) && dynamicQrPictureNeedsGate(['typeName' => 'DYNAMIC_URL']), 'Info 5: a dynamic_url picture meets the gate');
assertTrue(dynamicQrPictureNeedsGate(['typeName' => 'url', 'linkedDynamicCodes' => '1']) && dynamicQrPictureNeedsGate(['typeName' => null, 'linkedDynamicCodes' => 2]), 'Info 5: ...and so does any picture a code is linked to, whatever its type says');
assertFalse(dynamicQrPictureNeedsGate(['typeName' => 'url', 'linkedDynamicCodes' => '0']), 'Info 5: an ordinary picture with no linked code does not');
assertContains('dynamicQrPictureNeedsGate($row)', $dqDownload, 'Info 5: the download route uses it');
assertContains('dynamicQrPictureNeedsGate($row)', $dqSave, 'Info 5: the save route uses it');
assertEquals(2, substr_count($dqDownload . $dqSave, 'AS `linkedDynamicCodes`'), 'Info 5: both look-ups count the linked codes');
assertContains('DYNAMIC_CODE_NOT_SAVEABLE', $dqSave, 'saved codes: a dynamic code\'s picture cannot be claimed into saved codes (which would bypass the gate)');

$dqCron = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
assertContains('dynamicQrTidyPendingRows(', $dqCron, 'the existing cron job runs the tidy step for waiting rows');

// ==============================================================================
// ✅ Section 12: a typed destination made ready for the check (#181 Low 3)
// ==============================================================================
assertEquals('https://example.com/caf%C3%A9%20menu', dynamicQrPrepareDestination('https://example.com/café menu'), 'a pasted address with a space and an accent is put in Go2My.Link\'s stored form');
assertTrue(validateRedirectDestination(dynamicQrPrepareDestination('https://example.com/café menu'))['valid'], '...which the unchanged check then accepts');
assertEquals("https://example.com/\r\nx", dynamicQrPrepareDestination("https://example.com/\r\nx"), 'text with a control character is passed on unchanged...');
assertFalse(validateRedirectDestination(dynamicQrPrepareDestination("https://example.com/\r\nx"))['valid'], '...so the check still refuses it (nothing is silently removed)');
$dqPlan = dynamicQrPlanChange($dqRow(), ['destination_url' => 'https://example.com/a b'], $dqContext);
assertTrue($dqPlan['ok'] && $dqPlan['newDestination'] === 'https://example.com/a%20b' && $dqPlan['remoteTarget'] === 'https://example.com/a%20b', 'the change planner stores and sends the same encoded form');

// ------------------------------------------------------------------------------
// 🔒 Round-seven review, Medium 1 (#182): the website name is never changed.
//    The encoding used to delete every non-English letter and space from the
//    WHOLE address, so "bücher.de" became "bcher.de" - another website.
// ------------------------------------------------------------------------------
$dqReady = static function (string $dqTyped): array {
    return validateRedirectDestination(dynamicQrPrepareDestination($dqTyped));
};
$dqCheck = $dqReady('https://bücher.de/menü');
assertTrue($dqCheck['valid'] && $dqCheck['normalized'] === 'https://xn--bcher-kva.de/men%C3%BC', 'Medium 1: https://bücher.de/menü is stored as https://xn--bcher-kva.de/men%C3%BC (got ' . $dqCheck['normalized'] . ')');
assertEquals('https://xn--bcher-kva.de/', $dqReady('https://bücher.de/')['normalized'], 'Medium 1: https://bücher.de/ becomes https://xn--bcher-kva.de/');
foreach (['https://exämple.com/' => 'exmple.com', 'https://pаypal.com/login' => 'pypal.com', 'https://bücher.de/menü' => 'bcher.de'] as $dqTyped => $dqOtherSite) {
    $dqCheck = $dqReady($dqTyped);
    assertFalse(str_contains($dqCheck['normalized'], '//' . $dqOtherSite), 'Medium 1: ' . $dqTyped . ' is never stored as ' . $dqOtherSite . ' (got "' . $dqCheck['normalized'] . '")');
}
foreach (['https://ex ample.com/', 'https://example .com/x', 'https://ex.com:8ä0/', 'https://ex.com:/x', 'https://qrmy。link/x'] as $dqRefused) {
    assertFalse($dqReady($dqRefused)['valid'], 'Medium 1: refused, never "repaired": ' . $dqRefused);
}
assertEquals('https://exämple.com/a%20b', go2mylinkEncodeDestination('https://exämple.com/a b'), 'Medium 1: the encoding leaves the website name exactly as typed (only the part after it changes)');
assertEquals("https://example.com/a\x7Fb", go2mylinkEncodeDestination("https://example.com/a\x7Fb"), 'Medium 1: text the filter would shorten is handed back unchanged, never shortened');
assertTrue($dqReady('https://example.com:8443/x')['valid'], 'Medium 1: an ordinary port is still accepted');
assertTrue($dqReady('https://[2606:4700:4700::1111]:8443/x')['valid'], 'Medium 1: a public IPv6 address with a port is still accepted');
