<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Encrypted code contents: keys, records and pictures (#225)
 * ==============================================================================
 *
 * Path: tests/test_content_store.php
 *
 * The pure parts of _functions/fn_content_store.php, with keys passed in (no
 * database, nothing written outside a temporary folder):
 *   - only a proper key list is used, and the first entry writes (0111);
 *   - a record and a picture open again with their key;
 *   - a wrong or missing key, damage, or a move to another code is refused.
 * Over real HTTP and a real database: integration/content_store_real_mysql.php.
 *
 * ⚠️ Lives under repo-root tests/ - never deployed.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

requireFn('fn_content_store.php');

$csKey   = bin2hex(random_bytes(32));
$csOther = bin2hex(random_bytes(32));
$csList  = ['one' => $csKey];

// 🔑 The key list.
assertEquals(['one' => $csKey, 'two' => $csOther], contentStoreKeys(['one' => $csKey, 'two' => $csOther]), 'two good keys, in order');
assertEquals([], contentStoreKeys(['one' => 'REPLACE_ME_WITH_64_DIFFERENT_RANDOM_HEX_CHARACTERS']), 'the template placeholder is not a key');
assertEquals([], contentStoreKeys(['bad name' => $csKey]), 'a name with a space is refused');
assertEquals([], contentStoreKeys(['one' => substr($csKey, 0, 32)]), 'a short key is refused');
assertEquals([], contentStoreKeys([]), 'an empty list gives nothing');
if (defined('ENCRYPTION_KEY') && preg_match('/^[0-9a-fA-F]{64}$/D', (string) ENCRYPTION_KEY) === 1) {
    assertEquals([], contentStoreKeys(['one' => (string) ENCRYPTION_KEY]), 'ENCRYPTION_KEY is never a content key (0111)');
}
assertEquals(['name' => 'two', 'key' => $csOther], contentStoreCurrentKey(['two' => $csOther, 'one' => $csKey]), 'the first entry writes');
assertEquals(null, contentStoreCurrentKey(['new' => 'mistyped', 'one' => $csKey]), 'a mistyped first entry means no writing key, not the older one');
assertEquals(null, contentStoreCurrentKey([]), 'no list, no writing key');

// 🏷️ Every entry must be named.
assertEquals([], contentStoreKeys([$csKey, $csOther]), 'a list with no names is refused');
assertEquals(null, contentStoreCurrentKey([$csKey]), 'and gives no writing key');
assertEquals([], contentStoreKeys(['5' => $csKey]), 'a number for a name is refused');
assertEquals(null, contentStoreCurrentKey([$csKey, 'one' => $csOther]), 'an unnamed first entry means no writing key');

// 🗄️ A record.
$csPayload = "WIFI:S:home;P:\xff\xfe secret;;";
$csOptions = '{"frame_label":"Héllo"}';
$csRow     = [
    'qrID'          => 41,
    'qrPayload'     => '',
    'qrOptions'     => '{}',
    'contentKeyID'  => 'one',
    'contentSealed' => contentStoreSealRow(41, $csPayload, $csOptions, $csKey),
];
assertFalse(str_contains((string) base64_decode($csRow['contentSealed']), 'secret'), 'the bundle does not show the contents');
$csOpen = contentStoreOpenRow($csRow, $csList);
assertEquals($csPayload, $csOpen['qrPayload'], 'the contents come back byte for byte');
assertEquals($csOptions, $csOpen['qrOptions'], 'and the style');

$csPlain = ['qrID' => 1, 'qrPayload' => 'hello', 'qrOptions' => '{}', 'contentSealed' => null];
assertEquals($csPlain, contentStoreOpenRow($csPlain, []), 'an old plain record needs no key and is unchanged');
assertEquals(['qrPayload' => 'x'], contentStoreOpenRow(['qrPayload' => 'x'], []), 'as is a row from before upgrade 0047');

// ⚖️ Half a sealed record is still a sealed one, and is refused.
assertTrue(contentStoreRowIsSealed(['contentSealed' => '', 'contentKeyID' => null]), 'an empty bundle counts as encrypted');
assertTrue(contentStoreRowIsSealed(['contentSealed' => null, 'contentKeyID' => 'one']), 'a key name alone counts as encrypted');
assertFalse(contentStoreRowIsSealed(['contentSealed' => null, 'contentKeyID' => null]), 'neither means plain');
$csHalves = [
    'a bundle with no key name' => array_merge($csRow, ['contentKeyID' => null]),
    'a key name with no bundle' => array_merge($csRow, ['contentSealed' => null]),
    'an empty bundle'           => array_merge($csRow, ['contentSealed' => '']),
];
foreach ($csHalves as $csName => $csHalf) {
    assertThrows(static fn () => contentStoreOpenRow($csHalf, $csList), $csName . ' is refused', ContentStoreException::class);
}

// 🧾 The style must be a JSON list or object.
foreach (['' => 'nothing (a failed json_encode)', 'not json' => 'plain text', '"word"' => 'a single word'] as $csBadOptions => $csName) {
    assertThrows(static fn () => contentStoreSealRow(1, 'x', (string) $csBadOptions, $csKey), 'style settings that are ' . $csName . ' are refused', ContentStoreException::class);
}

$csDamaged = $csRow;
$csBytes   = (string) base64_decode($csRow['contentSealed']);
$csBytes[strlen($csBytes) - 1] = chr(ord($csBytes[strlen($csBytes) - 1]) ^ 1);
$csDamaged['contentSealed'] = base64_encode($csBytes);

$csRefused = [
    'a wrong key'           => [$csRow, ['one' => $csOther]],
    'a missing key'         => [$csRow, []],
    'an unknown key name'   => [array_merge($csRow, ['contentKeyID' => 'gone']), $csList],
    'a damaged bundle'      => [$csDamaged, $csList],
    'a swapped bundle'      => [array_merge($csRow, ['qrID' => 42]), $csList],
    'a bundle with no id'   => [array_diff_key($csRow, ['qrID' => 0]), $csList],
];
foreach ($csRefused as $csName => [$csBad, $csKeys]) {
    assertThrows(static fn () => contentStoreOpenRow($csBad, $csKeys), $csName . ' is refused', ContentStoreException::class);
}

// 🖼️ A picture.
$csUuid    = '11111111-2222-4333-8444-555555555555';
$csPicture = "\x89PNG\r\n\x1a\n" . random_bytes(2000);
$csSealed  = contentStoreSealPicture($csPicture, $csUuid, 'one', $csKey);
assertEquals($csPicture, contentStoreOpenPicture($csSealed, $csUuid, $csList), 'the picture comes back byte for byte');
assertThrows(static fn () => contentStoreOpenPicture($csSealed, $csUuid, ['one' => $csOther]), 'a picture with a wrong key is refused', ContentStoreException::class);
assertThrows(static fn () => contentStoreOpenPicture($csSealed, '99999999-2222-4333-8444-555555555555', $csList), 'a picture moved to another code is refused', ContentStoreException::class);
assertThrows(static fn () => contentStoreOpenPicture(substr($csSealed, 0, -8), $csUuid, $csList), 'a cut-off picture file is refused', ContentStoreException::class);
assertThrows(static fn () => contentStoreOpenPicture('nonsense', $csUuid, $csList), 'a file that is not a sealed picture is refused', ContentStoreException::class);

$csFile = tempnam(sys_get_temp_dir(), 'cuer-cs-');
file_put_contents($csFile, $csPicture);
assertEquals($csPicture, contentStoreReadPicture($csFile, $csUuid, []), 'a plain picture file is read as it is');
file_put_contents($csFile . '.sealed', $csSealed);
assertEquals($csPicture, contentStoreReadPicture($csFile . '.sealed', $csUuid, $csList), 'a ".sealed" file is opened');
unlink($csFile);
unlink($csFile . '.sealed');

assertTrue(uploadsRelativeIsSafe('qrcodes/' . $csUuid . '.0a1b2c3d.png.sealed', 'qrcodes'), 'the sealed file name is one the uploads folder accepts');

// 🎚️ A switch that cannot be read means "keep nothing", never "keep it
//    readable". In its own PHP process, with a database that always fails.
$csChild = <<<'PHP'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT')) {
        $GLOBALS['csInserted'] = true;
    }
    throw new \RuntimeException('database away');
}
requireFn('fn_qr_generate.php');
$gone = false;
$id   = saveQRCodeRecord('11111111-2222-4333-8444-555555555555', 'url', 'https://example.com/', [], 'png', $gone);
echo '@@RESULT@@' . json_encode(['switch' => contentStoreEncryptNew(), 'mode' => contentStorePrepareWrite()['mode'], 'id' => $id, 'inserted' => isset($GLOBALS['csInserted'])]);
PHP;
$csTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer-cs-' . bin2hex(random_bytes(6));
mkdir($csTmp, 0700);
$csRun = testRunPhpChild($csChild, '128M', $csTmp);
assertEquals(['switch' => null, 'mode' => 'none', 'id' => null, 'inserted' => false], $csRun['result'], 'an unreadable switch writes nothing at all');
array_map('unlink', (array) glob($csTmp . DIRECTORY_SEPARATOR . '*'));
rmdir($csTmp);

// 🎨 Decision 0113: a dynamic code's saved style.
$csStyle       = '{"frame_label":"Héllo secret"}';
$csSealedStyle = contentStoreSealStyle($csStyle, $csUuid, 'one', $csKey);
assertTrue(str_starts_with($csSealedStyle, 'cs1:one:') && !str_contains($csSealedStyle, 'secret'), 'a sealed style names its key and shows nothing');
assertEquals($csStyle, contentStoreOpenStyle($csSealedStyle, $csUuid, $csList), 'and opens again');
assertEquals($csStyle, contentStoreOpenStyle($csStyle, $csUuid, []), 'a plain style needs no key and is unchanged');
$csBadStyles = [
    'the wrong key'  => [$csSealedStyle, $csUuid, ['one' => $csOther]],
    'no key'         => [$csSealedStyle, $csUuid, []],
    'another code'   => [$csSealedStyle, '99999999-2222-4333-8444-555555555555', $csList],
    'a damaged value' => [substr($csSealedStyle, 0, -8), $csUuid, $csList],
    'half a value'   => ['cs1:one', $csUuid, $csList],
];
foreach ($csBadStyles as $csName => $csCase) {
    assertThrows(static fn () => contentStoreOpenStyle($csCase[0], $csCase[1], $csCase[2]), $csName . ' is refused, never read as no style', ContentStoreException::class);
}

// 🧹 Which picture goes after a redraw whose update failed, or may have.
requireFn('fn_api_qrcodes.php');
assertEquals(['/p/old'], qrPatchFilesToRemoveAfterError(false, '/p/new', '/p/new', '/p/old'), 'the update happened: the old picture is spare');
assertEquals(['/p/new'], qrPatchFilesToRemoveAfterError(false, '/p/old', '/p/new', '/p/old'), 'it did not: the new one is spare');
assertEquals([], qrPatchFilesToRemoveAfterError(false, '/p/old', '/p/old', '/p/old'), 'written over the old file: nothing goes');
assertEquals(['/p/new', '/p/old'], qrPatchFilesToRemoveAfterError(false, '/p/other', '/p/new', '/p/old'), 'the record points at a third picture: both of ours go');
assertEquals(['/p/new'], qrPatchFilesToRemoveAfterError(false, '/p/other', '/p/new', null), 'a third picture and no old one: only the new one goes');
assertEquals(['/p/new'], qrPatchFilesToRemoveAfterError(false, null, '/p/new', '/p/old'), 'the record names no picture: the old one is kept');
assertEquals(['/p/new'], qrPatchFilesToRemoveAfterError(true, null, '/p/new', '/p/old'), 'the code was deleted: the new picture goes');

// 📦 "Download my data" never puts readable text in its temporary file.
requireFn('fn_api_account.php');
if (!in_array('cuercode.export-cipher', stream_get_filters(), true)) {
    stream_filter_register('cuercode.export-cipher', CuercodeExportCipherFilter::class);
}
$csSecret = ['key' => random_bytes(32), 'nonce' => random_bytes(8)];
$csStream = fopen('php://temp/maxmemory:1024', 'w+b');
$csFilter = stream_filter_append($csStream, 'cuercode.export-cipher', STREAM_FILTER_WRITE, $csSecret);
$csText   = str_repeat('readable-contents ', 700);
foreach (str_split($csText, 37) as $csPiece) {
    fwrite($csStream, $csPiece);
}
stream_filter_remove($csFilter);
rewind($csStream);
$csHeld = (string) stream_get_contents($csStream);
assertTrue(strlen($csHeld) === strlen($csText) && !str_contains($csHeld, 'readable-contents'), 'the buffer holds only encrypted bytes, of the same length');
rewind($csStream);
stream_filter_append($csStream, 'cuercode.export-cipher', STREAM_FILTER_READ, $csSecret);
assertEquals($csText, (string) stream_get_contents($csStream), 'and reads back exactly');
fclose($csStream);

$csAccountSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
assertContains("stream_filter_append(\$buffer, 'cuercode.export-cipher', STREAM_FILTER_WRITE", $csAccountSource, 'the download\'s buffer is protected');
assertContains("COALESCE(NULLIF(`qrFilePath`, ''), CONCAT('qrcodes/'", $csAccountSource, 'every erased record is marked until its files are gone');

// 🖼️ #232: the one list of picture file names.
$csName = '11111111-2222-4333-8444-55555555abcd';
foreach (['.png', '.svg', '.0a1b2c3d.png', '.0a1b2c3d.pdf.sealed', '.0a1b2c3d.jpg.tmp'] as $csEnd) {
    assertEquals($csName, uploadsPictureFileUuid($csName . $csEnd), 'a picture of the code: ' . $csEnd);
}
assertEquals($csName, uploadsPictureFileUuid(strtoupper($csName) . '.png'), 'the id is compared in small letters');
foreach (['', '.png.bak', '.png.sealed', '.png.tmp', '.0a1b2c3.png', '.0A1B2C3D.png', '.0a1b2c3d.exe', '.0a1b2c3d.png.sealed.tmp', ".png\n", 'x.png'] as $csEnd) {
    assertEquals(null, uploadsPictureFileUuid($csName . $csEnd), 'not a picture file name: ' . json_encode($csEnd));
}
foreach (['.gitkeep', '.htaccess', 'logo.png', '../' . $csName . '.png', 'x' . $csName . '.png'] as $csEnd) {
    assertEquals(null, uploadsPictureFileUuid($csEnd), 'not a picture file name: ' . $csEnd);
}
$csQrSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php');
assertTrue(!str_contains($csQrSource, 'saveQRToFile($renderResult'), 'a redraw never writes over a picture file');

// 💾 A picture is written whole or not at all.
requireFn('fn_qr_generate.php');
$csTempFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer-whole-' . bin2hex(random_bytes(6));
mkdir($csTempFolder, 0700);
assertTrue(qrWriteWholeFile($csTempFolder . DIRECTORY_SEPARATOR . 'a', 'picture') && file_get_contents($csTempFolder . DIRECTORY_SEPARATOR . 'a') === 'picture', 'a new file is written');
assertFalse(qrWriteWholeFile($csTempFolder . DIRECTORY_SEPARATOR . 'a', 'other'), 'an existing file is never written over');
assertEquals('picture', (string) file_get_contents($csTempFolder . DIRECTORY_SEPARATOR . 'a'), 'and keeps what it held');
unlink($csTempFolder . DIRECTORY_SEPARATOR . 'a');
rmdir($csTempFolder);
