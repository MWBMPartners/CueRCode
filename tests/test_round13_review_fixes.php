<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-thirteen check findings, fixed (#195)
 * ==============================================================================
 *
 * Path: tests/test_round13_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), one block per finding of the independent
 * check of bbc7866..abe6244 (.claude/plans/launch-round13-review-report.md),
 * for the parts that need no database. The parts that do (deletion, the
 * tidy step, requests at the same moment, a database account that cannot see
 * a table) are proved in tests/integration/round_thirteen_fixes_real_mysql.php.
 *
 *   M1  A kept record of a made picture never holds an uploaded logo's
 *       picture: the word "upload" stands in for it, logos of the site's own
 *       and emoji stay, and upgrade 0019 cleans the records made before.
 *       Changing the style of a saved code made with an uploaded logo, without
 *       sending the logo again, is refused (400 LOGO_NOT_KEPT), not drawn
 *       without it.
 *
 *   M2  Every place a code becomes "failed" (never made) forgets its kept
 *       style; the tidy step and "Download my data" forget older ones; the
 *       download reads each kept style on its own (the database half, with
 *       the memory measured, is in the real-database script).
 *
 *   NO DATABASE IS OPENED: the record is caught by a stand-in dbQuery() in a
 *   child process.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#195)
 * @see         web/CueRCode.net/_functions/fn_qr_generate.php - qrOptionsForStorage()
 */

requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
requireFn('fn_api_qrcodes.php');
requireFn('fn_migrations.php');

// ==============================================================================
// 🧰 Helpers
// ==============================================================================

/**
 * 🧪 Run PHP in a child process with the test bootstrap loaded; its output.
 *
 * @param string $r13Snippet PHP code (no opening tag)
 * @return string What the child printed (STDOUT, then STDERR)
 */
function r13RunChild(string $r13Snippet): string
{
    $r13Program = '<?php' . PHP_EOL
        . 'require ' . var_export(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
        . $r13Snippet . PHP_EOL;
    $r13File = tempnam(sys_get_temp_dir(), 'cuercode_r13_');
    if ($r13File === false) {
        return 'tempnam failed';
    }
    file_put_contents($r13File, $r13Program);

    $r13Pipes = [];
    $r13Proc  = proc_open([PHP_BINARY, $r13File], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r13Pipes);
    $r13Out   = '';
    if (is_resource($r13Proc)) {
        fclose($r13Pipes[0]);
        $r13Out = (string) stream_get_contents($r13Pipes[1]) . (string) stream_get_contents($r13Pipes[2]);
        fclose($r13Pipes[1]);
        fclose($r13Pipes[2]);
        proc_close($r13Proc);
    }
    @unlink($r13File);
    if (str_contains($r13Out, 'CUERCODE-DEPRECATION:')) {
        assertTrue(false, 'a child process raised a deprecation: ' . substr($r13Out, 0, 300));
    }

    return $r13Out;
}

/** @var string A small real PNG (8 x 8, red) as an uploaded logo's data address. */
$r13LogoImage = imagecreatetruecolor(8, 8);
imagefill($r13LogoImage, 0, 0, imagecolorallocate($r13LogoImage, 200, 20, 20));
ob_start();
imagepng($r13LogoImage);
$r13LogoUri = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());

// ==============================================================================
// M1. A kept record never holds an uploaded logo's picture
// ==============================================================================

assertTrue(function_exists('qrOptionsForStorage'), 'M1: qrOptionsForStorage() exists');
if (function_exists('qrOptionsForStorage')) {
    $r13Stored = qrOptionsForStorage(['fg_color' => '#112233', 'logo' => $r13LogoUri, 'logo_data' => $r13LogoUri, 'logo_mime' => 'image/png', 'logo_size_pct' => 20]);
    assertEquals(['fg_color' => '#112233', 'logo' => 'upload', 'logo_mime' => 'image/png', 'logo_size_pct' => 20], $r13Stored, 'M1: an uploaded logo is kept only as the word "upload" (both copies of its picture go; its type and size stay)');
    assertEquals(['logo' => 5, 'fg_color' => '#000000'], qrOptionsForStorage(['logo' => 5, 'fg_color' => '#000000']), 'M1: a logo of the site\'s own (a number) is kept as it is');
    assertEquals(['logo' => 'emoji:1f600'], qrOptionsForStorage(['logo' => 'emoji:1f600']), 'M1: an emoji logo is kept as it is');
    assertEquals(['logo' => 'upload'], qrOptionsForStorage(['logo' => 'upload', 'logo_data' => $r13LogoUri]), 'M1: a second copy beside the word "upload" goes too');
}

// 💾 The record generateQRCode() really writes (a stand-in dbQuery() catches it).
$r13Record = r13RunChild(
    '$GLOBALS["r13Saved"] = [];' . PHP_EOL
    . <<<'PHP'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT INTO `tblQRCodes`')) {
        $GLOBALS['r13Saved'][] = $params[3];
    }
    return new class {
        public int $insert_id = 7;
        public function get_result()
        {
            return new class {
                public function fetch_assoc(): ?array
                {
                    return ['typeID' => 1];
                }
            };
        }
        public function close(): bool
        {
            return true;
        }
    };
}
requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
PHP
    . PHP_EOL . '$r13Logo = ' . var_export($r13LogoUri, true) . ';' . PHP_EOL
    . <<<'PHP'
$r13Made = generateQRCode('url', ['url' => 'https://example.com/m1'], ['format' => 'png', 'logo' => $r13Logo, 'logo_data' => $r13Logo, 'logo_mime' => 'image/png', 'save_file' => false]);
echo '@@M1@@' . json_encode(['ok' => $r13Made['success'], 'saved' => $GLOBALS['r13Saved']]) . PHP_EOL;
PHP
);
$r13RecordAt = strrpos($r13Record, '@@M1@@');
$r13Saved    = null;
if ($r13RecordAt !== false) {
    $r13Saved = json_decode(trim(substr($r13Record, $r13RecordAt + 6)), true);
}
assertTrue(is_array($r13Saved) && $r13Saved['ok'] === true && count($r13Saved['saved']) === 1, 'M1: a picture with an uploaded logo is made and recorded once (' . substr($r13Record, 0, 200) . ')');
$r13SavedJson = '';
if (is_array($r13Saved) && isset($r13Saved['saved'][0])) {
    $r13SavedJson = (string) $r13Saved['saved'][0];
}
assertFalse(str_contains($r13SavedJson, 'data:image') || str_contains($r13SavedJson, 'logo_data'), 'M1: the record kept with the picture holds no copy of the uploaded logo\'s picture');
assertContains('"logo":"upload"', $r13SavedJson, 'M1: the record still says an uploaded logo was used');

// ✏️ PATCH of a saved code made with an uploaded logo.
assertTrue(function_exists('qrPatchNeedsLogoAgain'), 'M1: qrPatchNeedsLogoAgain() exists');
if (function_exists('qrPatchNeedsLogoAgain')) {
    assertTrue(qrPatchNeedsLogoAgain(['logo' => 'upload', 'fg_color' => '#333333']), 'M1: restyling a code whose record says "upload", without the logo, needs the logo again (refused, not drawn without it)');
    assertFalse(qrPatchNeedsLogoAgain(['logo' => 'upload', 'logo_data' => $r13LogoUri]), 'M1: with the logo sent again it is drawn');
    assertFalse(qrPatchNeedsLogoAgain(['logo' => '', 'fg_color' => '#333333']) || qrPatchNeedsLogoAgain(['logo' => 5]), 'M1: no logo, or another logo, is fine');
}
$r13PatchSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php');
$r13PatchBody   = substr($r13PatchSource, (int) strpos($r13PatchSource, 'function handlePatchQRCode('));
assertTrue(strpos($r13PatchBody, 'qrPatchNeedsLogoAgain($mergedRaw)') !== false && strpos($r13PatchBody, 'qrPatchNeedsLogoAgain($mergedRaw)') < strpos($r13PatchBody, 'buildCustomizationFromRequest($mergedRaw)'), 'M1: PATCH /qrcodes/{uuid} asks before the new customisation is built');
assertContains("'LOGO_NOT_KEPT'", $r13PatchBody, 'M1: and refuses with 400 LOGO_NOT_KEPT');
assertContains('json_encode(qrOptionsForStorage($customization)', $r13PatchBody, 'M1: a PATCH keeps the new choices without the logo\'s picture');

// 🧱 Upgrade 0019: valid, and only touches records still holding an upload.
$r13UpgradeFile = CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0019_forget_uploaded_logo_pictures.php';
$r13Upgrade     = ['steps' => [['table' => '', 'sql' => ''], ['table' => '', 'sql' => '']]];
if (is_file($r13UpgradeFile)) {
    $r13Upgrade = require $r13UpgradeFile;
}
assertTrue(is_file($r13UpgradeFile), 'M1: upgrade 0019 exists');
assertEquals([], migrationValidateDefinition($r13Upgrade, '0019_forget_uploaded_logo_pictures'), 'M1: upgrade 0019 passes the upgrade runner\'s own checks');
assertTrue(count($r13Upgrade['steps']) === 2 && $r13Upgrade['steps'][0]['table'] === 'tblQRCodes' && $r13Upgrade['steps'][1]['table'] === 'tblQRCodes', 'M1: upgrade 0019 has two steps, both on the picture records');
assertContains("LIKE 'data:%'", $r13Upgrade['steps'][0]['sql'], 'M1: step 1 only matches a logo that is a picture');
assertContains("JSON_CONTAINS_PATH(`qrOptions`, 'one', '$.logo_data') = 1", $r13Upgrade['steps'][1]['sql'], 'M1: step 2 only matches a record with a second copy');

// ==============================================================================
// M2. A code that was never made keeps no style
// ==============================================================================
$r13Redirects = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
$r13Save      = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrSaveCreateState('), 2000);
assertContains("if (\$changed && \$state === 'failed') {", $r13Save, 'M2: saving a create as "failed" ...');
assertContains('dynamicQrForgetStyleOfFailedCode($redirectId);', $r13Save, 'M2: ... forgets that code\'s style');
$r13Tidy = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrTidyPendingRows('), 4000);
assertContains('dynamicQrForgetStylesOfFailedCodes();', $r13Tidy, 'M2: the every-minute tidy step forgets older ones');
$r13LinkChecks = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php');
assertEquals(2, substr_count($r13LinkChecks, "dynamicQrForgetStyleOfFailedCode((int) \$row['redirectID']);"), 'M2: both places the link-check queue marks a waiting code "not made" forget its style');
assertEquals(substr_count($r13LinkChecks, "SET `syncState` = 'failed'"), substr_count($r13LinkChecks, "dynamicQrForgetStyleOfFailedCode((int) \$row['redirectID']);"), 'M2: ... and there is no other');
$r13Member = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php');
$r13Export = substr($r13Member, (int) strpos($r13Member, 'function dynamicQrMemberExportCodes('), 5000);
assertTrue(!str_contains($r13Export, "'`styleJSON`'") && str_contains($r13Export, 'dynamicQrStyleTextOf((int) $row[\'redirectID\'])'), 'M2: "Download my data" reads each kept style on its own, never all at once');
assertContains('dynamicQrForgetStylesOfFailedCodes(null, $userId, PHP_INT_MAX);', $r13Export, 'M2: ... after forgetting the member\'s never-made codes\' styles');
