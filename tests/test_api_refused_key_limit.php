<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Refused API keys have a limit of their own (#230)
 * ==============================================================================
 *
 * Path: tests/test_api_refused_key_limit.php
 *
 * Runs checkRateLimit() and apiEnforceRateLimit() in a separate PHP with a
 * stand-in request log (the runner shares one process, so dbQuery() cannot be
 * defined here). The same rule is checked over real HTTP against a real
 * database in tests/integration/api_contract_real_mysql.php (part H).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#230)
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';

$rkReport = testRunPhpChild(<<<'PHP'
requireFn('fn_client_ip.php');
requireFn('fn_api_auth.php');

// 🧱 Stand-in request log: each entry is [apiKeyID, address, endpoint].
class RkStatement
{
    public function __construct(private int $count = 0) {}
    public function get_result(): self { return $this; }
    public function fetch_assoc(): array { return ['requestCount' => $this->count]; }
    public function close(): void {}
}
function dbQuery(string $sql, string $types = '', array $params = []): RkStatement
{
    if (str_starts_with($sql, 'INSERT')) {
        $GLOBALS['rkLog'][] = [$params[0], $params[1], $params[2]];
        return new RkStatement();
    }
    if (str_starts_with($sql, 'DELETE')) {
        return new RkStatement();
    }
    $count = 0;
    foreach ($GLOBALS['rkLog'] as [$keyId, $address, $endpoint]) {
        if (str_contains($sql, '`apiKeyID` IS NULL')) {
            $same = $keyId === null && $address === $params[0];
            if (str_contains($sql, '`endpoint` = ?')) {
                $same = $same && $endpoint === $params[1];
            }
            if (str_contains($sql, '`endpoint` <> ?')) {
                $same = $same && $endpoint !== $params[1];
            }
        } else {
            $same = $keyId === $params[0];
        }
        if ($same) {
            $count++;
        }
    }
    return new RkStatement($count);
}

$limits = ['perMin' => 3, 'perDay' => 100];
$ip     = '198.51.100.7';
$label  = CUERCODE_API_REFUSED_KEY_ENDPOINT;
$out    = [];

// Refused keys use up their own allowance only.
$rkLog = [[null, $ip, $label], [null, $ip, $label], [null, $ip, $label]];
$out['refusedFull']       = checkRateLimit(null, $ip, $limits, true)['allowed'];
$anonymous                = checkRateLimit(null, $ip, $limits);
$out['anonymousUntouched'] = [$anonymous['allowed'], $anonymous['remainingMin'], $anonymous['remainingDay']];

// Ordinary requests do not use up the refused keys' allowance.
$rkLog = [[null, $ip, 'types'], [null, $ip, 'generate-form'], [null, $ip, 'auth']];
$out['anonymousFull']    = checkRateLimit(null, $ip, $limits)['allowed'];
$refused                 = checkRateLimit(null, $ip, $limits, true);
$out['refusedUntouched'] = [$refused['allowed'], $refused['remainingMin'], $refused['remainingDay']];

// apiEnforceRateLimit() picks the count from the name, and records under it.
$rkLog = [[null, $ip, 'types'], [null, $ip, 'types'], [null, $ip, 'types']];
$_SERVER['REMOTE_ADDR'] = $ip;
apiEnforceRateLimit(null, $limits, $label);
$out['recorded'] = $rkLog[3];

echo '@@RESULT@@' . json_encode($out);
PHP, '128M', sys_get_temp_dir());

$rkResult = $rkReport['result'];
assertTrue(is_array($rkResult), 'refused keys: the child process answered (' . $rkReport['out'] . ')');

if (is_array($rkResult)) {
    assertTrue($rkResult['refusedFull'] === false, 'refused keys are still limited');
    assertTrue($rkResult['anonymousUntouched'] === [true, 3, 100], 'refused keys use up none of the anonymous or website allowance');
    assertTrue($rkResult['anonymousFull'] === false, 'ordinary requests are limited as before');
    assertTrue($rkResult['refusedUntouched'] === [true, 3, 100], 'a refused key is still answered when the ordinary allowance is used up');
    assertTrue($rkResult['recorded'] === [null, '198.51.100.7', 'api/refused-key'], 'a refused key is logged under its own name');
}

// 🔎 The router uses that name in both places a wrong key can end up.
$rkRouter = (string) file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR
    . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php'
);
assertTrue(
    str_contains($rkRouter, "apiEnforceRateLimit(null, \$auth['rateLimits'], CUERCODE_API_REFUSED_KEY_ENDPOINT);"),
    'the router: a key refused by the router is counted apart'
);
assertTrue(
    str_contains($rkRouter, "\$routeSegment = CUERCODE_API_REFUSED_KEY_ENDPOINT;"),
    'the router: a key refused later, on /auth/*, is counted apart too'
);
