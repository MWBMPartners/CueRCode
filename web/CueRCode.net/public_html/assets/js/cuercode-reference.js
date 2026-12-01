/**
 * ==============================================================================
 * 📂 CueRCode - Endpoint reference: open the endpoint a link points at
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-reference.js
 *
 * The endpoints on /developers/reference/ are <details> blocks, closed to start
 * with, which work without JavaScript. This only adds a convenience: arriving
 * with #op-... in the address (a shared link) opens that block.
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */
(function () {
    'use strict';

    /** 📂 Open the <details> named by the address's #part, if there is one. */
    function openLinked() {
        var name = window.location.hash.replace(/^#/, '');
        var block = name ? document.getElementById(name) : null;
        if (block && block.tagName === 'DETAILS' && !block.open) {
            block.open = true;
            block.scrollIntoView();
        }
    }

    window.addEventListener('hashchange', openLinked);
    openLinked();
}());
