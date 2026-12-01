<?php
/**
 * ==============================================================================
 * 🏷️ CueRCode - Versioned addresses for the site's own files (#206 M1)
 * ==============================================================================
 *
 * Path: _functions/fn_assets.php
 *
 * WHY (plain English). Browsers keep copies of scripts and stylesheets. Before
 * this file, every page named them by the same address after every deploy
 * (for example /assets/js/cuercode-head.js), so a visitor's browser - and the
 * offline worker - could go on using last week's script with this week's
 * page, and the page broke (the round-seventeen check showed sign-up and the
 * generator failing for up to a week).
 *
 * Now each address carries a short fingerprint of the file's CONTENT
 * (?v=...). When a file changes, its address changes, so no browser or cache
 * can serve the old copy with the new page. When it does not change, the
 * address stays the same between deploys, so nothing is downloaded again.
 *
 *   cuercodeAssetUrl('/assets/js/cuercode-page.js')
 *     → '/assets/js/cuercode-page.js?v=3f9a0c1d2b4e'
 *
 * Also here: the one small inline script that marks a page "scripts run"
 * (#198), and its Content-Security-Policy fingerprint for the admin area,
 * which refuses every inline script that is not named by its fingerprint.
 *
 * 📌 Works on shared hosting: no build step, no list to keep up to date. A
 *    file is read at most once per request (remembered in a static array).
 *
 * House rules kept here: full multi-line PHP (no ??, ternaries, arrow
 * functions or match). Loading defines functions only.
 *
 * @package     CueRCode
 * @subpackage  Templates
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#206 M1)
 * @see         https://developer.mozilla.org/en-US/docs/Web/HTTP/Caching
 * @see         https://www.php.net/manual/en/function.hash-file.php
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

/**
 * 📌 The body of the inline script that marks a page "scripts run" (#198).
 *    cuercode.css shows the no-JavaScript versions of the generator's
 *    controls only when this mark is missing. It is inline (not in a file)
 *    so it can never come from an old cached copy of a file (#206 M1).
 *    The admin area's Content-Security-Policy names it by its fingerprint
 *    (cuercodeScriptMarkCspSource()); change one character here and that
 *    fingerprint changes too (public_html/admin/.htaccess has it written
 *    out, and tests/test_asset_versions.php checks the two agree).
 */
if (!defined('CUERCODE_SCRIPT_MARK_JS')) {
    define('CUERCODE_SCRIPT_MARK_JS', "document.documentElement.classList.add('cuercode-js');");
}

if (!function_exists('cuercodeAssetUrl')) {
    /**
     * 🏷️ The address of one of the site's own files, with a fingerprint of
     *    its content added (?v=<12 hex characters>).
     *
     * Only addresses that start with /assets/ (the site's own scripts,
     * stylesheets and pictures) are changed. Anything else - a CDN address,
     * an address that already has a query, an address with ".." in it, or a
     * file that cannot be read - is given back unchanged, so a mistake here
     * can never break a page: at worst the old, unversioned address is used.
     *
     * The fingerprint is the start of the file's xxh128 hash: fast, and only
     * used to tell versions apart (not for security).
     *
     * @param string $path Address on this site, for example '/assets/js/cuercode-page.js'
     * @return string The same address with ?v=... added, or unchanged (see above)
     * @see https://www.php.net/manual/en/function.hash-file.php
     */
    function cuercodeAssetUrl(string $path): string
    {
        static $known = [];

        if (isset($known[$path])) {
            return $known[$path];
        }

        $answer = $path;

        // 🔒 Only our own /assets/ files, with no query and no ".." step.
        if (str_starts_with($path, '/assets/') && !str_contains($path, '?') && !str_contains($path, '#') && !str_contains($path, '..')) {
            $fingerprint = cuercodeAssetFingerprint(cuercodeAssetFilePath($path));
            if ($fingerprint !== '') {
                $answer = $path . '?v=' . $fingerprint;
            }
        }

        $known[$path] = $answer;

        return $answer;
    }
}

if (!function_exists('cuercodeAssetFingerprint')) {
    /**
     * 🔢 A short fingerprint of a file's content: the first 12 hex
     *    characters of its xxh128 hash, or '' when the file cannot be read.
     *    Any change to the content gives a different fingerprint.
     *
     * @param string $file Absolute file path ('' gives '')
     * @return string 12 hex characters, or ''
     * @see https://www.php.net/manual/en/function.hash-file.php
     */
    function cuercodeAssetFingerprint(string $file): string
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return '';
        }
        $hash = @hash_file('xxh128', $file);
        if (!is_string($hash) || $hash === '') {
            return '';
        }

        return substr($hash, 0, 12);
    }
}

if (!function_exists('cuercodeAssetFilePath')) {
    /**
     * 📂 Where an /assets/... address lives on disk: in the web folder that
     *    is serving this page when the file is there (#208 L3), else inside
     *    the public web folder (CUERCODE_PUBLIC_ROOT when the start-up code
     *    set it, else the public_html folder beside this one). '' when it
     *    cannot be worked out.
     *
     * 🗂️ #208 L3: the alpha and beta copies of the site are served from their
     *    own folders (public_html_dev_alpha, public_html_dev_beta) but share
     *    this code with the live copy, so the fingerprint used to be read
     *    from the LIVE copy's file: after an alpha deploy, alpha pages named
     *    their new scripts by the live scripts' fingerprints, and a browser
     *    could keep its old copy. The web server's own DOCUMENT_ROOT (set by
     *    the server, never by the visitor) says which folder that is.
     *
     * @param string $path Address starting with /assets/
     * @return string Absolute file path, or ''
     */
    function cuercodeAssetFilePath(string $path): string
    {
        $relative = str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/'));

        if (isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== '') {
            $served = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . DIRECTORY_SEPARATOR . $relative;
            if (is_file($served)) {
                return $served;
            }
        }

        if (defined('CUERCODE_PUBLIC_ROOT')) {
            $root = (string) CUERCODE_PUBLIC_ROOT;
        } else {
            $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR;
        }
        if ($root === '') {
            return '';
        }

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $relative;
    }
}

if (!function_exists('cuercodeScriptMarkCspSource')) {
    /**
     * 🔐 The Content-Security-Policy source that allows exactly the inline
     *    "scripts run" mark (CUERCODE_SCRIPT_MARK_JS) and nothing else:
     *    'sha256-<base64 of its SHA-256>'.
     *
     * Only the admin area needs it (its policy has no 'unsafe-inline'). The
     * rest of the site keeps 'unsafe-inline' for now, and a policy that names
     * a fingerprint makes browsers IGNORE 'unsafe-inline', so it must not be
     * added there.
     *
     * @return string For example "'sha256-AbC...='"
     * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/script-src#unsafe_inline_script
     */
    function cuercodeScriptMarkCspSource(): string
    {
        return "'sha256-" . base64_encode(hash('sha256', CUERCODE_SCRIPT_MARK_JS, true)) . "'";
    }
}
