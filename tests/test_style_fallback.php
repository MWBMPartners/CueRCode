<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Styles when the CDN cannot be reached (M6, #219)
 * ==============================================================================
 *
 * Path: tests/test_style_fallback.php
 *
 * WHAT THIS PROVES (plain English): pages stayed unstyled for about three
 * seconds with JavaScript, and for good without it, when the CDN could not be
 * reached. Now the committed copies are written in at once (no timer), in
 * front of the site's own stylesheet, and visitors without JavaScript get them
 * from <noscript> links. The CDN links and their integrity hashes are
 * unchanged. The real-browser run with outside hosts blocked is on #219.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'node_runner.php';

$sfDs     = DIRECTORY_SEPARATOR;
$sfHeader = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . $sfDs . 'header.php');
$sfScript = CUERCODE_SITE_ROOT . 'public_html' . $sfDs . 'assets' . $sfDs . 'js' . $sfDs . 'cuercode-fallback-css.js';

$sfCdn      = strpos($sfHeader, 'id="fontawesome-css"');
$sfNoscript = strpos($sfHeader, '<noscript>', (int) $sfCdn);
$sfCheck    = strpos($sfHeader, "cuercodeAssetUrl('/assets/js/cuercode-fallback-css.js')");
$sfOwn      = strpos($sfHeader, "cuercodeAssetUrl('/assets/css/cuercode.css')");
assertTrue($sfCdn !== false && $sfNoscript !== false && $sfCheck !== false && $sfOwn !== false && $sfCdn < $sfNoscript && $sfNoscript < $sfCheck && $sfCheck < $sfOwn, 'M6: CDN styles, then the no-JavaScript copies and the check, then the site\'s own stylesheet');
assertContains('integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"', $sfHeader, 'M6: the CDN Bootstrap integrity hash is unchanged');
assertFalse(str_contains((string) file_get_contents($sfScript), 'setTimeout'), 'M6: no waiting timer');

$sfNode = testNodeBinary();
if ($sfNode === '') {
    echo '  NOTE: Node.js not found - the fallback script was not run.' . PHP_EOL;
} else {
    $sfHarness = <<<'JS'
const fs = require('fs');
const source = fs.readFileSync(process.argv[2], 'utf8');
const out = {};
for (const [name, loaded] of [['arrived', true], ['failed', false]]) {
    const written = [];
    const window = { getComputedStyle: () => ({ position: loaded ? 'absolute' : 'static', fontFamily: loaded ? '"Font Awesome 6 Free"' : 'Times' }) };
    const document = { createElement: () => ({}), documentElement: { appendChild: () => {}, removeChild: () => {} }, write: (h) => written.push(h) };
    new Function('window', 'document', source)(window, document);
    out[name] = written.join('');
}
console.log(JSON.stringify(out));
JS;
    $sfRun    = testRunNodeScript($sfNode, $sfHarness, [$sfScript]);
    $sfResult = json_decode(trim($sfRun['out']), true);
    assertEquals('', $sfResult['arrived'] ?? null, 'M6: nothing is added when the CDN styles arrived (' . trim($sfRun['err']) . ')');
    assertContains('/assets/vendor/bootstrap/css/bootstrap.min.css?v=5.3.3', (string) ($sfResult['failed'] ?? ''), 'M6: the local Bootstrap styles are written in when they did not');
    assertContains('/assets/vendor/fontawesome/css/all.min.css?v=6.5.1', (string) ($sfResult['failed'] ?? ''), 'M6: ...and the local icon styles');
}

// 🧹 Free this file's variables (later tests measure the memory left).
unset($sfCdn, $sfCheck, $sfDs, $sfHarness, $sfHeader, $sfNode, $sfNoscript, $sfOwn, $sfResult, $sfRun, $sfScript);
