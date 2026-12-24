<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: the PHP client apps download
 * ==============================================================================
 *
 * Path: tests/test_php_client.php
 *
 * What needs no server: what it refuses before anything is sent, and that the
 * master copies stay fit to hand out. The rest, over real https, is in
 * tests/integration/php_client_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         ../web/CueRCode.net/_includes/downloads/php-client/CueRCodeClient.php
 */

require_once __DIR__ . '/bootstrap.php';

$phcSite   = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$phcFolder = $phcSite . '_includes' . DIRECTORY_SEPARATOR . 'downloads' . DIRECTORY_SEPARATOR . 'php-client' . DIRECTORY_SEPARATOR;
$phcClient = (string) file_get_contents($phcFolder . 'CueRCodeClient.php');
$phcSample = (string) file_get_contents($phcFolder . 'sample-app.php');
$phcPage   = (string) file_get_contents($phcSite . 'public_html/developers/php-client/index.php');
require_once $phcFolder . 'CueRCodeClient.php';

/**
 * 🚨 The error code of a call, or '' when it worked.
 */
function phcRefusal(callable $phcCall): string
{
    try {
        $phcCall();
    } catch (CueRCodeClientError $phcError) {
        return $phcError->errorCode;
    }
    return '';
}

$phcKey = 'cuercode_' . str_repeat('ab', 20);
foreach (['', 'x', $phcKey . "\n", $phcKey . "\r\nX-Other: 1", strtoupper($phcKey), substr($phcKey, 0, -1), ' ' . $phcKey] as $phcWrong) {
    assertEquals('NOT_SENT', phcRefusal(static fn() => new CueRCodeClient($phcWrong)), 'php client: refused as a key: ' . json_encode(substr($phcWrong, -14)));
}
assertEquals('NOT_SENT', phcRefusal(static fn() => new CueRCodeClient($phcKey, 'http://cuercode.net')), 'php client: an http address is refused');
assertEquals('NOT_SENT', phcRefusal(static fn() => new CueRCodeClient($phcKey, 'https://cuercode.net', 0)), 'php client: no time at all is refused');
$phcObject = new CueRCodeClient($phcKey, 'https://127.0.0.1:1');
assertEquals('NOT_SENT', phcRefusal(static fn() => $phcObject->make('dynamic_url', ['destination_url' => 'https://example.com/'])), 'php client: a dynamic code is refused before anything is sent');
assertEquals('NOT_SENT', phcRefusal(static fn() => $phcObject->make('url', ['url' => 'x'], [], ['external_reff' => 'a'])), 'php client: an option that does not exist is refused, not ignored');
assertEquals('NOT_SENT', phcRefusal(static fn() => $phcObject->make('url', ['url' => 'x'], [], ['idempotency_key' => "a\r\nX-Other: 1"])), 'php client: a label cannot add a header');
assertEquals('NOT_SENT', phcRefusal(static fn() => $phcObject->download('../me')), 'php client: an id cannot change the address');

// 🔒 The safety options are there, once, and never the other way.
foreach (['CURLOPT_SSL_VERIFYPEER    => true', 'CURLOPT_SSL_VERIFYHOST    => 2', 'CURLOPT_FOLLOWLOCATION    => false', 'CURLOPT_PROTOCOLS         => CURLPROTO_HTTPS'] as $phcLine) {
    assertEquals(1, substr_count($phcClient, $phcLine), 'php client: ' . $phcLine);
}
assertEquals(4, preg_match_all('/CURLOPT_(SSL_VERIFYPEER|SSL_VERIFYHOST|FOLLOWLOCATION|PROTOCOLS)/', $phcClient), 'php client: and nothing else sets them');

// 📦 One file that stands alone: apps have none of our own functions.
assertEquals(0, preg_match('/\b(require|include)(_once)?\b[^*\n]*;/', (string) preg_replace('#/\*.*?\*/#s', '', $phcClient)), 'php client: it loads no other file');
assertEquals(1, preg_match("/public const VERSION = '(\d+\.\d+\.\d+)';/", $phcClient, $phcVersion), 'php client: it has a version');
assertTrue(str_contains($phcPage, '<li><strong>' . ($phcVersion[1] ?? '?') . '</strong> ('), 'php client: the page tells what is new in this version');
foreach (['make', 'makeWithoutKeeping', 'makeBarcode', 'findByReference', 'download', 'change', 'delete', 'whoAmI'] as $phcMethod) {
    assertTrue(method_exists('CueRCodeClient', $phcMethod) && str_contains($phcPage, '<dt><code>' . $phcMethod . '('), 'php client: the page describes ' . $phcMethod . '()');
}
assertEquals(8, substr_count($phcPage, '<dt><code>'), 'php client: and nothing it cannot do');
assertTrue(str_contains($phcSample, "'CueRCodeClient.php'"), 'php client: the sample uses it');

// ==============================================================================
// #225 review: M1, M2, L1-L7, I1
// ==============================================================================

// 🏷️ M1: a failed make()/makeBarcode() carries the label it tried, so a caller
//    can try again later with that same label. Proved live (needs a real
//    server that gives up): tests/integration/php_client_real_mysql.php.
$phcError = new ReflectionClass('CueRCodeClientError');
assertTrue($phcError->hasProperty('idempotencyKey'), 'M1: CueRCodeClientError has an idempotencyKey property');
assertEquals('?string', (string) $phcError->getConstructor()->getParameters()[4]->getType(), 'M1: it is the constructor\'s 5th argument, and it is optional');
assertTrue($phcError->getConstructor()->getParameters()[4]->isDefaultValueAvailable() && $phcError->getConstructor()->getParameters()[4]->getDefaultValue() === null, 'M1: ...defaulting to null');
foreach (['That promise holds only for the retries made INSIDE one call', 'idempotencyKey and pass that same value in if you try again later'] as $phcText) {
    assertTrue(str_contains($phcClient, $phcText), 'M1: the file header says: ' . $phcText);
}
foreach (['php-client' => $phcPage, 'integration' => (string) file_get_contents($phcSite . 'public_html/developers/integration/index.php')] as $phcGuideName => $phcGuideText) {
    assertTrue(str_contains($phcGuideText, 'idempotencyKey'), 'M1: the ' . $phcGuideName . ' guide tells a caller to read CueRCodeClientError::$idempotencyKey back');
}

// 🚫 M2: the integration guide names a address that is kept aside for exactly
//    this and can never answer for real, and warns against a real site.
$phcIntegration = (string) file_get_contents($phcSite . 'public_html/developers/integration/index.php');
assertTrue(str_contains($phcIntegration, 'cuercode.invalid') && str_contains($phcIntegration, "Never put a real site's address there") && str_contains($phcIntegration, 'it would receive your key'), 'M2: the "wrong address" check names cuercode.invalid and warns against a real site, which would receive your key');

// 🔎 L1: the sample app gives the "no keep_days" retry its OWN fixed label
//    (never the first try's one, which now means a different shaped request)
//    and copes with IDEMPOTENCY_CODE_DELETED on that second try too.
assertTrue(str_contains($phcSample, "'sample-nokeepdays-' . \$fingerprint"), 'L1: the retry without keep_days gets its own, different, fixed label');
assertEquals(2, substr_count($phcSample, 'IDEMPOTENCY_CODE_DELETED'), 'L1: IDEMPOTENCY_CODE_DELETED is handled on both the first AND the second try');

// 🔎 L2: the function no longer claims to search by reference first (it never
//    did) - its own fixed label already gives back the one code there is.
assertFalse(str_contains($phcSample, 'find the code made earlier'), 'L2: the comment no longer claims to search for a code made earlier');
assertTrue(str_contains($phcSample, 'rather than'), 'L2: it explains why a search is not needed instead');

// 🚫 L3: an idempotency_key with a leading or trailing space is refused.
foreach ([' x', 'x ', ' x ', "\tx"] as $phcPadded) {
    assertEquals('NOT_SENT', phcRefusal(static fn() => $phcObject->make('url', ['url' => 'x'], [], ['idempotency_key' => $phcPadded])), 'L3: a padded label is refused: ' . json_encode($phcPadded));
}
// 🌐 A space INSIDE a label is still allowed (unchanged): proved live by
//    php_client_real_mysql.php's own 'job 1' label, made and matched again.

// 🙈 L4: the key is wrapped so var_export() and (array) hide it too, not only
//    var_dump()/print_r() (__debugInfo() only ever controlled those two).
//    Proved end to end (a real key, real casts): php_client_real_mysql.php.
assertEquals(1, preg_match('/private readonly \\\\SensitiveParameterValue \$apiKey;/', $phcClient), 'L4: the API key is stored wrapped in a SensitiveParameterValue');
assertEquals(0, preg_match('/private readonly string \$apiKey;/', $phcClient), 'L4: ...never as a plain string any more');

// 🔁 L5: a DELETE's 404 counts as "it already worked" only straight after a
//    try that gave no clear answer. Proved live: php_client_real_mysql.php.
assertTrue(str_contains($phcClient, "in_array(\$previousProblem->httpStatus, [502, 504], true)"), 'L5: only a gateway fault (502, 504) or no answer at all count as "unclear"');
assertFalse(str_contains($phcClient, '$tries > 1'), 'L5: it no longer judges by how many tries there have been, only by what the one just before said');

// 🔡 L6 (query names decoded the way PHP decodes them before being compared,
//    rather than matched against a fixed list of written-out separator
//    forms): tests/test_log_mask.php, which owns fn_log_mask.php's tests.

// 🖼️ L7: the API description no longer gives 410 a second meaning it does not
//    have any more (a missing picture is 503 CONTENT_UNREADABLE instead).
$phcOpenApi = (string) file_get_contents($phcSite . 'public_html/api/v1/openapi.json');
assertFalse(str_contains($phcOpenApi, 'or its picture is no longer available'), 'L7: the 410 IdempotencyCodeDeleted description no longer mentions a missing picture');
assertTrue(str_contains($phcIntegration, 'if it is missing, wait a minute'), 'L7: the guide says what to do when there is no Retry-After header');

// ℹ️ I1: a test site's rate limits are the same OR LOWER, never higher.
assertTrue(str_contains($phcIntegration, 'the same, or lower') && str_contains($phcIntegration, 'the stricter'), 'I1: the guide says test-site limits are the same or lower, never higher');

// 🔏 Changed without a new version? Copies in other projects could not tell.
//    A change to the client needs a new VERSION and its fingerprint here.
$phcKnown = [
    '1.0.0' => '6feaf1b45c9675e3cdc6565b3b14b93fe1a4826e3f4bf20141473fa9eecce3ee',
    '1.1.0' => '7f96e9112a1b37d0952b85cd35bdc62bbb5a60aa88cb9d63cce3dcfd756d4927',
];
assertEquals($phcKnown[$phcVersion[1] ?? ''] ?? 'unknown version', hash('sha256', $phcClient), 'php client: this version is exactly the one that was handed out');
