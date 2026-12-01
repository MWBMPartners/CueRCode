<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: a copy that cannot tell which copy it is (decision 0085)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_unknown.php
 *
 * Decision 0085: a copy of the site whose marker is missing or wrong
 * ("unknown") still shows its pages, with a red warning to administrators,
 * but sends no email, takes no payments, calls no outside service of any
 * kind and uses none of the 'own' settings (addresses, keys, payment mode,
 * switches). The forms that need the human check are refused plainly
 * (unless the check is switched off for every copy). The live copy is
 * unaffected. getConfig() on a real database is section O of
 * tests/integration/site_copy_values_real_mysql.php.
 *
 * NO DATABASE IS OPENED and nothing connects anywhere: every outside call
 * here is a stand-in, or is refused before a connection is opened.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210, decision 0085)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_oauth.php');
requireFn('fn_human_check.php');
requireFn('fn_go2mylink.php');
requireFn('fn_email.php');

// ==============================================================================
// 🧠 The settings layer: none of the 'own' group, live's for the rest
// ==============================================================================
$scuLiveUrl = ['settingValue' => 'https://cuercode.net', 'settingType' => 'url', 'isSensitive' => 0, 'isEditable' => 1, 'updatedAt' => null];
foreach (['site_url', 'go2mylink_api_key', 'turnstile_secret_key', 'paypal_mode', 'paypal_client_secret', 'graph_client_secret', 'email_enabled', 'dynamic_qr_enabled', 'sso_google_client_id', 'graph_token_cache'] as $scuKey) {
    $scuResolved = siteCopySettingResolve($scuKey, $scuLiveUrl, 'unknown', []);
    assertEquals('unset', $scuResolved['source'], 'unknown copy: the own setting ' . $scuKey . ' is not used (never live\'s)');
    assertTrue($scuResolved['row'] === null, 'unknown copy: ' . $scuKey . ' has no row');
    assertTrue(siteCopySettingDefaultIsOff($scuKey, 'unknown'), 'unknown copy: ' . $scuKey . ' is off, never the code default');
    assertEquals('live', siteCopySettingResolve($scuKey, $scuLiveUrl, 'live', [])['source'], 'live: ' . $scuKey . ' is live\'s own row, as before');
    assertFalse(siteCopySettingDefaultIsOff($scuKey, 'live'), 'live: ' . $scuKey . ' keeps the code default, as before');
}
foreach (['email_from_name', 'link_check_cap_per_day', 'max_login_attempts', 'bot_protection_provider'] as $scuKey) {
    assertEquals('live', siteCopySettingResolve($scuKey, $scuLiveUrl, 'unknown', [])['source'], 'unknown copy: ' . $scuKey . ' (not an own setting) shows live\'s value');
}
assertEquals('', siteCopyLiveFallback('https://cuercode.net', 'unknown'), 'unknown copy: no code falls back to a live address');
assertEquals('https://cuercode.net', siteCopyLiveFallback('https://cuercode.net', 'live'), 'live falls back as before');

// ==============================================================================
// 🌐 The outside-call lock
// ==============================================================================
foreach (['live', 'alpha', 'beta', 'rc'] as $scuCopy) {
    assertEquals('', siteCopyOutsideCallRefusal('PayPal', $scuCopy), $scuCopy . ' may call outside services (a test copy with its own keys)');
}
assertContains('Nothing was sent to PayPal', siteCopyOutsideCallRefusal('PayPal', 'unknown'), 'unknown copy: nothing is sent, and the reason names the service');
assertContains('takes no payments', siteCopyUnknownAdvice(), 'the advice says no payments are taken');
assertContains('calls no outside service', siteCopyUnknownAdvice(), 'the advice says no outside service is called');
assertContains('sends no email', siteCopyUnknownAdvice(), 'the advice says no email is sent');

// 🧱 Every function in _functions/ that opens a connection asks first. A
//    future payment or other outside call cannot forget: this fails.
$scuOpeners = 0;
foreach (glob(CUERCODE_FUNCTIONS_DIR . 'fn_*.php') as $scuFile) {
    $scuCode = '';
    foreach (token_get_all((string) file_get_contents($scuFile)) as $scuToken) {
        if (is_array($scuToken)) {
            if ($scuToken[0] === T_COMMENT || $scuToken[0] === T_DOC_COMMENT) {
                continue;
            }
            $scuCode .= $scuToken[1];
            continue;
        }
        $scuCode .= $scuToken;
    }
    foreach (preg_split('/\nfunction /', $scuCode) as $scuChunk) {
        if (preg_match('/\b(curl_init|curl_multi_init|fsockopen|stream_socket_client|stream_context_create)\s*\(/', $scuChunk) !== 1) {
            continue;
        }
        $scuOpeners++;
        $scuName = strtok($scuChunk, '(');
        // 📧 #210 P6: sendEmailNow() asks emailCopyRecipientRefusal(), which
        //    asks emailCopyRefusal() first (an unknown copy emails nobody).
        $scuGuarded = str_contains($scuChunk, 'siteCopyOutsideCallRefusal(') || str_contains($scuChunk, 'emailCopyRefusal(') || str_contains($scuChunk, 'emailCopyRecipientRefusal(');
        assertTrue($scuGuarded, basename($scuFile) . ' ' . $scuName . '(): opens a connection only after asking siteCopyOutsideCallRefusal() (decision 0085)');
    }
}
assertTrue($scuOpeners >= 7, 'the connection openers were found (' . $scuOpeners . ')');

// ==============================================================================
// 🤖 The human check fails closed, plainly
// ==============================================================================
$scuCalls = 0;
$scuOptions = [
    'configGetter' => static function (string $key, mixed $default): mixed {
        // 🔑 Made-up keys, built from parts (as in test_human_check.php) so
        //    the secret scanner does not mistake them for real ones.
        $values = ['bot_protection_provider' => 'auto', 'turnstile_site_key' => 'site-' . 'turnstile' . '-PUBLIC', 'turnstile_secret_key' => 'secret-' . 'turnstile' . '-PRIVATE'];
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }
        return $default;
    },
    'storedState'  => static function (string $key): string {
        return 'missing';
    },
    'transport'    => static function (string $url, array $fields, int $timeout) use (&$scuCalls): array {
        $scuCalls++;
        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['success' => true, 'hostname' => 'cuercode.net']), 'error' => ''];
    },
    'allowedHosts' => ['cuercode.net'],
    'purpose'      => 'login',
    'tokenClaimer' => static function (string $hash, string $provider): string {
        return 'claimed';
    },
    'health'       => static function (string $provider, int $maxAgeSeconds): string {
        return 'down';
    },
    'outageLogger' => static function (string $event, array $details): bool {
        return true;
    },
    'logDue'       => static function (string $key, int $seconds): bool {
        return false;
    },
];
siteCopyValuesPretend('unknown');
$scuRefused = humanCheckVerifyRequest(['cf-turnstile-response' => 'token-1'], $scuOptions);
assertFalse($scuRefused['ok'], 'unknown copy: sign-in with a token is refused');
assertEquals('copy_unknown', $scuRefused['reason'], '... for the copy reason');
assertEquals(503, $scuRefused['httpCode'], '... as "unavailable" (503)');
assertEquals('HUMAN_CHECK_UNAVAILABLE', $scuRefused['errorCode'], '... with the existing error code');
assertContains('set-up problem on our side', $scuRefused['message'], '... in words a visitor understands');
assertFalse(str_contains($scuRefused['message'], 'marker'), '... without the server details (those are for admins)');
assertEquals(0, $scuCalls, '... and no provider was asked');
$scuNoToken = humanCheckVerifyRequest([], $scuOptions);
assertEquals('copy_unknown', $scuNoToken['reason'], 'unknown copy: no token and every provider "down" is still refused (no outage let-through)');
$scuNoKeys = $scuOptions;
$scuNoKeys['configGetter'] = static function (string $key, mixed $default): mixed {
    return $default;
};
assertEquals('copy_unknown', humanCheckVerifyRequest([], $scuNoKeys)['reason'], 'unknown copy with no keys: refused, never "off" (that would let every form through unchecked)');
$scuSwitchedOff = $scuOptions;
$scuSwitchedOff['configGetter'] = static function (string $key, mixed $default): mixed {
    if ($key === 'bot_protection_provider') {
        return 'none';
    }
    return $default;
};
$scuOff = humanCheckVerifyRequest([], $scuSwitchedOff);
assertTrue($scuOff['ok'] && $scuOff['reason'] === 'off', 'unknown copy with the check switched off for every copy ("none"): the forms work, nothing is called');
assertTrue(humanCheckCopyUnknownRefuses('auto', 'unknown') && humanCheckCopyUnknownRefuses('turnstile', 'unknown'), 'unknown copy: the check counts as on (and cannot be done)');
assertFalse(humanCheckCopyUnknownRefuses('none', 'unknown'), '... unless switched off');
assertFalse(humanCheckCopyUnknownRefuses('auto', 'alpha') || humanCheckCopyUnknownRefuses('auto', 'live'), 'known copies are not affected');
assertFalse(humanCheckEmailRouteChosen(['human_check_email_route' => '1']), 'unknown copy: the "confirm by email" route is not taken (no email is sent), so the form gets the plain refusal');
$scuPost = humanCheckHttpPost('https://127.0.0.1:1/siteverify', ['secret' => 'x', 'response' => 'y'], 1);
assertTrue($scuPost['ok'] === false && $scuPost['fault'] === 'ours' && str_contains($scuPost['error'], 'decision 0085'), 'unknown copy: the provider call itself is refused before connecting, as our fault (never "provider down")');

// 🔗 Go2My.Link and Google (one transport) and Microsoft
$scuG2 = go2mylinkReadSettings(static function (string $key, mixed $default): mixed {
    $values = ['go2mylink_api_key' => 'g2ml_test_key', 'go2mylink_api_base_url' => 'https://go2my.link/api/v1', 'dynamic_redirect_base_url' => 'https://QRmy.Link'];
    if (array_key_exists($key, $values)) {
        return $values[$key];
    }
    return $default;
}, static function (string $key): string {
    return 'present';
}, 'unknown');
assertEquals('copy_unknown', $scuG2['problem'], 'unknown copy: Go2My.Link is refused for the real reason, even if keys were readable');
$scuG2NoKey = go2mylinkReadSettings(static function (string $key, mixed $default): mixed {
    return '';
}, static function (string $key): string {
    return 'missing';
}, 'unknown');
assertEquals('copy_unknown', $scuG2NoKey['problem'], 'unknown copy without keys: still "copy unknown", not "not set up" (the admin is told the real reason)');
$scuTransport = go2mylinkHttpTransport(['method' => 'GET', 'url' => 'https://127.0.0.1:1/x', 'headers' => [], 'body' => null], 1);
assertTrue($scuTransport['ok'] === false && $scuTransport['sent'] === false && $scuTransport['errno'] === 2, 'unknown copy: the Go2My.Link / Web Risk transport sends nothing (refused before connecting)');
// (Microsoft and the sign-in providers: the lock in each function is
//  checked above; getGraphAccessToken() on a real database is section O of
//  site_copy_values_real_mysql.php.)

// 🟢 Live: the same calls are made as before
siteCopyValuesPretend('live');
$scuCalls = 0;
$scuLive = humanCheckVerifyRequest(['cf-turnstile-response' => 'token-2'], $scuOptions);
assertTrue($scuLive['ok'] && $scuLive['reason'] === 'passed' && $scuCalls === 1, 'live: the human check asks the provider and passes, as before');
assertTrue(humanCheckEmailRouteChosen(['human_check_email_route' => '1']), 'live: the email route works as before');
$scuLiveTransport = go2mylinkHttpTransport(['method' => 'GET', 'url' => 'https://127.0.0.1:1/x', 'headers' => [], 'body' => null], 1);
assertTrue($scuLiveTransport['ok'] === false && $scuLiveTransport['errno'] !== 2, 'live: the transport really tries to connect, as before (errno ' . $scuLiveTransport['errno'] . ')');
siteCopyValuesPretend(null);

// ==============================================================================
// 🟥 The red warning for administrators
// ==============================================================================
$scuHeader = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'header.php');
assertContains('if ($headerShowAdminLink && function_exists(\'siteCopyCurrent\') && !siteCopyIsKnown(siteCopyCurrent()))', $scuHeader, 'the page header shows the warning only to a signed-in Global Admin on an unknown copy');
assertContains('id="site-copy-unknown-banner"', $scuHeader, '... as a red alert at the top of the page');
$scuNav = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'admin_nav.php');
assertContains('if (isset($headerCopyUnknownNotice) && $headerCopyUnknownNotice !== \'\')', $scuNav, 'the admin pages do not repeat it');
