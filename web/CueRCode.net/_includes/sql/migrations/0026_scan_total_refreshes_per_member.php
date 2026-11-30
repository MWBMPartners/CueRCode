<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0026: how many scan totals each member asked for each hour (#212 H1)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0026_scan_total_refreshes_per_member.php
 *
 * WHAT IT DOES (plain English):
 *   "Update scan totals" on My dynamic codes asks Go2My.Link about up to 25
 *   of the member's codes at a press, one call each. Nothing limited how
 *   often a member could press it, so one member with many codes could use
 *   up the calls a minute that every member shares (round-twenty-one check,
 *   H1). This upgrade adds one small table:
 *
 *   tblScanTotalRefreshes - for each member and each hour (UTC), how many
 *   scan totals they asked Go2My.Link for. Before each call the member's
 *   count for the hour is raised by one, in one statement, only while it is
 *   under the Global Admin's limit ("Scan totals a member may update an
 *   hour", 50 by default); past it the rest wait for the next hour. Rows
 *   older than two days are removed as new ones are written, and a
 *   member's rows go with their account (the link to tblUsers removes them).
 *
 * Nothing switches anything on. The step checks the live database first, so
 * the upgrade is safe to run again. Until it is applied the limit is not
 * counted (the 25 a press still applies).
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
 * @since       2026-11-30 (#212)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_member.php - dynamicQrRefreshScanTotals()
 */

return [
    'key'         => '0026_scan_total_refreshes_per_member',
    'description' => 'Each member\'s scan totals asked for in each hour are counted, so one member cannot use up the calls to Go2My.Link (#212)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblScanTotalRefreshes',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblScanTotalRefreshes` ('
                . ' `userID` INT UNSIGNED NOT NULL COMMENT \'👤 FK tblUsers - the member who pressed "Update scan totals"\','
                . ' `refreshHour` DATETIME NOT NULL COMMENT \'🕐 The hour (UTC, minutes and seconds 0) the totals were asked for in\','
                . ' `totalsAsked` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔢 Scan totals asked of Go2My.Link for this member in that hour (one call each)\','
                . ' PRIMARY KEY (`userID`, `refreshHour`),'
                . ' INDEX `idx_scan_refresh_hour` (`refreshHour`),'
                . ' CONSTRAINT `fk_scan_refresh_user` FOREIGN KEY (`userID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'📊 #212: scan totals each member asked Go2My.Link for each hour; their hourly limit is counted here before each call\'',
        ],
    ],
];
