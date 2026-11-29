<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0016: a daily link-check allowance per member, and a daily limit on each code's address changes (#193 M2)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0016_link_check_member_allowance.php
 *
 * WHAT IT DOES (plain English):
 *   Round-twelve review, Medium 2: one member could use up the whole day's
 *   shared link-safety checks (decision 0052) by changing a code's address
 *   back and forth, so everybody else's links waited until the next day,
 *   every day. Three Global Admin settings now stop that (they need no
 *   table rows: until an admin saves one, its default applies):
 *     - each member may use only so many checks a day (provisional default
 *       100);
 *     - part of the day's checks for new and changed links (20% by default)
 *       is kept for the links already waiting in the queue, so the queue can
 *       never be starved by checks made straight away;
 *     - each code's address may be changed only so many times a day (10 by
 *       default).
 *   This upgrade adds the two small tables those counts are kept in:
 *     - tblLinkCheckMemberUsage: how many checks each member used each day
 *       (UTC). A check is counted BEFORE it is sent, by one statement that
 *       only adds one while the allowance is not used up, as the daily cap is.
 *     - tblLinkCheckCodeChanges: how many times each code's address was
 *       changed each day (UTC), counted the same way.
 *   Neither holds an address; both are emptied of old days by the daily job.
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
 * @since       2026-11-29 (#193)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_link_checks.php - the allowance and the change limit
 */

return [
    'key'         => '0016_link_check_member_allowance',
    'description' => 'A daily link-check allowance per member and a daily limit on each code\'s address changes (#193)',
    'steps'       => [

        // ======================================================================
        // 👤 Checks each member used each day (UTC)
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblLinkCheckMemberUsage',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkCheckMemberUsage` ('
                . ' `userID` INT UNSIGNED NOT NULL COMMENT \'👤 FK tblUsers - the member the checks were made for\','
                . ' `usageDate` DATE NOT NULL COMMENT \'📅 The day (UTC)\','
                . ' `checks` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔢 Link-safety checks made for this member that day\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'🕒 Last change\','
                . ' PRIMARY KEY (`userID`, `usageDate`),'
                . ' INDEX `idx_link_member_usage_day` (`usageDate`),'
                . ' CONSTRAINT `fk_link_member_usage_user` FOREIGN KEY (`userID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'👤 Link-safety checks each member used each day (#193): their daily allowance is counted here before a check is sent\'',
        ],

        // ======================================================================
        // ✏️ Address changes of each code each day (UTC)
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblLinkCheckCodeChanges',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkCheckCodeChanges` ('
                . ' `redirectID` BIGINT UNSIGNED NOT NULL COMMENT \'🔗 FK tblQRRedirects - the dynamic code\','
                . ' `changeDate` DATE NOT NULL COMMENT \'📅 The day (UTC)\','
                . ' `changes` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔢 Times the code\'\'s address was changed (or asked to change) that day\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'🕒 Last change\','
                . ' PRIMARY KEY (`redirectID`, `changeDate`),'
                . ' INDEX `idx_link_code_changes_day` (`changeDate`),'
                . ' CONSTRAINT `fk_link_code_changes_redirect` FOREIGN KEY (`redirectID`)'
                . ' REFERENCES `tblQRRedirects` (`redirectID`) ON DELETE CASCADE ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'✏️ Address changes of each dynamic code each day (#193): the daily limit is counted here before the change is checked\'',
        ],
    ],
];
