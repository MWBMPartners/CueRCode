/**
 * ==============================================================================
 * 🔄 CueRCode - Stylesheet local fallback (loaded in <head>)
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-fallback-css.js
 *
 * Loaded straight after the CDN copies of the Bootstrap and Font Awesome
 * styles (_includes/header.php). A script waits for the stylesheets before it,
 * so by the time this runs each one has either arrived or failed. If one
 * failed, the committed copy is written into the page here, at once and in the
 * same place, so the page is never drawn unstyled and the site's own
 * stylesheet still comes after it (M6, #219: this used to wait 3 seconds and
 * then add the copy AFTER the site's styles). Visitors without JavaScript get
 * the same copies from <noscript> links in the header.
 *
 * Must stay a plain (blocking) script: document.write() only works while the
 * page is still being read.
 *
 * The local copies' addresses carry the library's version (?v=...), matching
 * the CDN addresses in _includes/header.php (tests/test_asset_versions.php
 * checks it).
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */
(function () {
    /* 📌 A throwaway element outside <body>, which does not exist yet */
    function styleOf(element) {
        document.documentElement.appendChild(element);
        var style = window.getComputedStyle(element);
        var answer = { position: String(style.position), fontFamily: String(style.fontFamily) };
        document.documentElement.removeChild(element);
        return answer;
    }

    /* 🎨 Bootstrap: its .visually-hidden class positions an element absolutely */
    var probe = document.createElement('div');
    probe.className = 'visually-hidden';
    if (styleOf(probe).position !== 'absolute') {
        document.write('<link rel="stylesheet" href="/assets/vendor/bootstrap/css/bootstrap.min.css?v=5.3.3">');
    }

    /* 🎨 Font Awesome: an icon element's font family names "Font Awesome" */
    var icon = document.createElement('i');
    icon.className = 'fa-solid fa-check';
    if (styleOf(icon).fontFamily.indexOf('Font Awesome') === -1) {
        document.write('<link rel="stylesheet" href="/assets/vendor/fontawesome/css/all.min.css?v=6.5.1">');
    }
}());
