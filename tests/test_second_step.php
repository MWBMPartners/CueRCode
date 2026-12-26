<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The second sign-in step, without a database (#218, 0139)
 * ==============================================================================
 *
 * Path: tests/test_second_step.php
 *
 * The published test values of RFC 4226 and RFC 6238 (app codes), RFC 4648
 * (Base32) and RFC 8949 (CBOR); passkeys made and used by Chrome's own test
 * device (tests/fixtures/second_step_chrome_passkeys.json, a different
 * program from ours) and by a small one here, with every part of an answer
 * spoiled in turn; recovery codes; and the rules that need no database.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         tests/integration/second_step_real_mysql.php - the rest
 */

requireFn('fn_auth.php');
requireFn('fn_second_step.php');

// ==============================================================================
// 🔤 Base32 (RFC 4648, section 10)
// ==============================================================================
foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $ssBytes => $ssText) {
    assertEquals($ssText, totpBase32Encode((string) $ssBytes), 'RFC 4648: "' . $ssBytes . '" as Base32');
    assertEquals((string) $ssBytes, totpBase32Decode($ssText), '...and back');
}
assertEquals('foob', totpBase32Decode('mzxw 6yq='), 'Base32: small letters, spaces and "=" do not matter');
assertEquals(null, totpBase32Decode('MZXW1'), 'Base32: 1 is not part of it');

// ==============================================================================
// 🔢 App codes (RFC 4226 appendix D, RFC 6238 appendix B)
// ==============================================================================
$ssSecret = '12345678901234567890';
foreach (['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'] as $ssCounter => $ssCode) {
    assertEquals($ssCode, totpCodeForCounter($ssSecret, $ssCounter), 'RFC 4226: counter ' . $ssCounter);
}
foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $ssTime => $ssCode) {
    assertEquals($ssCode, totpCodeForCounter($ssSecret, intdiv($ssTime, CUERCODE_TOTP_PERIOD), 8), 'RFC 6238: time ' . $ssTime);
}
assertEquals(1, totpMatchingPeriod($ssSecret, '287082', 59), 'a code of this period');
assertEquals(1, totpMatchingPeriod($ssSecret, '287082', 89), '...is still taken one period later');
assertEquals(1, totpMatchingPeriod($ssSecret, '287082', 29), '...and one earlier (a clock that is off)');
assertEquals(-1, totpMatchingPeriod($ssSecret, '287082', 90), '...but not two later');
assertEquals(-1, totpMatchingPeriod($ssSecret, '000000', 59), 'a wrong code');
assertEquals(['287082', '287082', '', '', ''], [totpCleanCode(' 287 082 '), totpCleanCode("287-082\n"), totpCleanCode('28708'), totpCleanCode('2870822'), totpCleanCode('28708a')], 'what is typed is tidied, or is no code');
assertEquals('otpauth://totp/CueRCode:me%40example.com?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=CueRCode&algorithm=SHA1&digits=6&period=30', totpSetUpAddress($ssSecret, 'me@example.com'), 'the text in the set-up picture');

// ==============================================================================
// 📦 CBOR (RFC 8949, appendix A)
// ==============================================================================
$ssCbor = static function (string $hex): mixed {
    $at    = 0;
    $bytes = (string) hex2bin($hex);
    try {
        $value = passkeyCborRead($bytes, $at);
    } catch (\UnexpectedValueException $e) {
        return 'refused';
    }
    if ($at !== strlen($bytes)) {
        return 'left over';
    }
    return $value;
};
foreach ([
    '00' => 0, '17' => 23, '1818' => 24, '1903e8' => 1000, '1a000f4240' => 1000000, '1b000000e8d4a51000' => 1000000000000,
    '20' => -1, '3863' => -100, '3903e7' => -1000, 'f4' => false, 'f5' => true, 'f6' => null,
    '4401020304' => "\x01\x02\x03\x04", '6449455446' => 'IETF', '80' => [], '83010203' => [1, 2, 3], 'a0' => [], 'a201020304' => [1 => 2, 3 => 4],
    'a26161016162820203' => ['a' => 1, 'b' => [2, 3]],
] as $ssHex => $ssValue) {
    assertEquals($ssValue, $ssCbor((string) $ssHex), 'RFC 8949: ' . $ssHex);
}
foreach (['1b8000000000000000' => 'a number too large', '5f42010243030405ff' => 'open-ended bytes', 'c11a514b67b0' => 'a tag', 'f90000' => 'a fraction', '44010203' => 'cut short', '9affffffff' => 'a list longer than the data', 'a201020103' => 'a key twice', '' => 'nothing', '8181818181818181' . '00' => 'too deep'] as $ssHex => $ssWhy) {
    assertEquals('refused', $ssCbor((string) $ssHex), 'CBOR: ' . $ssWhy . ' is refused');
}

// ==============================================================================
// 🌍 Which website does a passkey belong to?
// ==============================================================================
$ssLive = ['id' => 'cuercode.net', 'origins' => ['https://cuercode.net', 'https://www.cuercode.net']];
assertEquals($ssLive, passkeySite('https://cuercode.net', 'cuercode.net'), 'the site\'s own address');
assertEquals($ssLive, passkeySite('https://www.cuercode.net/', 'CueRCode.net'), '...with or without www.');
assertEquals(['id' => 'localhost', 'origins' => ['http://localhost:8080', 'http://www.localhost:8080']], passkeySite('http://localhost:8080', 'localhost:8080'), 'this machine, for tests');
foreach ([['https://cuercode.net', 'alpha.cuercode.net'], ['https://cuercode.net', 'evil.example'], ['http://cuercode.net', 'cuercode.net'], ['', 'cuercode.net'], ['https://192.0.2.1', '192.0.2.1'], ['https://cuercode.net', 'cuercode.net:8443']] as $ssPair) {
    assertEquals('', passkeySite($ssPair[0], $ssPair[1])['id'], 'no passkeys: address "' . $ssPair[0] . '", asked as "' . $ssPair[1] . '"');
}
assertEquals([null, null, null, "\xfb\xff"], [passkeyBase64UrlDecode(''), passkeyBase64UrlDecode('a+b='), passkeyBase64UrlDecode('-_9'), passkeyBase64UrlDecode('-_8')], 'base64url: only exactly what the bytes are written as');

// ==============================================================================
// 🔑 A small device of our own: make, use, and spoil
// ==============================================================================
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'pretend_passkey.php';
foreach (['ES256', 'RS256'] as $ssKind) {
    $ssDevice    = pretendPasskeyMake($ssKind, 'cuercode.net');
    $ssChallenge = random_bytes(32);
    $ssNew       = pretendPasskeyRegister($ssDevice, $ssChallenge, 'https://cuercode.net');
    $ssAdded     = passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'], $ssChallenge, 'cuercode.net', $ssLive['origins']);
    assertEquals([true, $ssDevice['id'], 0], [$ssAdded['ok'], $ssAdded['id'], $ssAdded['count']], $ssKind . ': a new passkey is accepted');

    $ssSpoiled = [
        'another question'      => passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'], random_bytes(32), 'cuercode.net', $ssLive['origins']),
        'no question'           => passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'], '', 'cuercode.net', $ssLive['origins']),
        'another website name'  => passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'], $ssChallenge, 'evil.example', $ssLive['origins']),
        'a page elsewhere'      => passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'], $ssChallenge, 'cuercode.net', ['https://other.example']),
        'something after it'    => passkeyCheckNew($ssNew['clientData'], $ssNew['attestation'] . "\0", $ssChallenge, 'cuercode.net', $ssLive['origins']),
        'cut short'             => passkeyCheckNew($ssNew['clientData'], substr($ssNew['attestation'], 0, -1), $ssChallenge, 'cuercode.net', $ssLive['origins']),
        'the other kind of note' => passkeyCheckNew(str_replace('webauthn.create', 'webauthn.get', $ssNew['clientData']), $ssNew['attestation'], $ssChallenge, 'cuercode.net', $ssLive['origins']),
        'inside another site'   => passkeyCheckNew(str_replace('"crossOrigin":false', '"crossOrigin":true', $ssNew['clientData']), $ssNew['attestation'], $ssChallenge, 'cuercode.net', $ssLive['origins']),
    ];
    foreach ($ssSpoiled as $ssWhat => $ssResult) {
        assertFalse($ssResult['ok'], $ssKind . ', new passkey, ' . $ssWhat . ': refused');
    }

    $ssUseCheck = static function (array $ssUse, array $ssOther = []) use ($ssDevice, $ssChallenge, $ssLive): array {
        $ssAll = $ssOther + ['key' => $ssDevice['cose'], 'count' => 4, 'challenge' => $ssChallenge, 'site' => 'cuercode.net'];
        return passkeyCheckUse($ssUse['clientData'], $ssUse['authenticatorData'], $ssUse['signature'], $ssAll['key'], $ssAll['count'], $ssAll['challenge'], $ssAll['site'], $ssLive['origins']);
    };
    $ssUse = pretendPasskeyUse($ssDevice, $ssChallenge, 'https://www.cuercode.net', 5);
    assertEquals(['ok' => true, 'reason' => '', 'count' => 5], $ssUseCheck($ssUse), $ssKind . ': it signs in');
    assertEquals('count', $ssUseCheck($ssUse, ['count' => 5])['reason'], $ssKind . ': the same count again is refused (a copy?)');
    assertTrue($ssUseCheck(pretendPasskeyUse($ssDevice, $ssChallenge, 'https://cuercode.net', 0), ['count' => 0])['ok'], $ssKind . ': a device that does not count always says 0');
    assertFalse($ssUseCheck(pretendPasskeyUse($ssDevice, $ssChallenge, 'https://cuercode.net', 0))['ok'], $ssKind . ': ...but not after it did count');
    assertFalse($ssUseCheck($ssUse, ['challenge' => random_bytes(32)])['ok'], $ssKind . ': another question');
    assertFalse($ssUseCheck($ssUse, ['site' => 'evil.example'])['ok'], $ssKind . ': another website name');
    assertFalse($ssUseCheck($ssUse, ['key' => pretendPasskeyMake($ssKind, 'cuercode.net')['cose']])['ok'], $ssKind . ': another key');
    assertFalse($ssUseCheck(['signature' => strrev($ssUse['signature'])] + $ssUse)['ok'], $ssKind . ': a spoiled signature');
    assertFalse($ssUseCheck(['signature' => ''] + $ssUse)['ok'], $ssKind . ': no signature');
    assertFalse($ssUseCheck(pretendPasskeyUse($ssDevice, $ssChallenge, 'https://cuercode.net.evil.example', 5))['ok'], $ssKind . ': signed on a copied page');
    assertFalse($ssUseCheck(pretendPasskeyUse($ssDevice, $ssChallenge, 'https://cuercode.net', 5, 0))['ok'], $ssKind . ': nobody touched the device');
    assertFalse(openssl_error_string(), $ssKind . ': no OpenSSL message is left behind');
}
assertEquals(null, passkeyPublicKey("\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_repeat("\1", 32) . "\x22\x58\x20" . str_repeat("\2", 32)), 'a point that is not on the curve is no key');
assertEquals(null, passkeyPublicKey("\xa1\x01\x02"), 'nor is half a key');

// 🧪 Made and used by Chrome's test device, not by our own code.
$ssChrome = json_decode((string) file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'second_step_chrome_passkeys.json'), true);
assertTrue(is_array($ssChrome) && count($ssChrome) >= 2, 'the answers of Chrome\'s test device are there');
foreach ($ssChrome as $ssOne) {
    $ssAdded = passkeyCheckNew(
        (string) passkeyBase64UrlDecode($ssOne['new']['clientData']),
        (string) passkeyBase64UrlDecode($ssOne['new']['attestation']),
        (string) passkeyBase64UrlDecode($ssOne['new']['challenge']),
        $ssOne['site'],
        [$ssOne['origin']]
    );
    assertEquals([true, $ssOne['id']], [$ssAdded['ok'], passkeyBase64UrlEncode($ssAdded['id'])], 'Chrome, ' . $ssOne['kind'] . ': its new passkey is accepted');
    $ssUsed = passkeyCheckUse(
        (string) passkeyBase64UrlDecode($ssOne['use']['clientData']),
        (string) passkeyBase64UrlDecode($ssOne['use']['authenticatorData']),
        (string) passkeyBase64UrlDecode($ssOne['use']['signature']),
        $ssAdded['publicKey'],
        $ssAdded['count'],
        (string) passkeyBase64UrlDecode($ssOne['use']['challenge']),
        $ssOne['site'],
        [$ssOne['origin']]
    );
    assertTrue($ssUsed['ok'], 'Chrome, ' . $ssOne['kind'] . ': and it signs in');
}

// ==============================================================================
// 🛟 Recovery codes, locks and names
// ==============================================================================
$ssCodes = [];
for ($ssMade = 0; $ssMade < 200; $ssMade++) {
    $ssCodes[] = recoveryCodeMake();
}
assertEquals(200, count(array_unique($ssCodes)), 'recovery codes differ');
assertEquals(32, count(count_chars(implode('', $ssCodes), 1)), '...and use every character');
assertEquals($ssCodes[0], recoveryCodeClean(' ' . strtolower(recoveryCodeShow($ssCodes[0])) . "\n"), 'a code is recognised as it is shown, in small letters too');
assertEquals('10101010ABCDEFGH', recoveryCodeClean('IoLO-iOl0-ABCD-EFGH'), 'letters that are not used are read as what they look like');
assertEquals(['', '', ''], [recoveryCodeClean('ABCD'), recoveryCodeClean('ABCD-EFGH-JKMN-PQR!'), recoveryCodeClean(str_repeat('A', 200))], 'anything else is no code');
assertTrue(recoveryCodeHash(1, $ssCodes[0]) !== recoveryCodeHash(2, $ssCodes[0]), 'the same code of two accounts is stored differently');
assertEquals([0, 0, 900, 900, 3600, 3600, 86400, 86400], array_map('secondStepLockSeconds', [0, 4, 5, 9, 10, 19, 20, 5000]), 'wrong codes: 15 minutes from the 5th, an hour from the 10th, a day from the 20th');
assertEquals(['Phone', 'My phone', 'Phone'], [secondStepName(null, 'Phone'), secondStepName("  My\n\u{202E}phone ", 'Phone'), secondStepName(['x'], 'Phone')], 'names are tidied');
assertEquals(100, mb_strlen(secondStepName(str_repeat('é', 300), 'x')), '...and cut to fit');

// 🚫 An ended, keyless or nameless passkey record never works.
$ssRow = ['credentialID' => 'abc', 'publicKey' => 'x', 'endedAt' => null, 'relyingPartyID' => 'cuercode.net'];
assertTrue(secondStepPasskeyWorks($ssRow), 'a working passkey record');
foreach ([['endedAt' => '2026-12-26 10:00:00'], ['credentialID' => 'ended:1:abc'], ['publicKey' => ''], ['relyingPartyID' => null]] as $ssChange) {
    assertFalse(secondStepPasskeyWorks($ssChange + $ssRow), 'not with ' . json_encode($ssChange));
}
assertFalse(secondStepPasskeyWorks(['credentialID' => 'abc', 'publicKey' => 'x', 'relyingPartyID' => 'x.example']), 'nor when it cannot be told whether it ended');
assertEquals(['abc'], secondStepPasskeyIDs([$ssRow, ['relyingPartyID' => 'alpha.cuercode.net', 'credentialID' => 'def']], 'cuercode.net'), 'only passkeys of this website are offered');

// ==============================================================================
// 🛡️ One gate, and nothing goes round it
// ==============================================================================
$ssFound = [];
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(CUERCODE_FUNCTIONS_DIR), \FilesystemIterator::SKIP_DOTS)) as $ssFile) {
    if ($ssFile->getExtension() !== 'php' || str_contains($ssFile->getPathname(), '_libraries')) {
        continue;
    }
    $ssText = php_strip_whitespace($ssFile->getPathname());
    if (preg_match('/INSERT INTO `tblUserSessions`/', $ssText) === 1) {
        $ssFound[] = 'writes: ' . $ssFile->getFilename();
    }
    if (preg_match_all('/(?<!function )authWriteUserSession\(/', $ssText) > 0) {
        $ssFound[] = 'calls: ' . $ssFile->getFilename();
    }
}
sort($ssFound);
assertEquals(['calls: fn_auth.php', 'calls: fn_second_step.php', 'writes: fn_auth.php'], $ssFound, 'a session is written in one place, called only by the gate and by the second step');
