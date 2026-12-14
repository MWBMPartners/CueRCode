<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-fourteen check findings, fixed (#196)
 * ==============================================================================
 *
 * Path: tests/test_round14_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), one block per finding of the independent
 * check of abe6244..7816053 (.claude/plans/launch-round14-review-report.md),
 * for the parts that need no database. The parts that do (the undo limit,
 * the waiting list, the record of harmful answers, the queue job) are proved
 * in tests/integration/link_checks_real_mysql.php, sections Z1 onwards.
 *
 *   M2  ONE canonical form of a destination (dynamicQrCanonicalAddress()):
 *       the same page spelt differently ("/page/", ":443", "#part", "%61",
 *       "/./", capitals or a trailing dot in the website name, an
 *       internationalised name) is one address everywhere addresses are
 *       compared or fingerprinted; a different query is a different address
 *       (decision 0063); nothing about the
 *       address sent to Go2My.Link changes. Upgrade 0020 lets the record of
 *       harmful answers find them under any spelling.
 *
 *   M3  A harmful earlier address that was replaced: the newer address is
 *       never assumed safe. One that has not passed its own check is
 *       checked first (as a waiting check, so it may use the room kept for
 *       the queue); harmful means a suspension; when it cannot be checked
 *       now it stays live, first in line, and the administrators are told.
 *
 *   L1  A lifted never-made code is marked "checked safe" only when the
 *       lift's own check said so (it was also marked when no check was made).
 *   L2  A change counted against the code's daily limit but not made is
 *       given back (one sent to the link service, or maybe sent, stays).
 *   L4  The logo note no longer promises every logo reads; the #194
 *       changelog entry no longer says older styles are drawn as before.
 *
 *   0061 A trusted member past their OWN daily allowance goes live first and
 *       is checked later (decision 0061), bounded by the "live and waiting"
 *       limit, decided under the member's lock (the race is proved with six
 *       processes in link_checks section Z4); the terms, privacy notice,
 *       member page, admin screens and openapi.json say so.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#196)
 * @see         web/CueRCode.net/_functions/fn_redirects.php - dynamicQrCanonicalAddress()
 */

requireFn('fn_redirects.php');
requireFn('fn_go2mylink.php');
requireFn('fn_migrations.php');
requireFn('fn_qr_options.php');

/**
 * 📄 One site file's text (for the checks on where something is used).
 *
 * @param string $r14Relative Path under web/CueRCode.net/
 * @return string
 */
function r14Source(string $r14Relative): string
{
    return (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $r14Relative));
}

// ==============================================================================
// M2. One canonical form of a destination
// ==============================================================================

assertTrue(function_exists('dynamicQrCanonicalAddress') && function_exists('dynamicQrSameAddress') && function_exists('dynamicQrAddressFingerprint'), 'M2: the canonical form, the comparison and the fingerprint exist');

// 🟰 Each of these is the SAME page as https://example.com/page (the
//    spellings the round-fourteen check used, and more).
$r14Same = [
    'https://example.com/page/'           => 'a trailing slash',
    'https://example.com/page//'          => 'two trailing slashes',
    'https://example.com:443/page'        => 'the default port',
    'https://example.com/page#part'       => 'a fragment',
    'https://example.com/page#'           => 'an empty fragment',
    'https://example.com/p%61ge'          => '%61 for "a"',
    'https://example.com/p%61%67e'        => 'two codes of letters',
    'https://example.com/./page'          => 'a "." part',
    'https://example.com/x/../page'       => 'a ".." part',
    'https://example.com/x/%2E%2E/page'   => 'a ".." part written as %2E%2E',
    'https://EXAMPLE.Com/page'            => 'capitals in the website name',
    'HTTPS://example.com/page'            => 'capitals in the scheme',
    'https://example.com./page'           => 'a trailing dot after the website name',
    'https://example.com/page?'           => 'an empty query',
    ' https://example.com/page '          => 'spaces round it',
];
foreach ($r14Same as $r14Spelling => $r14Why) {
    assertTrue(dynamicQrSameAddress('https://example.com/page', $r14Spelling), 'M2: ' . $r14Why . ' is the same address (' . trim($r14Spelling) . ')');
}
assertEquals('https://example.com/', dynamicQrCanonicalAddress('https://example.com'), 'M2: an empty path is written "/"');
assertTrue(dynamicQrSameAddress('https://example.com', 'https://example.com/') && dynamicQrSameAddress('https://example.com/', 'https://example.com:443/#top'), 'M2: the home page has one form');
assertTrue(dynamicQrSameAddress('https://xn--bcher-kva.de/x', 'https://bücher.de/x'), 'M2: an internationalised website name is the same as its xn-- form');
assertTrue(dynamicQrSameAddress('http://example.com:80/x', 'http://example.com/x'), 'M2: :80 is the default port of http');
assertEquals('https://example.com/a%2Fb~', dynamicQrCanonicalAddress('https://example.com/a%2fb%7e'), 'M2: other %XX codes keep their meaning, in capital hex; %7e is "~"');
assertEquals('https://example.com/caf%C3%A9', dynamicQrCanonicalAddress('https://example.com/caf%c3%a9'), 'M2: the %XX codes of a non-English letter are written in capital hex, the form Go2My.Link stores');

// ↔️ Each of these is a DIFFERENT address (no honest member is caught).
$r14Different = [
    'https://example.com/page?a=1'        => 'a query (decision 0063: a different query is a different address)',
    'https://example.com/Page'            => 'capitals in the path',
    'http://example.com/page'             => 'another scheme',
    'https://www.example.com/page'        => 'another website name (www.)',
    'https://example.com:8443/page'       => 'another port',
    'https://example.com/page2'           => 'another page',
    'https://example.com/pa%2Fge'         => 'a %2F (a slash kept as part of the name)',
];
foreach ($r14Different as $r14Spelling => $r14Why) {
    assertFalse(dynamicQrSameAddress('https://example.com/page', $r14Spelling), 'M2: ' . $r14Why . ' is a different address (' . $r14Spelling . ')');
}
assertFalse(dynamicQrSameAddress('https://example.com/p?a=1&b=2', 'https://example.com/p?b=2&a=1'), 'M2: the order in a query is never changed (it can matter to a website)');
assertFalse(dynamicQrSameAddress('https://example.com/p?q=a+b', 'https://example.com/p?q=a%20b'), 'M2: "+" in a query is never read as a space');
assertTrue(dynamicQrSameAddress('https://example.com/p?q=%3d', 'https://example.com/p?q=%3D#x'), 'M2: a query differing only in the case of a %XX code, or by a fragment, is the same');
assertTrue(dynamicQrSameAddress('https://example.com/p?q=%61', 'https://example.com/p?q=a'), 'M2: %61 is "a" in a query too');
assertFalse(dynamicQrSameAddress('not an address', 'Not An Address'), 'M2: text that is not an address is compared exactly');
assertFalse(dynamicQrSameAddress('https://user@example.com/page', 'https://example.com/page'), 'M2: an address with a user name is never "the same as" one without');

// 🔐 The fingerprint is of the canonical form.
assertEquals(hash('sha256', 'https://example.com/page'), dynamicQrAddressFingerprint('https://example.com:443/p%61ge/#x'), 'M2: the fingerprint is SHA-256 of the canonical form');

// 📤 What is SENT is unchanged: the form Go2My.Link stores keeps the
//    member's own spelling (validateRedirectDestination() and
//    go2mylinkEncodeDestination() only).
$r14Typed = validateRedirectDestination('https://Example.com:443/Menu/#drinks');
assertTrue($r14Typed['valid'] && go2mylinkEncodeDestination($r14Typed['normalized']) === 'https://example.com:443/Menu/#drinks', 'M2: the address kept and sent to Go2My.Link is the member\'s spelling (' . (string) $r14Typed['normalized'] . ')');

// 🧭 Where the canonical form is used.
$r14Changes = r14Source('_functions/fn_dynamic_qr_changes.php');
assertTrue(substr_count($r14Changes, 'dynamicQrAddressFingerprint((string) ') === 2 && str_contains($r14Changes, '`leftAddressHash` IN (?, ?)') && !str_contains($r14Changes, "hash('sha256', (string) \$row['destinationURL'])"), 'M2: the undo history is written and searched by the canonical fingerprint (and by the exact one, for rows written before #196)');
assertTrue(str_contains($r14Changes, "!dynamicQrSameAddress((string) \$plan['newDestination'], \$currentDestination)"), 'M2: a new spelling of the address the code uses NOW is never an undo');
$r14Links = r14Source('_functions/fn_link_checks.php');
assertTrue(str_contains($r14Links, '!dynamicQrSameHarmfulPage($current, $destination)') && !str_contains($r14Links, '$current !== $destination'), 'M2: "was the harmful address replaced?" compares canonical forms (#203 L1: the looser "same harmful page" form, built on it)');
assertTrue(str_contains($r14Links, 'function linkCheckWaitingEntriesTo(') && !str_contains($r14Links, "`wentLive` = 0 AND `destinationURL` = ?") && !str_contains($r14Links, "`wentLive` = 1 AND `destinationURL` = ?"), 'M2: the waiting list is matched by canonical form (no exact-text look-ups left)');
assertTrue(str_contains($r14Links, "COALESCE(`canonicalHash`, `urlHash`)") && str_contains($r14Links, "COALESCE(`pageHash`, `canonicalHash`, `urlHash`)"), 'M2: one address spelt several ways counts as ONE failed link (#203: by the page fingerprint from upgrade 0022)');
$r14Risk = r14Source('_functions/fn_url_reputation.php');
assertTrue(str_contains($r14Risk, '(`canonicalHash` = ? OR (`canonicalHash` IS NULL AND `urlHash` = ?))') && str_contains($r14Risk, 'function urlReputationOlderHitFor('), 'M2: a harmful answer is found again under any spelling, older answers too');

// 🧱 Upgrade 0020.
$r14UpgradeFile = CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0020_link_safety_hits_canonical_fingerprint.php';
$r14Upgrade = null;
if (is_file($r14UpgradeFile)) {
    $r14Upgrade = require $r14UpgradeFile;
}
assertTrue(is_array($r14Upgrade), 'M2: upgrade 0020 exists');
assertEquals([], migrationValidateDefinition($r14Upgrade, '0020_link_safety_hits_canonical_fingerprint'), 'M2: upgrade 0020 passes the upgrade runner\'s own checks');
assertTrue(is_array($r14Upgrade) && count($r14Upgrade['steps']) === 2 && $r14Upgrade['steps'][0]['type'] === 'add_column' && $r14Upgrade['steps'][0]['name'] === 'canonicalHash' && $r14Upgrade['steps'][1]['type'] === 'add_index', 'M2: upgrade 0020 adds the canonical fingerprint column and its index to the record of harmful answers');

// ==============================================================================
// M3. A replacement address is checked before the code is left working
// ==============================================================================

$r14Links = r14Source('_functions/fn_link_checks.php');
assertTrue(str_contains($r14Links, 'function linkCheckReplacementNow(') && str_contains($r14Links, '$newer = linkCheckReplacementNow($redirectId, $current, $ownerId, $options);'), 'M3: a replaced harmful address leads to a check of the newer one, under the owner\'s lock');
assertTrue(str_contains($r14Links, "if (\$newer['verdict'] !== 'unsafe') {\n                    \$outcome = 'replaced';"), 'M3: a newer address found harmful leaves the outcome "suspend"');
assertTrue(str_contains($r14Links, "\$safety = dynamicQrCheckDestinationSafety(\$current, 'queued', \$safetyOptions);") && !str_contains(substr($r14Links, (int) strpos($r14Links, 'function linkCheckReplacementNow('), 3000), 'budgetMember'), 'M3: the newer address is checked as a waiting check (the room kept for the queue), not against the member\'s own allowance (it is live)');
assertTrue(str_contains($r14Links, "if (\$waiting === [] && linkCheckCodeCheckedSafeSinceChange(\$redirectId, \$current)) {"), 'M3: only an address that passed its own check (and has none waiting) is not checked again (#203 I3: a "safe" about THIS address, noted after its last change)');
assertTrue(str_contains($r14Links, "linkCheckEnqueueQuietly(\$redirectId, \$current, 'change', null, true, \$ownerId);") && str_contains($r14Links, 'could NOT be checked just now'), 'M3: when it cannot be checked now it is queued (live) if nothing waits for it, and the administrators are told plainly');

// ==============================================================================
// L1, L2, L4
// ==============================================================================

$r14Takedown = r14Source('_functions/fn_dynamic_qr_takedown.php');
assertTrue(str_contains($r14Takedown, "} else {\n            \$checkedSafe = true;\n        }") && str_contains($r14Takedown, 'if ($checkedSafe) {') && !str_contains($r14Takedown, 'if (!$checkWaits) {'), 'L1: a lifted never-made code is marked "checked safe" only after the lift\'s own check said safe');
$r14Api = r14Source('_functions/fn_api_redirects.php');
assertTrue(str_contains($r14Api, 'linkCheckCountCodeChange($redirectId, null, $countedDay)') && str_contains($r14Api, "if (\$countedDay !== '' && \$progress['made'] !== true && \$progress['remoteMaybeChanged'] !== true) {\n            linkCheckUncountCodeChange(\$redirectId, \$countedDay);"), 'L2: a counted change that was not made (and never reached the link service) is given back, in a finally block (exceptions too)');
assertTrue(substr_count($r14Api, "\$progress['remoteMaybeChanged'] = true;") === 2 && str_contains($r14Api, "\$progress['made'] = (\$waits['ok'] === true);"), 'L2: a change the link service took (or may have) and one accepted to wait stay counted');
assertTrue(function_exists('linkCheckUncountCodeChange') || str_contains(r14Source('_functions/fn_link_checks.php'), 'function linkCheckUncountCodeChange(int $redirectId, string $day): void'), 'L2: the give-back exists');
assertTrue(str_contains(CUERCODE_QR_LOGO_ADJUSTED_NOTE, 'A busy or detailed logo can still make a code harder to read') && !str_contains(CUERCODE_QR_LOGO_ADJUSTED_NOTE, 'so phones can still read the code'), 'L4: the generator page no longer promises that every logo reads');
$r14Changelog = (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'CHANGELOG.md');
assertTrue(!str_contains($r14Changelog, 'Styles that already worked are drawn exactly as before.') && !str_contains($r14Changelog, '### Fixed - Every style the generator offers draws a readable QR code'), 'L4: the #194 changelog entry no longer over-states');

// ==============================================================================
// Decision 0061
// ==============================================================================

assertTrue(!str_contains($r14Api, "'member_allowance'") && str_contains($r14Api, '$place        = linkTrustTakeLiveFirstPlace($ownerUserId);') && str_contains($r14Api, "if (!\$makesLive || \$place['ok'] !== true) {"), '0061: neither the create nor the change makes a trusted member wait only because their own allowance is used up; the live-and-waiting limit still decides (decision 0067: and today\'s extra go-live-first links)');
assertTrue(str_contains(r14Source('public_html/terms.php'), 'your account\'s own share of them') && str_contains(r14Source('public_html/privacy.php'), 'their own share of the day&rsquo;s checks'), '0061: the terms and the privacy notice say so');
$r14OpenApi = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
assertTrue(substr_count($r14OpenApi, 'also past their own daily allowance (decision 0061)') === 2 && !str_contains($r14OpenApi, 'not past their own daily allowance'), '0061: openapi.json says so for making and changing a code');
