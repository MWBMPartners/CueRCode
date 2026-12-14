<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Run a command inside a PRETEND TERMINAL and answer its prompts
 * ==============================================================================
 *
 * Path: tests/lib/pretend_terminal.php
 *
 * WHY: the admin-access command asks for a password only when its keyboard
 * input is a real terminal, with the typing hidden (decision 0010). A test
 * can only reach that path through a "pseudo-terminal", which the standard
 * `script` tool makes. This runs a command that way and answers each prompt
 * one at a time, the way a person at the keyboard would: each step waits for
 * its prompt to appear AFTER the previous answer, then types its line.
 *
 * Moved here from tests/integration/admin_access_real_mysql.php (aiCliTty()),
 * which now calls it too, so the two real-database tests that type into the
 * command can never drift apart (#210, first Global Admin).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210)
 */

if (!function_exists('testPretendTerminalRun')) {
    /**
     * 🖥️ Run $command in a pretend terminal and answer its prompts.
     *
     * Returns null when this machine has no `script` tool this knows how to
     * use (macOS/BSD and Linux are supported), so the caller can say NOT RUN.
     *
     * @param array<int, string>                       $command The command and its arguments (no shell)
     * @param array<int, array{0: string, 1: string}>  $steps   [prompt to wait for, line to type]
     * @param array<string, string>|null               $env     The child's environment (null = this process's)
     * @param int                                      $seconds Longest the whole run may take
     * @return array{exit: int, out: string, stepsDone: int}|null
     */
    function testPretendTerminalRun(array $command, array $steps, ?array $env = null, int $seconds = 90): ?array
    {
        $scriptTool = '';
        foreach (['/usr/bin/script', '/bin/script'] as $candidate) {
            if (is_executable($candidate)) {
                $scriptTool = $candidate;
                break;
            }
        }
        if ($scriptTool === '') {
            return null;
        }

        if (PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'BSD') {
            // BSD/macOS: script -q <transcript file> <command...>
            $wrapped = array_merge([$scriptTool, '-q', '/dev/null'], $command);
        } elseif (PHP_OS_FAMILY === 'Linux') {
            // util-linux: script -q -e (pass the exit code on) -c "<command>" <transcript file>
            $quoted = [];
            foreach ($command as $part) {
                $quoted[] = escapeshellarg($part);
            }
            $wrapped = [$scriptTool, '-q', '-e', '-c', implode(' ', $quoted), '/dev/null'];
        } else {
            return null;
        }

        $pipes   = [];
        $process = proc_open($wrapped, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) {
            return null;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out        = '';
        $step       = 0;
        $searchFrom = 0;
        $deadline   = microtime(true) + $seconds;
        $status     = null;

        while (microtime(true) < $deadline) {
            $read   = [$pipes[1], $pipes[2]];
            $write  = null;
            $except = null;
            if (stream_select($read, $write, $except, 0, 100000) > 0) {
                foreach ($read as $readable) {
                    $chunk = fread($readable, 8192);
                    if (is_string($chunk)) {
                        $out .= $chunk;
                    }
                }
            }

            if ($step < count($steps)) {
                $promptAt = strpos($out, $steps[$step][0], $searchFrom);
                if ($promptAt !== false) {
                    fwrite($pipes[0], $steps[$step][1] . "\n");
                    $searchFrom = $promptAt + strlen($steps[$step][0]);
                    $step++;
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $out .= (string) stream_get_contents($pipes[2]);
                break;
            }
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        // proc_get_status() reports the exit code once; proc_close() after that gives -1.
        $exit = -1;
        if (is_array($status) && !$status['running']) {
            $exit = (int) $status['exitcode'];
            proc_close($process);
        } else {
            proc_terminate($process);
            proc_close($process);
        }

        return ['exit' => $exit, 'out' => $out, 'stepsDone' => $step];
    }
}
