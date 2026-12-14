<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Run a piece of PHP in a separate PHP, with its own memory limit
 * ==============================================================================
 *
 * Path: tests/lib/child_php.php
 *
 * WHY: the unit suite runs every test file in ONE PHP process, so the memory
 * left for a test depends on every file that ran before it. A test that
 * draws a large picture must measure what ONE web request has (the site's
 * memory_limit is 128M, public_html/.htaccess), not what is left after
 * thousands of other checks. On a PHP whose GD is built in (the php:8.4
 * Docker images, the usual Linux builds), picture memory counts against
 * memory_limit, and the 3,000-pixel check ran the whole suite out of memory
 * there (round-twenty-one check, L1, #212). Such a check runs here instead,
 * in a fresh PHP with the test bootstrap and the QR drawing code loaded.
 *
 * Moved here from tests/test_round15_review_fixes.php (r15Child()), which
 * now calls it too, so the two can never drift apart.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#212 L1)
 */

if (!function_exists('testRunPhpChild')) {
    /**
     * ▶️ Run a PHP snippet in a separate PHP with the given memory limit and
     *    temporary folder; the snippet starts with the test bootstrap and the
     *    QR generation functions loaded. It prints its answer after
     *    "@@RESULT@@" as JSON.
     *
     * @param string $code   PHP code (no opening tag)
     * @param string $memory memory_limit, for example '128M'
     * @param string $tmpDir The child's temporary folder (TMPDIR)
     * @return array{exit: int, result: mixed, out: string}
     */
    function testRunPhpChild(string $code, string $memory, string $tmpDir): array
    {
        $root   = dirname(__DIR__, 2);
        $script = $tmpDir . DIRECTORY_SEPARATOR . 'child_' . bin2hex(random_bytes(4)) . '.php';
        $boot   = '<?php' . PHP_EOL
            . 'require ' . var_export($root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
            . 'requireLibraryAutoloader();' . PHP_EOL
            . "foreach (['fn_validation.php', 'fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_accessible_pdf.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_qr_finder_shapes.php', 'fn_qr_generate.php', 'fn_api_generate.php'] as \$f) { requireFn(\$f); }" . PHP_EOL
            . 'unlink(__FILE__);' . PHP_EOL;
        file_put_contents($script, $boot . $code);

        $env           = getenv();
        $env['TMPDIR'] = $tmpDir;
        $pipes         = [];
        $process       = proc_open([PHP_BINARY, '-d', 'memory_limit=' . $memory, '-d', 'display_errors=stderr', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        @unlink($script);

        $result = null;
        $at     = strrpos($out, '@@RESULT@@');
        if ($at !== false) {
            $result = json_decode(trim(substr($out, $at + strlen('@@RESULT@@'))), true);
        }

        return ['exit' => $exit, 'result' => $result, 'out' => trim(substr($out . ' ' . $err, -400))];
    }
}
