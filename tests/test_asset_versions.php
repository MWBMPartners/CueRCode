<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Old cached scripts can never be used with new pages (#206 M1)
 * ==============================================================================
 *
 * Path: tests/test_asset_versions.php
 *
 * WHAT THIS PROVES (plain English). The round-seventeen check found that after
 * a deploy, browsers (and the offline worker) went on using last week's
 * scripts with this week's pages, which broke sign-up and the generator. Now:
 *   1. Every script, stylesheet and icon the shared header and footer name is
 *      named WITH a fingerprint of its content (?v=...), worked out from the
 *      file on disk - so a changed file gets a new address. Checked on the
 *      real HTML the header and footer write, and on every page's source.
 *   2. The fingerprint changes when the content changes, and odd addresses
 *      (CDN, "..", an existing query, a missing file) are left untouched.
 *   3. The local copies of jQuery, Bootstrap and Font Awesome that the
 *      fallback scripts load carry the same version as the CDN address.
 *   4. The one-week caching rule names "text/javascript" (what Apache 2.4
 *      calls a .js file today), and the offline worker file is "no-cache".
 *   5. The "scripts run" mark is an inline script in the header, and the
 *      admin policy names exactly its fingerprint.
 *   6. The offline worker moved to v8, fetches fresh copies when it installs
 *      (cache: 'reload') and precaches no unversioned script.
 * The behaviour in a real browser across a deploy is recorded in the #206
 * fix notes (headless Chrome on Apache 2.4); this test keeps the source from
 * drifting back.
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#206 M1)
 * @see         web/CueRCode.net/_functions/fn_assets.php
 */

requireFn('fn_assets.php');

$avSite = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$avWeb  = $avSite . 'public_html' . DIRECTORY_SEPARATOR;

// ==============================================================================
// 1. The header and footer, as a browser receives them
// ==============================================================================
// Drawn in a separate PHP process (the templates print a whole page), with no
// database and no start-up code: only what the templates themselves load.
$avChild = tempnam(sys_get_temp_dir(), 'cuercode_av_');
assertTrue(is_string($avChild), 'sanity: a temporary file for the page-drawing child was made');
$avHtml = '';
if (is_string($avChild)) {
    file_put_contents($avChild, '<?php' . PHP_EOL
        . '$_SERVER["REQUEST_URI"] = "/";' . PHP_EOL
        . '$pageJS = ["/assets/js/cuercode-generator.js"];' . PHP_EOL
        . '$pageCSS = [];' . PHP_EOL
        . 'require ' . var_export($avSite . '_includes' . DIRECTORY_SEPARATOR . 'header.php', true) . ';' . PHP_EOL
        . 'require ' . var_export($avSite . '_includes' . DIRECTORY_SEPARATOR . 'footer.php', true) . ';' . PHP_EOL);
    $avPipes   = [];
    $avProcess = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $avChild], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $avPipes);
    if (is_resource($avProcess)) {
        fclose($avPipes[0]);
        $avHtml = (string) stream_get_contents($avPipes[1]);
        $avErr  = (string) stream_get_contents($avPipes[2]);
        fclose($avPipes[1]);
        fclose($avPipes[2]);
        proc_close($avProcess);
        assertEquals('', trim($avErr), 'sanity: the header and footer drew without a PHP warning');
    }
    // 🧹 Always removed (tempnam() made it; nothing else is left behind).
    @unlink($avChild);
}
assertContains('</html>', $avHtml, 'sanity: the header and footer drew a whole page');

// 🔎 Every address of the site's own files in src= / href= attributes.
preg_match_all('/\b(?:src|href)="(\/assets\/[^"]*)"/', $avHtml, $avAddresses);
$avLocal = array_unique($avAddresses[1]);
assertTrue(count($avLocal) >= 12, 'sanity: the page names the site\'s own scripts, stylesheet and icons (' . count($avLocal) . ')');
foreach ($avLocal as $avAddress) {
    $avPath = (string) strtok($avAddress, '?');
    $avFile = $avWeb . str_replace('/', DIRECTORY_SEPARATOR, ltrim($avPath, '/'));
    $avWant = $avPath . '?v=' . substr((string) hash_file('xxh128', $avFile), 0, 12);
    assertEquals($avWant, html_entity_decode($avAddress, ENT_QUOTES, 'UTF-8'), '#206 M1: ' . $avPath . ' is named with the fingerprint of the file on disk');
}
foreach (['/assets/js/cuercode-head.js', '/assets/js/cuercode-common.js', '/assets/js/cuercode-page.js', '/assets/js/cuercode-fallback-jquery.js', '/assets/js/cuercode-fallback-bootstrap.js', '/assets/js/cuercode-fallback-css.js', '/assets/js/cuercode-generator.js', '/assets/css/cuercode.css'] as $avNeeded) {
    assertTrue(str_contains($avHtml, '"' . cuercodeAssetUrl($avNeeded) . '"'), '#206 M1: the page loads ' . $avNeeded . ' by its versioned address');
}

// 🏷️ The CDN copies keep their exact addresses and integrity hashes.
assertContains('src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"', $avHtml, '#206 M1: the CDN jQuery address is unchanged (its integrity hash still matches)');
assertContains('href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"', $avHtml, '#206 M1: the CDN Bootstrap address is unchanged');

// ✅ The "scripts run" mark is inline, before the head script.
$avMark = strpos($avHtml, '<script>' . CUERCODE_SCRIPT_MARK_JS . '</script>');
$avHead = strpos($avHtml, cuercodeAssetUrl('/assets/js/cuercode-head.js'));
assertTrue($avMark !== false && $avHead !== false && $avMark < $avHead, '#206 M1: the page is marked "scripts run" by an inline script before any file script');

// ==============================================================================
// 2. The fingerprint itself
// ==============================================================================
$avTemp = tempnam(sys_get_temp_dir(), 'cuercode_av_');
if (is_string($avTemp)) {
    file_put_contents($avTemp, 'first');
    $avOne = cuercodeAssetFingerprint($avTemp);
    file_put_contents($avTemp, 'second');
    $avTwo = cuercodeAssetFingerprint($avTemp);
    @unlink($avTemp);
    assertTrue(preg_match('/^[0-9a-f]{12}$/', $avOne) === 1, '#206 M1: a fingerprint is 12 hex characters');
    assertTrue($avOne !== $avTwo, '#206 M1: a changed file gets a different fingerprint');
}
assertEquals('', cuercodeAssetFingerprint(''), '#206 M1: no file, no fingerprint');
assertEquals('', cuercodeAssetFingerprint($avWeb . 'assets' . DIRECTORY_SEPARATOR . 'no-such-file.js'), '#206 M1: a missing file has no fingerprint');
foreach (['https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js', '/assets/js/../../index.php', '/assets/js/cuercode-page.js?x=1', '/assets/js/no-such-file.js', '/index.php'] as $avUnchanged) {
    assertEquals($avUnchanged, cuercodeAssetUrl($avUnchanged), '#206 M1: ' . $avUnchanged . ' is given back unchanged');
}

// ==============================================================================
// 3. No page names one of the site's own scripts or stylesheets unversioned
// ==============================================================================
// A literal src="/assets/..." or href="/assets/..." in a PHP page is a
// cached-copy trap. The two picture grids on the generator (site logos and
// emoji, one file per choice, chosen from data) are the deliberate exception.
$avPhpFiles = [];
foreach ([$avSite . '_includes', $avWeb] as $avFolder) {
    $avWalker = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($avFolder, FilesystemIterator::SKIP_DOTS));
    foreach ($avWalker as $avEntry) {
        $avName = (string) $avEntry;
        if (str_ends_with($avName, '.php') && !str_contains($avName, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
            $avPhpFiles[] = $avName;
        }
    }
}
assertTrue(count($avPhpFiles) > 50, 'sanity: the site\'s PHP pages were found (' . count($avPhpFiles) . ')');
$avUnversioned = [];
foreach ($avPhpFiles as $avPhpFile) {
    $avSource = (string) file_get_contents($avPhpFile);
    if (preg_match_all('/\b(?:src|href)=["\'](\/assets\/[^"\'<]*)/', $avSource, $avFound) > 0) {
        foreach ($avFound[1] as $avLiteral) {
            if (!str_starts_with($avLiteral, '/assets/img/logos/') && !str_starts_with($avLiteral, '/assets/img/emoji/')) {
                $avUnversioned[] = str_replace($avSite, '', $avPhpFile) . ': ' . $avLiteral;
            }
        }
    }
}
assertEquals([], $avUnversioned, '#206 M1: no PHP page names a script, stylesheet or icon of the site without its version');
$avFooter = (string) file_get_contents($avSite . '_includes' . DIRECTORY_SEPARATOR . 'footer.php');
$avHeaderSource = (string) file_get_contents($avSite . '_includes' . DIRECTORY_SEPARATOR . 'header.php');
assertContains('cuercodeAssetUrl((string) $jsFile)', $avFooter, '#206 M1: each page\'s own scripts ($pageJS) are versioned too');
assertContains('cuercodeAssetUrl((string) $cssFile)', $avHeaderSource, '#206 M1: each page\'s own stylesheets ($pageCSS) are versioned too');
$avDocs = (string) file_get_contents($avWeb . 'api' . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'index.php');
assertEquals(3, substr_count($avDocs, 'cuercodeAssetUrl(\'/assets/vendor/swagger-ui/'), '#206 M1: the API page\'s local Swagger UI copies (two scripts, one stylesheet) are versioned');

// ==============================================================================
// 4. The fallback scripts name the library version of the CDN copy
// ==============================================================================
$avJs = $avWeb . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR;
$avShared = $avHeaderSource . $avFooter;
$avPins = [
    ['cuercode-fallback-jquery.js', '/assets/vendor/jquery/jquery.min.js', '/jquery@(\d+\.\d+\.\d+)\/dist\/jquery\.min\.js/'],
    ['cuercode-fallback-bootstrap.js', '/assets/vendor/bootstrap/js/bootstrap.bundle.min.js', '/bootstrap@(\d+\.\d+\.\d+)\/dist\/js\/bootstrap\.bundle\.min\.js/'],
    ['cuercode-fallback-css.js', '/assets/vendor/bootstrap/css/bootstrap.min.css', '/bootstrap@(\d+\.\d+\.\d+)\/dist\/css\/bootstrap\.min\.css/'],
    ['cuercode-fallback-css.js', '/assets/vendor/fontawesome/css/all.min.css', '/font-awesome\/(\d+\.\d+\.\d+)\/css\/all\.min\.css/'],
];
foreach ($avPins as $avPin) {
    preg_match($avPin[2], $avShared, $avCdn);
    assertTrue(isset($avCdn[1]), 'sanity: the CDN address of ' . $avPin[1] . ' names a version');
    assertContains($avPin[1] . '?v=' . ($avCdn[1] ?? '?'), (string) file_get_contents($avJs . $avPin[0]), '#206 M1: ' . $avPin[0] . ' loads ' . $avPin[1] . ' with the CDN copy\'s version');
}

// ==============================================================================
// 5. Caching rules on Apache
// ==============================================================================
$avHtaccess = (string) file_get_contents($avWeb . '.htaccess');
assertContains('ExpiresByType text/javascript "access plus 1 week"', $avHtaccess, '#206 M1: the one-week rule names text/javascript (Apache 2.4\'s name for .js today)');
assertContains('ExpiresByType application/javascript "access plus 1 week"', $avHtaccess, '#206 M1: ...and still the older name');
assertTrue(preg_match('/<Files "sw\.js">\s*<IfModule mod_expires\.c>\s*ExpiresActive Off\s*<\/IfModule>\s*<IfModule mod_headers\.c>\s*Header set Cache-Control "no-cache"\s*<\/IfModule>\s*<\/Files>/', $avHtaccess) === 1, '#206 M1: the offline worker file is never kept for a week');

// ==============================================================================
// 6. The admin policy names exactly the mark
// ==============================================================================
assertTrue(preg_match('/^\'sha256-[A-Za-z0-9+\/]{43}=\'$/', cuercodeScriptMarkCspSource()) === 1, '#206 M1: the mark\'s policy source is a SHA-256 fingerprint');
assertEquals("'sha256-" . base64_encode(hash('sha256', "document.documentElement.classList.add('cuercode-js');", true)) . "'", cuercodeScriptMarkCspSource(), '#206 M1: ...of exactly the mark\'s text');
assertContains(cuercodeScriptMarkCspSource(), (string) file_get_contents($avWeb . 'admin' . DIRECTORY_SEPARATOR . '.htaccess'), '#206 M1: admin/.htaccess names the mark\'s fingerprint');
assertFalse(str_contains($avHtaccess, "'sha256-"), '#206 M1: the site policy names no fingerprint (that would make browsers ignore its \'unsafe-inline\')');

// ==============================================================================
// 7. The offline worker
// ==============================================================================
$avWorker = (string) file_get_contents($avWeb . 'sw.js');
$avWorkerCode = (string) preg_replace('#/\*.*?\*/#s', '', $avWorker);
$avWorkerCode = (string) preg_replace('#^\s*//.*$#m', '', $avWorkerCode);
preg_match("/var CACHE_VERSION = 'cuercode-v(\d+)';/", $avWorkerCode, $avVersion);
assertTrue(isset($avVersion[1]) && (int) $avVersion[1] >= 8, '#206 M1: the offline cache moved past v7, so every unversioned copy is deleted (v' . ($avVersion[1] ?? '?') . ')');
assertContains("fetch(assetUrl, { cache: 'reload' })", $avWorkerCode, '#206 M1: the install step fetches fresh copies, never the browser\'s kept ones');
preg_match('/var PRECACHE_ASSETS = \[(.*?)\];/s', $avWorkerCode, $avPrecache);
assertFalse(str_contains($avPrecache[1] ?? '', '/assets/'), '#206 M1: no unversioned script, stylesheet or icon is precached');
assertContains("'/offline.html'", $avPrecache[1] ?? '', '#206 M1: the offline page is still precached');
assertContains('forgetOtherVersions(cache, url);', $avWorkerCode, '#206 M1: a new version of a file replaces the kept older one');
assertContains("register('/sw.js', { updateViaCache: 'none' })", (string) file_get_contents($avJs . 'cuercode-page.js'), '#206 M1: the browser always asks the server for a new worker');
