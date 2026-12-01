<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0011: what happens to dynamic codes when their owner deletes their account (decision 0050, #184)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0011_account_deletion_dynamic_codes.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0050: a member deleting their account chooses what happens to
 *   all their dynamic codes - switched off (the default), or kept working for
 *   30 days, 90 days, 1 year, or for ever. The choice is kept on each code, and
 *   the every-minute cron job switches the codes off when their time comes
 *   (also when Go2My.Link could not be reached at the moment of deletion):
 *     - ownerErasedAt:         when the owner deleted their account (UTC);
 *     - erasureChoice:         what they chose (switch_off, keep_30_days,
 *                              keep_90_days, keep_1_year, keep_forever) - a
 *                              short word checked by the code, not an ENUM
 *                              (an upgrade may only ever add);
 *     - erasureSwitchOffDueAt: when the code is to be switched off (UTC);
 *                              NULL with ownerErasedAt set = kept for ever;
 *     - erasureSwitchedOffAt:  when the switch-off was confirmed (Go2My.Link
 *                              points at the neutral page, or nothing there
 *                              needed it); NULL while still to do.
 *   An index lets the cron job find the codes that are due without reading
 *   the whole table.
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
 * @since       2026-11-29 (decision 0050, #184)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_member.php - the choice and the switch-off step
 * @see         ../../../_functions/fn_api_account.php - eraseUserAccount()
 * @see         docs/decisions/0050
 */

return [
    'key'         => '0011_account_deletion_dynamic_codes',
    'description' => 'Dynamic codes remember their owner\'s account deletion and choice, and when they are to be (and were) switched off (decision 0050)',
    'steps'       => [

        // ======================================================================
        // 👤 When the owner deleted their account, and what they chose
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'ownerErasedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `ownerErasedAt` DATETIME NULL'
                . ' COMMENT \'👤 When the owner deleted their account (UTC); NULL = the owner still has an account\''
                . ' AFTER `ownerOrgID`',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'erasureChoice',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `erasureChoice` VARCHAR(16) NULL'
                . ' COMMENT \'🗳️ What the owner chose at deletion (decision 0050): switch_off, keep_30_days, keep_90_days, keep_1_year or keep_forever\''
                . ' AFTER `ownerErasedAt`',
        ],

        // ======================================================================
        // ⏰ When it is switched off, and when that was confirmed
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'erasureSwitchOffDueAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `erasureSwitchOffDueAt` DATETIME NULL'
                . ' COMMENT \'⏰ When the code is to be switched off because its owner deleted their account (UTC); NULL with ownerErasedAt set = kept for ever\''
                . ' AFTER `erasureChoice`',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'erasureSwitchedOffAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `erasureSwitchedOffAt` DATETIME NULL'
                . ' COMMENT \'✅ When that switch-off was confirmed (Go2My.Link points at the neutral page, or nothing there needed it; UTC); NULL = still to do\''
                . ' AFTER `erasureSwitchOffDueAt`',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_erasure_due',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_erasure_due` (`erasureSwitchOffDueAt`, `erasureSwitchedOffAt`)',
        ],
    ],
];
