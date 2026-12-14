<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-three check findings (#212): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round23_review_fixes.php
 *
 *   M1  A picture is never opened when its header names more than the logo
 *       limits or the memory left. A 142-byte animated WebP whose first
 *       frame says 10 x 10 but whose picture says 16383 x 16383 made GD ask
 *       for about 2 GB (from the public preview). Crafted files are built
 *       here and opened in a fresh PHP with the site's 128 MB limit; the
 *       memory the whole process really used is measured (on a PHP whose GD
 *       is a separate library, GD's memory does not count against
 *       memory_limit, so only the process's own size shows it).
 *
 *   L1  Dynamic codes cannot be switched on while a database upgrade waits
 *       (adminSettingsDynamicUpgradeProblem(); the real switch is checked
 *       on a real database in tests/integration/admin_settings_real_mysql.php).
 *
 * NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#212 round twenty-three)
 * @see         .claude/plans/launch-round23-review-report.md
 */

requireFn('fn_validation.php');
requireFn('fn_qr_logo.php');
requireFn('fn_admin_settings.php');
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';

// ==============================================================================
// 🧪 M1: crafted pictures
// ==============================================================================

/**
 * 🧱 One RIFF chunk: four letters, a 4-byte length, the data, padded to even.
 *
 * @param string $name Four letters
 * @param string $data The chunk's data
 * @return string
 */
function r23Chunk(string $name, string $data): string
{
    $padding = '';
    if (strlen($data) % 2 === 1) {
        $padding = "\x00";
    }
    return $name . pack('V', strlen($data)) . $data . $padding;
}

/**
 * 🧱 A real lossless WebP picture (VP8L) of any size in a few bytes: no
 *    transforms, no colour cache, and all five colour codes hold ONE symbol,
 *    so every dot takes no bits at all. libwebp decodes it for real (a
 *    20 x 20 one opens in GD), so a 16383 x 16383 one takes gigabytes.
 *    Bits are written lowest first, as the WebP lossless format reads them.
 *
 * @param int $width
 * @param int $height
 * @return string The VP8L chunk
 * @see https://developers.google.com/speed/webp/docs/webp_lossless_bitstream_specification
 */
function r23Vp8l(int $width, int $height): string
{
    $bits = [];
    $put  = static function (int $value, int $count) use (&$bits): void {
        for ($index = 0; $index < $count; $index++) {
            $bits[] = ($value >> $index) & 1;
        }
    };
    // 📐 Size, "no alpha", version 0.
    $put($width - 1, 14);
    $put($height - 1, 14);
    $put(0, 1);
    $put(0, 3);
    // 🚫 No transform, no colour cache, no meta codes.
    $put(0, 3);
    // 🎨 Five "simple" codes of one symbol each (symbol 0).
    for ($code = 0; $code < 5; $code++) {
        $put(1, 1);
        $put(0, 3);
    }
    $data = "\x2f";
    for ($index = 0; $index < count($bits); $index += 8) {
        $byte = 0;
        for ($bit = 0; $bit < 8 && $index + $bit < count($bits); $bit++) {
            $byte |= $bits[$index + $bit] << $bit;
        }
        $data .= chr($byte);
    }
    return r23Chunk('VP8L', $data);
}

// ✅ The builder makes a picture GD really opens (small, so it is safe here).
$r23SmallBody = r23Vp8l(20, 20);
$r23Small     = @imagecreatefromstring('RIFF' . pack('V', 4 + strlen($r23SmallBody)) . 'WEBP' . $r23SmallBody);
assertTrue($r23Small instanceof \GdImage && imagesx($r23Small) === 20, 'M1: the crafted lossless WebP is a real picture (a 20 x 20 one opens)');
unset($r23Small);

/**
 * 🧱 A 24-bit little-endian number.
 *
 * @param int $value
 * @return string
 */
function r23U24(int $value): string
{
    return substr(pack('V', $value), 0, 3);
}

// 🎞️ An animated WebP: a 10 x 10 canvas, one frame that says 10 x 10, whose
//    picture says 16383 x 16383 (the reviewer's file, rebuilt here).
$r23Frame    = r23U24(0) . r23U24(0) . r23U24(9) . r23U24(9) . r23U24(100) . "\x00" . r23Vp8l(16383, 16383);
$r23Animated = 'WEBP' . r23Chunk('VP8X', "\x02\x00\x00\x00" . r23U24(9) . r23U24(9)) . r23Chunk('ANIM', "\x00\x00\x00\x00\x00\x00") . r23Chunk('ANMF', $r23Frame);
$r23Animated = 'RIFF' . pack('V', strlen($r23Animated)) . $r23Animated;
assertTrue(strlen($r23Animated) < 200, 'M1: the crafted animated WebP is tiny (' . strlen($r23Animated) . ' bytes)');

// 🖼️ A still WebP whose extended header says 10 x 10 around a 16383 x 16383 picture.
$r23Still = 'WEBP' . r23Chunk('VP8X', "\x00\x00\x00\x00" . r23U24(9) . r23U24(9)) . r23Vp8l(16383, 16383);
$r23Still = 'RIFF' . pack('V', strlen($r23Still)) . $r23Still;

// 🖼️ A PNG whose header says 16383 x 16383, with no picture data.
$r23Ihdr = pack('NN', 16383, 16383) . "\x08\x06\x00\x00\x00";
$r23Png  = "\x89PNG\r\n\x1a\n"
    . pack('N', 13) . 'IHDR' . $r23Ihdr . pack('N', crc32('IHDR' . $r23Ihdr))
    . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));

$r23TmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_r23_' . bin2hex(random_bytes(6));
mkdir($r23TmpDir, 0700, true);
$r23Files = [];
foreach (['animated' => [$r23Animated, 'webp'], 'still' => [$r23Still, 'webp'], 'png' => [$r23Png, 'png']] as $r23Name => [$r23Bytes, $r23Ext]) {
    $r23Files[$r23Name] = $r23TmpDir . DIRECTORY_SEPARATOR . 'crafted_' . $r23Name . '.' . $r23Ext;
    file_put_contents($r23Files[$r23Name], $r23Bytes);
}

$r23Run = testRunPhpChild(
    '$files = ' . var_export($r23Files, true) . ';' . PHP_EOL
    . '$animated = (string) file_get_contents($files[\'animated\']);' . PHP_EOL
    . '$still    = (string) file_get_contents($files[\'still\']);' . PHP_EOL
    . '$uri      = \'data:image/webp;base64,\' . base64_encode($animated);' . PHP_EOL
    . '$refusal  = qrUploadedLogoRefusal([\'logo_data\' => $uri, \'logo\' => $uri]);' . PHP_EOL
    . '$answer = [' . PHP_EOL
    . '    \'firstFrame\'      => qrLogoWebpFirstFrame($animated) === null,' . PHP_EOL
    . '    \'animatedOpens\'   => qrLogoOpensAsPictureNow($animated),' . PHP_EOL
    . '    \'stillOpens\'      => qrLogoOpensAsPictureNow($still),' . PHP_EOL
    . '    \'refusal\'         => is_array($refusal) ? $refusal[\'errorCode\'] : null,' . PHP_EOL
    . '    \'loadAnimated\'    => loadLogoImage($files[\'animated\']) === null,' . PHP_EOL
    . '    \'loadStill\'       => loadLogoImage($files[\'still\']) === null,' . PHP_EOL
    . '    \'loadPng\'         => loadLogoImage($files[\'png\']) === null,' . PHP_EOL
    . '];' . PHP_EOL
    . '$usage = getrusage();' . PHP_EOL
    . '$answer[\'processMb\'] = (int) round(((int) $usage[\'ru_maxrss\']) * (PHP_OS_FAMILY === \'Darwin\' ? 1 : 1024) / 1048576);' . PHP_EOL
    . 'echo \'@@RESULT@@\' . json_encode($answer);' . PHP_EOL,
    '128M',
    $r23TmpDir
);
foreach ($r23Files as $r23File) {
    @unlink($r23File);
}
@rmdir($r23TmpDir);

$r23Result = [];
if (is_array($r23Run['result'])) {
    $r23Result = $r23Run['result'];
}
assertEquals(0, $r23Run['exit'], 'M1: opening the crafted pictures finishes normally within 128 MB (' . $r23Run['out'] . ')');
assertTrue(($r23Result['firstFrame'] ?? false) === true, 'M1: the crafted animated WebP\'s first frame is not opened (its picture is not the frame\'s size)');
assertTrue(($r23Result['animatedOpens'] ?? true) === false, 'M1: ...so the upload checks say it does not open as a picture');
assertEquals('LOGO_NOT_USABLE', $r23Result['refusal'] ?? null, 'M1: ...and the public preview and every upload refuse it (422 LOGO_NOT_USABLE)');
assertTrue(($r23Result['stillOpens'] ?? true) === false, 'M1: a still WebP whose outer header hides a 16383 x 16383 picture does not open');
assertTrue(($r23Result['loadAnimated'] ?? false) === true && ($r23Result['loadStill'] ?? false) === true, 'M1: the drawing\'s own loader opens neither crafted WebP file');
assertTrue(($r23Result['loadPng'] ?? false) === true, 'M1: the drawing\'s loader never opens a PNG whose header is over the logo limits');
// 📏 The limit is on the WHOLE process, whose ordinary size differs by system
//    (about 207 MB on GitHub's Linux PHP, much less on a Mac). 600 MB leaves
//    room for that and still catches the fault, which took 1.7 to 3.4 GB.
assertTrue(isset($r23Result['processMb']) && (int) $r23Result['processMb'] < 600, 'M1: the whole PHP process stayed small (' . ($r23Result['processMb'] ?? '?') . ' MB; the old code asked for about 2 GB)');

// ✅ An honest picture still passes the header check, and the check is used
//    before every opening in the logo code.
$r23Honest = imagecreatetruecolor(12, 8);
ob_start();
imagepng($r23Honest);
$r23HonestPng = (string) ob_get_clean();
assertTrue(qrPictureHeaderFits($r23HonestPng), 'M1: an ordinary 12 x 8 PNG fits');
assertTrue(qrPictureHeaderFits($r23HonestPng, 12, 8), 'M1: ...and is the size asked for');
assertFalse(qrPictureHeaderFits($r23HonestPng, 10, 10), 'M1: ...but not when another size is required');
assertFalse(qrPictureHeaderFits('not a picture'), 'M1: something that is not a picture does not fit');
$r23LogoSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_logo.php');
assertContains('if (!qrPictureHeaderFits($still, $width, $height)) {', $r23LogoSource, 'M1: the first-frame reader checks the frame picture\'s own header before opening it');
assertContains('if (!is_string($headerBytes) || !qrPictureHeaderFits($headerBytes)) {', $r23LogoSource, 'M1: the drawing\'s loader checks every raster file\'s header before opening it');

// ==============================================================================
// 🧪 L1: the dynamic-codes switch and waiting upgrades
// ==============================================================================
assertEquals('', adminSettingsDynamicUpgradeProblem(['ok' => true, 'pending' => [], 'missingTables' => []]), 'L1: nothing waiting: the switch may go on (as far as upgrades go)');
assertContains('2 database upgrade(s) are waiting', adminSettingsDynamicUpgradeProblem(['ok' => true, 'pending' => [['key' => '0027_x']], 'missingTables' => ['tblX']]), 'L1: an upgrade or a missing table waiting: refused, saying how many');
assertContains('could not be read', adminSettingsDynamicUpgradeProblem(['ok' => false, 'pending' => [], 'missingTables' => []]), 'L1: the status could not be read: refused (fail closed)');
$r23Switch = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php');
$r23SwitchFn = substr($r23Switch, (int) strpos($r23Switch, 'function adminSettingsDynamicSwitchOnProblem(): string'));
assertTrue(strpos($r23SwitchFn, 'adminSettingsDynamicUpgradeProblem($overview)') !== false && strpos($r23SwitchFn, 'adminSettingsDynamicUpgradeProblem($overview)') < strpos($r23SwitchFn, 'tblAdminAuditLog'), 'L1: the switch-on check asks about upgrades first');
