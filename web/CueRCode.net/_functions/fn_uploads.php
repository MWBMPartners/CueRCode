<?php
/**
 * ==============================================================================
 * 🖼️ CueRCode - The one folder for stored pictures, and finding a file in it
 * ==============================================================================
 *
 * Path: _functions/fn_uploads.php
 *
 * The live site and the test sites (alpha, beta, rc) are separate copies of
 * the program side by side in one service folder, sharing one database
 * (decisions 0071, 0072). A database row that points at a stored picture (a
 * saved QR code, an avatar) is shared by every copy, so every copy reads and
 * writes ONE folder (decision 0080):
 *
 *   on the server:          <service folder>/_uploads/
 *                           (the service folder holds .cuercode-service-folder,
 *                           and each copy is <service folder>/<copy>/CueRCode.net/)
 *   anywhere else (a developer's checkout, or a site still laid out the old
 *   way with no service folder):
 *                           <site>/_uploads/   (exactly as before)
 *
 * No symlinks are used for this (the upload refuses a copy folder that holds
 * one, tools/deploy/sftp-deploy.sh): the folder is worked out here.
 *
 * 📌 STORED PATHS are relative to that folder, with "/" between parts, for
 *    example "qrcodes/<uuid>.png" or "avatars/42.png", so the same row works
 *    on every copy. Rows written before this change may hold a full path on
 *    the server; uploadsResolve() still finds such a file, but only inside
 *    the uploads folder (see uploadsRelativeFromStored()). Nothing outside the
 *    uploads folder is ever opened, checked for existence, read or deleted.
 *
 * 🧪 Everything that only works on text is PURE (no file is touched), and the
 *    rest takes the uploads folder as an optional argument, so tests can use
 *    a throwaway folder.
 *
 * Short-lived working files (a bulk ZIP being built, a logo being drawn) stay
 * in PHP's own temporary folder: they last one request and are never shared.
 *
 * @package     CueRCode
 * @subpackage  Core
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P8)
 * @see         docs/decisions/0080-one-shared-folder-for-uploaded-pictures.md
 * @see         _includes/bootstrap.php - defines CUERCODE_UPLOADS_DIR from uploadsRootFor()
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilename = '';
}
if (basename($scriptFilename) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

/** 📄 The service folder's marker file, and the one line it holds (written by the owner). */
if (!defined('CUERCODE_SERVICE_MARKER_FILE')) {
    define('CUERCODE_SERVICE_MARKER_FILE', '.cuercode-service-folder');
}
if (!defined('CUERCODE_SERVICE_MARKER_TEXT')) {
    define('CUERCODE_SERVICE_MARKER_TEXT', 'cuercode-service-folder');
}

/**
 * 📋 The parts of the uploads folder that stored paths may point into.
 *
 * @return array<int, string>
 */
function uploadsAreas(): array
{
    return ['qrcodes', 'avatars', 'logos'];
}

/**
 * 🏠 The service folder a site folder sits in, when it has a correct marker
 *    file: <service>/<copy>/CueRCode.net/ is two levels below it. Null when
 *    there is none (a developer's checkout, or the old one-copy layout).
 *
 * @param string $siteRoot The site folder (CUERCODE_SITE_ROOT, "<copy>/CueRCode.net/")
 * @return string|null The service folder, ending with a separator
 */
function uploadsServiceFolderFor(string $siteRoot): ?string
{
    $service = dirname(rtrim($siteRoot, '/\\'), 2);
    $marker  = $service . DIRECTORY_SEPARATOR . CUERCODE_SERVICE_MARKER_FILE;

    if (!is_file($marker) || !is_readable($marker)) {
        return null;
    }

    // 📏 The marker holds one short line; never read more than a little.
    $text = @file_get_contents($marker, false, null, 0, 64);
    if (!is_string($text)) {
        return null;
    }

    $lines = preg_split('/\r\n|\r|\n/', $text);
    $first = '';
    if (is_array($lines) && isset($lines[0])) {
        $first = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $lines[0]));
    }

    if ($first !== CUERCODE_SERVICE_MARKER_TEXT) {
        return null;
    }

    return $service . DIRECTORY_SEPARATOR;
}

/**
 * 🖼️ The uploads folder for a site folder (decision 0080): the service
 *    folder's shared _uploads/ when the site is a copy in a marked service
 *    folder, otherwise the site's own _uploads/ (as before).
 *
 * @param string $siteRoot The site folder (CUERCODE_SITE_ROOT)
 * @return string The uploads folder, ending with a separator
 */
function uploadsRootFor(string $siteRoot): string
{
    $service = uploadsServiceFolderFor($siteRoot);
    if ($service !== null) {
        return $service . '_uploads' . DIRECTORY_SEPARATOR;
    }

    return rtrim($siteRoot, '/\\') . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR;
}

/**
 * 🖼️ This run's uploads folder: CUERCODE_UPLOADS_DIR (set by the start-up
 *    file, or by a test), otherwise worked out from this file's place.
 *
 * @return string Ending with a separator
 */
function uploadsRoot(): string
{
    if (defined('CUERCODE_UPLOADS_DIR')) {
        return rtrim((string) constant('CUERCODE_UPLOADS_DIR'), '/\\') . DIRECTORY_SEPARATOR;
    }

    return uploadsRootFor(dirname(__DIR__) . DIRECTORY_SEPARATOR);
}

/**
 * 📁 One part of the uploads folder ("qrcodes", "avatars", "logos"), where
 *    files of that kind are written.
 *
 * @param string      $area One of uploadsAreas()
 * @param string|null $root The uploads folder (null = uploadsRoot())
 * @return string Ending with a separator
 */
function uploadsFolder(string $area, ?string $root = null): string
{
    if (!in_array($area, uploadsAreas(), true)) {
        throw new \InvalidArgumentException('Unknown uploads area.');
    }
    if ($root === null) {
        $root = uploadsRoot();
    }

    return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $area . DIRECTORY_SEPARATOR;
}

/**
 * ✅ Is this a safe relative path inside one area ("qrcodes/abc.png")?
 *    Only letters, digits, ".", "_" and "-" in each part, no part starting
 *    with a dot (so no "." or ".."), and the first part is the area. PURE.
 *
 * @param string $relative The relative path
 * @param string $area     The area it must be in
 * @return bool
 */
function uploadsRelativeIsSafe(string $relative, string $area): bool
{
    if (preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$#D', $relative) !== 1) {
        return false;
    }

    return str_starts_with($relative, $area . '/');
}

/**
 * 🧭 The path to keep in the database for a file this run has just written:
 *    relative to the uploads folder, with "/" between parts. PURE (the text
 *    only). Null when the file is not inside the uploads folder.
 *
 * @param string      $absolute The file's full path
 * @param string|null $root     The uploads folder (null = uploadsRoot())
 * @return string|null
 */
function uploadsRelativeFromAbsolute(string $absolute, ?string $root = null): ?string
{
    if ($root === null) {
        $root = uploadsRoot();
    }

    $prefix = str_replace('\\', '/', rtrim($root, '/\\')) . '/';
    $path   = str_replace('\\', '/', $absolute);
    if (!str_starts_with($path, $prefix)) {
        return null;
    }

    $relative = substr($path, strlen($prefix));
    foreach (uploadsAreas() as $area) {
        if (uploadsRelativeIsSafe($relative, $area)) {
            return $relative;
        }
    }

    return null;
}

/**
 * 🧭 Turn a stored path into a safe path relative to the uploads folder,
 *    inside one area. PURE (the text only: nothing on disk is looked at, so
 *    a stored path can never make the site check or open a file elsewhere).
 *
 *   - "qrcodes/<uuid>.png" (the form written from #210 on): kept, if safe.
 *   - An older full path inside this uploads folder: the part after it.
 *   - An older full path elsewhere that has an "_uploads" folder in it
 *     (written by an earlier layout of the site, such as
 *     /home/user/old-site/CueRCode.net/_uploads/qrcodes/<uuid>.png): the
 *     part after the LAST "/_uploads/", looked for in THIS uploads folder.
 *   - Anything else (no "_uploads", a "..", odd characters, another area): null.
 *
 * @param string|null $stored The database value
 * @param string      $area   The area the file must be in
 * @param string|null $root   The uploads folder (null = uploadsRoot())
 * @return string|null
 */
function uploadsRelativeFromStored(?string $stored, string $area, ?string $root = null): ?string
{
    if ($stored === null) {
        return null;
    }

    $stored = trim($stored);
    if ($stored === '' || str_contains($stored, "\0") || str_contains($stored, '\\')) {
        return null;
    }

    $isAbsolute = (str_starts_with($stored, '/') || preg_match('#^[A-Za-z]:/#', $stored) === 1);
    if (!$isAbsolute) {
        if (uploadsRelativeIsSafe($stored, $area)) {
            return $stored;
        }
        return null;
    }

    // 📂 An older full path inside this very folder.
    $inside = uploadsRelativeFromAbsolute($stored, $root);
    if ($inside !== null) {
        if (uploadsRelativeIsSafe($inside, $area)) {
            return $inside;
        }
        return null;
    }

    // 🗂️ An older full path from another layout: the part after "/_uploads/".
    $at = strrpos($stored, '/_uploads/');
    if ($at === false) {
        return null;
    }
    $tail = substr($stored, $at + strlen('/_uploads/'));
    if (uploadsRelativeIsSafe($tail, $area)) {
        return $tail;
    }

    return null;
}

/**
 * 🔎 The full path of an existing stored file, or null. The ONE way the site
 *    finds a stored picture from a database value. The answer is always a
 *    plain file (not a symlink) inside the area's folder of the uploads
 *    folder; the stored value is checked as text first, so nothing outside
 *    the uploads folder is ever looked at.
 *
 * @param string|null $stored The database value (relative, or an older full path)
 * @param string      $area   One of uploadsAreas()
 * @param string|null $root   The uploads folder (null = uploadsRoot())
 * @return string|null The real path of the file
 */
function uploadsResolve(?string $stored, string $area, ?string $root = null): ?string
{
    if ($root === null) {
        $root = uploadsRoot();
    }

    $relative = uploadsRelativeFromStored($stored, $area, $root);
    if ($relative === null) {
        return null;
    }

    // 🔗 The area's folder must itself be inside the uploads folder (a
    //    "qrcodes" that is a symlink to somewhere else is never followed).
    $rootReal = realpath($root);
    $areaReal = realpath(uploadsFolder($area, $root));
    if ($rootReal === false || $areaReal === false || !str_starts_with($areaReal, $rootReal . DIRECTORY_SEPARATOR)) {
        return null;
    }

    $candidate = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (is_link($candidate)) {
        return null;
    }

    $real = realpath($candidate);
    if ($real === false || !str_starts_with($real, $areaReal . DIRECTORY_SEPARATOR) || !is_file($real)) {
        return null;
    }

    return $real;
}

// ==============================================================================
// 🖼️ The names of a code's picture files (#225, #232)
// ==============================================================================

/**
 * 🖼️ The code a picture file in qrcodes/ belongs to, from its name. PURE. The
 *    ONE list of the names this site writes, used by everything that removes
 *    pictures:
 *
 *      <id>.<ext>                         a new picture
 *      <id>.<8 characters>.<ext>          a redrawn one
 *      <id>.<8 characters>.<ext>.sealed   an encrypted one
 *      <id>.<8 characters>.<ext>.tmp      one still being written
 *
 *    <id> is the code's qrUUID. Any other name gives null and is never touched.
 *
 * @param string $name A file name, with no folder
 * @return string|null The id, in small letters
 */
function uploadsPictureFileUuid(string $name): ?string
{
    $id  = '([0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12})';
    $ext = '(?:png|jpg|jpeg|gif|webp|svg|pdf)';
    if (preg_match('/^' . $id . '(?:\\.' . $ext . '|\\.[a-f0-9]{8}\\.' . $ext . '(?:\\.sealed|\\.tmp)?)$/D', $name, $match) !== 1) {
        return null;
    }

    return strtolower($match[1]);
}

/**
 * 📂 The picture files now in qrcodes/, by code.
 *
 * @return array<string, array<int, string>>|null id in small letters => file
 *         names; null when the folder cannot be listed (which is never the
 *         same as "no files")
 */
function uploadsPictureFilesByUuid(): ?array
{
    $rootReal = realpath(uploadsRoot());
    $folder   = realpath(uploadsFolder('qrcodes'));
    if ($rootReal === false || $folder === false || !str_starts_with($folder, $rootReal . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $names = @scandir($folder);
    if ($names === false) {
        return null;
    }

    $files = [];
    foreach ($names as $name) {
        $uuid = uploadsPictureFileUuid($name);
        if ($uuid !== null) {
            $files[$uuid][] = $name;
        }
    }

    return $files;
}
