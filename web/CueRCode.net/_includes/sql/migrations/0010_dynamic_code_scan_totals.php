<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0010: each dynamic code's total scans, kept for the member page (WP4d, #167)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0010_dynamic_code_scan_totals.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0033: a member sees the TOTAL number of scans of each of their
 *   dynamic codes, and nothing more. Go2My.Link counts the scans (it answers
 *   the short address). So that the "My dynamic codes" page does not ask
 *   Go2My.Link on every visit, the last total it gave is kept on the code:
 *     - tblQRRedirects.scanTotal:   the total Go2My.Link last reported
 *       (NULL = not counted yet);
 *     - tblQRRedirects.scanTotalAt: when that was (UTC).
 *   The total is refreshed when the member presses "Update scan totals" on the
 *   page, and by the daily comparison with Go2My.Link (WP4g), which already
 *   looks every code up. The older hitCount column is left alone (lead choice
 *   L4: it is for a scan record CueRCode does not keep at first launch).
 *
 * Nothing switches anything on. Every step checks the live database first,
 * so the upgrade is safe to run again and to finish after stopping half-way.
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one. Upgrades 0008 and 0009 are not
 * edited: they have been applied, so new work goes here.)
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
 * @since       2026-11-29 (WP4d, #167)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_member.php - the member page's engine
 * @see         docs/decisions/0033
 */

return [
    'key'         => '0010_dynamic_code_scan_totals',
    'description' => 'Each dynamic code keeps the total scans Go2My.Link last reported, and when (decision 0033)',
    'steps'       => [

        // ======================================================================
        // 📊 tblQRRedirects: the last total Go2My.Link gave, and when
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'scanTotal',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `scanTotal` BIGINT UNSIGNED NULL'
                . ' COMMENT \'📊 Total scans Go2My.Link last reported for this code (decision 0033: totals only); NULL = not counted yet\''
                . ' AFTER `hitCount`',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'scanTotalAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `scanTotalAt` DATETIME NULL'
                . ' COMMENT \'📅 When scanTotal was last read from Go2My.Link (UTC)\''
                . ' AFTER `scanTotal`',
        ],
    ],
];
