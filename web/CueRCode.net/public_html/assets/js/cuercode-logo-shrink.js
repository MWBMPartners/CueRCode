/**
 * ==============================================================================
 * 🖼️ CueRCode - Make a large logo picture smaller in the browser (decision 0068)
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-logo-shrink.js
 *
 * WHY (plain English). A very large uploaded logo (for example a 4000 x 3000
 * photo) can need more memory than shared hosting gives one request, and the
 * code then fails (#205). The owner decided (decision 0068): a PICTURE logo
 * (PNG, JPEG, GIF, WebP) wider or taller than the limit - 2000 pixels by
 * default, a Global Admin setting - is made smaller HERE, in the visitor's
 * browser, before it is sent, keeping its shape (aspect ratio) and its
 * see-through parts. Vector (SVG) logos are never changed.
 *
 *   CueRCodeLogoShrink.prepare(file, { maxSide: 2000, maxBytes: 2097152 }, function (answer) {
 *       // answer.ok        true when answer.dataUrl may be sent
 *       // answer.dataUrl   'data:image/...;base64,...'
 *       // answer.mime      its type
 *       // answer.shrunk    true when it was made smaller
 *       // answer.from      {width, height} before, answer.to after (pictures only)
 *       // answer.message   plain words for the visitor ('' when nothing to say)
 *       // answer.level     'info' or 'warning' or 'danger'
 *   });
 *
 * Honest about the edges:
 *   - The new picture is a PNG (see-through parts kept), or a JPEG when the
 *     logo was a JPEG (which has no see-through parts). If a shrunk PNG is
 *     still over the byte limit, a WebP copy (also see-through) is tried
 *     where the browser can make one; otherwise the visitor is told.
 *   - An animated GIF or WebP keeps only its first frame - as every QR code
 *     drawing does anyway - and the visitor is told so.
 *   - A picture this browser cannot open is sent as it is (the server checks
 *     it and refuses it plainly if it is too large), and the visitor is told.
 *
 * Uses `var` and plain functions, like the site's other scripts.
 *
 * @package     CueRCode
 * @subpackage  JavaScript
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#205, decision 0068)
 * @see         https://developer.mozilla.org/en-US/docs/Web/API/HTMLCanvasElement/toDataURL
 * @see         https://developer.mozilla.org/en-US/docs/Web/API/CanvasRenderingContext2D/imageSmoothingQuality
 */
(function (window) {
    'use strict';

    /**
     * 📏 How many bytes a data address holds once decoded.
     *
     * @param {string} dataUrl
     * @returns {number}
     */
    function decodedBytes(dataUrl) {
        var comma = dataUrl.indexOf(',');
        var body = dataUrl.substring(comma + 1);
        var padding = 0;
        if (body.substring(body.length - 2) === '==') {
            padding = 2;
        } else if (body.substring(body.length - 1) === '=') {
            padding = 1;
        }
        return Math.floor(body.length * 3 / 4) - padding;
    }

    /**
     * 📖 Read a file as a data address.
     *
     * @param {File} file
     * @param {function(?string)} done Gets null when it could not be read
     */
    function readAsDataUrl(file, done) {
        var reader = new FileReader();
        reader.onload = function (event) {
            done(String(event.target.result));
        };
        reader.onerror = function () {
            done(null);
        };
        reader.readAsDataURL(file);
    }

    /**
     * 🔎 Open a picture file so it can be measured and drawn.
     *
     * createImageBitmap() first: it reads the file directly. Where a browser
     * lacks it, the file is read as a data address and opened as an image.
     * (A "blob:" address cannot be used: the site's security policy allows
     * pictures only from the site itself and "data:" addresses - checked in
     * headless Chrome, where blob: pictures were refused.)
     *
     * @param {File} file
     * @param {function(?Object, function())} done Gets {source, width, height},
     *        or null when the browser cannot open it; call the second
     *        argument when finished with it
     */
    function openPicture(file, done) {
        var fromDataUrl = function () {
            readAsDataUrl(file, function (dataUrl) {
                if (dataUrl === null) {
                    done(null, function () {});
                    return;
                }
                var image = new window.Image();
                image.onload = function () {
                    done({ source: image, width: image.naturalWidth, height: image.naturalHeight }, function () {});
                };
                image.onerror = function () {
                    done(null, function () {});
                };
                image.src = dataUrl;
            });
        };

        if (typeof window.createImageBitmap === 'function') {
            window.createImageBitmap(file).then(function (bitmap) {
                done({ source: bitmap, width: bitmap.width, height: bitmap.height }, function () {
                    if (typeof bitmap.close === 'function') {
                        bitmap.close();
                    }
                });
            }, function () {
                /* 📌 Some browsers open more kinds as an image than as a bitmap. */
                fromDataUrl();
            });
            return;
        }
        fromDataUrl();
    }

    /**
     * ✂️ Draw a picture at a new size and give it back as a data address.
     *
     * @param {CanvasImageSource} image An image or bitmap
     * @param {number} width
     * @param {number} height
     * @param {string} mime 'image/png', 'image/jpeg' or 'image/webp'
     * @returns {?string} null when the browser could not make that type
     */
    function drawAt(image, width, height, mime) {
        var canvas = window.document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        var context = canvas.getContext('2d');
        if (!context) {
            return null;
        }
        /* 📌 Best-quality scaling; the canvas starts fully see-through, so
           transparent parts stay transparent. */
        context.imageSmoothingEnabled = true;
        context.imageSmoothingQuality = 'high';
        context.drawImage(image, 0, 0, width, height);
        var dataUrl;
        if (mime === 'image/png') {
            dataUrl = canvas.toDataURL('image/png');
        } else {
            dataUrl = canvas.toDataURL(mime, 0.92);
        }
        /* 📌 A browser that cannot make the asked-for type gives a PNG back. */
        if (dataUrl.indexOf('data:' + mime + ';') !== 0) {
            return null;
        }
        return dataUrl;
    }

    /**
     * 🖼️ Get a chosen logo file ready to send (see the file header).
     *
     * @param {File} file
     * @param {{maxSide: number, maxBytes: number}} options
     * @param {function(Object)} done
     */
    function prepare(file, options, done) {
        var maxSide = Math.max(1, Math.floor(Number(options.maxSide) || 2000));
        var maxBytes = Math.max(1, Math.floor(Number(options.maxBytes) || 2097152));
        var tooManyBytes = 'The logo is larger than ' + Math.round(maxBytes / 1048576 * 10) / 10 + ' MB. Please choose a smaller file.';

        /* ✏️ Vector logos are never changed (decision 0068). */
        if (file.type === 'image/svg+xml') {
            if (file.size > maxBytes) {
                done({ ok: false, message: tooManyBytes, level: 'danger' });
                return;
            }
            readAsDataUrl(file, function (dataUrl) {
                if (dataUrl === null) {
                    done({ ok: false, message: 'The logo file could not be read. Please try again.', level: 'danger' });
                    return;
                }
                done({ ok: true, dataUrl: dataUrl, mime: file.type, shrunk: false, message: '', level: 'info' });
            });
            return;
        }

        openPicture(file, function (picture, release) {
            /* 🤷 This browser cannot open it: send it as it is, and say so. */
            if (picture === null) {
                if (file.size > maxBytes) {
                    done({ ok: false, message: tooManyBytes, level: 'danger' });
                    return;
                }
                readAsDataUrl(file, function (dataUrl) {
                    if (dataUrl === null) {
                        done({ ok: false, message: 'The logo file could not be read. Please try again.', level: 'danger' });
                        return;
                    }
                    done({ ok: true, dataUrl: dataUrl, mime: file.type, shrunk: false, level: 'warning',
                        message: 'Your browser could not open this picture to check its size, so it is sent as it is. If it is wider or taller than ' + maxSide + ' pixels it will be refused.' });
                });
                return;
            }

            var image = picture.source;
            var width = picture.width;
            var height = picture.height;

            /* ✅ Small enough already: sent unchanged. */
            if (width <= maxSide && height <= maxSide) {
                release();
                if (file.size > maxBytes) {
                    done({ ok: false, message: tooManyBytes, level: 'danger' });
                    return;
                }
                readAsDataUrl(file, function (dataUrl) {
                    if (dataUrl === null) {
                        done({ ok: false, message: 'The logo file could not be read. Please try again.', level: 'danger' });
                        return;
                    }
                    done({ ok: true, dataUrl: dataUrl, mime: file.type, shrunk: false, from: { width: width, height: height }, to: { width: width, height: height }, message: '', level: 'info' });
                });
                return;
            }

            /* 📐 The longer side becomes maxSide; the other keeps the shape. */
            var scale = maxSide / Math.max(width, height);
            var newWidth = Math.max(1, Math.round(width * scale));
            var newHeight = Math.max(1, Math.round(height * scale));

            /* 🎨 JPEG stays JPEG (it has no see-through parts); everything
               else becomes a PNG, which keeps see-through parts. */
            var mime = 'image/png';
            if (file.type === 'image/jpeg') {
                mime = 'image/jpeg';
            }
            var dataUrl = drawAt(image, newWidth, newHeight, mime);
            if (dataUrl !== null && decodedBytes(dataUrl) > maxBytes && mime === 'image/png') {
                /* 📦 Still too many bytes: a WebP copy also keeps see-through
                   parts and is usually much smaller, where the browser can make one. */
                var webp = drawAt(image, newWidth, newHeight, 'image/webp');
                if (webp !== null) {
                    dataUrl = webp;
                    mime = 'image/webp';
                }
            }
            release();

            if (dataUrl === null) {
                done({ ok: false, level: 'danger',
                    message: 'Your logo is ' + width + ' x ' + height + ' pixels and this browser could not make it smaller. Please use a picture at most ' + maxSide + ' pixels wide and high.' });
                return;
            }
            if (decodedBytes(dataUrl) > maxBytes) {
                done({ ok: false, level: 'danger',
                    message: 'Your logo was made smaller (' + newWidth + ' x ' + newHeight + ' pixels) but is still larger than ' + Math.round(maxBytes / 1048576 * 10) / 10 + ' MB. Please choose a simpler or smaller picture.' });
                return;
            }

            var message = 'Your logo was ' + width + ' x ' + height + ' pixels, so it was made smaller (' + newWidth + ' x ' + newHeight + ') in your browser before sending. Its shape and see-through parts are kept.';
            if (file.type === 'image/gif' || file.type === 'image/webp') {
                message += ' If it was animated, only its first frame is used, as in every QR code.';
            }
            done({ ok: true, dataUrl: dataUrl, mime: mime, shrunk: true,
                from: { width: width, height: height }, to: { width: newWidth, height: newHeight },
                message: message, level: 'info' });
        });
    }

    window.CueRCodeLogoShrink = {
        prepare: prepare,
        decodedBytes: decodedBytes
    };
}(window));
