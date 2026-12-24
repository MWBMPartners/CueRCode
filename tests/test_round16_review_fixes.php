<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-sixteen check findings, fixed (#203)
 * ==============================================================================
 *
 * Path: tests/test_round16_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), for the parts of the independent check
 * of 3559d6a..504ca21 (.claude/plans/launch-round16-review-report.md) that
 * need no database. The parts that do are proved in
 * tests/integration/link_checks_real_mysql.php, sections Z5 onwards.
 *
 *   M1  Decision 0067: upgrade 0021 (the extra go-live-first count) passes
 *       the upgrade runner's own checks.
 *
 *   L1  A LOOSER "same harmful page" form (dynamicQrHarmfulPageAddress()):
 *       repeated slashes, the long spelling of an IPv6 address and %XX
 *       codes in the path (also %2F, and codes of codes) are one page; the
 *       query, the scheme and the port still tell pages apart; the undo
 *       limit keeps its stricter canonical form; nothing sent to Go2My.Link
 *       changes. Upgrade 0022 lets the record of harmful answers find them.
 *
 *   I1  Older answers are never missed because there are many of them.
 *
 *   I3  A code's "checked safe" is only ever about its current address: a
 *       verdict is noted only while the code still has the address checked,
 *       and the replacement short-cut needs one noted after the last change.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#203)
 * @see         web/CueRCode.net/_functions/fn_redirects.php - dynamicQrHarmfulPageAddress()
 */

requireFn('fn_redirects.php');
requireFn('fn_go2mylink.php');
requireFn('fn_migrations.php');

/**
 * 📄 One site file's text (for the checks on where something is used).
 *
 * @param string $r16Relative Path under web/CueRCode.net/
 * @return string
 */
function r16Source(string $r16Relative): string
{
    return (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $r16Relative));
}

/**
 * 🧱 One upgrade file's definition, or null.
 *
 * @param string $r16Key
 * @return array<string, mixed>|null
 */
function r16Upgrade(string $r16Key): ?array
{
    $r16File = CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . $r16Key . '.php';
    if (!is_file($r16File)) {
        return null;
    }
    $r16Definition = require $r16File;
    if (!is_array($r16Definition)) {
        return null;
    }
    return $r16Definition;
}

// ==============================================================================
// M1. Upgrade 0021
// ==============================================================================
$r16Upgrade0021 = r16Upgrade('0021_trusted_extra_live_first_links');
assertTrue(is_array($r16Upgrade0021), 'M1: upgrade 0021 exists');
assertEquals([], migrationValidateDefinition($r16Upgrade0021, '0021_trusted_extra_live_first_links'), 'M1: upgrade 0021 passes the upgrade runner\'s own checks');
assertTrue(is_array($r16Upgrade0021) && count($r16Upgrade0021['steps']) === 1 && $r16Upgrade0021['steps'][0]['type'] === 'add_column' && $r16Upgrade0021['steps'][0]['table'] === 'tblLinkCheckMemberUsage' && $r16Upgrade0021['steps'][0]['name'] === 'extraLiveFirst', 'M1: upgrade 0021 adds the extra go-live-first count to each member\'s daily row');

// ==============================================================================
// L1. The looser "same harmful page" form
// ==============================================================================
assertTrue(function_exists('dynamicQrHarmfulPageAddress') && function_exists('dynamicQrSameHarmfulPage') && function_exists('dynamicQrHarmfulPageFingerprint') && function_exists('dynamicQrStandardIpv6'), 'L1: the form, the comparison, the fingerprint and the IPv6 spelling exist');

// 🟰 The same harmful page, however it is spelt.
foreach ([
    'a doubled slash'                    => ['https://example.com/login', 'https://example.com//login'],
    'many slashes, also at the end'      => ['https://example.com/a/b', 'https://example.com///a//b//'],
    'the canonical spellings still'      => ['https://example.com/login', 'https://EXAMPLE.com:443/./l%6fgin/#x'],
    'a slash written %2F'                => ['https://example.com/a/b', 'https://example.com/a%2Fb'],
    'a code of a code (%252F)'           => ['https://example.com/a/b', 'https://example.com/a%252Fb'],
    'an IPv6 address written long'       => ['https://[2606:4700::1111]/p', 'https://[2606:4700:0:0:0:0:0:1111]/p'],
    'IPv6 with leading zeros'            => ['https://[2606:4700::1111]/p', 'https://[2606:4700:0000:0000::1111]/p'],
    'IPv6 in capitals'                   => ['https://[2606:4700::abcd]/p', 'https://[2606:4700::ABCD]/p'],
    'IPv6 with an IPv4 tail'             => ['https://[::102:304]/', 'https://[::1.2.3.4]/'],
] as $r16Why => $r16Pair) {
    assertTrue(dynamicQrSameHarmfulPage($r16Pair[0], $r16Pair[1]), 'L1: ' . $r16Why . ' is the same harmful page (' . $r16Pair[1] . ')');
}

// ≠ Still different pages.
foreach ([
    'a different query (decision 0063)' => ['https://example.com/p?a=1', 'https://example.com/p?a=2'],
    'a different port'                  => ['https://example.com/p', 'https://example.com:8443/p'],
    'http and https'                    => ['https://example.com/p', 'http://example.com/p'],
    'a different path'                  => ['https://example.com/p', 'https://example.com/q'],
    'another website'                   => ['https://example.com/p', 'https://example.org/p'],
    'a different IPv6 address'          => ['https://[2606:4700::1111]/p', 'https://[2606:4700::1112]/p'],
    'capitals in the path'              => ['https://example.com/Login', 'https://example.com/login'],
] as $r16Why => $r16Pair) {
    assertFalse(dynamicQrSameHarmfulPage($r16Pair[0], $r16Pair[1]), 'L1: ' . $r16Why . ' is still a different page');
}

// 🌐 RFC 5952 spelling, worked out the same everywhere.
assertEquals('2001:0:0:1::1', dynamicQrStandardIpv6('2001:0:0:1:0:0:0:1'), 'L1: the LONGER run of zero groups becomes "::"');
assertEquals('2001:db8::1:0:0:1', dynamicQrStandardIpv6('2001:db8:0:0:1:0:0:1'), 'L1: of two equally long runs, the first becomes "::"');
assertEquals('1:0:2:3:4:5:6:7', dynamicQrStandardIpv6('1:0:2:3:4:5:6:7'), 'L1: a single zero group is never shortened');
assertEquals('', dynamicQrStandardIpv6('example.com'), 'L1: something that is not an IPv6 address has no IPv6 spelling');
assertEquals('https://example.com/a%20b%3Fc%23d%25e', dynamicQrHarmfulPageAddress('https://example.com/a%20b%3fc%23d%2525e'), 'L1: decoded characters that would change the address (space, ?, #, %) are written back as %XX codes, in one way');
assertEquals('not an address', dynamicQrHarmfulPageAddress('not an address'), 'L1: text that is not an address is compared exactly');
assertEquals(hash('sha256', 'https://example.com/login'), dynamicQrHarmfulPageFingerprint('https://example.com//login/'), 'L1: the fingerprint is SHA-256 of the form');

// ↩️ The undo limit keeps the STRICT form; nothing sent changes.
assertFalse(dynamicQrSameAddress('https://example.com/login', 'https://example.com//login'), 'L1: for the undo limit "//login" is still another address (the strict form is kept there)');
$r16Changes = r16Source('_functions/fn_dynamic_qr_changes.php');
assertTrue(str_contains($r16Changes, "!dynamicQrSameAddress((string) \$plan['newDestination'], \$currentDestination)") && !str_contains($r16Changes, 'dynamicQrSameHarmfulPage') && !str_contains($r16Changes, 'dynamicQrHarmfulPageFingerprint'), 'L1: the undo limit (fn_dynamic_qr_changes.php) uses only the strict form');
$r16Typed = validateRedirectDestination('https://example.com//login');
assertTrue($r16Typed['valid'] && go2mylinkEncodeDestination($r16Typed['normalized']) === 'https://example.com//login', 'L1: the address kept and sent to Go2My.Link is still the member\'s spelling');

// 🧭 Where the looser form is used.
$r16Links = r16Source('_functions/fn_link_checks.php');
assertTrue(str_contains($r16Links, "!dynamicQrSameHarmfulPage(\$current, \$destination)") && str_contains($r16Links, "if (dynamicQrSameHarmfulPage((string) \$entry['destinationURL'], \$destination)) {") && !str_contains($r16Links, 'dynamicQrSameAddress('), 'L1: "was the harmful address replaced?" and the waiting changes to a harmful address use the looser form');
assertTrue(str_contains($r16Links, "urlReputationFillPageHashes('member', \$userId, \$windowDays);") && str_contains($r16Links, 'COALESCE(`pageHash`, `canonicalHash`, `urlHash`)'), 'L1, I2: the failed-link count uses the page fingerprint, after the member\'s older rows are given one');
$r16Risk = r16Source('_functions/fn_url_reputation.php');
assertTrue(str_contains($r16Risk, "urlReputationFillPageHashes('unexpired');") && str_contains($r16Risk, '(`pageHash` = ? OR (`pageHash` IS NULL AND (`canonicalHash` = ? OR `urlHash` = ?)))'), 'L1: the record of harmful answers is searched by the page fingerprint (older answers filled in first, and found by their other fingerprints meanwhile)');
assertTrue(str_contains($r16Risk, "`canonicalHash`, `pageHash`, `createdAt`) '"), 'L1: every new harmful answer is recorded with its page fingerprint');

// ==============================================================================
// L1. Upgrade 0022
// ==============================================================================
$r16Upgrade0022 = r16Upgrade('0022_link_safety_hits_page_fingerprint');
assertTrue(is_array($r16Upgrade0022), 'L1: upgrade 0022 exists');
assertEquals([], migrationValidateDefinition($r16Upgrade0022, '0022_link_safety_hits_page_fingerprint'), 'L1: upgrade 0022 passes the upgrade runner\'s own checks');
assertTrue(is_array($r16Upgrade0022) && count($r16Upgrade0022['steps']) === 2 && $r16Upgrade0022['steps'][0]['name'] === 'pageHash' && $r16Upgrade0022['steps'][1]['type'] === 'add_index', 'L1: upgrade 0022 adds the page fingerprint and its index to the record of harmful answers');

// ==============================================================================
// I1. Older answers are read a batch at a time, all of them
// ==============================================================================
assertTrue(str_contains($r16Risk, 'AND `hitID` > ? ORDER BY `hitID` LIMIT ?') && !str_contains($r16Risk, 'WHERE `canonicalHash` IS NULL AND `expiresAt` > UTC_TIMESTAMP() ORDER BY `expiresAt` DESC LIMIT ?'), 'I1: before upgrade 0022, older answers are compared a batch at a time until none is left (it stopped at the newest 500)');
assertTrue(str_contains($r16Risk, 'if (count($rows) < CUERCODE_URL_REPUTATION_OLDER_HITS_SCAN || $thisBatch === 0) {'), 'I1: from upgrade 0022, older answers are filled in batch after batch until none is left (and it stops if a batch fills nothing)');

// ==============================================================================
// I3. A code's verdict is about its current address
// ==============================================================================
requireFn('fn_api_redirects.php');
$r16Api      = r16Source('_functions/fn_api_redirects.php');
$r16Takedown = r16Source('_functions/fn_dynamic_qr_takedown.php');
assertTrue(str_contains($r16Api, 'function dynamicQrNoteSafety(int $redirectId, string $verdict, string $checkedDestination): void') && str_contains($r16Api, "'UPDATE `tblQRRedirects` /* any kind of link */ SET `safetyVerdict` = ?, `safetyCheckedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ? AND `destinationURL` = ?'"), 'I3: a verdict is written only while the code still has the destination that was checked (the address is required)');
$r16AllNotes = $r16Api . $r16Links . $r16Takedown;
$r16TwoArgCalls = preg_match_all('/dynamicQrNoteSafety\((?:[^(),]|\([^()]*\))*,(?:[^(),]|\([^()]*\))*\);/', $r16AllNotes);
$r16ThreeArgCalls = preg_match_all('/dynamicQrNoteSafety\((?:[^(),]|\([^()]*\))*,(?:[^(),]|\([^()]*\))*,(?:[^(),]|\([^()]*\))*\);/', $r16AllNotes);
assertTrue($r16TwoArgCalls === 0 && $r16ThreeArgCalls === 8, 'I3: every place that notes a verdict (create, change, the queue job, the replacement check, a lift twice, the daily re-check, and #209 L3 a go-live-first link found harmful) passes the address it checked (' . $r16ThreeArgCalls . ' with it, ' . $r16TwoArgCalls . ' without)');
assertTrue(str_contains($r16Links, "if (\$waiting === [] && linkCheckCodeCheckedSafeSinceChange(\$redirectId, \$current)) {") && str_contains($r16Links, '(`destinationUpdatedAt` IS NULL OR `safetyCheckedAt` >= `destinationUpdatedAt`)') && !str_contains($r16Links, 'function linkCheckCodeVerdict('), 'I3: the replacement short-cut needs a "safe" about THIS address, noted no earlier than its last change');
