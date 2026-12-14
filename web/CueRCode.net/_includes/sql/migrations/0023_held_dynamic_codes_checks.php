<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0023: what the last check of a held dynamic code found (#209)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0023_held_dynamic_codes_checks.php
 *
 * WHAT IT DOES (plain English):
 *   A dynamic code is "held for an admin" (syncState = unconfirmed) when
 *   Go2My.Link holds a link under its short code that CueRCode cannot prove
 *   is its own, or cannot confirm will work. Until #209 nothing could ever
 *   settle such a code: it counted against its member for ever. The new
 *   Global Admin screen /admin/held-codes/ can now look each one up again,
 *   confirm it (only when the look-up proves it is CueRCode's), or mark it
 *   as not made (which frees the member's place). This adds two columns, so
 *   the screen can show what the last look-up found:
 *     - heldCheckedAt:   when an admin last pressed "Check again now" (UTC);
 *                        NULL = never;
 *     - heldCheckResult: what that look-up found, as one reason word
 *                        ("proved", "link_not_proven", "not_found", ...);
 *                        NULL = never checked.
 *   Who pressed it is in the admin change log, like every admin action.
 *
 * Nothing switches anything on. Every step checks the live database first,
 * so the upgrade is safe to run again and to finish after stopping half-way.
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one. Earlier upgrades are not
 * edited.)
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
 * @since       2026-11-30 (#209)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_held.php - the held-codes actions
 */

return [
    'key'         => '0023_held_dynamic_codes_checks',
    'description' => 'Held dynamic codes remember what an admin\'s last look-up found, for the new held-codes screen (#209)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'heldCheckedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `heldCheckedAt` DATETIME NULL'
                . ' COMMENT \'🔎 #209: when a Global Admin last looked this held code up again on /admin/held-codes/ (UTC); NULL = never\''
                . ' AFTER `lastSyncError`',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'heldCheckResult',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `heldCheckResult` VARCHAR(40) NULL'
                . ' COMMENT \'🔎 #209: what that look-up found, one reason word (proved, link_not_proven, not_found, ...); NULL = never checked\''
                . ' AFTER `heldCheckedAt`',
        ],
    ],
];
