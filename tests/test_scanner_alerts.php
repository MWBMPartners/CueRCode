<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The four code-scanner alerts on the alpha pull request (#162)
 * ==============================================================================
 *
 * Path: tests/test_scanner_alerts.php
 *
 * WHAT THIS PROVES (plain English): GitHub's code scanner (CodeQL) raised four
 * "high" alerts on draft pull request #202 into alpha. Each was looked at and
 * the code rewritten so that both the scanner and a reader can see it is safe:
 *
 *   1. cuercode-human-check.js loaded a script from an address written in
 *      the page (data-script / data-fallbacks). It only ever accepted
 *      https:// addresses and the server wrote fixed ones, but anything that
 *      could write into the page could choose the script. Now the page only
 *      NAMES the provider and the script loads its own fixed copy of the three
 *      addresses, which must match the server's list.
 *   2. cuercode-head.js showed a stand-in picture from an address written in
 *      the page (data-cuercode-fallback-src). A picture address cannot run
 *      code in today's browsers, so this was close to a false alarm; it is
 *      still rewritten: the page names the stand-in ("avatar") and the
 *      address is fixed in the script.
 *   3. + 4. cuercode-generator.js guessed the bulk file type with
 *      lastIndexOf() === length - N. That was a REAL (small) bug: a file
 *      called "list" (four letters, no ending) was treated as JSON and one
 *      called "abc" as CSV. Now a pattern anchored to the end of the name is
 *      used.
 *
 * The behaviour parts run the REAL scripts under Node.js with stand-in pages
 * (no browser, no network). Where Node.js is missing they are skipped with a
 * note; the source checks always run.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#162)
 * @see         web/CueRCode.net/public_html/assets/js/cuercode-human-check.js
 * @see         web/CueRCode.net/public_html/assets/js/cuercode-head.js
 * @see         web/CueRCode.net/public_html/assets/js/cuercode-generator.js
 * @see         https://codeql.github.com/codeql-query-help/javascript/js-xss-through-dom/
 * @see         https://codeql.github.com/codeql-query-help/javascript/js-incorrect-suffix-check/
 */

requireFn('fn_human_check.php');
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'node_runner.php';

$saDs     = DIRECTORY_SEPARATOR;
$saJsDir  = CUERCODE_SITE_ROOT . 'public_html' . $saDs . 'assets' . $saDs . 'js' . $saDs;
$saHuman  = (string) file_get_contents($saJsDir . 'cuercode-human-check.js');
$saHead   = (string) file_get_contents($saJsDir . 'cuercode-head.js');
$saGen    = (string) file_get_contents($saJsDir . 'cuercode-generator.js');
$saWorker = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $saDs . 'sw.js');

// ==============================================================================
// 1. Human check: the page names the provider, the script owns the addresses
// ==============================================================================

// 📜 The script's own table, read out of its source.
$saTable = [];
if (preg_match('/var PROVIDER_SCRIPTS = \{(.*?)\};/s', $saHuman, $saTableMatch) === 1) {
    preg_match_all("/'([a-z]+)': '([^']+)'/", $saTableMatch[1], $saPairs, PREG_SET_ORDER);
    foreach ($saPairs as $saPair) {
        $saTable[$saPair[1]] = $saPair[2];
    }
}
$saServer = [];
foreach (humanCheckProviders() as $saProvider => $saFacts) {
    $saServer[$saProvider] = $saFacts['scriptUrl'];
}
assertEquals($saServer, $saTable, '#162: the widget script\'s fixed addresses are exactly the server\'s three provider addresses (same names, same addresses)');
assertFalse(str_contains($saHuman, "getAttribute('data-script')"), '#162: the widget script no longer reads a script address from the page');
assertContains('script.src = PROVIDER_SCRIPTS[provider];', $saHuman, '#162: the only script address it sets comes from its own table');
assertFalse(str_contains($saHuman, 'next.script'), '#162: an address in data-fallbacks is never used');

// 🧱 The server's widget gives no address, with one provider or with fallbacks.
$saGetter = static function (array $values): callable {
    return static function (string $key, mixed $default) use ($values): mixed {
        return array_key_exists($key, $values) ? $values[$key] : $default;
    };
};
$saKeys = ['bot_protection_provider' => 'auto', 'site_url' => 'https://cuercode.net'];
foreach (['turnstile', 'recaptcha', 'hcaptcha'] as $saProvider) {
    $saKeys[$saProvider . '_site_key']   = 'site-' . $saProvider;
    $saKeys[$saProvider . '_secret_key'] = 'secret-' . $saProvider;
}
$saWidget = humanCheckWidgetHtml(humanCheckReadSettings($saGetter($saKeys)), '', ['cachedHealth' => static fn (string $provider): string => 'up']);
assertContains('data-provider="turnstile"', $saWidget, '#162: the widget names its first provider');
assertContains('data-fallbacks=', $saWidget, '#162: ... and lists the other two to try');
assertFalse(str_contains($saWidget, 'data-script') || str_contains($saWidget, 'https://'), '#162: ... but no script address anywhere in the box');

// ==============================================================================
// 2. Avatar stand-in: the page names it, the script owns the address
// ==============================================================================

assertFalse(str_contains($saHead, 'data-cuercode-fallback-src'), '#162: the head script no longer reads a picture address from the page');
assertContains("image.src = '/assets/img/branding/avatar-default.svg';", $saHead, '#162: the stand-in picture address is fixed in the script');
foreach (['_includes' . $saDs . 'header.php', 'public_html' . $saDs . 'account' . $saDs . 'index.php'] as $saTemplate) {
    $saSource = (string) file_get_contents(CUERCODE_SITE_ROOT . $saTemplate);
    assertContains('data-cuercode-fallback="avatar"', $saSource, '#162: ' . $saTemplate . ' names the avatar stand-in');
    assertFalse(str_contains($saSource, 'data-cuercode-fallback-src'), '#162: ' . $saTemplate . ' gives no stand-in address');
}

// ==============================================================================
// 3. Bulk file type: an ending check with no -1 edge
// ==============================================================================

assertFalse(preg_match('/lastIndexOf\([^)]*\) === [A-Za-z.]+\.length - \d/', $saGen) === 1, '#162: no "lastIndexOf(...) === length - N" ending check is left in the generator script');
$saModeFunction = '';
if (preg_match('/function bulkInputModeForFileName\(fileName\) \{.*?\n    \}/s', $saGen, $saModeMatch) === 1) {
    $saModeFunction = $saModeMatch[0];
}
assertTrue($saModeFunction !== '', '#162: the generator script has one small function that names the bulk mode for a file name');

// ==============================================================================
// 4. The offline cache moved on, so old copies of these scripts are not kept
// ==============================================================================

preg_match("/var CACHE_VERSION = 'cuercode-v(\d+)';/", $saWorker, $saVersion);
assertTrue(isset($saVersion[1]) && (int) $saVersion[1] >= 7, '#162: the offline cache version is past v6, so the old head, human-check and generator scripts are not served beside the new pages (v' . ($saVersion[1] ?? '?') . ')');

// ==============================================================================
// 🟢 Behaviour under Node.js
// ==============================================================================

$saNode = testNodeBinary();
if ($saNode === '') {
    assertTrue(true, 'NOTE: Node.js was not found, so the scanner-alert behaviour checks were skipped here (they run where Node.js is installed, including GitHub\'s ubuntu-latest runners)');
    return;
}

$saHarness = <<<'JS'
'use strict';
const fs = require('fs');
const human = fs.readFileSync(process.argv[2], 'utf8');
const head = fs.readFileSync(process.argv[3], 'utf8');
const modeFunction = process.argv[4];
const out = {};

// 🤖 Human check: a page that tries to name its own script addresses.
function runHuman(attrs, steps) {
  const timers = new Map(); let nextId = 1; const appended = [];
  const box = { innerHTML: '', getAttribute: (n) => (n in attrs ? attrs[n] : null), setAttribute: (n, v) => { attrs[n] = String(v); } };
  const window = {
    setTimeout: (fn, ms) => { const id = nextId++; timers.set(id, fn); return id; },
    clearTimeout: (id) => { timers.delete(id); },
    matchMedia: () => ({ matches: false })
  };
  const document = {
    readyState: 'complete', documentElement: { getAttribute: () => 'light' },
    head: { appendChild: (s) => { appended.push(s); } },
    createElement: () => ({}), querySelectorAll: () => [box], addEventListener: () => {}
  };
  new Function('window', 'document', human)(window, document);
  const fireTimers = () => { const due = Array.from(timers.values()); timers.clear(); due.forEach((fn) => fn()); };
  steps({ fireTimers });
  return { provider: box.getAttribute('data-provider'), scripts: appended.map((s) => s.src) };
}
out.hostile = runHuman({
  'data-provider': 'turnstile', 'data-sitekey': 'k', 'data-script': 'https://attacker.invalid/a.js',
  'data-fallbacks': JSON.stringify([
    { provider: 'recaptcha', sitekey: 'k2', script: 'https://attacker.invalid/b.js' },
    { provider: 'attacker', sitekey: 'k3', script: 'https://attacker.invalid/c.js' }
  ])
}, ({ fireTimers }) => { fireTimers(); fireTimers(); });
out.unknown = runHuman({ 'data-provider': 'attacker', 'data-sitekey': 'k' }, () => {});
out.inherited = runHuman({ 'data-provider': 'constructor', 'data-sitekey': 'k' }, () => {});

// 👤 Avatar stand-in: what each picture shows after it fails to load.
function runHead(attrs) {
  let listener = null;
  const document = {
    body: null, head: { appendChild: () => {} }, documentElement: { setAttribute: () => {}, classList: { add: () => {} } },
    createElement: () => ({ style: {}, setAttribute: () => {} }),
    addEventListener: (type, fn) => { if (type === 'error') { listener = fn; } }
  };
  const window = { localStorage: { getItem: () => null }, matchMedia: () => ({ matches: false }), getComputedStyle: () => ({}) };
  new Function('window', 'document', 'setTimeout', head)(window, document, () => 0);
  const image = { tagName: 'IMG', src: 'https://example.invalid/me.png',
    getAttribute: (n) => (n in attrs ? attrs[n] : null), removeAttribute: (n) => { delete attrs[n]; } };
  listener({ target: image });
  const firstSrc = image.src;
  listener({ target: image });
  return { first: firstSrc, second: image.src };
}
out.avatar = runHead({ 'data-cuercode-fallback': 'avatar' });
out.oldAttribute = runHead({ 'data-cuercode-fallback-src': 'javascript:alert(1)' });
out.otherName = runHead({ 'data-cuercode-fallback': 'https://attacker.invalid/x.png' });

// 📂 Bulk file type.
const bulkInputModeForFileName = new Function(modeFunction + '; return bulkInputModeForFileName;')();
out.modes = ['list', 'abc', 'json', 'codes.json', 'CODES.JSON', 'codes.csv', 'a.json.txt', 'csv', '', '.csv'].map((n) => [n, bulkInputModeForFileName(n)]);

console.log(JSON.stringify(out));
JS;

$saRun = testRunNodeScript($saNode, $saHarness, [$saJsDir . 'cuercode-human-check.js', $saJsDir . 'cuercode-head.js', $saModeFunction]);
$saResult = json_decode(trim($saRun['out']), true);
assertTrue($saRun['exit'] === 0 && is_array($saResult), 'the three scripts ran under Node.js (' . $saRun['exit'] . ' ' . trim($saRun['err']) . ')');
if (is_array($saResult)) {
    assertEquals([$saServer['turnstile'], $saServer['recaptcha']], $saResult['hostile']['scripts'] ?? null, '#162: addresses written into the page are ignored: only the real Turnstile, then reCAPTCHA, scripts are loaded (' . json_encode($saResult['hostile'] ?? null) . ')');
    assertEquals('recaptcha', $saResult['hostile']['provider'] ?? null, '#162: ... and an unknown provider in the fallbacks is never switched to');
    assertEquals([], $saResult['unknown']['scripts'] ?? null, '#162: a box naming an unknown provider loads nothing');
    assertEquals([], $saResult['inherited']['scripts'] ?? null, '#162: ... nor does a name every object has ("constructor")');

    assertEquals(['/assets/img/branding/avatar-default.svg', '/assets/img/branding/avatar-default.svg'], [$saResult['avatar']['first'] ?? null, $saResult['avatar']['second'] ?? null], '#162: a broken avatar shows the default avatar (once; a broken stand-in does not loop)');
    assertEquals('https://example.invalid/me.png', $saResult['oldAttribute']['first'] ?? null, '#162: an address in the old attribute is not used');
    assertEquals('https://example.invalid/me.png', $saResult['otherName']['first'] ?? null, '#162: an address in place of the name is not used');

    $saModes = [];
    foreach ($saResult['modes'] ?? [] as $saMode) {
        $saModes[$saMode[0]] = $saMode[1];
    }
    assertEquals(
        ['list' => '', 'abc' => '', 'json' => '', 'codes.json' => 'json', 'CODES.JSON' => 'json', 'codes.csv' => 'csv', 'a.json.txt' => '', 'csv' => '', '' => '', '.csv' => 'csv'],
        $saModes,
        '#162: the bulk mode follows the file\'s real ending; "list" and "abc" (the old -1 edge) leave the mode alone'
    );
}
