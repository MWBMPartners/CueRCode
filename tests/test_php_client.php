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

// 🔏 Changed without a new version? Copies in other projects could not tell.
//    A change to the client needs a new VERSION and its fingerprint here.
$phcKnown = ['1.0.0' => '6feaf1b45c9675e3cdc6565b3b14b93fe1a4826e3f4bf20141473fa9eecce3ee'];
assertEquals($phcKnown[$phcVersion[1] ?? ''] ?? 'unknown version', hash('sha256', $phcClient), 'php client: this version is exactly the one that was handed out');
