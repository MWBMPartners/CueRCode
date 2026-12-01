<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0014: the order codes of deleted accounts are tried in (round-eleven review, Low 2, #190)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0014_erasure_switch_off_retry_order.php
 *
 * WHAT IT DOES (plain English):
 *   When a member deletes their account, the every-minute cron job switches
 *   their dynamic codes off when their time comes (decision 0050), at most 25
 *   a run, the longest-due first. A code Go2My.Link keeps refusing stayed at
 *   the front, so 25 such codes could stop every code behind them from ever
 *   being switched off. This adds one column:
 *     - erasureSwitchOffTriedAt: when the cron job last tried to switch the
 *       code off and could not (UTC); NULL = not tried yet.
 *   The job then takes codes never tried first, then the ones tried longest
 *   ago, so a refused code goes to the back of the line.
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
 * @since       2026-11-29 (round-eleven review, Low 2, #190)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_member.php - dynamicQrApplyErasureSwitchOffs()
 * @see         docs/decisions/0050
 */

return [
    'key'         => '0014_erasure_switch_off_retry_order',
    'description' => 'Codes of deleted accounts remember when switching them off was last tried, so a refused code no longer blocks the others (#190)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'erasureSwitchOffTriedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `erasureSwitchOffTriedAt` DATETIME NULL'
                . ' COMMENT \'🔁 When switching this code off (its owner deleted their account) was last tried and could not be done (UTC); NULL = not tried yet\''
                . ' AFTER `erasureSwitchedOffAt`',
        ],
    ],
];
