<?php
/**
 * ==============================================================================
 * 🟢 CueRCode - Run a small JavaScript check under Node.js (tests only)
 * ==============================================================================
 *
 * Path: tests/lib/node_runner.php
 *
 * Several tests run the site's REAL browser scripts under Node.js with a
 * small stand-in page (no browser, no network). This file holds the two
 * shared steps so each test does not repeat them:
 *   - testNodeBinary()     finds Node.js ('' when it is not installed);
 *   - testRunNodeScript()  writes a harness to a temporary file, runs it with
 *                          the given arguments and returns its exit code and
 *                          output (the temporary file is always removed).
 *
 * Where Node.js is missing a test should record a NOTE and skip only its
 * behaviour part (GitHub's ubuntu-latest runners have Node.js).
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#162, shared by the widget and scanner-alert tests)
 * @see         https://www.php.net/manual/en/function.proc-open.php
 */

if (!function_exists('testNodeBinary')) {
    /**
     * 🔎 The path of the Node.js program, or '' when it cannot be found or
     *    proc_open() is not available.
     *
     * @return string
     */
    function testNodeBinary(): string
    {
        if (!function_exists('proc_open')) {
            return '';
        }
        // 📌 The usual places first (Homebrew on Apple silicon and Intel, Linux).
        foreach (['/opt/homebrew/bin/node', '/usr/local/bin/node', '/usr/bin/node'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        // 🔁 Otherwise ask the shell's search path.
        if (function_exists('exec')) {
            $found = [];
            exec('command -v node 2>/dev/null', $found);
            if (isset($found[0]) && is_executable(trim($found[0]))) {
                return trim($found[0]);
            }
        }
        return '';
    }
}

if (!function_exists('testRunNodeScript')) {
    /**
     * ▶️ Run a JavaScript harness under Node.js.
     *
     * @param string             $node      From testNodeBinary() (must not be '')
     * @param string             $harness   The JavaScript source to run
     * @param array<int, string> $arguments Passed to the harness (process.argv[2] onwards)
     * @return array{exit: int, out: string, err: string}
     */
    function testRunNodeScript(string $node, string $harness, array $arguments = []): array
    {
        $file = tempnam(sys_get_temp_dir(), 'cuercode_node_');
        if ($file === false) {
            return ['exit' => -1, 'out' => '', 'err' => 'could not create a temporary file'];
        }
        // 📌 Node.js reads the file by name; the ".js" ending is not required.
        file_put_contents($file, $harness);

        $pipes   = [];
        $process = proc_open(array_merge([$node, $file], $arguments), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            @unlink($file);
            return ['exit' => -1, 'out' => '', 'err' => 'could not start Node.js'];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        @unlink($file);

        return ['exit' => $exit, 'out' => $out, 'err' => $err];
    }
}
