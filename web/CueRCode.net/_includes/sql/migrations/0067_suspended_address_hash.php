<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0067: recognise a suspended web address
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0067_suspended_address_hash.php
 *
 * WHAT IT DOES (plain English):
 *   1. tblQRRedirects.suspendedAddressHash: a keyed fingerprint of the web
 *      address of a SUSPENDED code. Addresses are stored encrypted, so they
 *      cannot be searched; with this, a new short link to an address our team
 *      has switched off is found at once, whoever asks and however many codes
 *      are suspended. It is filled while a code is suspended and emptied when
 *      the suspension is lifted. The address cannot be worked out from it.
 *   2. An index on it.
 *
 * NO EXISTING RECORD IS CHANGED BY THIS UPGRADE. It only ADDS things (decision
 * 0074), so a test site may apply it. The every-minute job fills in the codes
 * that were suspended before (webLinkFingerprintSuspended()). Until it is
 * applied, web-link codes hold their address themselves.
 *
 * ⚠️ This file is DATA, not code: it only returns an array. It is read by
 *    _functions/fn_migrations.php, which checks every step before it runs.
 *    Never edit it after it has been applied anywhere - put new work in a new
 *    numbered file.
 *
 * @package     CueRCode
 * @subpackage  Database
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-25 (web-link short links, #225 review)
 * @see         ../../../_functions/fn_web_links.php
 */

return [
    'key'         => '0067_suspended_address_hash',
    'description' => 'Recognise the web address of a suspended code, so that it gets no new short link',
    'steps'       => [
        [
            'type'   => 'add_column',
            'table'  => 'tblQRRedirects',
            'name'   => 'suspendedAddressHash',
            'sql'    => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `suspendedAddressHash` CHAR(73) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔐 While suspended: which key, then a keyed fingerprint of the web address (NULL = none)\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_suspended_address',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_suspended_address` (`suspendedAddressHash`)',
        ],
    ],
];
