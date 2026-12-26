/**
 * ==============================================================================
 * 🔑 CueRCode - Passkeys (#218, decision 0139)
 * ==============================================================================
 *
 * Path: public_html/assets/js/cuercode-passkeys.js
 *
 * The server draws the whole form (secondStepPasskeyFormHtml() in
 * _functions/fn_second_step.php), with the question for the browser in
 * data-passkey-options and empty hidden fields:
 *
 *   <form data-passkey="use" data-passkey-options="{...}"> or data-passkey="new"
 *
 * This file shows its button when the browser can use passkeys, puts the
 * question to the browser, writes the answer into the fields and sends the
 * form. Everything is checked by the server; nothing here decides anything.
 *
 * @package     CueRCode
 * @subpackage  Assets / JS
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 */
(function () {
    'use strict';

    /**
     * 🔤 base64url text to bytes.
     * @param {string} text
     * @returns {Uint8Array}
     */
    function toBytes(text) {
        var plain = window.atob(text.replace(/-/g, '+').replace(/_/g, '/'));
        var bytes = new Uint8Array(plain.length);
        for (var i = 0; i < plain.length; i++) {
            bytes[i] = plain.charCodeAt(i);
        }
        return bytes;
    }

    /**
     * 🔤 Bytes to base64url text.
     * @param {ArrayBuffer} buffer
     * @returns {string}
     */
    function toText(buffer) {
        var bytes = new Uint8Array(buffer);
        var plain = '';
        for (var i = 0; i < bytes.length; i++) {
            plain += String.fromCharCode(bytes[i]);
        }
        return window.btoa(plain).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    /**
     * 🔤 The question as the browser wants it: its texts become bytes.
     * @param {Object} options
     * @returns {Object}
     */
    function prepare(options) {
        options.challenge = toBytes(options.challenge);
        if (options.user) {
            options.user.id = toBytes(options.user.id);
        }
        ['allowCredentials', 'excludeCredentials'].forEach(function (list) {
            (options[list] || []).forEach(function (item) {
                item.id = toBytes(item.id);
            });
        });
        return options;
    }

    /**
     * ✍️ Write one hidden field.
     * @param {HTMLFormElement} form
     * @param {string} name
     * @param {string} value
     */
    function fill(form, name, value) {
        var field = form.querySelector('input[name="' + name + '"]');
        if (field) {
            field.value = value;
        }
    }

    /**
     * 🗣️ What went wrong, in plain words.
     * @param {Error} error
     * @returns {string}
     */
    function words(error) {
        if (error && error.name === 'InvalidStateError') {
            return 'This device already has a passkey for your account.';
        }
        if (error && error.name === 'NotAllowedError') {
            return 'The passkey was not used: it was cancelled, or it took too long. You can try again.';
        }
        return 'This device or browser could not use a passkey here. Please use another way.';
    }

    /**
     * 🔑 Get one form ready.
     * @param {HTMLFormElement} form
     */
    function setUp(form) {
        var button = form.querySelector('.js-passkey-button');
        var status = form.querySelector('.js-passkey-status');
        if (!button || !status || !window.PublicKeyCredential || !navigator.credentials) {
            return;
        }
        form.querySelector('.js-passkey-unavailable').hidden = true;
        button.hidden = false;

        button.addEventListener('click', function () {
            var isNew  = form.getAttribute('data-passkey') === 'new';
            var asked;
            var answer;

            button.disabled = true;
            status.textContent = 'Follow the steps your device or browser shows.';
            try {
                asked  = prepare(JSON.parse(form.getAttribute('data-passkey-options')));
                answer = isNew ? navigator.credentials.create({ publicKey: asked }) : navigator.credentials.get({ publicKey: asked });
            } catch (error) {
                button.disabled = false;
                status.textContent = words(error);
                return;
            }

            answer.then(function (credential) {
                var response = credential.response;
                fill(form, 'passkey_id', toText(credential.rawId));
                fill(form, 'passkey_client_data', toText(response.clientDataJSON));
                if (isNew) {
                    fill(form, 'passkey_attestation', toText(response.attestationObject));
                    fill(form, 'passkey_transports', response.getTransports ? response.getTransports().join(',') : '');
                } else {
                    fill(form, 'passkey_authenticator_data', toText(response.authenticatorData));
                    fill(form, 'passkey_signature', toText(response.signature));
                }
                status.textContent = 'Checking...';
                form.submit();
            }).catch(function (error) {
                button.disabled = false;
                status.textContent = words(error);
            });
        });
    }

    document.querySelectorAll('form[data-passkey]').forEach(setUp);
}());
