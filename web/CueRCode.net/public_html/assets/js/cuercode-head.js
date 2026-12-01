/**
 * ==============================================================================
 * 🎨 CueRCode - Early page setup (loaded in <head>)
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-head.js
 *
 * Runs before the page is drawn, so there is no flash of the wrong colours.
 * These were inline scripts in _includes/header.php; they are a file so that
 * the admin area can refuse every inline script (#154).
 *
 *   1. Apply the saved (or system) light/dark mode.
 *   2. Apply the saved colourblind palette (FG-023).
 *   3. Show the default avatar if a profile picture cannot be loaded (this
 *      replaces an onerror="" attribute, which the admin policy refuses).
 *
 * The "cuercode-js" mark (#198) is no longer set here: it is a one-line
 * inline script in _includes/header.php (#206 M1), so an old cached copy of
 * this file can never leave it off a new page.
 *
 * The stylesheet fallbacks moved to cuercode-fallback-css.js (M6, #219).
 *
 * Must stay a plain (blocking) script: no "defer" or "async".
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (#154)
 * @see         https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/script-src
 */

/* 🌙 Auto-detect and apply colour scheme preference
   @see https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-color-scheme */
(function () {
    var theme = null;
    try {
        theme = window.localStorage.getItem('cuercode-theme');
    } catch (e) {
        /* 📌 Storage blocked: follow the system setting */
    }
    if (theme === 'dark' || theme === 'light') {
        document.documentElement.setAttribute('data-bs-theme', theme);
    } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
        document.documentElement.setAttribute('data-bs-theme', 'dark');
    } else {
        document.documentElement.setAttribute('data-bs-theme', 'light');
    }
}());

/* ♿ Apply the saved colourblind palette before first paint. The attribute is
   used by the [data-cuercode-cvd="..."] rules in cuercode.css; 'none' or no
   saved choice leaves the default brand colours. */
(function () {
    var cvd = null;
    try {
        cvd = window.localStorage.getItem('cuercode-cvd');
    } catch (e) {
        /* 📌 Storage blocked: default colours */
    }
    var valid = ['protanopia', 'deuteranopia', 'tritanopia'];
    if (valid.indexOf(cvd) !== -1) {
        document.documentElement.setAttribute('data-cuercode-cvd', cvd);
    }
}());

/* 👤 A picture marked data-cuercode-fallback="avatar" shows the default
   avatar instead if it cannot be loaded. "error" does not bubble, so it is
   caught on the way down (capture), which also covers pictures that appear
   later. The page only NAMES the stand-in; its address is fixed here, so
   nothing written into the page can choose what is loaded (#162: the code
   scanner's "DOM text reinterpreted" alert). */
document.addEventListener('error', function (event) {
    var image = event.target;
    if (!image || image.tagName !== 'IMG') {
        return;
    }
    if (image.getAttribute('data-cuercode-fallback') === 'avatar') {
        /* 🛑 Once only, so a broken fallback cannot loop */
        image.removeAttribute('data-cuercode-fallback');
        image.src = '/assets/img/branding/avatar-default.svg';
    }
}, true);
