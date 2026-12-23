<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0046: who made each code (#228)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0046_qr_code_maker.php
 *
 * WHAT IT DOES (plain English):
 *   Each code record can now say which account made it, whether signed in on
 *   the website or with an API key. This is separate from userID, which keeps
 *   meaning "kept in this person's saved codes", so the saved-codes allowance
 *   and lists do not change. Codes made before this upgrade have no maker and
 *   behave as they did. (The key used is kept in the apiKeyID column, which
 *   already existed.)
 *
 * It only ADDS an empty column and an ordinary index (decision 0074), so a
 * test site may apply it. Until it is applied, no maker is recorded.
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
 * @since       2026-12-23 (#228)
 * @see         ../../../_functions/fn_request_actor.php
 */

return [
    'key'         => '0046_qr_code_maker',
    'description' => 'Each code records the account that made it, so only that account can download or save it (#228)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'madeByUserID',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `madeByUserID` INT UNSIGNED NULL'
                . ' COMMENT \'👤 Account that made the code (NULL = anonymous, or made before upgrade 0046); userID means saved\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qr_made_by',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qr_made_by` (`madeByUserID`)',
        ],
    ],
];
