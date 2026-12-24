<?php
/**
 * ==============================================================================
 * 🔒 CueRCode - A small https front for PHP's built-in web server, for tests
 * ==============================================================================
 *
 * Path: tests/lib/tls_front_server.php
 *
 * PHP's own web server speaks plain HTTP only. This listens with a real
 * (throwaway) certificate, passes each request on to that server unchanged and
 * the answer back, so the PHP client can be tested over real https against the
 * real API. It can also spoil an answer on purpose.
 *
 * How it is run (by a test, never by hand on a real site):
 *   php tls_front_server.php <certFile> <keyFile> <logFile> <faultFile> <host:port> [address to listen on]
 * It prints "PORT <number>" when ready and stops when its standard input closes.
 *
 * <faultFile>: one fault for each coming request, one a line, used up from the
 * top; without one the answer is passed back as it is.
 *     drop         the request reaches the API; nothing comes back
 *     half         ...and only half the answer comes back
 *     hang         the connection is held for 3 seconds, then closed
 *     refuse       closed before the request reaches the API
 *     status N S   answers N itself; S: the Retry-After header (- for none)
 *     redirect     302 to /api/v1/me on this same server
 *     big          200 with 3 MB
 *     echo         400 that repeats the key it was sent
 *     html         200 with a web page
 *
 * <logFile>: a line for each request: method, path, the Idempotency-Key and
 * what was done. Never the API key.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @see         tests/integration/php_client_real_mysql.php
 */

if (PHP_SAPI !== 'cli' || !isset($argv[5])) {
    exit('Command line only: <certFile> <keyFile> <logFile> <faultFile> <host:port>');
}
[, $tfCert, $tfKey, $tfLog, $tfFaults, $tfBackend] = $argv;

$tfListen = '127.0.0.1';
if (isset($argv[6]) && str_starts_with($argv[6], '127.')) {
    $tfListen = $argv[6];
}
$tfServer = stream_socket_server('tls://' . $tfListen . ':0', $tfErrno, $tfErrstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create([
    'ssl' => ['local_cert' => $tfCert, 'local_pk' => $tfKey, 'verify_peer' => false, 'crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER],
]));
if ($tfServer === false) {
    fwrite(STDERR, 'could not listen: ' . $tfErrstr . PHP_EOL);
    exit(1);
}
$tfName = (string) stream_socket_get_name($tfServer, false);
fwrite(STDOUT, 'PORT ' . substr($tfName, strrpos($tfName, ':') + 1) . PHP_EOL);
fflush(STDOUT);

/**
 * 📥 Read one whole request.
 *
 * @param resource $tfClient
 * @return array{head: string, body: string}|null
 */
function tfRead($tfClient): ?array
{
    stream_set_timeout($tfClient, 10);
    $tfText = '';
    while (!str_contains($tfText, "\r\n\r\n")) {
        $tfPiece = fread($tfClient, 65536);
        if ($tfPiece === false || $tfPiece === '') {
            return null;
        }
        $tfText .= $tfPiece;
    }
    [$tfHead, $tfBody] = explode("\r\n\r\n", $tfText, 2);
    $tfLength = 0;
    if (preg_match('/^content-length:\s*(\d+)/im', $tfHead, $tfMatch) === 1) {
        $tfLength = (int) $tfMatch[1];
    }
    while (strlen($tfBody) < $tfLength) {
        $tfPiece = fread($tfClient, 65536);
        if ($tfPiece === false || $tfPiece === '') {
            return null;
        }
        $tfBody .= $tfPiece;
    }
    return ['head' => $tfHead, 'body' => $tfBody];
}

/**
 * ✉️ Write all of it.
 *
 * @param resource $tfTo
 */
function tfWrite($tfTo, string $tfText): void
{
    while ($tfText !== '') {
        $tfDone = @fwrite($tfTo, $tfText);
        if ($tfDone === false || $tfDone === 0) {
            return;
        }
        $tfText = substr($tfText, $tfDone);
    }
}

while (true) {
    $tfReady = [$tfServer, STDIN];
    $tfNone  = null;
    if (@stream_select($tfReady, $tfNone, $tfNone, 1) === false) {
        break;
    }
    if (in_array(STDIN, $tfReady, true)) {
        $tfInput = fread(STDIN, 1024);
        if ($tfInput === '' || $tfInput === false) {
            break;
        }
    }
    if (!in_array($tfServer, $tfReady, true)) {
        continue;
    }
    $tfClient = @stream_socket_accept($tfServer, 5);
    if ($tfClient === false) {
        // 🔐 The visitor did not trust the certificate and left.
        file_put_contents($tfLog, 'no secure connection' . PHP_EOL, FILE_APPEND);
        continue;
    }
    $tfRequest = tfRead($tfClient);
    if ($tfRequest === null) {
        fclose($tfClient);
        continue;
    }

    $tfLines = (array) file($tfFaults, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $tfFault = (string) array_shift($tfLines);
    file_put_contents($tfFaults, implode(PHP_EOL, $tfLines));

    [$tfMethod, $tfPath] = explode(' ', $tfRequest['head']);
    $tfLabel = '-';
    if (preg_match('/^idempotency-key:\s*(\S+)/im', $tfRequest['head'], $tfMatch) === 1) {
        $tfLabel = $tfMatch[1];
    }
    file_put_contents($tfLog, $tfMethod . ' ' . $tfPath . ' ' . $tfLabel . ' ' . $tfFault . PHP_EOL, FILE_APPEND);

    $tfAnswer = '';
    if ($tfFault === 'refuse') {
        fclose($tfClient);
        continue;
    }
    if ($tfFault === 'hang') {
        sleep(3);
        fclose($tfClient);
        continue;
    }
    if (preg_match('/^status (\d{3}) (.+)$/D', $tfFault, $tfMatch) === 1) {
        $tfAnswer = 'HTTP/1.1 ' . $tfMatch[1] . " Test\r\nContent-Type: application/json\r\nConnection: close\r\n";
        if ($tfMatch[2] !== '-') {
            $tfAnswer .= 'Retry-After: ' . $tfMatch[2] . "\r\n";
        }
        $tfAnswer .= "\r\n" . '{"success":false,"message":"A test answer.","data":{},"error_code":"TEST_ANSWER"}';
    } elseif ($tfFault === 'redirect') {
        $tfAnswer = "HTTP/1.1 302 Found\r\nLocation: /api/v1/me\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    } elseif ($tfFault === 'big') {
        $tfAnswer = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n" . str_repeat(' ', 3000000);
    } elseif ($tfFault === 'html') {
        $tfAnswer = "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nConnection: close\r\n\r\n<!DOCTYPE html><title>Hello</title>";
    } elseif ($tfFault === 'echo') {
        preg_match('/^x-api-key:\s*(\S+)/im', $tfRequest['head'], $tfMatch);
        $tfAnswer = "HTTP/1.1 400 Bad\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
            . json_encode(['success' => false, 'message' => str_repeat('x', 990) . ' ' . $tfMatch[1], 'data' => [], 'error_code' => $tfMatch[1]]);
    } else {
        $tfInside = stream_socket_client('tcp://' . $tfBackend, $tfErrno, $tfErrstr, 10);
        if ($tfInside !== false) {
            stream_set_timeout($tfInside, 60);
            $tfHead = (string) preg_replace('/^connection:.*\r\n/im', '', $tfRequest['head'] . "\r\n");
            tfWrite($tfInside, $tfHead . "Connection: close\r\n\r\n" . $tfRequest['body']);
            $tfAnswer = (string) stream_get_contents($tfInside);
            fclose($tfInside);
        }
    }
    if ($tfFault === 'drop') {
        $tfAnswer = '';
    }
    if ($tfFault === 'half') {
        $tfAnswer = substr($tfAnswer, 0, intdiv(strlen($tfAnswer), 2));
    }
    tfWrite($tfClient, $tfAnswer);
    @fclose($tfClient);
}
