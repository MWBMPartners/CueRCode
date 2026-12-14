<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - One shared folder for stored pictures (#210 P8, decision 0080)
 * ==============================================================================
 *
 * Path: tests/test_uploads_shared.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   1. Which folder: a copy inside a marked service folder uses the service
 *      folder's _uploads/ (every copy the same one); a developer's checkout,
 *      or a folder without a correct marker, keeps the site's own _uploads/
 *      exactly as before.
 *   2. Stored paths: new ones are relative ("qrcodes/<uuid>.png"); older
 *      full paths are still understood, but only as a place INSIDE the
 *      uploads folder; "..", odd characters, another area or a path with no
 *      "_uploads" folder are refused as text, before anything is looked at.
 *   3. Finding a file: only a plain file inside the area's folder; a symlink
 *      (the file, or the area folder) that leads outside is never followed;
 *      a file of the old layout is found in the shared folder.
 *   4. SOURCE: every writer and reader of stored pictures uses the resolver
 *      (saved codes, downloads, previews, avatars, dynamic-code clean-up,
 *      account deletion, the installer's folder check), and the start-up
 *      file sets CUERCODE_UPLOADS_DIR from it.
 *
 *   Uses only a throwaway folder under the system's temporary folder, which
 *   it removes again. No database.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         web/CueRCode.net/_functions/fn_uploads.php
 */

requireFn('fn_uploads.php');
requireFn('fn_install_checks.php');

$upDs   = DIRECTORY_SEPARATOR;
$upBase = sys_get_temp_dir() . $upDs . 'cuercode_uploads_test_' . bin2hex(random_bytes(6));

// 🏗️ A pretend service folder with two copies, and a pretend old-style site.
$upService = $upBase . $upDs . 'svc';
$upLive    = $upService . $upDs . 'live' . $upDs . 'CueRCode.net' . $upDs;
$upAlpha   = $upService . $upDs . 'alpha' . $upDs . 'CueRCode.net' . $upDs;
$upOld     = $upBase . $upDs . 'old' . $upDs . 'CueRCode.net' . $upDs;
foreach ([$upLive, $upAlpha, $upOld . '_uploads' . $upDs . 'qrcodes', $upService . $upDs . '_uploads' . $upDs . 'qrcodes', $upService . $upDs . '_uploads' . $upDs . 'avatars', $upBase . $upDs . 'outside'] as $upMake) {
    mkdir($upMake, 0700, true);
}

// ==============================================================================
// 1️⃣ Which folder
// ==============================================================================
assertEquals($upOld . '_uploads' . $upDs, uploadsRootFor($upOld), 'no service folder: the site\'s own _uploads, as before');
assertEquals($upLive . '_uploads' . $upDs, uploadsRootFor($upLive), 'no marker yet: still the copy\'s own folder');
file_put_contents($upService . $upDs . '.cuercode-service-folder', "something-else\n");
assertEquals($upLive . '_uploads' . $upDs, uploadsRootFor($upLive), 'a marker with the wrong words does not count');
file_put_contents($upService . $upDs . '.cuercode-service-folder', "\xEF\xBB\xBFcuercode-service-folder\r\n");
assertEquals($upService . $upDs . '_uploads' . $upDs, uploadsRootFor($upLive), 'a marked service folder: live uses the shared folder');
assertEquals(uploadsRootFor($upLive), uploadsRootFor($upAlpha), 'alpha uses the very same folder as live (decision 0080)');
assertEquals(dirname(CUERCODE_FUNCTIONS_DIR) . $upDs . '_uploads' . $upDs, uploadsRootFor(dirname(CUERCODE_FUNCTIONS_DIR) . $upDs), 'the developer checkout keeps web/CueRCode.net/_uploads');
assertEquals($upService . $upDs . '_uploads' . $upDs . 'qrcodes' . $upDs, uploadsFolder('qrcodes', uploadsRootFor($upAlpha)), 'the qrcodes part of the shared folder');
assertThrows(static function (): void {
    uploadsFolder('../etc');
}, 'an unknown area is refused', \InvalidArgumentException::class);
$upChecks = installStorageFolders($upAlpha);
assertTrue(isset($upChecks['_uploads (in the service folder, shared by every copy)']) && $upChecks['_uploads (in the service folder, shared by every copy)']['path'] === $upService . $upDs . '_uploads' . $upDs, 'the installer checks the shared folder on the server');
assertEquals($upOld . '_uploads' . $upDs, installStorageFolders($upOld)['_uploads']['path'], 'and the site\'s own folder elsewhere, as before');

// ==============================================================================
// 2️⃣ Stored paths, as text only
// ==============================================================================
$upRoot = uploadsRootFor($upLive);
assertEquals('qrcodes/a1.png', uploadsRelativeFromAbsolute($upRoot . 'qrcodes' . $upDs . 'a1.png', $upRoot), 'a new file is stored relative to the uploads folder');
assertTrue(uploadsRelativeFromAbsolute($upBase . $upDs . 'outside' . $upDs . 'a1.png', $upRoot) === null, 'a file outside the uploads folder is never stored');
assertEquals('qrcodes/a1.png', uploadsRelativeFromStored('qrcodes/a1.png', 'qrcodes', $upRoot), 'a relative path is kept');
assertEquals('qrcodes/a1.png', uploadsRelativeFromStored($upRoot . 'qrcodes/a1.png', 'qrcodes', $upRoot), 'an older full path inside this folder');
assertEquals('qrcodes/a1.png', uploadsRelativeFromStored('/home/someone/old-site/CueRCode.net/_uploads/qrcodes/a1.png', 'qrcodes', $upRoot), 'an older full path from the old layout: its place inside _uploads');
assertEquals('avatars/42.png', uploadsRelativeFromStored('avatars/42.png', 'avatars', $upRoot), 'an avatar path, as stored since #23');
$upRefused = [
    'qrcodes/../avatars/42.png'                    => 'a ".." part',
    'qrcodes/./a1.png'                             => 'a "." part',
    'qrcodes/.htaccess'                            => 'a hidden file',
    '../_auth_keys/auth_creds.php'                 => 'climbing out',
    'avatars/42.png'                               => 'another area',
    '/etc/passwd'                                  => 'a full path with no _uploads folder',
    '/home/x/_uploads/../_auth_keys/creds.php'     => 'a full path with ".." after _uploads',
    'qrcodes\\a1.png'                              => 'a backslash',
    "qrcodes/a1.png\0.txt"                         => 'a NUL byte',
    'qrcodes//a1.png'                              => 'an empty part',
    'qrcodes'                                      => 'only the area',
    ''                                             => 'nothing',
];
foreach ($upRefused as $upStored => $upWhy) {
    assertTrue(uploadsRelativeFromStored($upStored, 'qrcodes', $upRoot) === null, 'refused as text: ' . $upWhy);
}
assertTrue(uploadsRelativeFromStored(null, 'qrcodes', $upRoot) === null, 'no stored path');

// ==============================================================================
// 3️⃣ Finding a file
// ==============================================================================
file_put_contents($upRoot . 'qrcodes' . $upDs . 'a1.png', 'picture');
file_put_contents($upBase . $upDs . 'outside' . $upDs . 'secret.png', 'secret');
$upReal = realpath($upRoot . 'qrcodes' . $upDs . 'a1.png');
assertEquals($upReal, uploadsResolve('qrcodes/a1.png', 'qrcodes', $upRoot), 'a relative path finds the file');
assertEquals($upReal, uploadsResolve('/home/someone/old-site/CueRCode.net/_uploads/qrcodes/a1.png', 'qrcodes', $upRoot), 'an old-layout path finds the file moved into the shared folder');
assertTrue(uploadsResolve('qrcodes/missing.png', 'qrcodes', $upRoot) === null, 'a missing file: null');
assertTrue(uploadsResolve($upBase . $upDs . 'outside' . $upDs . 'secret.png', 'qrcodes', $upRoot) === null, 'a full path outside the uploads folder: never found');
assertTrue(uploadsResolve('qrcodes/a1.png', 'avatars', $upRoot) === null, 'a file of another area: never found');
mkdir($upRoot . 'qrcodes' . $upDs . 'sub.png');
assertTrue(uploadsResolve('qrcodes/sub.png', 'qrcodes', $upRoot) === null, 'a folder is not a file');
if (function_exists('symlink')) {
    @symlink($upBase . $upDs . 'outside' . $upDs . 'secret.png', $upRoot . 'qrcodes' . $upDs . 'link.png');
    assertTrue(uploadsResolve('qrcodes/link.png', 'qrcodes', $upRoot) === null, 'a symlink to a file outside is never followed');
    @symlink($upBase . $upDs . 'outside', $upRoot . 'logos');
    assertTrue(uploadsResolve('logos/secret.png', 'logos', $upRoot) === null, 'an area folder that is a symlink to elsewhere is never followed');
}
assertEquals($upOld . '_uploads' . $upDs, uploadsRootFor($upOld), 'the old-style site is unchanged by all of that');

// ==============================================================================
// 4️⃣ SOURCE: every writer and reader uses the resolver
// ==============================================================================
$upSite = dirname(CUERCODE_FUNCTIONS_DIR) . $upDs;
$upRead = static function (string $relative) use ($upSite): string {
    return (string) file_get_contents($upSite . str_replace('/', DIRECTORY_SEPARATOR, $relative));
};
assertContains("define('CUERCODE_UPLOADS_DIR', uploadsRootFor(CUERCODE_SITE_ROOT));", $upRead('_includes/bootstrap.php'), 'the start-up file sets the uploads folder from the resolver');
assertContains("uploadsFolder('qrcodes')", $upRead('_functions/fn_qr_generate.php'), 'saved codes are written to the shared qrcodes folder');
assertContains('uploadsRelativeFromAbsolute($filePath)', $upRead('_functions/fn_qr_generate.php'), 'a saved code\'s path is stored relative');
assertContains('uploadsRelativeFromAbsolute($savedPath)', $upRead('_functions/fn_api_qrcodes.php'), 'a re-drawn code\'s path is stored relative');
assertContains("uploadsResolve(\$oldStored, 'qrcodes')", $upRead('_functions/fn_api_qrcodes.php'), 'the old picture is removed only inside the uploads folder');
assertContains("uploadsResolve((string) \$filePath, 'qrcodes')", $upRead('_functions/fn_api_download.php'), 'downloads use the resolver');
assertContains("uploadsResolve((string) \$row['qrFilePath'], 'qrcodes')", $upRead('public_html/account/qr-preview/index.php'), 'previews use the resolver');
assertContains("uploadsResolve(\$avatarPath, 'avatars')", $upRead('public_html/account/avatar/index.php'), 'avatars are read through the resolver');
assertContains("uploadsFolder('avatars')", $upRead('_functions/fn_api_account.php'), 'avatars are written and deleted in the shared avatars folder');
assertContains("uploadsResolve((string) \$row['qrFilePath'], 'qrcodes')", $upRead('_functions/fn_api_redirects.php'), 'dynamic-code and account-deletion clean-up use the resolver');
assertContains('installStorageFolders($siteRoot)', $upRead('public_html/install/index.php'), 'the installer checks the folder the site will use');
foreach (['_functions/fn_api_download.php', 'public_html/account/qr-preview/index.php', 'public_html/account/avatar/index.php', '_functions/fn_api_redirects.php'] as $upFile) {
    assertFalse(str_contains($upRead($upFile), 'realpath((string) $row[\'qrFilePath\'])') || str_contains($upRead($upFile), 'is_file($filePath)'), $upFile . ' never checks a stored path outside the resolver');
}

// 🧹 Remove the throwaway folder (symlinks first, never followed).
$upItems = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($upBase, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
foreach ($upItems as $upItem) {
    if ($upItem->isLink() || $upItem->isFile()) {
        @unlink($upItem->getPathname());
    } else {
        @rmdir($upItem->getPathname());
    }
}
@rmdir($upBase);
assertFalse(file_exists($upBase), 'the throwaway folder is removed');
