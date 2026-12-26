<?php
/**
 * ==============================================================================
 * 🔑 CueRCode - Passkey checks (WebAuthn; #218, decision 0139)
 * ==============================================================================
 *
 * Path: _functions/fn_passkeys.php
 *
 * A passkey is a key pair made by a phone, a computer or a security key. The
 * private half never leaves the device; the site keeps the public half. To
 * prove it is there, the device signs a random question ("challenge") of ours.
 * The browser adds the web address it is on, so a copied (phishing) page gets
 * an answer that is no use here.
 *
 * Our own code, no library. It reads only what the standard says a device
 * sends, refuses anything unusual, and asks for no proof of the make of the
 * device ("attestation: none"), because any make is allowed.
 *
 * Accepted signatures: ES256 (almost every passkey) and RS256 (older Windows
 * Hello). Everything here is PURE: no database, no session.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         https://www.w3.org/TR/webauthn-3/#sctn-registering-a-new-credential
 * @see         https://www.w3.org/TR/webauthn-3/#sctn-verifying-assertion
 * @see         https://www.rfc-editor.org/rfc/rfc8949 - CBOR (how the device packs its answer)
 * @see         https://www.rfc-editor.org/rfc/rfc9053 - COSE (how it writes its public key)
 * @see         fn_second_step.php - which passkeys an account has
 * @see         ../public_html/assets/js/cuercode-passkeys.js - the browser's part
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $passkeysScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $passkeysScriptFilename = '';
}
if (basename($passkeysScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

/** @var int The number the standard gives ES256. */
const CUERCODE_PASSKEY_ES256 = -7;

/** @var int The number the standard gives RS256. */
const CUERCODE_PASSKEY_RS256 = -257;

/** @var int Longest identity (bytes) that fits its column as text (tblWebAuthnCredentials.credentialID). */
const CUERCODE_PASSKEY_MAX_ID_BYTES = 190;

/** @var int Largest answer (bytes) that is read at all. */
const CUERCODE_PASSKEY_MAX_ANSWER_BYTES = 16384;

// ==============================================================================
// 🔤 Base64url
// ==============================================================================

/**
 * 🔤 Bytes as base64url text without filling. PURE.
 *
 * @param string $bytes
 * @return string
 */
function passkeyBase64UrlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * 🔤 Base64url text to bytes. PURE.
 *
 * @param string $text
 * @return string|null Null when it is empty, too long, or not exactly what those bytes are written as
 */
function passkeyBase64UrlDecode(string $text): ?string
{
    if ($text === '' || strlen($text) > CUERCODE_PASSKEY_MAX_ANSWER_BYTES * 2 || preg_match('/\A[A-Za-z0-9_-]+\z/', $text) !== 1) {
        return null;
    }
    $bytes = base64_decode(strtr($text, '-_', '+/'), true);
    if ($bytes === false || passkeyBase64UrlEncode($bytes) !== $text) {
        return null;
    }

    return $bytes;
}

// ==============================================================================
// 📦 CBOR: the few kinds of value a device sends
// ==============================================================================

/**
 * 📦 Read one CBOR value. PURE. Whole numbers, bytes, text, lists, maps and
 *    true/false/null only; no open-ended lengths, no fractions, no tags.
 *
 * @param string $data  Everything
 * @param int    $at    Where to start; moved past what was read
 * @param int    $depth How deep inside other values this one is
 * @return mixed Bytes and text both come back as a string
 * @throws \UnexpectedValueException When it is anything else, or cut short
 */
function passkeyCborRead(string $data, int &$at, int $depth = 0): mixed
{
    if ($depth > 6 || $at >= strlen($data)) {
        throw new \UnexpectedValueException('CBOR: cut short, or too deep');
    }

    $first = ord($data[$at]);
    $at++;
    $kind   = $first >> 5;
    $length = $first & 31;

    if ($kind === 7) {
        $simple = [20 => false, 21 => true, 22 => null];
        if (!array_key_exists($length, $simple)) {
            throw new \UnexpectedValueException('CBOR: a kind of value that is not used here');
        }
        return $simple[$length];
    }

    if ($length >= 24) {
        $sizes = [24 => 1, 25 => 2, 26 => 4, 27 => 8];
        if (!isset($sizes[$length])) {
            throw new \UnexpectedValueException('CBOR: open-ended length');
        }
        $size   = $sizes[$length];
        $packed = substr($data, $at, $size);
        if (strlen($packed) !== $size) {
            throw new \UnexpectedValueException('CBOR: cut short');
        }
        $at    += $size;
        $length = unpack('J', str_pad($packed, 8, "\0", STR_PAD_LEFT))[1];
        if ($length < 0) {
            throw new \UnexpectedValueException('CBOR: number too large');
        }
    }

    if ($kind === 0) {
        return $length;
    }
    if ($kind === 1) {
        return -1 - $length;
    }
    if ($kind === 2 || $kind === 3) {
        if ($length > strlen($data) - $at) {
            throw new \UnexpectedValueException('CBOR: cut short');
        }
        $bytes = substr($data, $at, $length);
        $at   += $length;
        return $bytes;
    }
    if ($kind === 4 || $kind === 5) {
        // 📏 Every entry takes at least one byte, so a huge number is a lie.
        if ($length > strlen($data) - $at) {
            throw new \UnexpectedValueException('CBOR: cut short');
        }
        $values = [];
        for ($entry = 0; $entry < $length; $entry++) {
            if ($kind === 4) {
                $values[] = passkeyCborRead($data, $at, $depth + 1);
                continue;
            }
            $key = passkeyCborRead($data, $at, $depth + 1);
            if ((!is_int($key) && !is_string($key)) || array_key_exists($key, $values)) {
                throw new \UnexpectedValueException('CBOR: a map key that is not allowed, or is there twice');
            }
            $values[$key] = passkeyCborRead($data, $at, $depth + 1);
        }
        return $values;
    }

    throw new \UnexpectedValueException('CBOR: a kind of value that is not used here');
}

// ==============================================================================
// 🔐 The public key
// ==============================================================================

/**
 * 🧱 One piece of DER (the format OpenSSL reads keys in). PURE.
 *
 * @param int    $tag
 * @param string $content
 * @return string
 */
function passkeyDer(int $tag, string $content): string
{
    $length = strlen($content);
    if ($length < 128) {
        return chr($tag) . chr($length) . $content;
    }
    $packed = ltrim(pack('N', $length), "\0");

    return chr($tag) . chr(128 | strlen($packed)) . $packed . $content;
}

/**
 * 🧱 A whole number, never negative, as DER. PURE.
 *
 * @param string $bytes
 * @return string
 */
function passkeyDerNumber(string $bytes): string
{
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '' || (ord($bytes[0]) & 128) !== 0) {
        $bytes = "\0" . $bytes;
    }

    return passkeyDer(0x02, $bytes);
}

/**
 * 🔐 A device's public key (COSE, as bytes) in a form OpenSSL can use. PURE.
 *
 * @param string $coseBytes
 * @return array{algorithm: int, pem: string}|null Null when it is not a sound ES256 or RS256 key
 */
function passkeyPublicKey(string $coseBytes): ?array
{
    try {
        $at  = 0;
        $key = passkeyCborRead($coseBytes, $at);
    } catch (\UnexpectedValueException $e) {
        return null;
    }
    if (!is_array($key) || $at !== strlen($coseBytes) || !isset($key[1], $key[3])) {
        return null;
    }

    if ($key[3] === CUERCODE_PASSKEY_ES256) {
        // 📌 Key type 2, curve 1 (P-256), two coordinates of 32 bytes.
        if ($key[1] !== 2 || !isset($key[-1], $key[-2], $key[-3]) || $key[-1] !== 1
            || !is_string($key[-2]) || !is_string($key[-3]) || strlen($key[-2]) !== 32 || strlen($key[-3]) !== 32
        ) {
            return null;
        }
        // 🧱 "elliptic curve public key" on "prime256v1", then the point.
        $der = passkeyDer(0x30, (string) hex2bin('301306072a8648ce3d020106082a8648ce3d030107') . passkeyDer(0x03, "\0\x04" . $key[-2] . $key[-3]));
    } elseif ($key[3] === CUERCODE_PASSKEY_RS256) {
        if ($key[1] !== 3 || !isset($key[-1], $key[-2]) || !is_string($key[-1]) || !is_string($key[-2])
            || strlen($key[-1]) < 256 || strlen($key[-1]) > 512 || strlen($key[-2]) < 1 || strlen($key[-2]) > 4
        ) {
            return null;
        }
        $numbers = passkeyDer(0x30, passkeyDerNumber($key[-1]) . passkeyDerNumber($key[-2]));
        // 🧱 "RSA", then the two numbers.
        $der = passkeyDer(0x30, (string) hex2bin('300d06092a864886f70d0101010500') . passkeyDer(0x03, "\0" . $numbers));
    } else {
        return null;
    }

    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";

    // 🔎 OpenSSL refuses a point that is not on the curve, and other nonsense.
    $opened = openssl_pkey_get_public($pem);
    while (openssl_error_string() !== false) {
        // 🧹 Its messages are ours alone; leave none behind for other code.
    }
    if ($opened === false) {
        return null;
    }

    return ['algorithm' => $key[3], 'pem' => $pem];
}

// ==============================================================================
// 🌍 Which web address is this?
// ==============================================================================

/**
 * 🌍 The name passkeys belong to on this copy of the site, and the addresses a
 *    page may have. PURE.
 *
 * Taken from the site's own address setting, never from the request alone. The
 * visitor must be on that address (with or without "www."), because a browser
 * refuses a passkey anywhere else: then the page does not offer one.
 *
 * @param string $siteUrl     The site_url setting ('' = not set)
 * @param string $requestHost The Host header, with a port if there is one
 * @return array{id: string, origins: array<int, string>} id '' = no passkeys here
 */
function passkeySite(string $siteUrl, string $requestHost): array
{
    $none  = ['id' => '', 'origins' => []];
    $parts = parse_url(trim($siteUrl));
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return $none;
    }

    $scheme = strtolower((string) $parts['scheme']);
    $host   = strtolower((string) $parts['host']);
    $port   = '';
    if (isset($parts['port'])) {
        $port = ':' . (int) $parts['port'];
    }
    // 🔒 Browsers offer passkeys on https only, and on this machine for tests.
    if ($scheme !== 'https' && !($scheme === 'http' && $host === 'localhost')) {
        return $none;
    }
    if (str_starts_with($host, 'www.')) {
        $host = substr($host, 4);
    }
    // 📌 A name, not an IP number.
    if (strlen($host) > 253 || preg_match('/\A(?:localhost|(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*)\z/', $host) !== 1) {
        return $none;
    }

    $names = [$host . $port, 'www.' . $host . $port];
    if (!in_array(strtolower(trim($requestHost)), $names, true)) {
        return $none;
    }

    return ['id' => $host, 'origins' => [$scheme . '://' . $names[0], $scheme . '://' . $names[1]]];
}

// ==============================================================================
// ✅ Checking an answer
// ==============================================================================

/**
 * 🧾 Is the browser's own note right: the kind of answer, OUR question, and a
 *    page of this site that is not inside another site's page? PURE.
 *
 * @param string             $clientData The note (JSON), as bytes
 * @param string             $type       'webauthn.create' or 'webauthn.get'
 * @param string             $challenge  The question that was asked, as bytes
 * @param array<int, string> $origins
 * @return bool
 */
function passkeyClientDataOk(string $clientData, string $type, string $challenge, array $origins): bool
{
    $note = json_decode($clientData, true);
    if (!is_array($note) || !isset($note['type'], $note['challenge'], $note['origin'])
        || !is_string($note['type']) || !is_string($note['challenge']) || !is_string($note['origin'])
    ) {
        return false;
    }
    if (isset($note['crossOrigin']) && $note['crossOrigin'] !== false) {
        return false;
    }

    return $challenge !== ''
        && $note['type'] === $type
        && hash_equals(passkeyBase64UrlEncode($challenge), $note['challenge'])
        && in_array($note['origin'], $origins, true);
}

/**
 * 🧾 The first, fixed part of what a device signs. PURE.
 *
 * @param string $authenticatorData
 * @param string $relyingPartyID
 * @return array{flags: int, count: int}|null Null when it is too short, for another
 *         website, or nobody touched the device
 */
function passkeyAuthenticatorData(string $authenticatorData, string $relyingPartyID): ?array
{
    if (strlen($authenticatorData) < 37 || $relyingPartyID === '' || !hash_equals(hash('sha256', $relyingPartyID, true), substr($authenticatorData, 0, 32))) {
        return null;
    }
    $flags = ord($authenticatorData[32]);

    // 👆 Bit 0: somebody was there. Bit 4 (it is backed up) cannot be set
    //    without bit 3 (it may be backed up).
    if (($flags & 1) !== 1 || (($flags & 16) !== 0 && ($flags & 8) === 0)) {
        return null;
    }

    return ['flags' => $flags, 'count' => unpack('N', substr($authenticatorData, 33, 4))[1]];
}

/**
 * ➕ Check a NEW passkey. PURE.
 *
 * @param string             $clientData        As bytes
 * @param string             $attestationObject As bytes
 * @param string             $challenge         The question that was asked, as bytes
 * @param string             $relyingPartyID    From passkeySite()
 * @param array<int, string> $origins           From passkeySite()
 * @return array{ok: bool, reason: string, id: string, publicKey: string, count: int}
 *         id and publicKey as bytes; reason: '', 'invalid', 'key' (a kind we
 *         cannot use) or 'id_too_long'
 */
function passkeyCheckNew(string $clientData, string $attestationObject, string $challenge, string $relyingPartyID, array $origins): array
{
    $answer = ['ok' => false, 'reason' => 'invalid', 'id' => '', 'publicKey' => '', 'count' => 0];

    if (strlen($attestationObject) > CUERCODE_PASSKEY_MAX_ANSWER_BYTES || !passkeyClientDataOk($clientData, 'webauthn.create', $challenge, $origins)) {
        return $answer;
    }

    try {
        $at     = 0;
        $object = passkeyCborRead($attestationObject, $at);
        if (!is_array($object) || $at !== strlen($attestationObject) || !isset($object['authData']) || !is_string($object['authData'])) {
            return $answer;
        }
        $authenticatorData = $object['authData'];
        $facts             = passkeyAuthenticatorData($authenticatorData, $relyingPartyID);
        // 📌 Bit 6: a key is included. After the fixed 37 bytes: the make of
        //    the device (16, not looked at), the length of the identity (2),
        //    the identity, and the public key.
        if ($facts === null || ($facts['flags'] & 64) === 0 || strlen($authenticatorData) < 55) {
            return $answer;
        }
        $idLength = unpack('n', substr($authenticatorData, 53, 2))[1];
        $id       = substr($authenticatorData, 55, $idLength);
        if ($idLength < 1 || strlen($id) !== $idLength) {
            return $answer;
        }

        $keyStart = 55 + $idLength;
        $at       = $keyStart;
        passkeyCborRead($authenticatorData, $at);
        $publicKey = substr($authenticatorData, $keyStart, $at - $keyStart);
        // 🧩 Bit 7: extra answers follow. None were asked for; they are skipped.
        if (($facts['flags'] & 128) !== 0) {
            passkeyCborRead($authenticatorData, $at);
        }
        if ($at !== strlen($authenticatorData)) {
            return $answer;
        }
    } catch (\UnexpectedValueException $e) {
        return $answer;
    }

    if ($idLength > CUERCODE_PASSKEY_MAX_ID_BYTES) {
        $answer['reason'] = 'id_too_long';
        return $answer;
    }
    if (passkeyPublicKey($publicKey) === null) {
        $answer['reason'] = 'key';
        return $answer;
    }

    return ['ok' => true, 'reason' => '', 'id' => $id, 'publicKey' => $publicKey, 'count' => $facts['count']];
}

/**
 * ✅ Check a passkey that is used to sign in. PURE.
 *
 * The device may count its answers. If it does, the number must go up: one that
 * does not means there may be two copies of the key. Passkeys kept in step
 * between devices always say 0.
 *
 * @param string             $clientData        As bytes
 * @param string             $authenticatorData As bytes
 * @param string             $signature         As bytes
 * @param string             $publicKey         The stored key (COSE), as bytes
 * @param int                $storedCount       The last number seen
 * @param string             $challenge         The question that was asked, as bytes
 * @param string             $relyingPartyID    From passkeySite()
 * @param array<int, string> $origins           From passkeySite()
 * @return array{ok: bool, reason: string, count: int} reason: '', 'invalid' or 'count'
 */
function passkeyCheckUse(
    string $clientData,
    string $authenticatorData,
    string $signature,
    string $publicKey,
    int $storedCount,
    string $challenge,
    string $relyingPartyID,
    array $origins
): array {
    $answer = ['ok' => false, 'reason' => 'invalid', 'count' => 0];

    if (strlen($authenticatorData) > CUERCODE_PASSKEY_MAX_ANSWER_BYTES || !passkeyClientDataOk($clientData, 'webauthn.get', $challenge, $origins)) {
        return $answer;
    }
    $facts = passkeyAuthenticatorData($authenticatorData, $relyingPartyID);
    $key   = passkeyPublicKey($publicKey);
    if ($facts === null || $key === null) {
        return $answer;
    }

    $verified = openssl_verify($authenticatorData . hash('sha256', $clientData, true), $signature, $key['pem'], OPENSSL_ALGO_SHA256);
    while (openssl_error_string() !== false) {
        // 🧹 As in passkeyPublicKey().
    }
    if ($verified !== 1) {
        return $answer;
    }

    if (($facts['count'] !== 0 || $storedCount !== 0) && $facts['count'] <= $storedCount) {
        $answer['reason'] = 'count';
        return $answer;
    }

    return ['ok' => true, 'reason' => '', 'count' => $facts['count']];
}

// ==============================================================================
// ❓ What the browser is asked
// ==============================================================================

/**
 * 👤 The account's own number as a passkey sees it: always the same for one
 *    account, with nothing personal in it. PURE.
 *
 * @param int $userID
 * @return string Bytes
 */
function passkeyUserHandle(int $userID): string
{
    return hash('sha256', 'cuercode-passkey-account|' . $userID, true);
}

/**
 * ❓ The question for making a new passkey (bytes as base64url). PURE.
 *
 * @param int                $userID
 * @param string             $email       Shown by the device, so the right one can be picked later
 * @param string             $displayName
 * @param string             $challenge   Bytes
 * @param string             $relyingPartyID
 * @param array<int, string> $existingIds Passkeys the account has already, so one device is not added twice
 * @return array<string, mixed>
 */
function passkeyOptionsNew(int $userID, string $email, string $displayName, string $challenge, string $relyingPartyID, array $existingIds): array
{
    $exclude = [];
    foreach ($existingIds as $id) {
        $exclude[] = ['type' => 'public-key', 'id' => $id];
    }
    if ($displayName === '') {
        $displayName = $email;
    }

    return [
        'rp'                     => ['id' => $relyingPartyID, 'name' => 'CueRCode'],
        'user'                   => ['id' => passkeyBase64UrlEncode(passkeyUserHandle($userID)), 'name' => $email, 'displayName' => $displayName],
        'challenge'              => passkeyBase64UrlEncode($challenge),
        'pubKeyCredParams'       => [['type' => 'public-key', 'alg' => CUERCODE_PASSKEY_ES256], ['type' => 'public-key', 'alg' => CUERCODE_PASSKEY_RS256]],
        'timeout'                => 120000,
        'excludeCredentials'     => $exclude,
        'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
        'attestation'            => 'none',
    ];
}

/**
 * ❓ The question for using a passkey (bytes as base64url). PURE.
 *
 * @param array<int, string> $ids The account's passkeys for this website
 * @param string             $challenge Bytes
 * @param string             $relyingPartyID
 * @return array<string, mixed>
 */
function passkeyOptionsUse(array $ids, string $challenge, string $relyingPartyID): array
{
    $allow = [];
    foreach ($ids as $id) {
        $allow[] = ['type' => 'public-key', 'id' => $id];
    }

    return [
        'challenge'        => passkeyBase64UrlEncode($challenge),
        'timeout'          => 120000,
        'rpId'             => $relyingPartyID,
        'allowCredentials' => $allow,
        'userVerification' => 'preferred',
    ];
}
