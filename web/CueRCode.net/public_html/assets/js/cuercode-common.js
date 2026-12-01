/**
 * ==============================================================================
 * 🔧 CueRCode - Common JavaScript Utilities
 * ==============================================================================
 *
 * Shared utilities used across all pages of the CueRCode application.
 * Provides CSRF token management, AJAX wrappers, toast notifications,
 * debounce helper, file size formatting, and clipboard utilities.
 *
 * Dependencies: jQuery 3.x
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @version     1.0.0
 * @since       Phase 1
 * @see         https://api.jquery.com/jQuery.ajax/
 * @see         https://getbootstrap.com/docs/5.3/components/toasts/
 */

/* global jQuery, bootstrap */

var CueRCode;
if (window.CueRCode) {
    CueRCode = window.CueRCode;
} else {
    CueRCode = {};
}

// ==============================================================================
// 💾 Safe localStorage Helpers
// ==============================================================================

/**
 * 💾 localStorage keys used by CueRCode (single source of truth).
 *
 * These are the ONLY browser-storage keys the site writes, and all three
 * are "essential" (functional preferences + a consent flag) — no analytics
 * or tracking storage is used. Keeping the names here avoids typos and makes
 * the cookie-notice copy honest about exactly what is stored.
 */
CueRCode.storageKeys = {
    theme: 'cuercode-theme',          /* 🌙 'dark' | 'light' (set by theme toggle) */
    cvd: 'cuercode-cvd',              /* ♿ colourblind palette choice (FG-023) */
    consent: 'cuercode-consent'       /* 🍪 cookie-notice acknowledgement (FG-026) */
};

/**
 * 💾 Read a value from localStorage, guarding against environments where
 * storage is unavailable or throws (private mode, disabled storage, quota).
 *
 * @param {string} key - The storage key to read
 * @returns {string|null} The stored string value, or null if absent/unavailable
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Window/localStorage
 */
CueRCode.storageGet = function (key) {
    try {
        return window.localStorage.getItem(key);
    } catch (e) {
        /* 📌 Storage unavailable (e.g. blocked) - behave as "no value" */
        return null;
    }
};

/**
 * 💾 Write a value to localStorage, swallowing any error so a storage
 * failure never breaks the page.
 *
 * @param {string} key - The storage key to write
 * @param {string} value - The string value to store
 * @returns {boolean} True if the write succeeded, false otherwise
 */
CueRCode.storageSet = function (key, value) {
    try {
        window.localStorage.setItem(key, value);
        return true;
    } catch (e) {
        return false;
    }
};

// ==============================================================================
// ♿ Colourblind (CVD) Palette Toggle — FG-023
// ==============================================================================

/**
 * ♿ The set of valid colourblind palette choices. 'none' (or any
 * unrecognised value) clears the override and restores the brand palette.
 * These strings must match the CSS attribute selectors in cuercode.css
 * (`[data-cuercode-cvd="..."]`) and the pre-paint block in header.php.
 */
CueRCode.cvdModes = ['none', 'protanopia', 'deuteranopia', 'tritanopia'];

/**
 * ♿ Apply a colourblind palette by setting (or removing) the
 * `data-cuercode-cvd` attribute on the <html> element. The CSS does the
 * rest by overriding the --cuercode-* custom properties.
 *
 * @param {string} mode - One of CueRCode.cvdModes; anything else => 'none'
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Element/setAttribute
 */
CueRCode.applyCVD = function (mode) {
    var root = document.documentElement;

    if (CueRCode.cvdModes.indexOf(mode) === -1 || mode === 'none') {
        /* 📌 No (valid) override requested - remove the attribute entirely */
        root.removeAttribute('data-cuercode-cvd');
    } else {
        root.setAttribute('data-cuercode-cvd', mode);
    }
};

/**
 * ♿ Persist and apply a colourblind palette choice, then update the
 * dropdown UI (checkmarks + trigger aria state) to reflect it.
 *
 * @param {string} mode - One of CueRCode.cvdModes
 */
CueRCode.setCVD = function (mode) {
    if (CueRCode.cvdModes.indexOf(mode) === -1) {
        mode = 'none';
    }

    CueRCode.applyCVD(mode);
    CueRCode.storageSet(CueRCode.storageKeys.cvd, mode);
    CueRCode.updateCVDMenu(mode);
};

/**
 * ♿ Sync the CVD dropdown menu UI to the active mode: mark the chosen
 * option with aria-checked="true" (and .active) and clear the others.
 *
 * @param {string} activeMode - The currently active CVD mode
 */
CueRCode.updateCVDMenu = function (activeMode) {
    var options = document.querySelectorAll('.cvd-option');
    var i;
    for (i = 0; i < options.length; i = i + 1) {
        var optMode = options[i].getAttribute('data-cvd');
        if (optMode === activeMode) {
            options[i].setAttribute('aria-checked', 'true');
            options[i].classList.add('active');
        } else {
            options[i].setAttribute('aria-checked', 'false');
            options[i].classList.remove('active');
        }
    }
};

/**
 * ♿ Initialise the colourblind palette control: read the persisted choice,
 * apply it (header.php already applied it pre-paint, but this keeps the
 * runtime in sync and updates the menu), and wire up the dropdown options.
 *
 * Each option behaves as a menuitemradio: clicking it (mouse, Enter, or
 * Space via the native <button>) selects that palette. Bootstrap's dropdown
 * handles open/close and arrow-key roving focus.
 */
CueRCode.initCVDToggle = function () {
    var stored = CueRCode.storageGet(CueRCode.storageKeys.cvd);
    var current;
    if (CueRCode.cvdModes.indexOf(stored) !== -1) {
        current = stored;
    } else {
        current = 'none';
    }

    /* 📌 Ensure attribute + menu reflect the persisted value */
    CueRCode.applyCVD(current);
    CueRCode.updateCVDMenu(current);

    /* 📌 Wire up each menu option to select its palette on activation */
    var options = document.querySelectorAll('.cvd-option');
    var i;
    for (i = 0; i < options.length; i = i + 1) {
        options[i].addEventListener('click', function () {
            var mode = this.getAttribute('data-cvd');
            CueRCode.setCVD(mode);
        });
    }
};

// ==============================================================================
// 🍪 Cookie / Storage Consent Banner — FG-026
// ==============================================================================

/**
 * 🍪 Initialise the cookie-consent notice banner.
 *
 * The banner markup lives in footer.php and starts with the `hidden`
 * attribute set. If the user has NOT yet acknowledged the notice (no
 * consent flag in localStorage), we reveal it. Accepting/dismissing writes
 * the flag and hides the banner. The banner is a non-modal region and never
 * traps focus, so the rest of the page stays fully usable while it shows.
 */
CueRCode.initCookieBanner = function () {
    var banner = document.getElementById('cuercode-cookie-banner');
    if (!banner) {
        return;
    }

    /* 📌 Already acknowledged? Leave the banner hidden and do nothing more. */
    if (CueRCode.storageGet(CueRCode.storageKeys.consent)) {
        return;
    }

    /* 📌 Reveal the banner (drop the hidden attribute, add the visible class
       that triggers the optional slide-in animation). */
    var reveal = function () {
        banner.removeAttribute('hidden');
        banner.classList.add('is-visible');
    };

    /* 📌 Dismiss handler: persist the acknowledgement and hide the banner. */
    var dismiss = function () {
        CueRCode.storageSet(CueRCode.storageKeys.consent, 'acknowledged');
        banner.classList.remove('is-visible');
        banner.setAttribute('hidden', '');
    };

    var acceptBtn = document.getElementById('cuercode-cookie-accept');
    if (acceptBtn) {
        acceptBtn.addEventListener('click', dismiss);
    }

    var closeBtn = document.getElementById('cuercode-cookie-close');
    if (closeBtn) {
        closeBtn.addEventListener('click', dismiss);
    }

    reveal();
};

// ==============================================================================
// 🛡️ CSRF Token Management
// ==============================================================================

/**
 * 🛡️ Get the current CSRF token from the meta tag
 *
 * Reads the CSRF token from the <meta name="csrf-token"> tag placed in
 * the page <head> by header.php.
 *
 * @returns {string} The CSRF token value, or empty string if not found
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Document/querySelector
 */
CueRCode.getCSRFToken = function () {
    /* 📌 First check the CueRCodeConfig global (set in index.php) */
    if (typeof CueRCodeConfig !== 'undefined' && CueRCodeConfig.csrfToken) {
        return CueRCodeConfig.csrfToken;
    }

    /* 📌 Fallback: read from meta tag */
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
        return meta.getAttribute('content');
    } else {
        return '';
    }
};

// ==============================================================================
// ⏳ Waiting words (M4, #219)
// ==============================================================================

/**
 * ⏳ How many seconds a "too many requests" answer asks for: the Retry-After
 * header, else "retry_after" in the answer, else a minute.
 *
 * @param {Object} xhr - The failed request (jqXHR)
 * @returns {number} Whole seconds, at least 1
 */
CueRCode.retryAfterSeconds = function (xhr) {
    var seconds = NaN;
    if (xhr && typeof xhr.getResponseHeader === 'function') {
        seconds = parseInt(xhr.getResponseHeader('Retry-After'), 10);
    }
    if (isNaN(seconds) && xhr && xhr.responseJSON) {
        seconds = parseInt(xhr.responseJSON.retry_after, 10);
    }
    if (isNaN(seconds) || seconds < 1) {
        seconds = 60;
    }
    return seconds;
};

/**
 * ⏳ A wait said in everyday words (the same words as plainWaitWords() on the
 * server).
 *
 * @param {number} seconds
 * @returns {string} For example "45 seconds" or "about 2 minutes"
 */
CueRCode.waitWords = function (seconds) {
    if (seconds < 60) {
        return seconds === 1 ? '1 second' : seconds + ' seconds';
    }
    var minutes = Math.ceil(seconds / 60);
    if (minutes === 1) {
        return 'about 1 minute';
    }
    if (minutes < 60) {
        return 'about ' + minutes + ' minutes';
    }
    var hours = Math.ceil(seconds / 3600);
    return hours === 1 ? 'about 1 hour' : 'about ' + hours + ' hours';
};

// ==============================================================================
// 📡 AJAX Wrapper
// ==============================================================================

/**
 * 📡 Make an AJAX request with CSRF token included automatically
 *
 * Wraps jQuery.ajax() with default settings including the CSRF token
 * in the X-CSRF-Token header for all requests.
 *
 * @param {Object} options - jQuery.ajax() options object
 * @returns {jqXHR} The jQuery XMLHttpRequest object
 *
 * @see https://api.jquery.com/jQuery.ajax/
 *
 * @example
 *   CueRCode.ajax({
 *       url: '/api/v1/preview',
 *       method: 'POST',
 *       data: JSON.stringify({ type: 'url', url: 'https://example.com' }),
 *       contentType: 'application/json',
 *       success: function(response) { CueRCode.notify('Preview ready.', 'success'); },
 *       error: function(xhr) { CueRCode.notify('Preview failed.', 'danger'); }
 *   });
 */
CueRCode.ajax = function (options) {
    /* 📌 Default AJAX settings */
    var defaults = {
        method: 'POST',
        dataType: 'json',
        headers: {
            'X-CSRF-Token': CueRCode.getCSRFToken()
        },
        timeout: 30000,
        error: function (xhr, status, error) {
            /* 📌 Default error handler. Each message names the problem and
               says what to do next, in plain words (no status codes). */
            if (status === 'abort') {
                /* 📌 A request that was cancelled on purpose is not an error */
                return;
            } else if (status === 'timeout') {
                CueRCode.notify('CueRCode took too long to answer. Check your connection and try again.', 'warning');
            } else if (xhr.status === 403) {
                CueRCode.notify('Your session has expired. Refresh the page, then try again.', 'danger');
            } else if (xhr.status === 429) {
                CueRCode.notify('Too many requests just now. Please try again in ' + CueRCode.waitWords(CueRCode.retryAfterSeconds(xhr)) + '.', 'warning');
            } else if (xhr.status >= 500) {
                CueRCode.notify('Something went wrong on our side. Please try again in a few minutes.', 'danger');
            } else if (xhr.status === 0) {
                /* 📌 Status 0 means the request never got an answer (offline,
                   dropped connection, or the site could not be reached). */
                CueRCode.notify('We couldn\'t reach CueRCode just now. Check your connection and try again.', 'danger');
            }
        }
    };

    /* 📌 Merge defaults with provided options (deep merge for headers) */
    var merged = jQuery.extend(true, {}, defaults, options);

    return jQuery.ajax(merged);
};

// ==============================================================================
// 🔔 Toast Notification System
// ==============================================================================

/**
 * 🔔 Show a Bootstrap 5 toast notification
 *
 * Creates and displays a toast message at the top-right of the screen.
 * The toast container is created on first use and reused thereafter.
 *
 * @param {string} message - The notification message to display
 * @param {string} [type='info'] - Bootstrap colour type: success, danger, warning, info
 * @param {number} [duration=4000] - Auto-hide delay in milliseconds (0 = no auto-hide)
 *
 * @see https://getbootstrap.com/docs/5.3/components/toasts/
 *
 * @example
 *   CueRCode.notify('QR code generated successfully!', 'success');
 *   CueRCode.notify('Invalid URL format.', 'danger');
 *   CueRCode.notify('Generating preview...', 'info', 2000);
 */
CueRCode.notify = function (message, type, duration) {
    if (type) {
        type = type;
    } else {
        type = 'info';
    }
    if (typeof duration !== 'undefined') {
        duration = duration;
    } else {
        duration = 4000;
    }

    /* 📌 Icon mapping for toast types */
    var iconMap = {
        success: 'fa-solid fa-circle-check',
        danger:  'fa-solid fa-circle-xmark',
        warning: 'fa-solid fa-triangle-exclamation',
        info:    'fa-solid fa-circle-info'
    };

    var icon;
    if (iconMap[type]) {
        icon = iconMap[type];
    } else {
        icon = iconMap.info;
    }

    /* 📌 Ensure toast container exists */
    var $container = jQuery('#cuercode-toast-container');
    if ($container.length === 0) {
        $container = jQuery(
            '<div id="cuercode-toast-container" class="toast-container position-fixed top-0 end-0 p-3" '
            + 'style="z-index: 1090;"></div>'
        ).appendTo('body');
    }

    /* 📌 Build the toast HTML */
    /* 📌 Use role="alert" for danger/warning (assertive), role="status" with aria-live="polite" for success/info */
    var toastId = 'toast-' + Date.now();
    var roleAttr;
    if (type === 'danger' || type === 'warning') {
        roleAttr = 'role="alert"';
    } else {
        roleAttr = 'role="status" aria-live="polite"';
    }
    var durationAttr;
    if (duration > 0) {
        durationAttr = ' data-bs-delay="' + duration + '"';
    } else {
        durationAttr = ' data-bs-autohide="false"';
    }
    /* 🛡️ HTML-escape the message before building the toast markup so any
       HTML/script characters in the text are rendered as literal text
       rather than parsed into the DOM (closes the latent DOM-XSS sink
       documented in SECURITY.md F-018). escapeHtml() returns '' for
       non-string input, preserving the existing behaviour for plain text. */
    var safeMessage = CueRCode.escapeHtml(String(message));
    var toastHtml =
        '<div id="' + toastId + '" class="toast align-items-center text-bg-' + type + ' border-0" '
        + roleAttr + ' aria-atomic="true"'
        + durationAttr + '>'
        + '<div class="d-flex">'
        + '<div class="toast-body"><i class="' + icon + ' me-2"></i>' + safeMessage + '</div>'
        + '<button type="button" class="btn-close btn-close-white me-2 m-auto" '
        + 'data-bs-dismiss="toast" aria-label="Close"></button>'
        + '</div></div>';

    /* 📌 Add toast to container and show it */
    var $toast = jQuery(toastHtml).appendTo($container);

    /* @see https://getbootstrap.com/docs/5.3/components/toasts/#usage */
    if (typeof bootstrap !== 'undefined' && bootstrap.Toast) {
        var bsToast = new bootstrap.Toast($toast[0]);
        bsToast.show();
    }

    /* 📌 Remove toast element from DOM after it's hidden */
    $toast.on('hidden.bs.toast', function () {
        jQuery(this).remove();
    });
};

// ==============================================================================
// ⏱️ Debounce Helper
// ==============================================================================

/**
 * ⏱️ Create a debounced version of a function
 *
 * Returns a new function that delays invoking the provided function
 * until after the specified wait time has elapsed since the last
 * invocation. Useful for rate-limiting expensive operations like
 * AJAX preview calls triggered by user input.
 *
 * @param {Function} func - The function to debounce
 * @param {number} wait - The debounce delay in milliseconds
 * @returns {Function} The debounced function
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/setTimeout
 *
 * @example
 *   var debouncedSearch = CueRCode.debounce(function() {
 *       // Perform search
 *   }, 300);
 *
 *   jQuery('#search-input').on('input', debouncedSearch);
 */
CueRCode.debounce = function (func, wait) {
    var timeout;

    return function () {
        var context = this;
        var args = arguments;

        clearTimeout(timeout);

        timeout = setTimeout(function () {
            func.apply(context, args);
        }, wait);
    };
};

// ==============================================================================
// 📏 File Size Formatter
// ==============================================================================

/**
 * 📏 Format a byte count into a human-readable file size string
 *
 * Converts bytes to the most appropriate unit (B, KB, MB, GB)
 * with the specified number of decimal places.
 *
 * @param {number} bytes - The file size in bytes
 * @param {number} [decimals=1] - Number of decimal places
 * @returns {string} The formatted file size string (e.g., "1.5 MB")
 *
 * @example
 *   CueRCode.formatFileSize(1024);      // "1.0 KB"
 *   CueRCode.formatFileSize(5242880);   // "5.0 MB"
 *   CueRCode.formatFileSize(0);         // "0 Bytes"
 */
CueRCode.formatFileSize = function (bytes, decimals) {
    if (bytes === 0) {
        return '0 Bytes';
    }

    if (typeof decimals !== 'undefined') {
        decimals = decimals;
    } else {
        decimals = 1;
    }
    var k = 1024;
    var sizes = ['Bytes', 'KB', 'MB', 'GB'];
    var i = Math.floor(Math.log(bytes) / Math.log(k));

    return parseFloat((bytes / Math.pow(k, i)).toFixed(decimals)) + ' ' + sizes[i];
};

// ==============================================================================
// 📋 Clipboard Utility
// ==============================================================================

/**
 * 📋 Copy text to the system clipboard
 *
 * Uses the modern Clipboard API with a fallback to the legacy
 * document.execCommand('copy') method for older browsers.
 *
 * @param {string} text - The text to copy to the clipboard
 * @returns {Promise<boolean>} Resolves to true if copy succeeded
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Clipboard/writeText
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Document/execCommand
 *
 * @example
 *   CueRCode.copyToClipboard('https://cuercode.net').then(function(success) {
 *       if (success) {
 *           CueRCode.notify('Copied to clipboard!', 'success');
 *       }
 *   });
 */
CueRCode.copyToClipboard = function (text) {
    /* 📌 Modern Clipboard API */
    /* @see https://developer.mozilla.org/en-US/docs/Web/API/Clipboard/writeText */
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        return navigator.clipboard.writeText(text).then(
            function () { return true; },
            function () { return false; }
        );
    }

    /* 📌 Legacy fallback using a temporary textarea */
    /* @see https://developer.mozilla.org/en-US/docs/Web/API/Document/execCommand */
    return new Promise(function (resolve) {
        var textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.style.position = 'fixed';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.select();

        try {
            var success = document.execCommand('copy');
            resolve(success);
        } catch (err) {
            resolve(false);
        } finally {
            document.body.removeChild(textarea);
        }
    });
};

// ==============================================================================
// ✅ Form Validation Helper
// ==============================================================================

/**
 * ✅ Validate a hex colour string
 *
 * Checks if the provided string is a valid CSS hex colour
 * in 3-digit (#fff) or 6-digit (#ffffff) format.
 *
 * @param {string} hex - The colour string to validate
 * @returns {boolean} True if valid hex colour
 *
 * @example
 *   CueRCode.isValidHexColor('#ff0000');  // true
 *   CueRCode.isValidHexColor('#abc');     // true
 *   CueRCode.isValidHexColor('red');      // false
 */
CueRCode.isValidHexColor = function (hex) {
    return /^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/.test(hex);
};

/**
 * ✅ Validate a URL string
 *
 * Basic URL validation - checks for http:// or https:// protocol.
 *
 * @param {string} url - The URL string to validate
 * @returns {boolean} True if the string appears to be a valid URL
 */
CueRCode.isValidURL = function (url) {
    try {
        var parsed = new URL(url);
        return parsed.protocol === 'http:' || parsed.protocol === 'https:';
    } catch (e) {
        return false;
    }
};

/**
 * ✅ Validate an email address string
 *
 * Basic email validation using a simple regex pattern.
 *
 * @param {string} email - The email string to validate
 * @returns {boolean} True if the string appears to be a valid email
 */
CueRCode.isValidEmail = function (email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
};

// ==============================================================================
// 🔧 Utility: Escape HTML
// ==============================================================================

/**
 * 🔧 Escape HTML special characters to prevent XSS
 *
 * Converts &, <, >, ", and ' to their HTML entity equivalents.
 *
 * @param {string} str - The string to escape
 * @returns {string} The HTML-escaped string
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
 */
CueRCode.escapeHtml = function (str) {
    if (typeof str !== 'string') {
        return '';
    }

    var entityMap = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    };

    return str.replace(/[&<>"']/g, function (s) {
        return entityMap[s];
    });
};

// ==============================================================================
// 🔄 Initialisation
// ==============================================================================

/**
 * 🔄 Initialise common functionality when DOM is ready
 *
 * Sets up global AJAX defaults and any common event handlers.
 *
 * @see https://api.jquery.com/jQuery.ajaxSetup/
 * @see https://api.jquery.com/ready/
 */
jQuery(document).ready(function ($) {
    /* 📌 Set up global AJAX defaults with CSRF token */
    /* @see https://api.jquery.com/jQuery.ajaxSetup/ */
    $.ajaxSetup({
        headers: {
            'X-CSRF-Token': CueRCode.getCSRFToken()
        }
    });

    /* ♿ Wire up the colourblind palette dropdown (FG-023) */
    CueRCode.initCVDToggle();

    /* 🍪 Wire up the cookie/storage consent banner (FG-026) */
    CueRCode.initCookieBanner();

    /* 📌 Sync colour picker inputs with hex text inputs */
    /* When colour picker changes, update the text input */
    $(document).on('input', '.form-control-color', function () {
        var hexInput = $(this).siblings('.color-hex-input');
        if (hexInput.length > 0) {
            hexInput.val(this.value);
        }
    });

    /* When hex text input changes, update the colour picker */
    $(document).on('change', '.color-hex-input', function () {
        var hex = $(this).val().trim();
        /* 📌 Add # prefix if missing */
        if (hex.length > 0 && hex.charAt(0) !== '#') {
            hex = '#' + hex;
            $(this).val(hex);
        }

        if (CueRCode.isValidHexColor(hex)) {
            var colorInput = $(this).siblings('.form-control-color');
            if (colorInput.length > 0) {
                colorInput.val(hex);
            }
        }
    });
});
