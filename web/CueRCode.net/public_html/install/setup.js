/**
 * ==============================================================================
 * 🧭 CueRCode - Set-up wizard extras (#216)
 * ==============================================================================
 *
 * Path: public_html/install/setup.js
 *
 * Nice-to-haves only: every step works without this file. It
 *   1. shows a "Copy" button beside each scheduled-job line and copies the
 *      line when pressed (the line can always be selected by hand);
 *   2. moves keyboard focus to the first box with a problem after a form
 *      comes back with errors.
 *
 * Loaded with "defer" from the install folder (no inline script, so the
 * wizard's content security policy holds).
 *
 * @package     CueRCode
 * @subpackage  Installation
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#216)
 */
(function () {
    'use strict';

    // 📋 1. Copy buttons (hidden in the page until this file runs).
    var buttons = document.querySelectorAll('.setup-copy-button[data-copy-from]');
    Array.prototype.forEach.call(buttons, function (button) {
        var box = document.getElementById(button.getAttribute('data-copy-from'));
        if (!box) {
            return;
        }
        button.hidden = false;
        button.addEventListener('click', function () {
            var done = function () {
                button.textContent = 'Copied';
                window.setTimeout(function () {
                    button.textContent = 'Copy';
                }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(box.value).then(done, function () {
                    box.select();
                });
            } else {
                box.select();
            }
        });
    });

    // 🎯 2. Focus the first box with a problem.
    var invalid = document.querySelector('.setup-main [aria-invalid="true"], .setup-main .is-invalid');
    if (invalid && typeof invalid.focus === 'function') {
        invalid.focus();
    }
}());
