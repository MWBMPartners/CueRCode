/**
 * ==============================================================================
 * 🎯 CueRCode - QR Code Generator Page JavaScript
 * ==============================================================================
 *
 * Main interactive JavaScript for the CueRCode QR code generator page.
 * Handles dynamic form rendering, customisation grid interactions, live AJAX
 * preview, logo upload, frame controls, and download functionality.
 *
 * Dependencies:
 *   - jQuery 3.x (loaded before this file)
 *   - Bootstrap 5.3 JS bundle (loaded before this file)
 *   - CueRCode global object from cuercode-common.js (loaded before this file)
 *   - CueRCodeConfig global object set by PHP in index.php
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @version     1.0.0
 * @since       Phase 1
 * @see         cuercode-common.js
 * @see         index.php
 */

/* global jQuery, bootstrap, CueRCode, CueRCodeConfig */

(function ($) {
    'use strict';

    // ==========================================================================
    // 📦 Module State
    // ==========================================================================
    // Private state variables used throughout the generator module.
    // ==========================================================================

    /**
     * 📌 Currently selected QR code type name (e.g. 'url', 'text', 'email')
     * @type {string}
     */
    var selectedType = 'url';

    /**
     * 📌 Base64-encoded custom logo data (set when user uploads a logo)
     * @type {string|null}
     */
    var uploadedLogoBase64 = null;

    /**
     * 📌 MIME type of the uploaded logo file
     * @type {string|null}
     */
    var uploadedLogoMimeType = null;

    /**
     * 🎫 #208 L1: which logo choice is the latest. Every choice (an upload
     * starting, a site logo, an emoji, "remove") adds one; a picture that
     * finishes shrinking after a later choice was made is then ignored, so
     * it can no longer replace the logo the visitor chose afterwards.
     * @type {number}
     */
    var logoChoiceNumber = 0;

    /**
     * 📌 Reference to the current preview AJAX request (for aborting stale calls)
     * @type {jqXHR|null}
     */
    var currentPreviewXHR = null;

    /**
     * 📌 Flag indicating whether a valid QR code has been generated for download
     * @type {boolean}
     */
    var previewReady = false;

    /**
     * ⏳ M4 (#219): how long to wait after the last change before asking for a
     * preview, so that clicking through several choices makes one request.
     * (The site's request limits are unchanged.)
     * @type {number}
     */
    var PREVIEW_PAUSE_MS = 1000;

    /**
     * ⏳ M4: after a "too many requests" answer, no preview is asked for before
     * this time (milliseconds since 1970); 0 when not waiting.
     * @type {number}
     */
    var previewWaitUntil = 0;

    /**
     * ⏳ M4: the timer that asks for the preview again when the wait ends.
     * @type {number|null}
     */
    var previewWaitTimer = null;

    /**
     * 🔁 M4: the request whose picture is on screen ('' when none), so that
     * choices which change nothing do not ask again.
     * @type {string}
     */
    var shownPreviewKey = '';

    /**
     * 📌 Allowed file extensions for logo uploads
     * @type {Array<string>}
     */
    var allowedLogoTypes = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/svg+xml',
        'image/webp'
    ];

    /**
     * 📌 Frame styles that support a text label
     * @type {Array<string>}
     */
    var framesWithLabel = ['bottom-label', 'top-label', 'banner-bottom', 'pill'];

    /**
     * 📌 Frame styles that support only a colour (no label)
     * @type {Array<string>}
     */
    var framesWithColorOnly = ['simple', 'rounded'];

    // ==========================================================================
    // 🔧 Helper Functions
    // ==========================================================================

    /**
     * 🔧 Collect all current dynamic form field values into a key-value object
     *
     * Iterates over every input, select, and textarea inside #qr-form-fields
     * and collects their values. Checkbox fields are collected as booleans.
     *
     * @returns {Object} An object mapping field names to their current values
     *
     * @see https://api.jquery.com/serializeArray/
     */
    function collectFormData() {
        var data = {};

        /* 📌 Process each form element inside the dynamic fields container */
        $('#qr-form-fields').find('input, select, textarea').each(function () {
            var $el = $(this);
            var name = $el.attr('name');

            /* 📌 Skip elements without a name attribute */
            if (!name) {
                return;
            }

            /* 📌 Handle checkboxes as boolean values */
            if ($el.attr('type') === 'checkbox') {
                data[name] = $el.is(':checked');
            } else {
                data[name] = $el.val();
            }
        });

        return data;
    }

    /**
     * 🔧 Collect all customisation options into a structured object
     *
     * Reads values from all colour pickers, design grids, logo settings,
     * frame settings, and output options to build the customisation payload
     * sent to the API.
     *
     * @returns {Object} The customisation options object
     */
    function collectCustomization() {
        var markerColorVal = $('#opt-marker-color-hex').val().trim();
        var markerColor;
        if (markerColorVal) {
            markerColor = markerColorVal;
        } else {
            markerColor = '';
        }

        var customization = {
            /* 🎨 Colour options */
            fg_color:     $('#opt-fg-color').val(),
            bg_color:     $('#opt-bg-color').val(),
            marker_color: markerColor,
            transparent:  $('#opt-transparent').is(':checked'),

            /* 🔲 Design options */
            pattern:       $('#opt-pattern').val(),
            marker_border: $('#opt-marker-border').val(),
            marker_center: $('#opt-marker-center').val(),

            /* 🖼️ Logo options */
            logo:         $('#opt-logo').val(),
            logo_size_pct: parseInt($('#opt-logo-size').val(), 10),

            /* 📐 Frame options */
            frame_style: $('#opt-frame-style').val(),
            frame_label: $('#opt-frame-label').val(),
            frame_color: $('#opt-frame-color').val(),

            /* ⚙️ Output options */
            format:     $('#opt-format').val(),
            size:       parseInt($('#opt-size').val(), 10),
            ecc:        $('input[name="ecc_level"]:checked').val(),
            quiet_zone: $('#opt-quiet-zone').is(':checked'),

            /* ♿ PDF print layout (E5 / #49): only meaningful when format=pdf;
               harmless (ignored server-side) otherwise, so it is always safe
               to include. */
            pdf_layout: $('#opt-pdf-layout').val()
        };

        /* 🔢 QR version (B-055): only send a pinned version when the user picks
           a numeric value; 'auto' (the default) is omitted so the API/library
           auto-selects the smallest version that fits the payload. */
        var versionVal = $('#opt-version').val();
        if (versionVal && versionVal !== 'auto') {
            customization.version = parseInt(versionVal, 10);
        }

        /* ♿ Accessible QR preset (E5 / #48): 'accessible' when the toggle is
           checked, 'none' otherwise. The API treats 'none' as a complete
           no-op, so it is always safe to send. */
        if ($('#opt-accessible-preset').is(':checked')) {
            customization.preset = 'accessible';
        } else {
            customization.preset = 'none';
        }

        /* 📏 Intended scan distance (cm), used server-side to compute the
           recommended print size via the 10:1 rule. Only sent when the user
           has entered a positive value - omitted otherwise (matches the
           "when set" contract). */
        var scanDistanceVal = parseInt($('#opt-scan-distance').val(), 10);
        if (scanDistanceVal && scanDistanceVal > 0) {
            customization.scan_distance_cm = scanDistanceVal;
        }

        /* 📌 Include uploaded logo base64 data if present */
        if (uploadedLogoBase64 && customization.logo === 'upload') {
            customization.logo_data = uploadedLogoBase64;
            customization.logo_mime = uploadedLogoMimeType;
        }

        return customization;
    }

    /**
     * 🔧 Render dynamic form fields from a JSON field definitions array
     *
     * Clears the #qr-form-fields container and builds Bootstrap 5 form
     * elements for each field definition. Supports text, url, email, tel,
     * textarea, number, select, password, checkbox, and datetime-local types.
     *
     * @param {Array<Object>} fields - Array of field definition objects
     *
     * @see https://getbootstrap.com/docs/5.3/forms/overview/
     */
    function renderFormFields(fields) {
        var $container = $('#qr-form-fields');
        $container.empty();

        /* 📌 Guard: if no fields provided, show a helpful message */
        if (!fields || !fields.length) {
            $container.html(
                '<p class="text-body-secondary mb-0">'
                + '<i class="fa-solid fa-circle-info me-1"></i>'
                + 'No additional input required for this QR type.'
                + '</p>'
            );
            return;
        }

        /* 📌 Iterate over each field definition and build the HTML */
        for (var i = 0; i < fields.length; i++) {
            var field = fields[i];
            var fieldId = 'field-' + CueRCode.escapeHtml(field.name);
            var fieldName = CueRCode.escapeHtml(field.name);

            var fieldLabelRaw;
            if (field.label) {
                fieldLabelRaw = field.label;
            } else {
                fieldLabelRaw = field.name;
            }
            var fieldLabel = CueRCode.escapeHtml(fieldLabelRaw);

            var fieldType;
            if (field.type) {
                fieldType = field.type;
            } else {
                fieldType = 'text';
            }

            var isRequired = field.required === true;

            var placeholder;
            if (field.placeholder) {
                placeholder = field.placeholder;
            } else {
                placeholder = '';
            }

            var maxlength;
            if (field.maxlength) {
                maxlength = field.maxlength;
            } else {
                maxlength = '';
            }

            var hint;
            if (field.hint) {
                hint = field.hint;
            } else {
                hint = '';
            }

            var defaultValue;
            if (field.default) {
                defaultValue = field.default;
            } else {
                defaultValue = '';
            }

            var html = '';

            /* 📌 Build different HTML based on the field type */
            if (fieldType === 'checkbox') {
                /* ☑️ Checkbox: rendered as a Bootstrap switch */
                html += '<div class="mb-3">';
                html += '<div class="form-check form-switch">';
                html += '<input class="form-check-input qr-field" type="checkbox" role="switch"';
                html += ' id="' + fieldId + '" name="' + fieldName + '"';
                if (defaultValue === true || defaultValue === 'true' || defaultValue === '1') {
                    html += ' checked';
                }
                html += '>';
                html += '<label class="form-check-label" for="' + fieldId + '">' + fieldLabel + '</label>';
                html += '</div>';
                if (hint) {
                    html += '<div class="form-text">' + CueRCode.escapeHtml(hint) + '</div>';
                }
                html += '</div>';

            } else if (fieldType === 'textarea') {
                /* 📝 Textarea */
                var rows;
                if (field.rows) {
                    rows = field.rows;
                } else {
                    rows = 4;
                }
                html += '<div class="mb-3">';
                html += '<label for="' + fieldId + '" class="form-label">' + fieldLabel + '</label>';
                html += '<textarea class="form-control qr-field" id="' + fieldId + '"';
                html += ' name="' + fieldName + '" rows="' + rows + '"';
                if (placeholder) {
                    html += ' placeholder="' + CueRCode.escapeHtml(placeholder) + '"';
                }
                if (maxlength) {
                    html += ' maxlength="' + parseInt(maxlength, 10) + '"';
                }
                if (isRequired) {
                    html += ' required';
                }
                html += '>' + CueRCode.escapeHtml(String(defaultValue)) + '</textarea>';
                html += '<div class="invalid-feedback">Please fill in this field.</div>';
                if (hint) {
                    html += '<div class="form-text">' + CueRCode.escapeHtml(hint) + '</div>';
                }
                html += '</div>';

            } else if (fieldType === 'select') {
                /* 📋 Select dropdown */
                var options;
                if (field.options) {
                    options = field.options;
                } else {
                    options = [];
                }
                html += '<div class="mb-3">';
                html += '<label for="' + fieldId + '" class="form-label">' + fieldLabel + '</label>';
                html += '<select class="form-select qr-field" id="' + fieldId + '"';
                html += ' name="' + fieldName + '"';
                if (isRequired) {
                    html += ' required';
                }
                html += '>';
                for (var j = 0; j < options.length; j++) {
                    var optVal = options[j];
                    var optLabel = optVal;

                    /* 📌 Support options as objects with value/label or plain strings */
                    if (typeof optVal === 'object' && optVal !== null) {
                        var optLabelRaw;
                        if (optVal.label) {
                            optLabelRaw = optVal.label;
                        } else {
                            optLabelRaw = optVal.value;
                        }
                        optLabel = CueRCode.escapeHtml(optLabelRaw);
                        optVal = optVal.value;
                    }
                    var isSelected;
                    if (String(optVal) === String(defaultValue)) {
                        isSelected = ' selected';
                    } else {
                        isSelected = '';
                    }
                    html += '<option value="' + CueRCode.escapeHtml(String(optVal)) + '"' + isSelected + '>';
                    html += CueRCode.escapeHtml(String(optLabel));
                    html += '</option>';
                }
                html += '</select>';
                html += '<div class="invalid-feedback">Please select an option.</div>';
                if (hint) {
                    html += '<div class="form-text">' + CueRCode.escapeHtml(hint) + '</div>';
                }
                html += '</div>';

            } else {
                /* 📝 Standard input: text, url, email, tel, password, number, datetime-local */
                html += '<div class="mb-3">';
                html += '<label for="' + fieldId + '" class="form-label">' + fieldLabel + '</label>';
                html += '<input type="' + CueRCode.escapeHtml(fieldType) + '"';
                html += ' class="form-control qr-field" id="' + fieldId + '"';
                html += ' name="' + fieldName + '"';
                if (placeholder) {
                    html += ' placeholder="' + CueRCode.escapeHtml(placeholder) + '"';
                }
                if (maxlength) {
                    html += ' maxlength="' + parseInt(maxlength, 10) + '"';
                }
                if (isRequired) {
                    html += ' required';
                }
                if (defaultValue !== '') {
                    html += ' value="' + CueRCode.escapeHtml(String(defaultValue)) + '"';
                }

                /* 📌 Add autocomplete attribute for recognised input types */
                if (fieldType === 'email') {
                    html += ' autocomplete="email"';
                } else if (fieldType === 'tel') {
                    html += ' autocomplete="tel"';
                } else if (fieldType === 'url') {
                    html += ' autocomplete="url"';
                }

                /* 📌 Add number-specific attributes if present */
                if (fieldType === 'number') {
                    if (typeof field.min !== 'undefined' && field.min !== '') {
                        html += ' min="' + CueRCode.escapeHtml(String(field.min)) + '"';
                    }
                    if (typeof field.max !== 'undefined' && field.max !== '') {
                        html += ' max="' + CueRCode.escapeHtml(String(field.max)) + '"';
                    }
                    if (typeof field.step !== 'undefined' && field.step !== '') {
                        html += ' step="' + CueRCode.escapeHtml(String(field.step)) + '"';
                    }
                }

                html += '>';

                /* 📌 Add appropriate validation feedback message */
                var feedbackMsg = 'Please fill in this field.';
                if (field.validation === 'url' || fieldType === 'url') {
                    feedbackMsg = 'Please enter a valid URL (e.g. https://example.com).';
                } else if (field.validation === 'email' || fieldType === 'email') {
                    feedbackMsg = 'Please enter a valid email address.';
                } else if (field.validation === 'phone' || fieldType === 'tel') {
                    feedbackMsg = 'Please enter a valid phone number.';
                }
                html += '<div class="invalid-feedback">' + CueRCode.escapeHtml(feedbackMsg) + '</div>';

                if (hint) {
                    html += '<div class="form-text">' + CueRCode.escapeHtml(hint) + '</div>';
                }
                html += '</div>';
            }

            /* 📌 Append the constructed HTML to the fields container */
            $container.append(html);
        }
    }

    /**
     * 🔧 Trigger a file download from data
     *
     * Creates a temporary anchor element with a download attribute to prompt
     * the browser to save the file. Supports both base64 data URIs and
     * raw blob data for SVG downloads.
     *
     * @param {string} data     - The file data (base64 data URI or raw content)
     * @param {string} filename - The suggested download filename
     * @param {string} mimeType - The MIME type of the file
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/API/HTMLAnchorElement/download
     * @see https://developer.mozilla.org/en-US/docs/Web/API/Blob
     */
    function downloadFile(data, filename, mimeType) {
        var link = document.createElement('a');
        link.style.display = 'none';

        /* 📌 Handle SVG as a blob download */
        if (mimeType === 'image/svg+xml' && data.indexOf('data:') !== 0) {
            var blob = new Blob([data], { type: mimeType });
            var blobUrl = URL.createObjectURL(blob);
            link.href = blobUrl;
            link.download = filename;
            document.body.appendChild(link);
            link.click();

            /* 📌 Clean up the blob URL after a short delay */
            setTimeout(function () {
                URL.revokeObjectURL(blobUrl);
                document.body.removeChild(link);
            }, 100);
            return;
        }

        /* 📌 Handle base64 data URI download */
        if (data.indexOf('data:') === 0) {
            link.href = data;
        } else {
            /* 📌 Construct data URI from raw base64 */
            link.href = 'data:' + mimeType + ';base64,' + data;
        }

        link.download = filename;
        document.body.appendChild(link);
        link.click();

        /* 📌 Clean up the temporary anchor element */
        setTimeout(function () {
            document.body.removeChild(link);
        }, 100);
    }

    /**
     * 🔧 Get the file extension string for a given format value
     *
     * Maps the output format select value to the appropriate file extension.
     *
     * @param {string} format - The format value (png, svg, jpg, webp, gif, pdf)
     * @returns {string} The file extension including the dot (e.g. '.png')
     */
    function getFileExtension(format) {
        var extMap = {
            'png':  '.png',
            'svg':  '.svg',
            'jpg':  '.jpg',
            'jpeg': '.jpg',
            'webp': '.webp',
            'gif':  '.gif',
            'pdf':  '.pdf'
        };
        if (extMap[format]) {
            return extMap[format];
        } else {
            return '.png';
        }
    }

    /**
     * 🔧 Get the MIME type string for a given format value
     *
     * @param {string} format - The format value (png, svg, jpg, webp, gif, pdf)
     * @returns {string} The MIME type string
     */
    function getMimeType(format) {
        var mimeMap = {
            'png':  'image/png',
            'svg':  'image/svg+xml',
            'jpg':  'image/jpeg',
            'jpeg': 'image/jpeg',
            'webp': 'image/webp',
            'gif':  'image/gif',
            'pdf':  'application/pdf'
        };
        if (mimeMap[format]) {
            return mimeMap[format];
        } else {
            return 'image/png';
        }
    }

    /**
     * 🔧 Validate the content form fields before making a preview/generate call
     *
     * Checks that at least one content field has a non-empty value. Uses
     * native HTML5 constraint validation for fields that have validation
     * attributes (required, type=url, type=email, etc.).
     *
     * @returns {boolean} True if the form content is valid enough for a preview
     */
    function validateFormContent() {
        var hasContent = false;
        var $fields = $('#qr-form-fields').find('input, select, textarea');

        $fields.each(function () {
            var $el = $(this);
            var val = $el.val();

            /* 📌 Check if any field has a non-empty value */
            if ($el.attr('type') === 'checkbox') {
                hasContent = true; /* checkboxes always contribute */
            } else if (val && val.trim().length > 0) {
                hasContent = true;
            }
        });

        return hasContent;
    }

    // ==========================================================================
    // 📊 Barcodes (H1, #219)
    // ==========================================================================
    // The barcode tiles are NOT QR codes: they are previewed and downloaded
    // through POST /api/v1/barcode/preview and /api/v1/barcode, which take a
    // "symbology", one "data" value and a few drawing options. Nothing from the
    // QR customisation applies to them.
    // ==========================================================================

    /**
     * 📊 The barcode symbology of a type name ('barcode_ean13' gives 'ean13'),
     * or '' for a QR code type.
     *
     * @param {string} typeName
     * @returns {string}
     */
    function barcodeSymbology(typeName) {
        var name = String(typeName || '');
        if (name.indexOf('barcode_') === 0) {
            return name.substring('barcode_'.length);
        }
        return '';
    }

    /**
     * 📊 Is this symbology a square or stacked (2D) code?
     *
     * @param {string} symbology
     * @returns {boolean}
     */
    function isTwoDimensionalBarcode(symbology) {
        return ['datamatrix', 'pdf417', 'aztec'].indexOf(symbology) !== -1;
    }

    /**
     * 📊 Read one number box: the whole number in it, or null when it is empty
     * or not a number (the server then uses its own default). The server also
     * brings a number outside the allowed range back inside it.
     *
     * @param {string} selector
     * @returns {number|null}
     */
    function barcodeNumber(selector) {
        var value = parseInt($(selector).val(), 10);
        if (isNaN(value)) {
            return null;
        }
        return value;
    }

    /**
     * 📊 The request body for the barcode endpoints, holding only the options
     * that apply to the chosen symbology.
     *
     * @param {string} symbology
     * @param {string} format 'svg' or 'png'
     * @returns {Object}
     */
    function collectBarcodeRequest(symbology, format) {
        var options = { format: format };
        var scale = barcodeNumber('#barcode-scale');
        if (scale !== null) {
            options.scale = scale;
        }

        /* 📌 Height: bar height for 1D codes, row height for PDF417 only. */
        if (!isTwoDimensionalBarcode(symbology) || symbology === 'pdf417') {
            var height = barcodeNumber('#barcode-height');
            if (height !== null) {
                options.height = height;
            }
        }

        if (!isTwoDimensionalBarcode(symbology)) {
            options.show_text = $('#barcode-show-text').is(':checked');
        }

        if (symbology === 'pdf417' || symbology === 'aztec') {
            var ecc = barcodeNumber('#barcode-ecc');
            if (ecc !== null) {
                options.ecc = ecc;
            }
        }

        var data = collectFormData().data;
        return {
            symbology: symbology,
            data: typeof data === 'string' ? data : '',
            options: options
        };
    }

    /**
     * 📊 A picture address for a barcode answer: PNG answers already are one;
     * SVG answers are the SVG text itself, so it is wrapped as one (the site's
     * security policy allows data: pictures).
     *
     * @param {string} image
     * @returns {string}
     */
    function barcodeImageSource(image) {
        var text = String(image || '');
        if (text.indexOf('data:') === 0) {
            return text;
        }
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(text);
    }

    /**
     * 📊 What to send, and where, for the current choice: a barcode or a QR code.
     *
     * @param {string} purpose 'preview' or 'generate'
     * @returns {{url: string, body: Object}}
     */
    function currentRequest(purpose) {
        var symbology = barcodeSymbology(selectedType);
        if (symbology !== '') {
            var path = purpose === 'preview' ? '/barcode/preview' : '/barcode';
            return {
                url: CueRCodeConfig.apiBase + path,
                body: collectBarcodeRequest(symbology, $('#barcode-format').val())
            };
        }
        return {
            url: CueRCodeConfig.apiBase + '/' + purpose,
            body: {
                type:          selectedType,
                input:         collectFormData(),
                customization: collectCustomization()
            }
        };
    }

    /**
     * 📊 Show the controls that apply to the chosen type and hide the rest:
     * barcode options in place of the QR customisation and the dynamic-link
     * card, and the wording on the preview card.
     *
     * @param {string} typeName
     */
    function applyTypeMode(typeName) {
        var symbology = barcodeSymbology(typeName);
        var isBarcode = symbology !== '';

        $('#barcode-options-card').toggleClass('d-none', !isBarcode);
        $('#qr-customize-card').toggleClass('d-none', isBarcode);
        $('#qr-dynamic-card').toggleClass('d-none', isBarcode);
        $('#download-size-wrap').toggleClass('d-none', isBarcode);
        $('#btn-download-label').text(isBarcode ? 'Download barcode' : 'Download QR Code');
        $('#preview-placeholder-noun').text(isBarcode ? 'barcode' : 'QR code');

        if (!isBarcode) {
            handleFormatLabel();
            return;
        }

        var twoD = isTwoDimensionalBarcode(symbology);
        $('#barcode-scale-label').text(twoD ? 'Square size (1 to 10)' : 'Bar width (1 to 10)');
        $('#barcode-show-text-group').toggleClass('d-none', twoD);

        /* 📌 Height: its meaning and range differ between 1D codes and PDF417. */
        $('#barcode-height-group').toggleClass('d-none', twoD && symbology !== 'pdf417');
        if (symbology === 'pdf417') {
            $('#barcode-height-label').text('Row height (1 to 10)');
            $('#barcode-height').attr({ min: 1, max: 10, placeholder: 'Same as square size' }).val('');
        } else {
            $('#barcode-height-label').text('Bar height in pixels (10 to 300)');
            $('#barcode-height').attr({ min: 10, max: 300 }).removeAttr('placeholder').val(50);
        }

        $('#barcode-ecc-group').toggleClass('d-none', symbology !== 'pdf417' && symbology !== 'aztec');
        $('#barcode-ecc').val('');
        if (symbology === 'pdf417') {
            $('#barcode-ecc-label').text('Error correction level (0 to 8)');
            $('#barcode-ecc').attr({ min: 0, max: 8 });
        } else if (symbology === 'aztec') {
            $('#barcode-ecc-label').text('Error correction percentage (1 to 100)');
            $('#barcode-ecc').attr({ min: 1, max: 100 });
        }

        handleFormatLabel();
    }

    /**
     * 📊 The "Format:" line under the download button, for the chosen type.
     */
    function handleFormatLabel() {
        var label;
        if (barcodeSymbology(selectedType) !== '') {
            label = String($('#barcode-format').val() || 'svg').toUpperCase();
        } else {
            label = String($('#opt-format option:selected').text()).split(' -')[0].trim() || 'PNG';
        }
        $('#download-format-label').text(label);
    }

    // ==========================================================================
    // 👁️ Live AJAX Preview
    // ==========================================================================

    /**
     * 🗣️ Pick the most useful error text out of an API error body.
     *
     * The API sends its explanation in `message` (errorResponse() in
     * fn_response.php). Some older code paths used `error`, so that is read
     * second. If neither holds readable text the caller's plain fallback is
     * used. Always returns a string.
     *
     * @param {Object|undefined} body     Parsed JSON body (xhr.responseJSON), if any
     * @param {string}           fallback Plain-English text to use when the body has none
     * @returns {string} The text to show the visitor
     */
    function getApiErrorText(body, fallback) {
        if (body && typeof body.message === 'string' && body.message !== '') {
            return body.message;
        }
        if (body && typeof body.error === 'string' && body.error !== '') {
            return body.error;
        }
        return fallback;
    }

    /**
     * 🌐 Plain-English text for a request that never got an answer
     * (offline, dropped connection). Used when xhr.status is 0.
     *
     * @type {string}
     */
    var UNREACHABLE_TEXT = 'We couldn\'t reach CueRCode just now. Check your connection and try again.';

    /**
     * 👁️ Execute the live preview AJAX call
     *
     * Sends the current form data and customisation options to the preview
     * API endpoint. Manages the loading/success/error states of the preview
     * panel. Aborts any in-flight preview request before starting a new one.
     *
     * @see CueRCode.ajax()
     * @see https://api.jquery.com/jQuery.ajax/
     */
    function executePreview() {
        /* 📌 Require at least some content before requesting a preview */
        if (!validateFormContent()) {
            showPreviewPlaceholder();
            return;
        }

        /* 📌 Abort any in-flight preview request to avoid race conditions */
        if (currentPreviewXHR && typeof currentPreviewXHR.abort === 'function') {
            currentPreviewXHR.abort();
            currentPreviewXHR = null;
        }

        /* 📌 The request for a QR code or a barcode (H1, #219) */
        var request = currentRequest('preview');
        var isBarcode = barcodeSymbology(selectedType) !== '';
        var requestKey = request.url + ' ' + JSON.stringify(request.body);

        /* ⏳ M4: still inside a wait the server asked for: say so, ask later */
        if (Date.now() < previewWaitUntil) {
            showPreviewWait();
            return;
        }

        /* 🔁 M4: the picture on screen is already for exactly these choices */
        if (requestKey === shownPreviewKey) {
            return;
        }

        /* 📌 Show loading state */
        showPreviewLoading();

        /* 📌 Make the preview AJAX call */
        currentPreviewXHR = CueRCode.ajax({
            url: request.url,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(request.body),
            beforeSend: function () {
                /* 📌 Update status badge to show generating state */
                $('#preview-status').removeClass('d-none bg-success bg-danger bg-secondary')
                    .addClass('bg-secondary')
                    .text('Generating...');
            },
            success: function (response) {
                currentPreviewXHR = null;

                if (response.success && response.data) {
                    /* 📌 Show the generated preview image.
                       🐛 Fixed alongside the E3 stage 2b "Save" wiring: the
                       API's `data` is an OBJECT ({image, metadata, ...}), not
                       a bare base64 string - passing the whole object here
                       previously rendered a broken "[object Object]" <img
                       src>. See handleGenerate()'s identical `data.image`
                       shape in fn_api_generate.php. */
                    if (isBarcode) {
                        /* 📊 H1 (#219): SVG text becomes a picture address */
                        response.data.image = barcodeImageSource(response.data.image);
                    }
                    showPreviewImage(response.data.image, response.data.notes);
                    $('#qr-preview-image')
                        .attr('alt', isBarcode ? 'Generated barcode preview' : 'Generated QR code preview')
                        .toggleClass('cuercode-barcode-preview', isBarcode);
                    previewReady = true;
                    shownPreviewKey = requestKey;

                    /* 📌 Enable the download + save-to-account buttons */
                    $('#btn-download').prop('disabled', false);
                    $('#btn-save-account').prop('disabled', false).attr('aria-disabled', 'false');

                    /* 📌 Update status badge to success */
                    $('#preview-status').removeClass('bg-secondary bg-danger')
                        .addClass('bg-success')
                        .text('Ready');

                    /* 📌 Hide status badge after a short delay */
                    setTimeout(function () {
                        $('#preview-status').addClass('d-none');
                    }, 2000);
                } else {
                    /* 📌 API returned an error in the response (text is in `message`) */
                    var errorMsg = getApiErrorText(response, 'We couldn\'t create a preview. Please try again.');
                    showPreviewError(errorMsg);
                    previewReady = false;
                    $('#btn-download').prop('disabled', true);
                    $('#btn-save-account').prop('disabled', true).attr('aria-disabled', 'true');
                }
            },
            error: function (xhr, status) {
                currentPreviewXHR = null;

                /* 📌 Ignore aborted requests (they are intentional) */
                if (status === 'abort') {
                    return;
                }

                /* ⏳ M4: too many requests: wait as long as asked, then try again */
                if (xhr.status === 429) {
                    startPreviewWait(CueRCode.retryAfterSeconds(xhr));
                    return;
                }

                /* 📌 Show error state in preview panel */
                var errorMsg = 'We couldn\'t create a preview. Please try again.';
                if (xhr.status === 0) {
                    errorMsg = UNREACHABLE_TEXT;
                }
                /* 🐛 The API's explanation is in `message`, not `error` */
                errorMsg = getApiErrorText(xhr.responseJSON, errorMsg);
                showPreviewError(errorMsg);
                previewReady = false;
                $('#btn-download').prop('disabled', true);
                $('#btn-save-account').prop('disabled', true).attr('aria-disabled', 'true');

                /* 📌 Update status badge to error */
                $('#preview-status').removeClass('d-none bg-secondary bg-success')
                    .addClass('bg-danger')
                    .text('Not generated');
            }
        });
    }

    /**
     * ⏳ M4 (#219): say in the preview panel that the site is asking us to wait,
     * and when the preview will update.
     */
    function showPreviewWait() {
        var seconds = Math.max(1, Math.ceil((previewWaitUntil - Date.now()) / 1000));
        var when = new Date(previewWaitUntil).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
        showPreviewError(
            'Too many previews just now. You can carry on choosing: the preview will update by itself in '
            + CueRCode.waitWords(seconds) + ' (at about ' + when + ').'
        );
        $('#btn-download').prop('disabled', true);
        $('#btn-save-account').prop('disabled', true).attr('aria-disabled', 'true');
        $('#preview-status').removeClass('bg-danger').addClass('bg-secondary').text('Waiting');
    }

    /**
     * ⏳ M4: begin a wait of the given length and set one timer to try again.
     *
     * @param {number} seconds
     */
    function startPreviewWait(seconds) {
        previewReady = false;
        previewWaitUntil = Date.now() + (seconds * 1000);
        if (previewWaitTimer !== null) {
            window.clearTimeout(previewWaitTimer);
        }
        previewWaitTimer = window.setTimeout(function () {
            previewWaitTimer = null;
            previewWaitUntil = 0;
            executePreview();
        }, (seconds * 1000) + 500);
        showPreviewWait();
    }

    /**
     * 👁️ Debounced preview trigger (waits for a pause, PREVIEW_PAUSE_MS)
     *
     * Wraps executePreview with CueRCode.debounce() so that rapid changes
     * (e.g. typing in a text field, or clicking through design choices) only
     * fire one preview request after the visitor pauses.
     *
     * @type {Function}
     * @see CueRCode.debounce()
     */
    var triggerPreview = CueRCode.debounce(function () {
        executePreview();
    }, PREVIEW_PAUSE_MS);

    // ==========================================================================
    // 👁️ Preview Panel State Management
    // ==========================================================================

    /**
     * 👁️ Show the placeholder state (no QR generated yet)
     *
     * Hides the loading spinner, image, and error, then shows the
     * placeholder icon and message.
     */
    function showPreviewPlaceholder() {
        shownPreviewKey = '';
        $('#qr-preview-placeholder').removeClass('d-none');
        $('#qr-preview-note').addClass('d-none').text('');
        $('#qr-preview-loading').addClass('d-none');
        $('#qr-preview-image').addClass('d-none');
        $('#qr-preview-error').addClass('d-none');
        $('#preview-status').addClass('d-none');
        $('#btn-download').prop('disabled', true);
        $('#btn-save-account').prop('disabled', true).attr('aria-disabled', 'true');
        previewReady = false;
    }

    /**
     * 👁️ Show the loading spinner state
     *
     * Hides the placeholder, image, and error, then shows the
     * loading spinner animation.
     */
    function showPreviewLoading() {
        shownPreviewKey = '';
        $('#qr-preview-placeholder').addClass('d-none');
        $('#qr-preview-note').addClass('d-none').text('');
        $('#qr-preview-loading').removeClass('d-none');
        $('#qr-preview-image').addClass('d-none');
        $('#qr-preview-error').addClass('d-none');
        $('#preview-status').removeClass('d-none');
    }

    /**
     * 👁️ Show the generated QR code preview image
     *
     * Hides the placeholder, loading spinner, and error, then displays
     * the generated QR code image using the provided data URI or URL.
     *
     * @param {string} imageSrc - The image source (data URI or URL)
     * @param {Array<string>} [notes] - Plain-words notes from the server (#212 L4)
     */
    function showPreviewImage(imageSrc, notes) {
        $('#qr-preview-placeholder').addClass('d-none');
        $('#qr-preview-loading').addClass('d-none');
        $('#qr-preview-error').addClass('d-none');
        $('#qr-preview-image')
            .attr('src', imageSrc)
            .attr('alt', 'Generated QR code preview')
            .removeClass('d-none');

        /* 🗣️ #212 L4: what the preview could not hold (for example an SVG
           logo this server cannot draw into a picture), said under it. */
        if (Array.isArray(notes) && notes.length > 0) {
            $('#qr-preview-note').text(notes.join(' ')).removeClass('d-none');
        } else {
            $('#qr-preview-note').addClass('d-none').text('');
        }
    }

    /**
     * 👁️ Show an error message in the preview panel
     *
     * Hides the placeholder, loading spinner, and image, then displays
     * the error icon and message text.
     *
     * @param {string} message - The error message to display
     */
    function showPreviewError(message) {
        shownPreviewKey = '';
        $('#qr-preview-placeholder').addClass('d-none');
        $('#qr-preview-note').addClass('d-none').text('');
        $('#qr-preview-loading').addClass('d-none');
        $('#qr-preview-image').addClass('d-none');
        $('#qr-preview-error').removeClass('d-none').attr('role', 'alert');
        $('#qr-preview-error-text').text(message);

        /* 📌 Update status badge to error state */
        $('#preview-status').removeClass('d-none bg-secondary bg-success')
            .addClass('bg-danger')
            .text('Not generated');
    }

    // ==========================================================================
    // 📱 QR Type Switching
    // ==========================================================================

    /**
     * 📱 Handle QR code type button click
     *
     * Updates the active state on the type selector grid, parses the
     * field definitions from the button's data-fields attribute, renders
     * the dynamic form fields, and triggers a preview update.
     *
     * @param {jQuery.Event} e - The click event
     *
     * @see renderFormFields()
     * @see https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/JSON/parse
     */
    function handleTypeChange(e) {
        var $btn = $(e.currentTarget);

        /* 📌 Update active state and aria-pressed on all type buttons */
        $('#qr-type-grid .qr-type-btn').removeClass('active').attr('aria-pressed', 'false');
        $btn.addClass('active').attr('aria-pressed', 'true');

        /* 📌 Update the hidden input and module state */
        selectedType = $btn.data('type');
        $('#qr-type-input').val(selectedType);

        /* 📌 Parse field definitions from the data-fields attribute */
        var fieldsJSON;
        if ($btn.attr('data-fields')) {
            fieldsJSON = $btn.attr('data-fields');
        } else {
            fieldsJSON = '[]';
        }
        var fields = [];
        try {
            fields = JSON.parse(fieldsJSON);
        } catch (parseError) {
            /* 📌 Log parse error but continue with empty fields */
            if (typeof console !== 'undefined' && console.error) {
                console.error('CueRCode: Failed to parse form fields JSON:', parseError);
            }
            fields = [];
        }

        /* 📌 Render the new form fields */
        renderFormFields(fields);

        /* 📊 H1 (#219): show the controls for this kind of code, and drop the
           old picture so it can never be downloaded as the new type. */
        applyTypeMode(selectedType);
        if (currentPreviewXHR && typeof currentPreviewXHR.abort === 'function') {
            currentPreviewXHR.abort();
            currentPreviewXHR = null;
        }
        showPreviewPlaceholder();

        /* 📌 Update the content card header label */
        var typeLabel;
        if ($btn.find('span').text()) {
            typeLabel = $btn.find('span').text();
        } else {
            typeLabel = selectedType;
        }
        $('#content-header-label').text(typeLabel + ' Content');

        /* 📌 Trigger preview update for the new type */
        triggerPreview();
    }

    // ==========================================================================
    // 🎨 Colour Synchronisation
    // ==========================================================================

    /**
     * 🎨 Synchronise a colour picker with its paired hex text input
     *
     * When the colour picker value changes, updates the hex text input.
     * When the hex text input changes, validates and updates the colour picker.
     * Also triggers a preview update on any colour change.
     *
     * @param {string} pickerId          - The colour picker element ID (with #)
     * @param {string} hexId             - The hex text input element ID (with #)
     * @param {Function} [onChange]      - Optional extra callback fired after a
     *                                     valid colour change (e.g. to refresh a
     *                                     live contrast read-out). Used by the
     *                                     fg/bg pairs only - @see updateContrastReadout()
     */
    function setupColourSync(pickerId, hexId, onChange) {
        /* 📌 Colour picker -> hex text input */
        $(pickerId).on('input change', function () {
            $(hexId).val($(this).val());
            triggerPreview();
            if (typeof onChange === 'function') {
                onChange();
            }
        });

        /* 📌 Hex text input -> colour picker */
        $(hexId).on('change', function () {
            var hex = $(this).val().trim();

            /* 📌 Add # prefix if missing */
            if (hex.length > 0 && hex.charAt(0) !== '#') {
                hex = '#' + hex;
                $(this).val(hex);
            }

            /* 📌 Only update the picker if the hex is valid */
            if (CueRCode.isValidHexColor(hex)) {
                $(pickerId).val(hex);
                triggerPreview();
                if (typeof onChange === 'function') {
                    onChange();
                }
            }
        });
    }

    // ==========================================================================
    // ♿ Accessibility Helpers (E5 / #48) - WCAG contrast + print-size calculator
    // ==========================================================================
    // Client-side mirrors of qrContrastRatio() and qrRecommendedPrintSizeMm()
    // (web/CueRCode.net/_functions/fn_qr_options.php) so the live UI read-outs
    // update instantly (no AJAX round-trip needed). The server remains the
    // AUTHORITATIVE calculation - these are for immediate user feedback only;
    // the final /generate and /preview responses carry the server-computed
    // values in `data.metadata` whenever preset=accessible is sent.
    // ==========================================================================

    /**
     * ♿ Convert a hex colour string to an [r, g, b] array (0-255 each)
     *
     * Mirrors hexToRgb() in fn_qr_options.php: supports 3/6/8-digit hex, with
     * or without a leading '#'. Malformed input falls back to black, matching
     * the PHP implementation's fallback.
     *
     * @param {string} hex
     * @returns {Array<number>} [r, g, b]
     */
    function hexToRgbClient(hex) {
        var h = (hex || '').replace('#', '').trim();

        if (h.length === 3) {
            h = h.charAt(0) + h.charAt(0) + h.charAt(1) + h.charAt(1) + h.charAt(2) + h.charAt(2);
        }
        if (h.length === 8) {
            h = h.substring(0, 6);
        }
        if (h.length !== 6 || !/^[0-9a-fA-F]{6}$/.test(h)) {
            return [0, 0, 0];
        }

        return [
            parseInt(h.substring(0, 2), 16),
            parseInt(h.substring(2, 4), 16),
            parseInt(h.substring(4, 6), 16)
        ];
    }

    /**
     * ♿ Compute the WCAG 2.1 contrast ratio between two hex colours
     *
     * Client-side mirror of qrContrastRatio() (fn_qr_options.php): sRGB
     * linearisation -> relative luminance -> (lighter + 0.05) / (darker + 0.05).
     *
     * @param {string} hexA
     * @param {string} hexB
     * @returns {number} Contrast ratio, 1.0-21.0
     *
     * @see https://www.w3.org/TR/WCAG21/#dfn-relative-luminance
     */
    function computeContrastRatio(hexA, hexB) {
        function lineariseChannel(channel) {
            var normalised = channel / 255;
            if (normalised <= 0.03928) {
                return normalised / 12.92;
            }
            return Math.pow((normalised + 0.055) / 1.055, 2.4);
        }

        function relativeLuminance(rgb) {
            return (0.2126 * lineariseChannel(rgb[0]))
                + (0.7152 * lineariseChannel(rgb[1]))
                + (0.0722 * lineariseChannel(rgb[2]));
        }

        var luminanceA = relativeLuminance(hexToRgbClient(hexA));
        var luminanceB = relativeLuminance(hexToRgbClient(hexB));
        var lighter = Math.max(luminanceA, luminanceB);
        var darker = Math.min(luminanceA, luminanceB);

        return (lighter + 0.05) / (darker + 0.05);
    }

    /**
     * ♿ Compute the recommended minimum print size (mm) from a scan distance (cm)
     *
     * Client-side mirror of qrRecommendedPrintSizeMm() (fn_qr_options.php):
     * the 10:1 scan-distance rule with a 20mm practical floor.
     *
     * @param {number} scanDistanceCm
     * @returns {number} Recommended print size in millimetres (>= 20)
     */
    function computeRecommendedPrintSizeMm(scanDistanceCm) {
        var distanceCm = Math.max(0, scanDistanceCm || 0);
        var distanceMm = distanceCm * 10;
        var recommendedMm = Math.ceil(distanceMm / 10);

        return Math.max(20, recommendedMm);
    }

    /**
     * ♿ Refresh the live WCAG contrast read-out from the current fg/bg colours
     *
     * Updates the role="status" ratio text, and shows/hides the role="alert"
     * warning banner: red/blocking language below 3:1 (matches the Accessible
     * QR preset's hard rejection), amber/advisory language from 3:1 up to
     * 4.5:1 (matches the preset's non-blocking warning band).
     */
    function updateContrastReadout() {
        var fg = $('#opt-fg-color').val();
        var bg = $('#opt-bg-color').val();
        var ratio = computeContrastRatio(fg, bg);
        var ratioDisplay = ratio.toFixed(2);

        $('#contrast-ratio-value').text('Contrast ratio: ' + ratioDisplay + ':1');

        var $warning = $('#contrast-warning');

        if (ratio < 3) {
            $warning.removeClass('d-none alert-warning').addClass('alert-danger').text(
                'This colour pair fails WCAG contrast (' + ratioDisplay + ':1). The Accessible QR '
                + 'preset will reject it - use at least 3:1 contrast (4.5:1 recommended).'
            );
        } else if (ratio < 4.5) {
            $warning.removeClass('d-none alert-danger').addClass('alert-warning').text(
                'Contrast is ' + ratioDisplay + ':1 - below the recommended WCAG AA level of 4.5:1. '
                + 'Consider a higher-contrast colour pair for maximum readability.'
            );
        } else {
            $warning.addClass('d-none');
        }
    }

    /**
     * ♿ Refresh the live physical print-size recommendation from the scan-distance input
     *
     * Reads #opt-scan-distance and writes a human-readable recommendation
     * into the role="status" #print-size-readout element.
     */
    function updatePrintSizeReadout() {
        var scanDistanceVal = parseInt($('#opt-scan-distance').val(), 10);
        var $readout = $('#print-size-readout');

        if (!scanDistanceVal || scanDistanceVal <= 0 || isNaN(scanDistanceVal)) {
            $readout.text('Enter a scan distance to see the recommended minimum print size.');
            return;
        }

        var sizeMm = computeRecommendedPrintSizeMm(scanDistanceVal);
        var sizeCm = (sizeMm / 10).toFixed(1);

        $readout.text(
            'Recommended minimum print size: ' + sizeMm + 'mm (' + sizeCm + 'cm) square, '
            + 'per the 10:1 scan-distance rule.'
        );
    }

    // ==========================================================================
    // 🔲 Design Grid Interactions
    // ==========================================================================

    /**
     * 🔲 Set up a selection grid (pattern, marker, logo, or frame)
     *
     * Binds click handlers to all buttons within the grid container.
     * When a button is clicked, removes .active from siblings, adds
     * .active to the clicked button, updates the hidden input, and
     * triggers a preview update.
     *
     * @param {string} gridSelector   - CSS selector for the grid container
     * @param {string} btnSelector    - CSS selector for buttons within the grid
     * @param {string} dataAttr       - The data attribute name (e.g. 'pattern', 'marker-border')
     * @param {string} hiddenInputId  - The hidden input element ID (with #)
     * @param {Function} [callback]   - Optional callback after selection changes
     */
    function setupSelectionGrid(gridSelector, btnSelector, dataAttr, hiddenInputId, callback) {
        $(gridSelector).on('click', btnSelector, function () {
            var $btn = $(this);

            /* 📌 Update active state and aria-pressed */
            $(gridSelector).find(btnSelector).removeClass('active').attr('aria-pressed', 'false');
            $btn.addClass('active').attr('aria-pressed', 'true');

            /* 📌 Update the corresponding hidden input */
            var value = $btn.data(dataAttr);
            var inputVal;
            if (value !== undefined) {
                inputVal = value;
            } else {
                inputVal = '';
            }
            $(hiddenInputId).val(inputVal);

            /* 📌 Execute optional callback */
            if (typeof callback === 'function') {
                callback(value, $btn);
            }

            /* 📌 Trigger preview update */
            triggerPreview();
        });
    }

    // ==========================================================================
    // 📐 Frame Controls Visibility
    // ==========================================================================

    /**
     * 📐 Update frame label and colour group visibility based on selected style
     *
     * - "none": hide both label and colour groups
     * - "simple" or "rounded": show colour group only, hide label group
     * - Frames with labels (bottom-label, top-label, banner-bottom, pill):
     *   show both label and colour groups
     *
     * @param {string} frameStyle - The selected frame style value
     */
    function updateFrameControls(frameStyle) {
        var $labelGroup = $('#frame-label-group');
        var $colorGroup = $('#frame-color-group');

        if (frameStyle === 'none') {
            /* 📌 No frame: hide all frame-specific controls */
            $labelGroup.slideUp(200);
            $colorGroup.slideUp(200);
        } else if (framesWithColorOnly.indexOf(frameStyle) !== -1) {
            /* 📌 Simple/Rounded: show colour only */
            $labelGroup.slideUp(200);
            $colorGroup.slideDown(200);
        } else if (framesWithLabel.indexOf(frameStyle) !== -1) {
            /* 📌 Label frames: show both label and colour */
            $labelGroup.slideDown(200);
            $colorGroup.slideDown(200);
        } else {
            /* 📌 Fallback: show colour only for unknown frame types */
            $labelGroup.slideUp(200);
            $colorGroup.slideDown(200);
        }
    }

    // ==========================================================================
    // 🖼️ Logo Upload Handling
    // ==========================================================================

    /**
     * 🖼️ Handle custom logo file upload
     *
     * Validates the selected file type, then hands it to
     * CueRCodeLogoShrink.prepare() (decision 0068), which checks the byte
     * limit and makes a picture over the pixel limit smaller in the
     * browser, then shows a preview and stores the base64 data for
     * inclusion in API requests.
     *
     * @param {jQuery.Event} e - The change event from the file input
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/API/FileReader
     * @see https://developer.mozilla.org/en-US/docs/Web/API/FileReader/readAsDataURL
     */
    function handleLogoUpload(e) {
        var fileInput = e.target;
        var file;
        if (fileInput.files) {
            file = fileInput.files[0];
        } else {
            file = null;
        }

        /* 🎫 #208 L1, round twenty L3: EVERY change of the file box is a new
           choice - also a cancelled dialog (no file) or a file of the wrong
           kind - so an earlier picture still being made smaller is dropped
           when it finishes, instead of appearing after the visitor moved on. */
        logoChoiceNumber += 1;
        var thisChoice = logoChoiceNumber;

        /* 📌 No file selected - do nothing */
        if (!file) {
            return;
        }

        /* 📌 Validate file type */
        if (allowedLogoTypes.indexOf(file.type) === -1) {
            CueRCode.notify(
                'Invalid file type. Please upload a PNG, JPG, GIF, SVG, or WEBP image.',
                'danger'
            );
            /* 📌 Reset the file input */
            $(fileInput).val('');
            return;
        }

        /* 📌 Decision 0068 (#205): the byte and pixel limits. A picture
           wider or taller than max_logo_side is made smaller here, in the
           browser, keeping its shape and see-through parts; SVG is never
           changed (cuercode-logo-shrink.js). */
        var maxSize;
        if (CueRCodeConfig.defaults.max_logo_size) {
            maxSize = CueRCodeConfig.defaults.max_logo_size;
        } else {
            maxSize = 5242880;
        }
        var maxSide;
        if (CueRCodeConfig.defaults.max_logo_side) {
            maxSide = CueRCodeConfig.defaults.max_logo_side;
        } else {
            maxSide = 2000;
        }

        window.CueRCodeLogoShrink.prepare(file, { maxSide: maxSide, maxBytes: maxSize }, function (answer) {
            /* 🎫 #208 L1: another logo was chosen while this one was being
               made smaller (a large photo can take a second or two): the
               later choice stands, and this result is dropped quietly. */
            if (thisChoice !== logoChoiceNumber) {
                return;
            }
            if (!answer.ok) {
                CueRCode.notify(answer.message, 'danger', 9000);
                $(fileInput).val('');
                return;
            }
            if (answer.message) {
                CueRCode.notify(answer.message, answer.level, 9000);
            }

            /* 📌 Store the base64 data and MIME type */
            uploadedLogoBase64 = answer.dataUrl;
            uploadedLogoMimeType = answer.mime;

            /* 📌 Show the upload preview with descriptive alt text */
            $('#logo-upload-img').attr('src', answer.dataUrl).attr('alt', 'Preview of uploaded logo: ' + file.name);
            $('#logo-upload-preview').removeClass('d-none');

            /* 📌 Deselect any predefined logo */
            $('#predefined-logo-grid .logo-btn').removeClass('active');

            /* 📌 Deselect any emoji centre-icon too (Issue #67 - shares #opt-logo) */
            $('#emoji-logo-grid .emoji-btn').removeClass('active').attr('aria-pressed', 'false');

            /* 📌 Set the hidden logo input to indicate an uploaded logo */
            $('#opt-logo').val('upload');

            /* 📌 Trigger preview update with the new logo */
            triggerPreview();
        });
    }

    /**
     * 🖼️ Remove the uploaded custom logo
     *
     * Clears the file input, hides the upload preview, resets the logo
     * hidden input to empty, clears stored base64 data, and re-selects
     * the "None" predefined logo button.
     */
    function removeUploadedLogo() {
        /* 🎫 #208 L1: a later choice than any upload still being shrunk. */
        logoChoiceNumber += 1;

        /* 📌 Clear the file input */
        $('#opt-logo-upload').val('');

        /* 📌 Hide the upload preview */
        $('#logo-upload-preview').addClass('d-none');
        $('#logo-upload-img').attr('src', '');

        /* 📌 Clear stored logo data */
        uploadedLogoBase64 = null;
        uploadedLogoMimeType = null;

        /* 📌 Reset logo selection to "None" */
        $('#opt-logo').val('');
        $('#predefined-logo-grid .logo-btn').removeClass('active');
        $('#predefined-logo-grid .logo-btn[data-logo=""]').addClass('active');

        /* 📌 Deselect any emoji centre-icon too (Issue #67 - shares #opt-logo) */
        $('#emoji-logo-grid .emoji-btn').removeClass('active').attr('aria-pressed', 'false');

        /* 📌 Trigger preview update */
        triggerPreview();
    }

    /**
     * 🖼️ Handle predefined logo selection
     *
     * When a predefined logo button is clicked, clears any uploaded logo,
     * updates the hidden input with the selected logo ID, and triggers
     * a preview update.
     *
     * @param {string} logoValue - The selected logo ID (or empty for "None")
     * @param {jQuery}  $btn     - The clicked button element
     */
    function handlePredefinedLogoSelect(logoValue, $btn) {
        /* 🎫 #208 L1: a later choice than any upload still being shrunk. */
        logoChoiceNumber += 1;

        /* 📌 Clear any uploaded logo when selecting a predefined one */
        if (uploadedLogoBase64) {
            $('#opt-logo-upload').val('');
            $('#logo-upload-preview').addClass('d-none');
            $('#logo-upload-img').attr('src', '');
            uploadedLogoBase64 = null;
            uploadedLogoMimeType = null;
        }

        /* 📌 The predefined-logo-grid and the emoji-logo-grid (Issue #67)
           share ONE hidden #opt-logo input - deselect any active emoji
           button so only one source is ever visually "selected" at a time. */
        $('#emoji-logo-grid .emoji-btn').removeClass('active').attr('aria-pressed', 'false');

        /* 📌 The hidden input and active state are handled by setupSelectionGrid */
        /* No additional action needed here beyond clearing the upload */
    }

    /**
     * 🙂 Handle emoji centre-icon selection (Issue #67)
     *
     * When an emoji button is clicked, clears any uploaded logo and any
     * active predefined-logo selection (the two grids share ONE hidden
     * #opt-logo input, set by setupSelectionGrid() to 'emoji:<seq>').
     *
     * @param {string} logoValue - The selected 'emoji:<codepoint-seq>' value
     * @param {jQuery}  $btn     - The clicked button element
     */
    function handleEmojiLogoSelect(logoValue, $btn) {
        /* 🎫 #208 L1: a later choice than any upload still being shrunk. */
        logoChoiceNumber += 1;

        /* 📌 Clear any uploaded logo when selecting an emoji */
        if (uploadedLogoBase64) {
            $('#opt-logo-upload').val('');
            $('#logo-upload-preview').addClass('d-none');
            $('#logo-upload-img').attr('src', '');
            uploadedLogoBase64 = null;
            uploadedLogoMimeType = null;
        }

        /* 📌 Deselect any active predefined-logo button (shared hidden input) */
        $('#predefined-logo-grid .logo-btn').removeClass('active').attr('aria-pressed', 'false');
    }

    /**
     * 🔎 Filter the emoji grid (Issue #67) by search text AND/OR category
     *
     * Pure client-side, progressive-enhancement filtering: every emoji
     * button already exists in the server-rendered markup (the no-JS
     * fallback), this only toggles the native `hidden` attribute on the
     * buttons that do not match. Matching is a simple case-insensitive
     * substring test against each button's pre-lowercased `data-search`
     * attribute (name + keywords, rendered server-side).
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/HTML/Global_attributes/hidden
     */
    function filterEmojiGrid() {
        var $grid = $('#emoji-logo-grid');
        if ($grid.length === 0) {
            return;
        }

        var searchTerm = $.trim($('#emoji-search').val() || '').toLowerCase();
        var category = $('#emoji-category').val() || '';
        var visibleCount = 0;

        $grid.find('.emoji-btn').each(function () {
            var $btn = $(this);
            var matchesSearch = searchTerm === '' || (($btn.data('search') || '') + '').indexOf(searchTerm) !== -1;
            var matchesCategory = category === '' || $btn.data('group') === category;

            if (matchesSearch && matchesCategory) {
                $btn.prop('hidden', false);
                visibleCount++;
            } else {
                $btn.prop('hidden', true);
            }
        });

        /* 📌 Toggle the "no results" status message (aria-live, announced
           to assistive tech when the filtered set becomes empty). */
        if (visibleCount === 0) {
            $('#emoji-no-results').removeClass('d-none');
        } else {
            $('#emoji-no-results').addClass('d-none');
        }
    }

    // ==========================================================================
    // 📥 Download Functionality
    // ==========================================================================

    /**
     * 📥 Handle download button click
     *
     * Sends the current form data and customisation options to the generate
     * API endpoint to produce the full-quality QR code for download. Uses
     * the selected output format and size rather than the preview resolution.
     *
     * @see CueRCode.ajax()
     * @see downloadFile()
     */
    function handleDownload() {
        /* 📌 Require a valid preview before allowing download */
        if (!previewReady) {
            CueRCode.notify('Please generate a preview first.', 'warning');
            return;
        }

        /* 📌 Disable the button to prevent double-clicks */
        var $btn = $('#btn-download');
        var originalHtml = $btn.html();
        $btn.prop('disabled', true).html(
            '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>'
            + 'Generating...'
        );

        /* 📌 The request for a QR code or a barcode (H1, #219) */
        var request = currentRequest('generate');
        var symbology = barcodeSymbology(selectedType);
        var isBarcode = symbology !== '';
        var format = isBarcode ? $('#barcode-format').val() : $('#opt-format').val();
        var noun = isBarcode ? 'barcode' : 'QR code';

        /* 📌 Make the generate AJAX call */
        CueRCode.ajax({
            url: request.url,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(request.body),
            success: function (response) {
                if (response.success && response.data) {
                    /* 📌 Build the download filename */
                    var filename = 'cuercode-' + selectedType.replace(/_/g, '-') + '-' + Date.now() + getFileExtension(format);
                    var mimeType = getMimeType(format);

                    /* 📌 Trigger the file download.
                       🐛 Fixed alongside the E3 stage 2b "Save" wiring: see
                       the identical fix + explanation on the /preview
                       success handler above - `response.data` is
                       {uuid, image, download_url, mime_type, format, ...},
                       not a bare base64 string. */
                    downloadFile(response.data.image, filename, mimeType);

                    CueRCode.notify(isBarcode ? 'Barcode downloaded.' : 'QR code downloaded.', 'success');

                    /* 🗣️ #195 M3: anything the file could not hold (for
                       example a PDF print layout leaves the logo out), said
                       in plain words and kept on screen until closed. */
                    if (response.data.notes && Array.isArray(response.data.notes)) {
                        response.data.notes.forEach(function (note) {
                            CueRCode.notify(note, 'warning', 0);
                        });
                    }
                } else {
                    /* 📌 API returned an error (text is in `message`) */
                    var errorMsg = getApiErrorText(response, 'We couldn\'t create your ' + noun + '. Please try again.');
                    CueRCode.notify(errorMsg, 'danger');
                }
            },
            error: function (xhr, status) {
                /* 📌 Ignore aborted requests */
                if (status === 'abort') {
                    return;
                }

                var errorMsg = 'We couldn\'t create your ' + noun + '. Please try again.';
                if (xhr.status === 0) {
                    errorMsg = UNREACHABLE_TEXT;
                }
                /* 🐛 The API's explanation is in `message`, not `error` */
                errorMsg = getApiErrorText(xhr.responseJSON, errorMsg);
                if (xhr.status === 429) {
                    /* ⏳ M4: when to try again */
                    errorMsg = 'Too many requests just now. Please try again in '
                        + CueRCode.waitWords(CueRCode.retryAfterSeconds(xhr)) + '.';
                }
                CueRCode.notify(errorMsg, 'danger', 9000);
            },
            complete: function () {
                /* 📌 Restore the download button state */
                $btn.prop('disabled', false).html(originalHtml);
            }
        });
    }

    // ==========================================================================
    // 💾 Save-to-Account Functionality (Epic E3 stage 2b, #52/#24)
    // ==========================================================================

    /**
     * 💾 Handle "Save to my account" button click
     *
     * Anonymous visitors are sent to /login/ (never a silent no-op) with a
     * `?next=` back to this page. Logged-in visitors get a FRESH
     * POST /api/v1/generate call (the same one #btn-download makes - preview
     * generation never persists a row, see fn_api_generate.php
     * handlePreview()'s `save_file = false`) to obtain a claimable `uuid`,
     * then POST /api/v1/save with that uuid. A 402 plan-limit response shows
     * the aria-disabled-style upgrade prompt panel (never silently hidden);
     * every other failure is surfaced via CueRCode.notify().
     *
     * @see CueRCodeConfig.isLoggedIn - set server-side in index.php
     */
    function handleSaveToAccount() {
        if (!previewReady) {
            CueRCode.notify('Please generate a preview first.', 'warning');
            return;
        }

        if (!CueRCodeConfig.isLoggedIn) {
            var nextUrl = encodeURIComponent(window.location.pathname + window.location.search);
            window.location.href = '/login/?next=' + nextUrl;
            return;
        }

        var $btn         = $('#btn-save-account');
        var $status      = $('#save-account-status');
        var $upgradePanel = $('#save-account-upgrade');
        var originalHtml = $btn.html();

        $upgradePanel.addClass('d-none');
        $status.addClass('d-none').text('');

        $btn.prop('disabled', true).attr('aria-disabled', 'true').html(
            '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving...'
        );

        var request = currentRequest('generate');
        var noun = barcodeSymbology(selectedType) !== '' ? 'barcode' : 'QR code';

        CueRCode.ajax({
            url: request.url,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify(request.body),
            success: function (generateResponse) {
                if (!generateResponse.success || !generateResponse.data || !generateResponse.data.uuid) {
                    CueRCode.notify('We couldn\'t prepare your ' + noun + ' for saving. Please try again.', 'danger');
                    return;
                }

                CueRCode.ajax({
                    url: CueRCodeConfig.apiBase + '/save',
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify({ uuid: generateResponse.data.uuid }),
                    success: function (saveResponse) {
                        $status.removeClass('d-none').text(saveResponse.message || 'Saved to your account.');
                        CueRCode.notify(saveResponse.message || 'Saved to your account.', 'success');
                    },
                    error: function (xhr, status) {
                        if (status === 'abort') {
                            return;
                        }

                        /* ♿ 402 = plan saved_codes limit reached - show the
                           persistent, visible upgrade panel (never silently
                           hidden) rather than only a transient toast. */
                        if (xhr.status === 402) {
                            if (xhr.responseJSON && xhr.responseJSON.upgrade_url) {
                                $('#save-account-upgrade-link').attr('href', xhr.responseJSON.upgrade_url);
                            }
                            $upgradePanel.removeClass('d-none');
                            return;
                        }

                        var errorMsg = 'We couldn\'t save this ' + noun + ' to your account. Please try again.';
                        if (xhr.responseJSON && xhr.responseJSON.message) {
                            errorMsg = xhr.responseJSON.message;
                        }
                        CueRCode.notify(errorMsg, 'danger');
                    }
                });
            },
            error: function (xhr, status) {
                if (status === 'abort') {
                    return;
                }
                /* 🗣️ #219: the server's own explanation when it gives one */
                CueRCode.notify(getApiErrorText(xhr.responseJSON, 'We couldn\'t prepare your ' + noun + ' for saving. Please try again.'), 'danger');
            },
            complete: function () {
                $btn.prop('disabled', false).attr('aria-disabled', 'false').html(originalHtml);
            }
        });
    }

    // ==========================================================================
    // 📏 Range Slider Updates
    // ==========================================================================

    /**
     * 📏 Handle output size slider changes
     *
     * Updates the size display label and the download info label
     * when the user adjusts the output size slider.
     */
    function handleSizeChange() {
        var size = $('#opt-size').val();
        $('#size-value').text(size);
        $('#download-size-label').text(size + 'px');
        triggerPreview();
    }

    /**
     * 📏 Handle logo size slider changes
     *
     * Updates the logo size percentage display label.
     */
    function handleLogoSizeChange() {
        var logoSize = $('#opt-logo-size').val();
        $('#logo-size-value').text(logoSize);
        triggerPreview();
    }

    /**
     * 📏 Handle output format dropdown changes
     *
     * Updates the download format label display and shows/hides the PDF
     * print-layout panel (E5 / #49 - only meaningful when format=pdf; the
     * live preview is always PNG regardless of pdf_layout, so no preview
     * refresh is needed for that panel itself).
     */
    function handleFormatChange() {
        var format = $('#opt-format').val();
        var formatLabel = $('#opt-format option:selected').text().split(' -')[0].trim();
        var formatDisplay;
        if (formatLabel) {
            formatDisplay = formatLabel;
        } else {
            formatDisplay = format.toUpperCase();
        }
        $('#download-format-label').text(formatDisplay);

        /* ♿ PDF print layout (E5 / #49): only relevant when format=pdf. */
        if (format === 'pdf') {
            $('#pdf-layout-panel').removeClass('d-none');
        } else {
            $('#pdf-layout-panel').addClass('d-none');
        }

        applySizeLimitForFormat(format);

        triggerPreview();
    }

    /**
     * 📐 Decision 0070 (#207): the size slider goes up to the picture cap
     * for PNG, JPEG, GIF and WebP, and to the full limit for SVG and PDF. A
     * size above the new top is brought down to it (the server does the
     * same, and says so, for anyone who sends more).
     *
     * @param {string} format The chosen output format
     */
    function applySizeLimitForFormat(format) {
        var $size = $('#opt-size');
        var fullMax = parseInt($size.attr('data-max-all'), 10);
        var pictureMax = parseInt($size.attr('data-max-picture'), 10);
        if (!fullMax || !pictureMax) {
            return;
        }
        var top = fullMax;
        if (format === 'png' || format === 'jpg' || format === 'jpeg' || format === 'gif' || format === 'webp') {
            top = pictureMax;
        }
        $size.attr('max', top);
        $('#size-max-label').text(top.toLocaleString('en-GB') + 'px');
        if (parseInt($size.val(), 10) > top) {
            $size.val(top);
            $('#size-value').text(top);
            $('#download-size-label').text(top + 'px');
        }
    }

    // ==========================================================================
    // 🚀 Initialisation
    // ==========================================================================

    /**
     * 🚀 Initialise all generator functionality when DOM is ready
     *
     * Sets up event handlers for type selection, form fields, colour pickers,
     * design grids, logo upload, frame controls, range sliders, and the
     * download button. Also initialises the default type's form fields.
     *
     * @see https://api.jquery.com/ready/
     */
    // ==========================================================================
    // 📦 Bulk Generation Panel (FG-003)
    // ==========================================================================

    /**
     * 📦 Count the items implied by the current bulk textarea contents.
     *
     * For CSV mode this is the number of non-blank lines minus the header row.
     * For JSON mode it is the length of the parsed `items` array. Returns -1
     * when the input cannot be interpreted (so callers can show a hint without
     * claiming a misleading count).
     *
     * @param {string} mode - 'csv' or 'json'
     * @param {string} text - The raw textarea contents
     * @returns {number} The item count, or -1 if indeterminate
     */
    function bulkCountItems(mode, text) {
        var trimmed = (text || '').trim();
        if (trimmed === '') {
            return 0;
        }

        if (mode === 'json') {
            try {
                var parsed = JSON.parse(trimmed);
                if (parsed && Array.isArray(parsed.items)) {
                    return parsed.items.length;
                }
                return -1;
            } catch (e) {
                return -1;
            }
        }

        /* 📌 CSV mode: count non-blank lines, minus the header row. */
        var lines = trimmed.split(/\r\n|\r|\n/);
        var nonBlank = 0;
        for (var i = 0; i < lines.length; i++) {
            if (lines[i].trim() !== '') {
                nonBlank++;
            }
        }
        return Math.max(0, nonBlank - 1);
    }

    /**
     * 🔢 Refresh the live "items detected" count preview for the bulk panel.
     */
    function updateBulkCount() {
        var mode = $('#bulk-input-mode').val();
        var text = $('#bulk-data').val();
        var count = bulkCountItems(mode, text);
        var $count = $('#bulk-count');

        if (count === -1) {
            $count.text('Could not read the data — check it matches the selected format.');
            return;
        }
        if (count === 0) {
            $count.text('No items detected yet.');
            return;
        }
        if (count === 1) {
            $count.text('1 item detected.');
            return;
        }
        $count.text(count + ' items detected.');
    }

    /**
     * 📦 Build the JSON request body for the bulk endpoint from the panel.
     *
     * @returns {Object|null} The request body object, or null on a JSON parse
     *                        error (an error message is shown to the user).
     */
    function buildBulkPayload() {
        var mode = $('#bulk-input-mode').val();
        var text = $('#bulk-data').val();
        var sharedFormat = $('#bulk-format').val();

        var body = {};

        if (mode === 'json') {
            try {
                var parsed = JSON.parse((text || '').trim());
                if (parsed && typeof parsed === 'object') {
                    body = parsed;
                } else {
                    showBulkError('JSON body must be an object with an "items" array.');
                    return null;
                }
            } catch (e) {
                showBulkError('Invalid JSON: ' + e.message);
                return null;
            }
        } else {
            body.csv = text;
        }

        /* 📌 Apply the shared output format (when chosen) without clobbering an
              existing customization object the user may have supplied in JSON. */
        if (sharedFormat) {
            if (!body.customization || typeof body.customization !== 'object') {
                body.customization = {};
            }
            body.customization.format = sharedFormat;
        }

        return body;
    }

    /**
     * ❌ Show a bulk-panel error message (and hide any success message).
     *
     * @param {string} message - The error text to display
     */
    function showBulkError(message) {
        $('#bulk-success').addClass('d-none').text('');
        $('#bulk-error').removeClass('d-none').text(message);
    }

    /**
     * ✅ Show a bulk-panel success message (and hide any error message).
     *
     * @param {string} message - The success text to display
     */
    function showBulkSuccess(message) {
        $('#bulk-error').addClass('d-none').text('');
        $('#bulk-success').removeClass('d-none').text(message);
    }

    /**
     * 🗣️ Plain-English text for a failed bulk request, chosen by HTTP status.
     * Visitors never see a raw status number.
     *
     * @param {number} status The HTTP status of the failed response
     * @param {number} [retryAfter] Seconds the server asks us to wait (429, M4)
     * @returns {string} A short sentence saying what happened and what to do
     */
    function bulkErrorTextForStatus(status, retryAfter) {
        if (status === 413) {
            return 'That is too many rows to create in one go. Split your list into smaller batches and try again.';
        }
        if (status === 429) {
            var wait = retryAfter ? CueRCode.waitWords(retryAfter) : 'about 1 minute';
            return 'Too many requests just now. Please try again in ' + wait + '.';
        }
        if (status >= 500) {
            return 'Something went wrong on our side while creating your ZIP. Please try again in a few minutes.';
        }
        return 'We couldn\'t create your ZIP. Please check your data and try again.';
    }

    /**
     * 📦 Submit the bulk request and trigger a ZIP download.
     *
     * Uses the native fetch() API because the response is a binary ZIP blob
     * (jQuery's JSON dataType cannot handle it). The CSRF token is sent in the
     * X-CSRF-Token header so session-based (web UI) requests authenticate, even
     * though the endpoint is anonymous-capable. On a non-OK response the JSON
     * error body is parsed and surfaced.
     */
    function submitBulk() {
        var payload = buildBulkPayload();
        if (payload === null) {
            return;
        }

        var count = bulkCountItems($('#bulk-input-mode').val(), $('#bulk-data').val());
        if (count === 0) {
            showBulkError('Enter at least one item before generating.');
            return;
        }

        var $btn = $('#bulk-submit');
        var originalHtml = $btn.html();
        $btn.prop('disabled', true).html(
            '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Generating...'
        );
        $('#bulk-error').addClass('d-none').text('');
        $('#bulk-success').addClass('d-none').text('');

        var headers = {
            'Content-Type': 'application/json'
        };
        if (CueRCode && typeof CueRCode.getCSRFToken === 'function') {
            headers['X-CSRF-Token'] = CueRCode.getCSRFToken();
        }

        fetch(CueRCodeConfig.apiBase + '/bulk-generate', {
            method: 'POST',
            headers: headers,
            body: JSON.stringify(payload)
        }).then(function (response) {
            var contentType = response.headers.get('Content-Type') || '';

            if (response.ok && contentType.indexOf('application/zip') === 0) {
                /* 📌 Success: download the ZIP blob. */
                var succeeded = response.headers.get('X-Bulk-Succeeded');
                var failed = response.headers.get('X-Bulk-Failed');
                return response.blob().then(function (blob) {
                    var blobUrl = URL.createObjectURL(blob);
                    var link = document.createElement('a');
                    link.href = blobUrl;
                    link.download = 'cuercode-bulk.zip';
                    link.style.display = 'none';
                    document.body.appendChild(link);
                    link.click();
                    setTimeout(function () {
                        URL.revokeObjectURL(blobUrl);
                        document.body.removeChild(link);
                    }, 100);

                    var msg = 'ZIP downloaded.';
                    if (succeeded !== null) {
                        msg = 'ZIP downloaded — ' + succeeded + ' generated';
                        if (failed !== null && parseInt(failed, 10) > 0) {
                            msg += ', ' + failed + ' failed (see manifest.txt inside the ZIP)';
                        }
                        msg += '.';
                    }
                    showBulkSuccess(msg);
                });
            }

            /* 📌 Error: try to parse a JSON error body for a useful message.
               Two statuses always get a plain-English sentence of our own
               (too many rows / too many requests); everything else shows the
               server's own explanation when there is one, else a generic line. */
            return response.json().then(function (data) {
                var retryAfter = parseInt(response.headers.get('Retry-After'), 10) || 0;
                var message = bulkErrorTextForStatus(response.status, retryAfter);
                /* 📦 #208 M1: a request too large in bytes (not too many rows)
                   has the server's own plain explanation. */
                var tooManyBytes = response.status === 413 && data && data.error_code === 'PAYLOAD_TOO_LARGE';
                if ((response.status !== 413 || tooManyBytes) && response.status !== 429) {
                    message = getApiErrorText(data, message);
                }
                showBulkError(message);
            }).catch(function () {
                /* 📌 The error body was not JSON - use the status-based sentence */
                showBulkError(bulkErrorTextForStatus(response.status));
            });
        }).catch(function () {
            showBulkError('We couldn\'t reach CueRCode to create your ZIP. Check your connection and try again.');
        }).then(function () {
            $btn.prop('disabled', false).html(originalHtml);
        });
    }

    /**
     * 🏷️ The bulk input mode a file's name suggests: 'json' for a name ending
     *    in .json, 'csv' for .csv (in any capitals), otherwise '' (leave the
     *    mode as it is).
     *
     * #162: this used to compare lastIndexOf() with the name's length minus
     * the ending's length. For a name with no such ending lastIndexOf() gives
     * -1, so a four-letter name such as "list" counted as ".json" and a
     * three-letter one as ".csv" (the code scanner's "incorrect suffix check").
     * A pattern anchored to the end of the name has no such edge.
     *
     * @param {string} fileName
     * @returns {string} 'json', 'csv' or ''
     */
    function bulkInputModeForFileName(fileName) {
        var name = String(fileName || '');
        if (/\.json$/i.test(name)) {
            return 'json';
        }
        if (/\.csv$/i.test(name)) {
            return 'csv';
        }
        return '';
    }

    /**
     * 📂 Read an uploaded file into the bulk textarea and auto-detect the mode.
     *
     * @param {Event} e - The file input change event
     */
    function handleBulkFileUpload(e) {
        var input = e.target;
        if (!input.files || input.files.length === 0) {
            return;
        }

        var file = input.files[0];

        /* 📌 Auto-select the input mode from the file extension. */
        var detectedMode = bulkInputModeForFileName(file.name);
        if (detectedMode !== '') {
            $('#bulk-input-mode').val(detectedMode);
        }

        var reader = new FileReader();
        reader.onload = function (readerEvent) {
            $('#bulk-data').val(readerEvent.target.result);
            updateBulkCount();
        };
        reader.onerror = function () {
            showBulkError('Could not read the selected file.');
        };
        reader.readAsText(file);
    }

    $(document).ready(function () {

        // ======================================================================
        // 📦 Bulk Generate Panel Events (FG-003)
        // ======================================================================

        /* 📌 Live count preview on data / mode changes. */
        $('#bulk-data').on('input', updateBulkCount);
        $('#bulk-input-mode').on('change', updateBulkCount);

        /* 📌 File upload fills the textarea. */
        $('#bulk-file').on('change', handleBulkFileUpload);

        /* 📌 Submit + clear. */
        $('#bulk-submit').on('click', submitBulk);
        $('#bulk-clear').on('click', function () {
            $('#bulk-data').val('');
            $('#bulk-file').val('');
            $('#bulk-error').addClass('d-none').text('');
            $('#bulk-success').addClass('d-none').text('');
            updateBulkCount();
        });

        // ======================================================================
        // 📱 QR Type Selector
        // ======================================================================

        /* 📌 Bind click handler to QR type buttons */
        $('#qr-type-grid').on('click', '.qr-type-btn', handleTypeChange);

        /* 📊 H1 (#219): barcode options redraw the preview */
        $('#barcode-scale, #barcode-height, #barcode-ecc').on('input', function () {
            triggerPreview();
        });
        $('#barcode-show-text').on('change', function () {
            triggerPreview();
        });
        $('#barcode-format').on('change', function () {
            handleFormatLabel();
            triggerPreview();
        });

        // ======================================================================
        // 📝 Dynamic Form Field Change Events (delegated)
        // ======================================================================

        /* 📌 Trigger preview on any change within the dynamic form fields */
        /* Using delegated events since fields are dynamically rendered */
        /* @see https://api.jquery.com/on/#direct-and-delegated-events */
        $('#qr-form-fields').on('input', 'input, textarea', function () {
            triggerPreview();
        });
        $('#qr-form-fields').on('change', 'select, input[type="checkbox"]', function () {
            triggerPreview();
        });

        // ======================================================================
        // 🎨 Colour Picker Synchronisation
        // ======================================================================

        /* 📌 Set up two-way sync for each colour picker / hex input pair.
           The fg/bg pair also refreshes the live WCAG contrast read-out
           (E5 / #48) on every valid colour change. */
        setupColourSync('#opt-fg-color', '#opt-fg-color-hex', updateContrastReadout);
        setupColourSync('#opt-bg-color', '#opt-bg-color-hex', updateContrastReadout);
        setupColourSync('#opt-marker-color', '#opt-marker-color-hex');
        setupColourSync('#opt-frame-color', '#opt-frame-color-hex');

        /* 📌 Transparent background toggle triggers preview */
        $('#opt-transparent').on('change', function () {
            triggerPreview();
        });

        // ======================================================================
        // 🔲 Design Tab: Pattern Grid
        // ======================================================================

        /* 📌 Set up pattern selection grid */
        setupSelectionGrid(
            '#pattern-grid',
            '.pattern-btn',
            'pattern',
            '#opt-pattern'
        );

        // ======================================================================
        // 🔲 Design Tab: Marker Border Grid
        // ======================================================================

        /* 📌 Set up marker border selection grid */
        setupSelectionGrid(
            '#marker-border-grid',
            '.marker-btn',
            'marker-border',
            '#opt-marker-border'
        );

        // ======================================================================
        // 🔲 Design Tab: Marker Centre Grid
        // ======================================================================

        /* 📌 Set up marker centre selection grid */
        setupSelectionGrid(
            '#marker-center-grid',
            '.marker-btn',
            'marker-center',
            '#opt-marker-center'
        );

        // ======================================================================
        // 🖼️ Logo Tab: Upload
        // ======================================================================

        /* 📌 Logo file input change handler */
        $('#opt-logo-upload').on('change', handleLogoUpload);

        /* 📌 Remove uploaded logo button */
        $('#btn-remove-logo').on('click', removeUploadedLogo);

        // ======================================================================
        // 🖼️ Logo Tab: Predefined Logo Grid
        // ======================================================================

        /* 📌 Set up predefined logo selection grid with custom callback */
        setupSelectionGrid(
            '#predefined-logo-grid',
            '.logo-btn',
            'logo',
            '#opt-logo',
            handlePredefinedLogoSelect
        );

        // ======================================================================
        // 🙂 Logo Tab: Emoji Centre-Icon Picker (Issue #67)
        // ======================================================================

        /* 📌 Set up the emoji selection grid - SAME shared #opt-logo hidden
           input as the predefined logo grid above (setupSelectionGrid()
           reads each button's data-logo attribute, which server-side already
           renders as 'emoji:<seq>' for these buttons). */
        setupSelectionGrid(
            '#emoji-logo-grid',
            '.emoji-btn',
            'logo',
            '#opt-logo',
            handleEmojiLogoSelect
        );

        /* 📌 Search box: filter the emoji grid as the user types */
        $('#emoji-search').on('input', filterEmojiGrid);

        /* 📌 Category dropdown: filter the emoji grid by group */
        $('#emoji-category').on('change', filterEmojiGrid);

        // ======================================================================
        // 📐 Frame Tab: Frame Style Grid
        // ======================================================================

        /* 📌 Set up frame style selection grid with visibility callback */
        setupSelectionGrid(
            '#frame-grid',
            '.frame-btn',
            'frame',
            '#opt-frame-style',
            function (frameStyle) {
                updateFrameControls(frameStyle);
            }
        );

        /* 📌 Frame label and colour changes trigger preview */
        $('#opt-frame-label').on('input', function () {
            triggerPreview();
        });

        /* 📌 Initialise frame controls visibility based on default state */
        updateFrameControls($('#opt-frame-style').val());

        // ======================================================================
        // ⚙️ Options Tab: Format, Size, ECC, Quiet Zone
        // ======================================================================

        /* 📌 Output format change */
        $('#opt-format').on('change', handleFormatChange);

        /* 📌 Output size slider */
        $('#opt-size').on('input', handleSizeChange);

        /* 📌 Error correction level radio buttons */
        $('input[name="ecc_level"]').on('change', function () {
            triggerPreview();
        });

        /* 📌 Quiet zone checkbox */
        $('#opt-quiet-zone').on('change', function () {
            triggerPreview();
        });

        /* 📌 #206 (older finding): the QR version list - choosing a version
           (or "auto") used to leave the old preview on screen. */
        $('#opt-version').on('change', function () {
            triggerPreview();
        });

        /* 📌 Logo size slider */
        $('#opt-logo-size').on('input', handleLogoSizeChange);

        // ======================================================================
        // ♿ Accessible QR preset (E5 / #48)
        // ======================================================================

        /* 📌 Toggling the Accessible QR preset re-requests a preview so the
           enforced ECC/quiet-zone/version take effect immediately. */
        $('#opt-accessible-preset').on('change', function () {
            triggerPreview();
        });

        /* 📌 Scan-distance input: refresh the local print-size read-out
           instantly (a pure calculation - no AJAX round-trip needed) AND
           request a fresh preview so the server-side metadata stays in sync. */
        $('#opt-scan-distance').on('input', function () {
            updatePrintSizeReadout();
            triggerPreview();
        });

        // ======================================================================
        // 📥 Download Button
        // ======================================================================

        /* 📌 Download button click handler */
        $('#btn-download').on('click', handleDownload);
        $('#btn-save-account').on('click', handleSaveToAccount);

        // ======================================================================
        // 🔗 Dynamic (editable) link: send the chosen style (decision 0054, #167)
        // ======================================================================

        /* 📌 As the "Make a dynamic code" form is sent, it carries the SAME
           settings the preview uses (colours, logo - including an emoji or an
           uploaded picture - and frame) as one JSON field, and the picture
           format chosen here (PNG, SVG or PDF; any other choice becomes PNG).
           The server checks the style again before the code is made. */
        $('#qr-dynamic-form').on('submit', function () {
            $('#qr-dynamic-style').val(JSON.stringify(collectCustomization()));
            var dynamicFormat = $('#opt-format').val();
            if (['png', 'svg', 'pdf'].indexOf(dynamicFormat) === -1) {
                dynamicFormat = 'png';
            }
            $('#qr-dynamic-format').val(dynamicFormat);
        });

        // ======================================================================
        // 🔄 Initialise Default State
        // ======================================================================

        /* 📌 Load the default type's form fields (first active type or 'url') */
        var $defaultBtn = $('#qr-type-grid .qr-type-btn.active');
        if ($defaultBtn.length > 0) {
            if ($defaultBtn.data('type')) {
                selectedType = $defaultBtn.data('type');
            } else {
                selectedType = 'url';
            }
            var defaultFieldsJSON;
            if ($defaultBtn.attr('data-fields')) {
                defaultFieldsJSON = $defaultBtn.attr('data-fields');
            } else {
                defaultFieldsJSON = '[]';
            }
            try {
                var defaultFields = JSON.parse(defaultFieldsJSON);
                renderFormFields(defaultFields);
            } catch (e) {
                /* 📌 Keep the server-rendered fields if JSON parsing fails.
                   This is a normal fallback, so nothing is written to the console. */
            }

            /* 📌 Update the content header label */
            var defaultLabel;
            if ($defaultBtn.find('span').text()) {
                defaultLabel = $defaultBtn.find('span').text();
            } else {
                defaultLabel = selectedType;
            }
            $('#content-header-label').text(defaultLabel + ' Content');
        }

        /* 📌 Set initial display values for sliders and format */
        $('#size-value').text($('#opt-size').val());
        $('#download-size-label').text($('#opt-size').val() + 'px');
        $('#logo-size-value').text($('#opt-logo-size').val());
        var initFormat = $('#opt-format option:selected').text().split(' -')[0].trim();
        var initFormatDisplay;
        if (initFormat) {
            initFormatDisplay = initFormat;
        } else {
            initFormatDisplay = 'PNG';
        }
        $('#download-format-label').text(initFormatDisplay);

        /* 📐 Decision 0070: the size slider's top for the starting format. */
        applySizeLimitForFormat($('#opt-format').val());

        /* ♿ PDF print layout panel (E5 / #49): initial visibility mirrors
           handleFormatChange()'s toggle, without triggering a redundant
           preview request at page load. */
        if ($('#opt-format').val() === 'pdf') {
            $('#pdf-layout-panel').removeClass('d-none');
        } else {
            $('#pdf-layout-panel').addClass('d-none');
        }

        /* ♿ Initialise the accessibility read-outs (E5 / #48) from the
           server-rendered default colours/scan-distance so they are never
           blank on first paint. */
        updateContrastReadout();
        updatePrintSizeReadout();
    });

    // ==========================================================================
    // 📤 Exported Functions (CueRCode Namespace)
    // ==========================================================================
    // Expose key functions on the CueRCode namespace for external use or debugging.
    // ==========================================================================

    /**
     * 📤 Force a preview refresh from external code
     *
     * Can be called as CueRCode.refreshPreview() to manually trigger
     * a preview update from other scripts or the browser console.
     */
    CueRCode.refreshPreview = function () {
        triggerPreview();
    };

    /**
     * 📤 Collect current form data (exposed for debugging/external use)
     *
     * @returns {Object} Current form field values
     */
    CueRCode.getFormData = function () {
        return collectFormData();
    };

    /**
     * 📤 Collect current customisation options (exposed for debugging/external use)
     *
     * @returns {Object} Current customisation settings
     */
    CueRCode.getCustomization = function () {
        return collectCustomization();
    };

})(jQuery);
