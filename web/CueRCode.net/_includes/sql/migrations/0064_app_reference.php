<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0064: an app's own reference on a code
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0064_app_reference.php
 *
 * WHAT IT DOES (plain English):
 *   Makes room for a short reference that an app gives a code ("link:123"), so
 *   it can find that code again later with GET /qrcodes?external_ref=link:123.
 *   One column, and two indexes: one to find it among the codes an account made
 *   and did not save, one among the codes it saved.
 *
 *   The column compares byte for byte ("utf8mb4_bin"), so capitals matter:
 *   "Link:1" and "link:1" are two references. It is not unique: an app may give
 *   several codes the same one.
 *
 * NO EXISTING RECORD IS CHANGED: every code starts without a reference. It only
 * ADDS things (decision 0074), so a test site may apply it. Until it is
 * applied, the site works as before and a request with a reference is refused.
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
 * @since       2026-12-24 (app integration, stage 1)
 * @see         ../../../_functions/fn_app_reference.php
 */

return [
    'key'         => '0064_app_reference',
    'description' => 'Room for the reference an app gives a code, so it can find the code again',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'externalRef',
            'sql'   => "ALTER TABLE `tblQRCodes` ADD COLUMN `externalRef` VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL COMMENT 'The app''s own reference for this code. Emptied when the code is deleted'",
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qrcodes_maker_reference',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qrcodes_maker_reference` (`madeByUserID`, `externalRef`)',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qrcodes_owner_reference',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qrcodes_owner_reference` (`userID`, `externalRef`)',
        ],
    ],
];
