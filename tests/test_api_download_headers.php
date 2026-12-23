<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - A download's cross-site and cache headers (#226)
 * ==============================================================================
 *
 * Path: tests/test_api_download_headers.php
 *
 * Runs the real handleDownload() behind PHP's built-in web server, after the
 * real emitCorsHeaders() (the same order as the API router), and reads the
 * headers a caller really receives:
 *   - a website on the allowed list gets exactly its own address back;
 *   - any other website, or a blank setting, gets no cross-site header;
 *   - "*" (chosen on purpose) still gives "*";
 *   - the file is never to be kept by a shared cache or the browser.
 * The database is a stand-in: no real one is opened.
 *
 * ⚠️ NOT covered: Apache's mod_expires (PHP's server has no such thing).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#226)
 * @see         web/CueRCode.net/_functions/fn_api_download.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

$dlhFunctions = CUERCODE_FUNCTIONS_DIR;

assertContains(
    'emitCorsHeaders();',
    (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php'),
    '#226: the API router sends the cross-site header (the download handler no longer does)'
);

if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
    assertTrue(true, 'download header cases skipped (no proc_open, or Windows)');
    return;
}

$dlhUuid = 'a1b2c3d4-e5f6-4890-abcd-ef1234567890';
$dlhRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_dlh_' . bin2hex(random_bytes(4));
mkdir($dlhRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'qrcodes', 0700, true);
$dlhPicture = $dlhRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . $dlhUuid . '.png';
file_put_contents($dlhPicture, 'stand-in picture bytes');

// 🎭 The stand-in "router": the settings, the database row, then the real code.
file_put_contents($dlhRoot . DIRECTORY_SEPARATOR . 'router.php', <<<'PHP'
<?php
define('CUERCODE_UPLOADS_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR);
function getConfig(string $key, mixed $default = null): mixed
{
    if ($key === 'api_cors_allowed_origins') {
        return (string) ($_SERVER['HTTP_X_TEST_SETTING'] ?? '');
    }
    return $default;
}
function dbQuery(string $sql, string $types = '', array $params = []): object
{
    return new class {
        public function get_result(): object
        {
            return new class {
                public function fetch_assoc(): array
                {
                    return [
                        'qrID' => 1, 'qrUUID' => 'x', 'typeName' => 'url', 'qrOutputFormat' => 'png',
                        'qrFilePath' => '', 'userID' => null, 'isPublic' => 0, 'deletedAt' => null,
                        'linkedDynamicCodes' => 0,
                    ];
                }
            };
        }
        public function close(): void
        {
        }
    };
}
$functions = getenv('DLH_FUNCTIONS');
require $functions . 'fn_response.php';
require $functions . 'fn_redirects.php';
require $functions . 'fn_api_download.php';
emitCorsHeaders();
handleDownload('a1b2c3d4-e5f6-4890-abcd-ef1234567890');
PHP);

$dlhProbe = stream_socket_server('tcp://127.0.0.1:0');
$dlhName  = (string) stream_socket_get_name($dlhProbe, false);
fclose($dlhProbe);
$dlhPort = (int) substr($dlhName, (int) strrpos($dlhName, ':') + 1);

$dlhServer = itWebServerStart(
    ['-S', '127.0.0.1:' . $dlhPort, $dlhRoot . DIRECTORY_SEPARATOR . 'router.php'],
    $dlhRoot . DIRECTORY_SEPARATOR . 'server.log',
    array_merge(getenv(), ['DLH_FUNCTIONS' => $dlhFunctions])
);

/**
 * 📨 One request: the response headers (lower-case name => every value) and body.
 *
 * @return array{headers: array<string, array<int, string>>, body: string}
 */
function dlhRequest(int $port, string $setting, string $origin): array
{
    $context = stream_context_create(['http' => [
        'header'        => 'Origin: ' . $origin . "\r\n" . 'X-Test-Setting: ' . $setting . "\r\n",
        'timeout'       => 5,
        'ignore_errors' => true,
    ]]);
    $stream = false;
    for ($attempt = 0; $attempt < 50 && $stream === false; $attempt++) {
        $stream = @fopen('http://127.0.0.1:' . $port . '/', 'r', false, $context);
        if ($stream === false) {
            usleep(100000);
        }
    }
    if ($stream === false) {
        return ['headers' => [], 'body' => ''];
    }
    $headers = [];
    foreach (stream_get_meta_data($stream)['wrapper_data'] as $line) {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $headers[strtolower($parts[0])][] = trim($parts[1]);
        }
    }
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    return ['headers' => $headers, 'body' => $body];
}

assertTrue($dlhServer !== null, '#226: the test web server started');

if ($dlhServer !== null) {
    $dlhList = 'https://go2my.link, https://app.example';

    $dlhAllowed = dlhRequest($dlhPort, $dlhList, 'https://app.example');
    assertEquals('stand-in picture bytes', $dlhAllowed['body'], '#226: the file is streamed');
    assertEquals(['https://app.example'], $dlhAllowed['headers']['access-control-allow-origin'] ?? [], '#226: an allowed website gets exactly its own address back, never the whole list');
    assertEquals(['Origin'], $dlhAllowed['headers']['vary'] ?? [], '#226: ...marked as depending on who asked');
    assertEquals(['private, no-store, max-age=0'], $dlhAllowed['headers']['cache-control'] ?? [], '#226: no shared cache and no browser keeps a download');
    assertEquals(['Thu, 01 Jan 1970 00:00:00 GMT'], $dlhAllowed['headers']['expires'] ?? [], '#226: already expired, so Apache adds no lifetime of its own');

    $dlhRefused = dlhRequest($dlhPort, $dlhList, 'https://evil.example');
    assertEquals([], $dlhRefused['headers']['access-control-allow-origin'] ?? [], '#226: a website not on the list gets no cross-site header');

    $dlhBlank = dlhRequest($dlhPort, '', 'https://app.example');
    assertEquals([], $dlhBlank['headers']['access-control-allow-origin'] ?? [], '#226: a blank setting gives no cross-site header (not an empty one)');

    $dlhStar = dlhRequest($dlhPort, '*', 'https://app.example');
    assertEquals(['*'], $dlhStar['headers']['access-control-allow-origin'] ?? [], '#226: "*", chosen on purpose, still works');

    itWebServerStop($dlhServer);
}

unlink($dlhPicture);
unlink($dlhRoot . DIRECTORY_SEPARATOR . 'router.php');
@unlink($dlhRoot . DIRECTORY_SEPARATOR . 'server.log');
rmdir($dlhRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'qrcodes');
rmdir($dlhRoot . DIRECTORY_SEPARATOR . 'uploads');
rmdir($dlhRoot);
