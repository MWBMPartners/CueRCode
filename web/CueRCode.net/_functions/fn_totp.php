<?php
/**
 * ==============================================================================
 * 🔢 CueRCode - Authenticator app codes (#218, decision 0139)
 * ==============================================================================
 *
 * Path: _functions/fn_totp.php
 *
 * The six-digit codes an authenticator app shows (Google Authenticator,
 * Microsoft Authenticator, 1Password and the like). The site and the app share
 * a secret; every 30 seconds both work out the same six digits from the secret
 * and the time. Our own code, no library: it is short, and the standards
 * publish values to test it with (tests/test_second_step.php).
 *
 * Everything here is PURE: no database, no session, no clock.
 *
 * @package     CueRCode
 * @subpackage  Security
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 * @see         https://www.rfc-editor.org/rfc/rfc4226 - HOTP (the digits)
 * @see         https://www.rfc-editor.org/rfc/rfc6238 - TOTP (the time)
 * @see         https://www.rfc-editor.org/rfc/rfc4648 - Base32 (the secret as text)
 * @see         fn_second_step.php - who may use one, how often, and only once
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $totpScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $totpScriptFilename = '';
}
if (basename($totpScriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

/** @var int Seconds one code lasts. Every common app uses 30. */
const CUERCODE_TOTP_PERIOD = 30;

/** @var int Digits in a code. Every common app uses 6. */
const CUERCODE_TOTP_DIGITS = 6;

/** @var int Periods before and after now that are accepted too, for a clock that is a little off. */
const CUERCODE_TOTP_WINDOW = 1;

/** @var int Bytes in a new secret (160 bits, what RFC 4226 recommends). */
const CUERCODE_TOTP_SECRET_BYTES = 20;

/** @var string The Base32 alphabet of RFC 4648. */
const CUERCODE_BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * 🔤 Bytes as Base32 text, without the "=" filling (apps do not want it). PURE.
 *
 * @param string $bytes
 * @return string
 */
function totpBase32Encode(#[\SensitiveParameter] string $bytes): string
{
    $text   = '';
    $buffer = 0;
    $bits   = 0;

    for ($at = 0; $at < strlen($bytes); $at++) {
        $buffer = ($buffer << 8) | ord($bytes[$at]);
        $bits  += 8;
        while ($bits >= 5) {
            $bits  -= 5;
            $text  .= CUERCODE_BASE32_ALPHABET[($buffer >> $bits) & 31];
            $buffer = $buffer & ((1 << $bits) - 1);
        }
    }
    if ($bits > 0) {
        $text .= CUERCODE_BASE32_ALPHABET[($buffer << (5 - $bits)) & 31];
    }

    return $text;
}

/**
 * 🔤 Base32 text back to bytes. Spaces, capitals and "=" do not matter. PURE.
 *
 * @param string $text
 * @return string|null Null when it holds anything that is not Base32
 */
function totpBase32Decode(#[\SensitiveParameter] string $text): ?string
{
    $clean  = strtoupper(rtrim((string) preg_replace('/\s+/', '', $text), '='));
    $bytes  = '';
    $buffer = 0;
    $bits   = 0;

    for ($at = 0; $at < strlen($clean); $at++) {
        $value = strpos(CUERCODE_BASE32_ALPHABET, $clean[$at]);
        if ($value === false) {
            return null;
        }
        $buffer = ($buffer << 5) | $value;
        $bits  += 5;
        if ($bits >= 8) {
            $bits  -= 8;
            $bytes .= chr(($buffer >> $bits) & 255);
            $buffer = $buffer & ((1 << $bits) - 1);
        }
    }

    return $bytes;
}

/**
 * 🔢 The code for one counter value (RFC 4226, section 5.3). PURE.
 *
 * @param string $secret  The secret, as bytes
 * @param int    $counter For an app: which 30-second period since 1970
 * @param int    $digits
 * @return string With its leading zeros
 */
function totpCodeForCounter(#[\SensitiveParameter] string $secret, int $counter, int $digits = CUERCODE_TOTP_DIGITS): string
{
    $hash   = hash_hmac('sha1', pack('J', $counter), $secret, true);
    $offset = ord($hash[19]) & 15;
    $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

    return str_pad((string) ($number % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/**
 * 🧹 What was typed, as six digits: spaces, dashes and full-width digits are
 *    put right. PURE.
 *
 * @param string $typed
 * @return string '' when it is not a code at all
 */
function totpCleanCode(#[\SensitiveParameter] string $typed): string
{
    if (strlen($typed) > 64) {
        return '';
    }
    $code = (string) preg_replace('/[\s\-]+/u', '', mb_convert_kana($typed, 'n', 'UTF-8'));

    if (preg_match('/\A[0-9]{' . CUERCODE_TOTP_DIGITS . '}\z/', $code) !== 1) {
        return '';
    }

    return $code;
}

/**
 * ✅ Which period does this code belong to? Now, or one either side. PURE.
 *
 * All of them are always worked out, so the time taken says nothing.
 *
 * @param string $secret The secret, as bytes
 * @param string $code   From totpCleanCode()
 * @param int    $now    Unix time
 * @return int The period, or -1 when the code is wrong. If it fits two, the later one
 */
function totpMatchingPeriod(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $now): int
{
    $period = intdiv($now, CUERCODE_TOTP_PERIOD);
    $found  = -1;

    for ($step = -CUERCODE_TOTP_WINDOW; $step <= CUERCODE_TOTP_WINDOW; $step++) {
        if (hash_equals(totpCodeForCounter($secret, $period + $step), $code)) {
            $found = $period + $step;
        }
    }

    return $found;
}

/**
 * 🔗 The text inside the set-up picture. PURE.
 *
 * @param string $secret  The secret, as bytes
 * @param string $account Shown in the app under the site's name (the email address)
 * @param string $issuer  The site's name
 * @return string
 */
function totpSetUpAddress(#[\SensitiveParameter] string $secret, string $account, string $issuer = 'CueRCode'): string
{
    return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
        . '?secret=' . totpBase32Encode($secret) . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=' . CUERCODE_TOTP_DIGITS . '&period=' . CUERCODE_TOTP_PERIOD;
}
