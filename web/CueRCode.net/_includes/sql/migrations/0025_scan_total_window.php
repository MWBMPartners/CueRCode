<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0025: a scan total says which days it counts (#209 M2)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0025_scan_total_window.php
 *
 * WHAT IT DOES (plain English):
 *   Each dynamic code keeps its total scans from Go2My.Link (upgrade 0010,
 *   decision 0033: totals only). Go2My.Link now counts clicks only within
 *   a plan's statistics window when the plan has one (its #259): its look-up
 *   then gives click_count_since, the first day counted, and the total can
 *   go DOWN as old days leave the window. This adds one column:
 *     - scanTotalSince: the first day (UTC) the kept total counts from;
 *       NULL = the total counts every scan (all-time).
 *   The member page and the daily email then say "since <day>" for such a
 *   total, so a falling total is never shown as an all-time one.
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
 * @since       2026-11-30 (#209 M2)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_member.php - dynamicQrNoteScanTotal(), dynamicQrMemberScanText()
 * @see         docs/decisions/0033
 */

return [
    'key'         => '0025_scan_total_window',
    'description' => 'A dynamic code\'s kept scan total says which days it counts, when Go2My.Link counts only a window (#209 M2)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'scanTotalSince',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `scanTotalSince` DATETIME NULL'
                . ' COMMENT \'📊 #209 M2: the first day (UTC) the kept scan total counts from, when Go2My.Link counts only a window; NULL = every scan (all-time)\''
                . ' AFTER `scanTotalAt`',
        ],
    ],
];
