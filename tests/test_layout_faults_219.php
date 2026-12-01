<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Phone and long-text layout faults (M1, M2, M3, M11, #219)
 * ==============================================================================
 *
 * Path: tests/test_layout_faults_219.php
 *
 * WHAT THIS PROVES (plain English, from the source; the real-browser run at
 * 320-1920 px is recorded on #219):
 *   - M1: the preview card is only pushed down where it sticks (992 px up);
 *   - M2: the session list shows a short session ending and wraps long text;
 *   - M3: a long display name in the top bar is cut short with "...";
 *   - M11: the human-check box uses the compact widget where the normal one
 *     does not fit.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */

$lfDs      = DIRECTORY_SEPARATOR;
$lfPublic  = CUERCODE_SITE_ROOT . 'public_html' . $lfDs;
$lfPage    = (string) file_get_contents($lfPublic . 'index.php');
$lfCss     = (string) file_get_contents($lfPublic . 'assets' . $lfDs . 'css' . $lfDs . 'cuercode.css');
$lfAccount = (string) file_get_contents($lfPublic . 'account' . $lfDs . 'index.php');
$lfHeader  = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . $lfDs . 'header.php');

assertContains('<div class="card shadow-sm sticky-lg-top" id="preview-card">', $lfPage, 'M1: the preview card has no inline offset');
assertMatches('/@media \(min-width: 992px\) \{\s*#preview-card \{\s*top: 80px;/', $lfCss, 'M1: the offset applies from 992 px only');
assertContains('cuercode-session-detail', $lfAccount, 'M2: the session rows are the wrapping kind');
assertContains("mb_substr(\$sessionItem['masked_id'], -8)", $lfAccount, 'M2: only the end of the session number is shown');
assertMatches('/\.cuercode-session-detail \{[^}]*overflow-wrap: anywhere;/', $lfCss, 'M2: long text wraps');
assertContains('cuercode-account-name', $lfHeader, 'M3: the name in the top bar can be cut short');
assertMatches('/\.cuercode-account-name \{[^}]*text-overflow: ellipsis;/', $lfCss, 'M3: ...with "..."');

require_once __DIR__ . $lfDs . 'lib' . $lfDs . 'node_runner.php';

// 📱 M11: the real widget script, with stand-in widths.
$lfNode = testNodeBinary();
if ($lfNode === '') {
    echo '  NOTE: Node.js not found - the widget size behaviour was not run.' . PHP_EOL;
} else {
    $lfHarness = <<<'JS'
const fs = require('fs');
const source = fs.readFileSync(process.argv[2], 'utf8');
const out = [];
for (const width of [270, 303, 304, 500]) {
    const attributes = { 'data-provider': 'turnstile', 'data-sitekey': 'k' };
    const box = { clientWidth: width, getAttribute: (n) => attributes[n] || null };
    let seen = null;
    const window = { innerWidth: 320, setTimeout: () => 1, clearTimeout: () => {} };
    window.turnstile = { render: (b, s) => { seen = s; return 'w'; }, getResponse: () => '', reset: () => {} };
    const document = {
        readyState: 'complete', documentElement: { getAttribute: () => 'light' },
        querySelectorAll: () => [box], createElement: () => ({}), head: { appendChild: () => {} }, addEventListener: () => {}
    };
    new Function('window', 'document', source)(window, document);
    window.cuercodeHumanCheckLoaded();
    out.push(width + ':' + (seen && seen.size ? seen.size : 'normal'));
}
console.log(out.join(' '));
JS;
    $lfRun = testRunNodeScript($lfNode, $lfHarness, [$lfPublic . 'assets' . $lfDs . 'js' . $lfDs . 'cuercode-human-check.js']);
    assertEquals('270:compact 303:compact 304:normal 500:normal', trim($lfRun['out']), 'M11: compact below 304 px, normal otherwise (' . trim($lfRun['err']) . ')');
}

// 🧹 Free this file's variables (later tests measure the memory left).
unset($lfAccount, $lfCss, $lfDs, $lfHarness, $lfHeader, $lfNode, $lfPage, $lfPublic, $lfRun);
