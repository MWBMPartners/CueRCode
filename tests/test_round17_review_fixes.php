<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-seventeen check findings, fixed (#206)
 * ==============================================================================
 *
 * Path: tests/test_round17_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), for the findings of the independent check
 * of 504ca21..c41df6a (.claude/plans/launch-round17-review-report.md). M1
 * (old cached scripts) has its own file, tests/test_asset_versions.php.
 *
 *   M2  An SVG logo that states its width and height is taken on PHP 8.5
 *       and 8.6 exactly as on PHP 8.4 (from 8.5, PHP's picture-measuring
 *       function also recognises SVG, and the old code then refused it or
 *       left it out without a word). A file SENT as a PNG that is really an
 *       SVG is still refused. Run this file on PHP 8.4 and on 8.5 or later.
 *
 *   M3  The no-JavaScript generator form has the same limit as the
 *       generator's script calls to the programming interface (per minute
 *       and per day, per visitor address, in the same log), checked
 *       BEFORE anything is drawn; over the limit the visitor gets a plain
 *       "wait a little" and status 429. Proved with a stand-in database in a
 *       separate PHP process (so nothing here is affected).
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#206)
 * @see         .claude/plans/launch-round17-review-report.md
 */

requireFn('fn_validation.php');
requireFn('fn_qr_logo.php');
requireFn('fn_api_generate.php');

// ==============================================================================
// M2. SVG logos on PHP 8.5 and 8.6
// ==============================================================================

// 📐 An SVG that states its size: from PHP 8.5 getimagesizefromstring()
//    measures it (IMAGETYPE_SVG); before that it returned false.
$r17SizedSvg = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL
    . '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
    . '<circle cx="32" cy="32" r="30" fill="#2c7a7b"/></svg>';
$r17Measured = @getimagesizefromstring($r17SizedSvg);
if (defined('IMAGETYPE_SVG')) {
    assertTrue(is_array($r17Measured) && $r17Measured[2] === IMAGETYPE_SVG, 'sanity (PHP ' . PHP_VERSION . '): this PHP measures an SVG that states its size, the case M2 is about');
} else {
    assertFalse($r17Measured, 'sanity (PHP ' . PHP_VERSION . '): this PHP does not measure SVG; the same answers are expected anyway');
}

assertEquals('image/svg+xml', detectEmbeddableLogoMime($r17SizedSvg), 'M2 (PHP ' . PHP_VERSION . '): an SVG logo that states its size is recognised as SVG');
assertEquals('image/svg+xml', detectEmbeddableLogoMime('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"></svg>'), 'M2: ...and one that does not, as before');
// 📌 IMAGETYPE_SVG is 21 on PHP 8.5 and later (the constant does not exist before).
assertEquals(null, qrLogoRasterMime([64, 64, 21, 'width="64" height="64"']), 'M2: an "SVG" answer from the measuring function is not a raster kind');
assertEquals('image/png', qrLogoRasterMime([1, 1, IMAGETYPE_PNG]), 'M2: a PNG answer is');
assertEquals(null, qrLogoRasterMime(false), 'M2: no answer is not a raster kind');

// 📝 The no-JavaScript form takes it (it was "must be a PNG, JPEG, GIF, WebP or SVG picture").
$r17Form = noScriptGeneratorRawCustomization(['qr_type' => 'url'], $r17SizedSvg, UPLOAD_ERR_OK, '#000000');
assertEquals(null, $r17Form['error'], 'M2 (PHP ' . PHP_VERSION . '): the no-JavaScript form accepts an SVG logo that states its size');
assertEquals('image/svg+xml', $r17Form['raw']['logo_mime'] ?? '', 'M2: ...as an SVG');

// 🖼️ An SVG code embeds it (it was left out without a word).
$r17LogoFile = tempnam(sys_get_temp_dir(), 'cuercode_r17_');
if (is_string($r17LogoFile)) {
    file_put_contents($r17LogoFile, $r17SizedSvg);
    $r17Base = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200"><rect width="200" height="200" fill="#ffffff"/></svg>';
    $r17WithLogo = overlayLogoOnSVG($r17Base, $r17LogoFile, ['size_pct' => 20]);
    @unlink($r17LogoFile);
    assertContains('data:image/svg+xml;base64,', $r17WithLogo, 'M2 (PHP ' . PHP_VERSION . '): an SVG code embeds an SVG logo that states its size');
}

// 🚫 A file SENT as a PNG that is really an SVG is still refused (on PHP 8.4
//    getimagesize() could not read it; from 8.5 it reads it as an SVG).
$r17SavedAsPng = saveBase64LogoToTemp('data:image/png;base64,' . base64_encode($r17SizedSvg));
if (is_string($r17SavedAsPng)) {
    @unlink($r17SavedAsPng);
}
assertEquals(null, $r17SavedAsPng, 'M2 (PHP ' . PHP_VERSION . '): an SVG sent as a PNG is refused, not kept as a ".png" that drawing then drops');

// ✅ A real SVG sent as an SVG is kept (and removed again here).
$r17SavedAsSvg = saveBase64LogoToTemp('data:image/svg+xml;base64,' . base64_encode($r17SizedSvg));
assertTrue(is_string($r17SavedAsSvg) && str_ends_with($r17SavedAsSvg, '.svg'), 'M2: an SVG sent as an SVG is kept as an SVG');
if (is_string($r17SavedAsSvg)) {
    @unlink($r17SavedAsSvg);
}

// ==============================================================================
// M3. A limit for the no-JavaScript generator
// ==============================================================================

// 🧪 A separate PHP with a stand-in database: dbQuery() counts what was
//    written, and the counting queries answer with that number.
$r17RateChild = tempnam(sys_get_temp_dir(), 'cuercode_r17_');
$r17RateOut   = '';
if (is_string($r17RateChild)) {
    file_put_contents($r17RateChild, '<?php' . PHP_EOL . <<<'PHPCHILD'
$GLOBALS['r17Written'] = [];
$GLOBALS['r17Config']  = ['api_rate_limit_csrf_per_min' => 3, 'api_rate_limit_csrf_per_day' => 1000];
function getConfig($key, $default = null)
{
    if (array_key_exists($key, $GLOBALS['r17Config'])) {
        return $GLOBALS['r17Config'][$key];
    }
    return $default;
}
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT')) {
        $GLOBALS['r17Written'][] = $params;
    }
    return new class (count($GLOBALS['r17Written'])) {
        public function __construct(private int $count)
        {
        }
        public function get_result()
        {
            return new class ($this->count) {
                public function __construct(private int $count)
                {
                }
                public function fetch_assoc()
                {
                    return ['requestCount' => $this->count];
                }
            };
        }
        public function close()
        {
        }
    };
}
PHPCHILD
        . PHP_EOL . 'require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php', true) . ';' . PHP_EOL
        . '$answers = [];' . PHP_EOL
        . 'for ($i = 0; $i < 5; $i++) { $answers[] = generatorFormRateCheck("203.0.113.9"); }' . PHP_EOL
        . 'echo json_encode(["answers" => $answers, "written" => $GLOBALS["r17Written"], "limits" => apiCsrfRateLimits()]);' . PHP_EOL);
    $r17RateOut = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r17RateChild) . ' 2>&1');
    @unlink($r17RateChild);
}
$r17Rate = json_decode($r17RateOut, true);
assertTrue(is_array($r17Rate), 'M3 set-up: the stand-in run answered (' . substr($r17RateOut, 0, 200) . ')');
if (is_array($r17Rate)) {
    assertEquals(['perMin' => 3, 'perDay' => 1000], $r17Rate['limits'], 'M3: the limits are the API\'s website-call settings (api_rate_limit_csrf_per_min / _per_day)');
    $r17Allowed = [];
    foreach ($r17Rate['answers'] as $r17Answer) {
        $r17Allowed[] = $r17Answer['allowed'];
    }
    assertEquals([true, true, true, false, false], $r17Allowed, 'M3: with a limit of 3 a minute, the fourth and fifth codes are refused');
    assertEquals(60, $r17Rate['answers'][3]['retryAfter'], 'M3: ...with "try again in 60 seconds"');
    assertEquals(3, count($r17Rate['written']), 'M3: only the allowed requests are written to the log');
    assertEquals([null, '203.0.113.9', 'generate-form'], $r17Rate['written'][0], 'M3: ...in the same log as the script calls, by visitor address, as "generate-form"');
}

// 📄 The generator page asks before it draws anything, and says so plainly.
$r17Index = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php');
$r17RateAt = strpos($r17Index, '$noScriptRate = generatorFormRateCheck(getClientIP());');
$r17DrawAt = strpos($r17Index, '$generatedResult = generateQRCode($postType, $inputData, $noScriptPrepared[\'customization\']);');
assertTrue($r17RateAt !== false && $r17DrawAt !== false && $r17RateAt < $r17DrawAt, 'M3: the no-JavaScript form checks the limit before any code is drawn');
assertContains("if (!\$noScriptRate['allowed']) {\n            http_response_code(429);", $r17Index, 'M3: over the limit the answer is status 429');
assertContains('Please wait a little and try again.', $r17Index, 'M3: ...with a plain message');
$r17Auth = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php');
assertContains("\$result['rateLimits']    = apiCsrfRateLimits();", $r17Auth, 'M3: the API\'s website calls read their limits from the same place');
