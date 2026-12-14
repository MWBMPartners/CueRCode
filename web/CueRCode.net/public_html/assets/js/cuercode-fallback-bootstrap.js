/**
 * ==============================================================================
 * 🔄 CueRCode - Bootstrap local fallback
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-fallback-bootstrap.js
 *
 * Loaded straight after the CDN copy of Bootstrap (_includes/footer.php). If that
 * copy did not arrive, the committed copy is written into the page here, so it
 * loads before the scripts that need it. A file rather than an inline script
 * so that the admin area can refuse every inline script (#154).
 *
 * Must stay a plain (blocking) script: document.write() only works while the
 * page is still being read.
 *
 * 🏷️ #206 M1: the local copy's address carries the library's version
 * (?v=...), so a browser never mixes an old cached copy with a newer page.
 * It must match the version in the CDN address in _includes/footer.php
 * (tests/test_asset_versions.php checks it).
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (#154)
 */
if (typeof window.bootstrap === 'undefined') {
    document.write('<script src="/assets/vendor/bootstrap/js/bootstrap.bundle.min.js?v=5.3.3"><\/script>');
}
