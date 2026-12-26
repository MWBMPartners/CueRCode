<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - A pretend passkey device for the tests (#238)
 * ==============================================================================
 *
 * Path: tests/lib/pretend_passkey.php
 *
 * Makes a key pair and answers as a phone or security key would, without a
 * browser. It is written from the standard, but by the same hand as the code it
 * tests, so the tests also use answers made by Chrome's own test device.
 *
 * Loading this file defines functions only.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#238)
 */

/**
 * 📦 A length or number as CBOR.
 */
function pretendCborHead(int $kind, int $number): string
{
    if ($number < 24) {
        return chr($kind << 5 | $number);
    }
    if ($number < 256) {
        return chr($kind << 5 | 24) . chr($number);
    }
    return chr($kind << 5 | 25) . pack('n', $number);
}

/**
 * 🔑 A new device with one key.
 *
 * @return array{id: string, key: \OpenSSLAsymmetricKey, cose: string, site: string}
 */
function pretendPasskeyMake(string $kind, string $site): array
{
    if ($kind === 'RS256') {
        $key     = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $details = openssl_pkey_get_details($key);
        $cose    = "\xa4\x01\x03\x03\x39\x01\x00\x20" . pretendCborHead(2, strlen($details['rsa']['n'])) . $details['rsa']['n']
            . "\x21" . pretendCborHead(2, strlen($details['rsa']['e'])) . $details['rsa']['e'];
    } else {
        $key     = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = openssl_pkey_get_details($key);
        $cose    = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    return ['id' => random_bytes(20), 'key' => $key, 'cose' => $cose, 'site' => $site];
}

/**
 * 🧾 The browser's note.
 */
function pretendClientData(string $type, string $challenge, string $origin): string
{
    return '{"type":"' . $type . '","challenge":"' . rtrim(strtr(base64_encode($challenge), '+/', '-_'), '=') . '","origin":"' . $origin . '","crossOrigin":false}';
}

/**
 * ➕ The answer to "make a passkey".
 *
 * @return array{clientData: string, attestation: string}
 */
function pretendPasskeyRegister(array $device, string $challenge, string $origin): array
{
    $data = hash('sha256', $device['site'], true) . "\x45" . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($device['id'])) . $device['id'] . $device['cose'];

    return [
        'clientData'  => pretendClientData('webauthn.create', $challenge, $origin),
        'attestation' => "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData" . pretendCborHead(2, strlen($data)) . $data,
    ];
}

/**
 * ✅ The answer to "use the passkey".
 *
 * @return array{clientData: string, authenticatorData: string, signature: string}
 */
function pretendPasskeyUse(array $device, string $challenge, string $origin, int $count, int $flags = 5): array
{
    $clientData = pretendClientData('webauthn.get', $challenge, $origin);
    $data       = hash('sha256', $device['site'], true) . chr($flags) . pack('N', $count);
    $signature  = '';
    openssl_sign($data . hash('sha256', $clientData, true), $signature, $device['key'], OPENSSL_ALGO_SHA256);

    return ['clientData' => $clientData, 'authenticatorData' => $data, 'signature' => $signature];
}
