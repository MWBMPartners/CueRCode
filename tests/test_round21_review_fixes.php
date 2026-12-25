<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-one check findings (#212): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round21_review_fixes.php
 *
 *   H1  Takedowns have calls of each minute that nobody else may use (kind
 *       "priority"), the every-minute job sends takedowns before anything
 *       else, and a member's scan totals are limited per hour (both numbers
 *       are Global Admin settings).
 *   M1  A day-long "wait" from Go2My.Link holds a takedown at most a few
 *       minutes (then gently), CueRCode keeps under a daily number with a
 *       share kept for takedowns, and the Global Admins are emailed about
 *       a long hold-up.
 *   L2  An animated WebP logo is drawn from its first frame (it was refused
 *       as damaged although the documents say "first frame").
 *   L3  Round and dotted codes read at 4 pixels a module (drawn without the
 *       larger canvas) and at 2; every other size looks exactly as before.
 *   L4  An SVG logo on a picture, where this server cannot draw SVG: the code
 *       is made without it (no empty square) and the answer and the preview
 *       say so; a logo that could not be drawn after all is said too.
 *   L5  A held-back scan refresh says "busy" and how long, not "unreachable"
 *       (the database part is check F8 of the real-database script).
 *   Info  The daily email says when it lists windowed and all-time scan
 *       totals together (and keeps a live total's window); the every-minute
 *       job runs its dynamic-code steps one run at a time; "Confirm it
 *       exists" checks the destination again (checks F10 and F11 of the
 *       real-database script).
 *
 * The database parts are proved by section F of
 * tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (round twenty-one, #212)
 */

requireFn('fn_dynamic_qr_monitor.php');
requireFn('fn_dynamic_qr_member.php');
requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();

$r21Getter = static function (array $r21Values): callable {
    return static function (string $r21Key, mixed $r21Default) use ($r21Values): mixed {
        if (array_key_exists($r21Key, $r21Values)) {
            return $r21Values[$r21Key];
        }
        return $r21Default;
    };
};

// ==============================================================================
// ✅ H1: takedowns' own calls, the job's order, a member's scan totals
// ==============================================================================
$r21Pace = go2mylinkPaceSettings($r21Getter([]));
assertTrue($r21Pace['priorityReserve'] === 5 && $r21Pace['stopReserve'] === 2 && $r21Pace['member'] === 43 && $r21Pace['background'] === 23, 'H1: by default 5 calls of the 50 a minute are kept for takedowns and 2 for links a person has stopped (#225 M2); members may use 43, the jobs 23');
assertEquals(['perMinute' => 2, 'priorityReserve' => 1, 'stopReserve' => 0, 'memberReserve' => 0, 'member' => 1, 'background' => 1], go2mylinkPaceLimits(2, 5, 5), 'H1: every reserve is clamped so the kind below keeps at least one call a minute');
assertEquals(['perMinute' => 1, 'priorityReserve' => 0, 'stopReserve' => 0, 'memberReserve' => 0, 'member' => 1, 'background' => 1], go2mylinkPaceLimits(1, 5, 5), 'H1: one call a minute is shared by everyone');
assertEquals('priority', go2mylinkPaceKind(['paceKind' => 'priority']), 'H1: a takedown\'s call is "priority" (it used to be counted as an ordinary scheduled job\'s)');
assertEquals('background', go2mylinkPaceKind(['paceKind' => 'anything']), 'H1: an unknown kind is never priority');

$r21Takedown = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_takedown.php');
$r21Locked   = substr($r21Takedown, (int) strpos($r21Takedown, 'function dynamicQrApplySuspensionLocked('), 4000);
// 🔁 Round 23 M2: "priority" unless the every-minute job has used its per-run cap (then "background").
assertTrue(strpos($r21Locked, "\$paceKind = 'priority';") !== false && strpos($r21Locked, "\$go2Options['paceKind'] = \$paceKind;") !== false && strpos($r21Locked, "\$go2Options['paceKind'] = \$paceKind;") < strpos($r21Locked, 'go2mylinkUpdateDestination('), 'H1: every takedown is sent as "priority" (round 23: unless the every-minute job\'s cap a run is used), before its first call');

$r21Minute = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
$r21At = static function (string $r21Needle) use ($r21Minute): int {
    $r21Found = strpos($r21Minute, $r21Needle);
    if ($r21Found === false) {
        return PHP_INT_MAX;
    }
    return $r21Found;
};
$r21Takedowns = $r21At('dynamicQrApplyPendingSuspensions()');
foreach (['dynamicQrTidyPendingRows()', 'dynamicQrApplyErasureSwitchOffs()', 'linkCheckProcessQueue()', 'dynamicQrCompareWithGo2MyLink()'] as $r21Step) {
    assertTrue($r21Takedowns < $r21At($r21Step), 'H1: the every-minute job sends takedowns before ' . $r21Step);
}

$r21Settings = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php');
foreach (['CUERCODE_SETTING_GO2MYLINK_PRIORITY_RESERVE', 'CUERCODE_SETTING_SCAN_TOTALS_PER_HOUR'] as $r21Key) {
    assertContains("'key' => " . $r21Key . ',', $r21Settings, 'H1: a Global Admin can set ' . $r21Key);
}
assertEquals(50, dynamicQrScanTotalsHourlyLimit(), 'H1: a member may update 50 scan totals an hour by default');
$r21Member = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php');
$r21Refresh = substr($r21Member, (int) strpos($r21Member, 'function dynamicQrRefreshScanTotals('), 5000);
assertTrue(strpos($r21Refresh, 'dynamicQrTakeScanTotalPlace(') !== false && strpos($r21Refresh, 'dynamicQrTakeScanTotalPlace(') < strpos($r21Refresh, 'go2mylinkScanTotal('), 'H1: a place in the member\'s hour is taken before each scan-total call');

// ==============================================================================
// ✅ M1: a long "wait", the day's number, the admins' email
// ==============================================================================
assertEquals(['perDay' => 4500, 'priorityPerDay' => 250, 'stopPerDay' => 50, 'takedownMaxWait' => 300], go2mylinkPaceDaySettings($r21Getter([])), 'M1: by default 4,500 calls a day (under Go2My.Link\'s 5,000), 250 of them kept for takedowns, 50 for links a person has stopped (#225 M2), and a takedown waits at most 5 minutes');
assertEquals(['perDay' => 100, 'priorityPerDay' => 99, 'stopPerDay' => 0, 'takedownMaxWait' => 3600], go2mylinkPaceDaySettings($r21Getter(['go2mylink_calls_per_day' => '100', 'go2mylink_priority_reserve_per_day' => '500', 'go2mylink_takedown_max_wait_minutes' => '60'])), 'M1: the takedowns\' daily share always leaves members one call; the longest wait is at most an hour');
assertEquals(300, go2mylinkPaceDaySettings($r21Getter(['go2mylink_takedown_max_wait_minutes' => '0']))['takedownMaxWait'], 'M1: a takedown never waits forever (0 is not usable: the default applies)');
$r21Never = static function (string $r21Key, int $r21Gap): bool {
    return false;
};
assertEquals(['sent' => 0, 'why' => ''], dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 50, 'pauseLength' => 60, 'pauseUntil' => '', 'dayUsed' => 10, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15]), 'M1: a one-minute wait on an ordinary day says nothing');
assertEquals(['sent' => 0, 'why' => 'pause'], dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 86000, 'pauseLength' => 86400, 'pauseUntil' => '2026-12-01 10:00:00', 'dayUsed' => null, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15]), 'M1: a day-long wait is worth an email (none now: one was sent in the last 6 hours)');
assertEquals('day', dynamicQrGo2MyLinkPauseAlert(['state' => ['pauseLeft' => 0, 'pauseLength' => 0, 'pauseUntil' => '', 'dayUsed' => 4250, 'dayStop' => 4250, 'perDay' => 4500], 'due' => $r21Never, 'alertMinutes' => 15])['why'], 'M1: the day\'s calls for members used up is worth an email too');
$r21Paced = substr((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php'), (int) strpos((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_go2mylink.php'), 'function go2mylinkPaceTake('), 6000);
assertTrue(strpos($r21Paced, "\$day['takedownMaxWait']") !== false && strpos($r21Paced, 'go2mylinkPaceDayUsed()') !== false, 'M1: the pacing reads the takedowns\' longest wait and the day\'s count');
assertTrue($r21At('dynamicQrGo2MyLinkPauseAlert()') !== PHP_INT_MAX, 'M1: the every-minute job emails the admins about a long hold-up');
foreach (['CUERCODE_SETTING_GO2MYLINK_PER_DAY', 'CUERCODE_SETTING_GO2MYLINK_PRIORITY_PER_DAY', 'CUERCODE_SETTING_GO2MYLINK_TAKEDOWN_MAX_WAIT', 'CUERCODE_SETTING_GO2MYLINK_PAUSE_ALERT'] as $r21Key) {
    assertContains("'key' => " . $r21Key . ',', $r21Settings, 'M1: a Global Admin can set ' . $r21Key);
}

// ==============================================================================
// ✅ L2: an animated WebP logo, drawn from its first frame
// ==============================================================================
// 🎞️ Three-frame and two-frame animations (red, then green, then blue), 24 x
//    24, made with Pillow 13: lossless with a see-through strip outside the
//    first frame, lossy with a see-through square INSIDE it (an ALPH chunk),
//    and lossy without see-through parts.
$r21Webps = [
    'lossless, see-through outside the frame' => 'UklGRroAAABXRUJQVlA4WAoAAAACAAAAFwAAFwAAQU5JTQYAAAAAAAAAAABBTk1GKgAAAAAAAAMAABcAABEAAGQAAAJWUDhMEQAAAC8XQAQAB1CPItej/4GI6H8AAEFOTUYqAAAAAAAAAwAAFwAAEQAAZAAAAFZQOEwRAAAALxdABAAHUNB6lKf/gYjofwAAQU5NRioAAAAAAAADAAAXAAARAABkAAAAVlA4TBEAAAAvF0AEAAdQnnoUuf+BiOh/AAA=',
    'lossy, see-through inside the frame'     => 'UklGRnwBAABXRUJQVlA4WAoAAAASAAAAFwAAFwAAQU5JTQYAAAAAAAAAAABBTk1GrAAAAAAAAAAAABcAABcAAGQAAAJBTFBIHAAAAAEPMP8REYJM2kZC/Xsd5JyFiP4HALQPAAAAAABWUDggcAAAAPADAJ0BKhgAGAA+bTKVR6QioiEoCACADYlmAMkCgCGqvYtFrSDHagAA/vA4Q/NIeUIjaf1Lty8xowxw15xj/9Dy/kS7lH/yu9w7kz/10Dahj/n/44UJL/1zsAX7pKPZZbJ/wuk8/b80L3+ch/jPYABBTk1GnAAAAAAAAAAAABcAABcAAGQAAABBTFBIHAAAAAEPMP8REYJM2kZC/Xsd5JyFiP4HALQPAAAAAABWUDggYAAAADQDAJ0BKhgAGAA+bTKVR4KAgAAA2JZADFBoAfh8LWkGO1AA/ubO33cFqD1L9gB8fVoIB7HOf5//kVvdF/Eo5qcJ+1gAOKZrlcvl/W5dOghRr6lCk/cV3/RFzCqapgAAAA==',
    'lossy, no see-through parts'             => 'UklGRjoBAABXRUJQVlA4WAoAAAACAAAAFwAAFwAAQU5JTQYAAAAAAAAAAABBTk1GWgAAAAAAAAAAABcAABcAAGQAAAJWUDggQgAAAHADAJ0BKhgAGAA+bTSWR6QjIiEoCACADYllAMkCgALIl1DFAAD+8DhD/W0maFMh//aWf/Us/+pZ/jy/2m/P5+AAAEFOTUZQAAAAAAAAAAAAFwAAFwAAZAAAAFZQOCA4AAAA1AIAnQEqGAAYAD5tNJZHgoCAAADYllAHYABMUOHaMAD+5s7f/jebzWzj//+dg/7P/gfZL+48AABBTk1GVAAAAAAAAAAAABcAABcAAGQAAABWUDggPAAAANQCAJ0BKhgAGAA+bTSWR4KAgAAA2JZQB2AATFDh2jAA/vHcj//64D/5wH/zgP5lv/8bzea1rf+W8gAAAA==',
];
$r21GdWebp = (function_exists('gd_info') && isset(gd_info()['WebP Support']) && gd_info()['WebP Support'] === true);
if (!$r21GdWebp) {
    // 🐘 GD without WebP (the php:8.4 Docker image): no WebP can be drawn there at all.
    assertTrue(qrLogoWebpFirstFrame((string) base64_decode($r21Webps['lossy, no see-through parts'])) === null, 'L2: this PHP\'s GD cannot open WebP, so no frame is read (the WebP checks need GD with WebP)');
} else {
    foreach ($r21Webps as $r21What => $r21Base64) {
        $r21Bytes = (string) base64_decode($r21Base64);
        assertFalse(@imagecreatefromstring($r21Bytes) instanceof \GdImage, 'L2 (' . $r21What . '): GD alone cannot open the animation');
        $r21Frame = qrLogoWebpFirstFrame($r21Bytes);
        $r21Image = null;
        if ($r21Frame !== null) {
            $r21Image = @imagecreatefromstring($r21Frame);
        }
        assertTrue($r21Image instanceof \GdImage && imagesx($r21Image) === 24 && imagesy($r21Image) === 24, 'L2 (' . $r21What . '): its first frame is a 24 x 24 still picture');
        if ($r21Image instanceof \GdImage) {
            $r21Middle = imagecolorsforindex($r21Image, imagecolorat($r21Image, 18, 18));
            assertTrue($r21Middle['red'] > 150 && $r21Middle['green'] < 80 && $r21Middle['alpha'] === 0, 'L2 (' . $r21What . '): ...the FIRST frame (red), not a later one (' . json_encode($r21Middle) . ')');
        }
        assertTrue(qrLogoOpensAsPicture($r21Bytes), 'L2 (' . $r21What . '): it counts as a picture that opens');
        assertEquals(null, qrUploadedLogoRefusal(['logo' => 'data:image/webp;base64,' . $r21Base64, 'logo_data' => 'data:image/webp;base64,' . $r21Base64]), 'L2 (' . $r21What . '): it is no longer refused as damaged (LOGO_NOT_USABLE)');
    }
    $r21Hole = imagecreatefromstring((string) qrLogoWebpFirstFrame((string) base64_decode($r21Webps['lossy, see-through inside the frame'])));
    assertEquals(127, imagecolorsforindex($r21Hole, imagecolorat($r21Hole, 6, 6))['alpha'], 'L2: see-through parts inside the frame stay see-through');
    $r21Strip = imagecreatefromstring((string) qrLogoWebpFirstFrame((string) base64_decode($r21Webps['lossless, see-through outside the frame'])));
    assertEquals(127, imagecolorsforindex($r21Strip, imagecolorat($r21Strip, 12, 2))['alpha'], 'L2: the canvas outside the first frame is see-through, and the frame sits where it belongs');

    // 🖨️ The whole way through: a PNG code with the animated logo has it in the middle.
    $r21Logo = 'data:image/webp;base64,' . $r21Webps['lossy, no see-through parts'];
    $r21Asked = buildCustomizationFromRequest(['format' => 'png', 'size' => 300, 'logo' => 'upload', 'logo_data' => $r21Logo]);
    $r21Asked['save_file'] = false;
    $r21Code = generateQRCode('url', ['url' => 'https://cuercode.net/l2'], $r21Asked);
    $r21Drawn = null;
    if ($r21Code['success'] === true) {
        $r21Drawn = @imagecreatefromstring((string) base64_decode(substr((string) $r21Code['data'], (int) strpos((string) $r21Code['data'], ',') + 1)));
    }
    $r21Centre = ['red' => 0, 'green' => 0, 'blue' => 0];
    if ($r21Drawn instanceof \GdImage) {
        $r21Centre = imagecolorsforindex($r21Drawn, imagecolorat($r21Drawn, intdiv(imagesx($r21Drawn), 2), intdiv(imagesy($r21Drawn), 2)));
    }
    assertTrue($r21Centre['red'] > 150 && $r21Centre['green'] < 80 && $r21Centre['blue'] < 80, 'L2: a PNG code made with an animated WebP logo shows its first frame in the middle (not an empty square): ' . json_encode($r21Centre));
}
$r21Cut = substr((string) base64_decode($r21Webps['lossy, no see-through parts']), 0, 120);
assertEquals(null, qrLogoWebpFirstFrame($r21Cut), 'L2: a cut-off animation gives no frame (its lengths are checked against the file)');
assertEquals(null, qrLogoWebpFirstFrame('RIFF' . pack('V', 22) . 'WEBPVP8X' . pack('V', 10) . chr(0x02) . str_repeat("\x00", 9) . 'ANMF' . pack('V', 999999)), 'L2: a frame that claims more bytes than the file has gives no frame');

// ==============================================================================
// ✅ L3: round and dotted modules at 4 (and 2) pixels a module
// ==============================================================================
assertEquals(0.5, qrSmallDotRadius('png', 4, false, 0.45), 'L3: a PNG at 4 pixels a module without the larger canvas: the dot fills its square');
assertEquals(0.5, qrSmallDotRadius('jpg', 2, true, 0.45), 'L3: ...and at 2 pixels a module (the shrunk dot was too pale)');
foreach ([[3, false], [3, true], [4, true], [5, false], [6, false], [8, true], [20, true]] as $r21Case) {
    assertEquals(0.45, qrSmallDotRadius('png', $r21Case[0], $r21Case[1], 0.45), 'L3: ' . $r21Case[0] . ' pixels a module' . ($r21Case[1] ? ' (larger canvas)' : '') . ' looks exactly as before');
}
foreach (['svg', 'pdf'] as $r21Format) {
    assertEquals(0.45, qrSmallDotRadius($r21Format, 4, false, 0.45), 'L3: ' . strtoupper($r21Format) . ' draws true shapes, so it is never changed');
}
$r21DotUrl  = 'https://cuercode.net/' . str_repeat('AbcdEfgh12', 50);
$r21DotMods = qrRealModulesPerSide($r21DotUrl, mapEccLevel('M'), -1, true);
$r21Ink = static function (string $r21Pattern) use ($r21DotUrl, $r21DotMods): array {
    $r21Opts  = buildQROptions(['format' => 'png', 'pattern' => $r21Pattern, 'ecc' => 'M', 'size' => $r21DotMods * 4, 'payload' => $r21DotUrl]);
    $r21Image = imagecreatefromstring(qrCodeRendererFor($r21Opts)->render($r21DotUrl));
    $r21Dark  = 0;
    for ($r21X = 0; $r21X < imagesx($r21Image); $r21X++) {
        for ($r21Y = 0; $r21Y < imagesy($r21Image); $r21Y++) {
            if ((imagecolorat($r21Image, $r21X, $r21Y) & 0xFF) < 128) {
                $r21Dark++;
            }
        }
    }
    return ['dark' => $r21Dark, 'scale' => $r21Opts->scale, 'canvas' => $r21Opts->gdImageUseUpscale];
};
$r21Round  = $r21Ink('round');
$r21Square = $r21Ink('square');
assertTrue($r21Round['scale'] === 4 && $r21Round['canvas'] === false, 'L3 set-up: a ' . strlen($r21DotUrl) . '-character code at 4 pixels a module is drawn without the larger canvas');
assertTrue($r21Round['dark'] / max(1, $r21Square['dark']) > 0.6, 'L3: its round dots are solid enough to read (' . round($r21Round['dark'] / max(1, $r21Square['dark']), 2) . ' of the square code\'s dark pixels; e2715c4 drew "+" shapes: 0.33)');

// ==============================================================================
// ✅ L4: an SVG logo on a picture, without Imagick: said, never an empty square
// ==============================================================================
$r21SvgLogo = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40"><rect width="40" height="40" fill="#c81e1e"/></svg>');
$r21Centre = static function (array $r21Result): float {
    $r21Image = @imagecreatefromstring((string) base64_decode(substr((string) $r21Result['data'], (int) strpos((string) $r21Result['data'], ',') + 1)));
    if (!($r21Image instanceof \GdImage)) {
        return -1.0;
    }
    $r21Side  = imagesx($r21Image);
    $r21From  = (int) round($r21Side * 0.42);
    $r21To    = (int) round($r21Side * 0.58);
    $r21Dark  = 0;
    $r21All   = 0;
    for ($r21X = $r21From; $r21X < $r21To; $r21X++) {
        for ($r21Y = $r21From; $r21Y < $r21To; $r21Y++) {
            $r21All++;
            if ((imagecolorat($r21Image, $r21X, $r21Y) & 0xFF) < 128) {
                $r21Dark++;
            }
        }
    }
    return $r21Dark / max(1, $r21All);
};
if (extension_loaded('imagick')) {
    assertFalse(qrLogoSvgCannotBePictured($r21SvgLogo), 'L4: with Imagick an SVG logo can be drawn into a picture (the checks below need a PHP without it)');
} else {
    assertTrue(qrLogoSvgCannotBePictured($r21SvgLogo), 'L4: an uploaded SVG logo cannot be drawn into a picture on a PHP without Imagick');
    assertFalse(qrLogoSvgCannotBePictured('data:image/webp;base64,' . $r21Webps['lossy, no see-through parts']), 'L4: a picture logo can');
    assertFalse(qrLogoSvgCannotBePictured('emoji:1f600'), 'L4: a site emoji (an SVG with its PNG twin) can');
    $r21Asked = buildCustomizationFromRequest(['format' => 'png', 'size' => 300, 'logo' => 'upload', 'logo_data' => $r21SvgLogo]);
    $r21Asked['save_file'] = false;
    $r21Png = generateQRCode('url', ['url' => 'https://cuercode.net/l4'], $r21Asked);
    assertTrue($r21Png['success'] === true && in_array(CUERCODE_QR_SVG_LOGO_PICTURE_NOTE, $r21Png['notes'], true), 'L4: a PNG with an SVG logo is made, and its answer says plainly that the logo was left out and why');
    assertTrue($r21Centre($r21Png) > 0.2, 'L4: ...with modules in the middle, not an empty square (' . round($r21Centre($r21Png), 2) . ' of the middle is dark; e2715c4 left it white)');
    $r21SvgAsked = buildCustomizationFromRequest(['format' => 'svg', 'size' => 300, 'logo' => 'upload', 'logo_data' => $r21SvgLogo]);
    $r21SvgAsked['save_file'] = false;
    $r21Svg = generateQRCode('url', ['url' => 'https://cuercode.net/l4'], $r21SvgAsked);
    assertTrue($r21Svg['success'] === true && $r21Svg['notes'] === [] && str_contains((string) $r21Svg['data'], 'data:image/svg+xml;base64,'), 'L4: an SVG code keeps the SVG logo, with no note');
    $r21Preview = generatePreview('url', ['url' => 'https://cuercode.net/l4'], buildCustomizationFromRequest(['format' => 'svg', 'logo' => 'upload', 'logo_data' => $r21SvgLogo]));
    assertTrue($r21Preview['success'] === true && in_array(CUERCODE_QR_SVG_LOGO_PICTURE_NOTE, $r21Preview['notes'], true) && $r21Centre($r21Preview) > 0.2, 'L4: the (PNG) preview says so too, with no empty square');
}
$r21Gen = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
$r21PreviewHandler = substr($r21Gen, (int) strpos($r21Gen, 'function handlePreview('), 9000);
assertContains("\$responseData['notes'] = \$result['notes'];", $r21PreviewHandler, 'L4: the preview\'s API answer carries its notes');
assertContains("showPreviewImage(response.data.image, response.data.notes);", (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js'), 'L4: the website shows them under the preview');
assertContains('id="qr-preview-note"', (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php'), 'L4: ...in a place of their own on the generator page');
$r21Generate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_generate.php');
assertEquals(3, substr_count($r21Generate, '$result[\'notes\'][] = CUERCODE_QR_LOGO_NOT_DRAWN_NOTE;'), 'L4: a logo that could not be drawn after all is said, never left as a silent empty square (the code\'s two ways and the preview\'s)');

// ==============================================================================
// ✅ L5: a held-back scan refresh is "busy", with the wait in plain words
// ==============================================================================
assertEquals('a minute', dynamicQrWaitWords(40), 'L5: a short wait is "a minute"');
assertEquals('about 5 minutes', dynamicQrWaitWords(280), 'L5: ...minutes are rounded up');
assertEquals('about 24 hours', dynamicQrWaitWords(86400), 'L5: ...and a day-long wait is said in hours');
$r21Scans = substr($r21Member, (int) strpos($r21Member, "if (\$action === 'scans') {"), 3000);
assertTrue(strpos($r21Scans, "'busy'") !== false && strpos($r21Scans, "'busy'") < strpos($r21Scans, "'unreachable'"), 'L5: a held-back refresh is answered as busy before the "could not be reached" answer');

// ==============================================================================
// ✅ Info: mixed totals, the minute job's lock, a confirm checks safety again
// ==============================================================================
$r21Recheck = ['ok' => true, 'skipped' => '', 'checked' => 0, 'safe' => 0, 'unsafe' => 0, 'unchecked' => 0, 'notCheckable' => 0, 'suspended' => 0, 'stoppedEarly' => false, 'left' => 0, 'reason' => ''];
$r21Compare = ['ok' => true, 'skipped' => '', 'compared' => 2, 'differences' => [], 'stoppedEarly' => false, 'reason' => '', 'paced' => false, 'totals' => [
    ['row' => ['shortCode' => 'Abc1234', 'ownerUserID' => 5], 'total' => 70, 'since' => '2026-11-01 00:00:00'],
    ['row' => ['shortCode' => 'Xyz9876', 'ownerUserID' => 6], 'total' => 40, 'since' => ''],
]];
$r21Busiest = [];
foreach (dynamicQrMonitorReport(['recheck' => $r21Recheck, 'compare' => $r21Compare, 'copy' => '', 'siteCopy' => 'live'])['sections'] as $r21Section) {
    if (str_starts_with($r21Section['title'], 'Busiest codes')) {
        $r21Busiest = $r21Section['lines'];
    }
}
assertTrue(isset($r21Busiest[0]) && str_contains($r21Busiest[0], '70 scans since 2026-11-01'), 'Info: a total read just now keeps the days it counts (it was shown as all-time): ' . json_encode($r21Busiest));
assertTrue(isset($r21Busiest[2]) && str_contains($r21Busiest[2], 'only a rough guide'), 'Info: when windowed and all-time totals are listed together, the email says the order is only a rough guide');
$r21Lock = strpos($r21Minute, 'dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true)');
assertTrue($r21Lock !== false && $r21Lock > $r21At('dynamicQrApplyPendingSuspensions()') && $r21Lock < $r21At('dynamicQrTidyPendingRows()'), 'Info: the every-minute job takes its dynamic-code lock after the takedowns and before the other steps');
// 🤝 #210 P5: Step 14 (the hold-up alert) is also the live copy's alone.
assertEquals(5, substr_count($r21Minute, "if (\$parsedArguments['check'] !== true && \$dynamicStepsRun) {"), 'Info: Steps 10 to 13 (and 10b, #27) run only while this run holds that lock');
assertEquals(1, substr_count($r21Minute, "if (\$parsedArguments['check'] !== true && \$dynamicStepsRun && \$siteCopyRunsShared) {"), 'Info: ...and Step 14 too (on live only, #210 P5)');
$r21Held = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_held.php');
$r21Confirm = substr($r21Held, (int) strpos($r21Held, 'function dynamicQrHeldConfirm('), 7000);
assertTrue(strpos($r21Confirm, 'dynamicQrCheckDestinationSafety(') !== false && strpos($r21Confirm, 'dynamicQrCheckDestinationSafety(') < strpos($r21Confirm, 'go2mylinkSettleFoundLink('), 'Info: "Confirm it exists" checks the destination again before Go2My.Link is told anything');
