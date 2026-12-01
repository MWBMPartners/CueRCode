<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0017: limits on changing a dynamic code back and forth, and its cooling-off (decision 0059, #193)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0017_dynamic_code_undo_and_cooling_off.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0059: a member may "undo" a change of a dynamic code - go back
 *   to a web address the code used in the last 24 hours, or switch it off
 *   and on again - once a day; a second undo that day is refused. The third
 *   undo within 30 days starts a 7-day "cooling-off" for that code: it keeps
 *   working exactly as it is, but it cannot be changed. Every number is a
 *   Global Admin setting, and a Global Admin can end a cooling-off early.
 *   Two small tables:
 *     - tblDynamicCodeChangeHistory: each change of a code's address and
 *       each switch off or on, when it happened (UTC) and whether it was an
 *       undo. The address the code LEFT is kept only as a one-way
 *       fingerprint (SHA-256), never as the address itself, so an undo can
 *       be recognised without keeping old addresses. The daily job deletes
 *       rows older than the longest period any limit looks back over.
 *     - tblDynamicCodeCoolingOff: one row per code that has had a
 *       cooling-off: until when, since when, and - when a Global Admin ended
 *       it early - when and by whom (also in the admin change log). Undos
 *       before an early end no longer count.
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
 * @since       2026-11-29 (decision 0059, #193)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_dynamic_qr_changes.php - the limits and the cooling-off
 * @see         docs/decisions/0059
 */

return [
    'key'         => '0017_dynamic_code_undo_and_cooling_off',
    'description' => 'Limits on changing a dynamic code back and forth: its change history (undos) and its cooling-off (decision 0059)',
    'steps'       => [

        // ======================================================================
        // 🕰️ Each change of a code, and whether it was an undo
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblDynamicCodeChangeHistory',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblDynamicCodeChangeHistory` ('
                . ' `historyID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `redirectID` BIGINT UNSIGNED NOT NULL COMMENT \'🔗 FK tblQRRedirects - the dynamic code\','
                . ' `changeKind` VARCHAR(16) NOT NULL COMMENT \'✏️ address (a new destination), switch_off or switch_on\','
                . ' `leftAddressHash` CHAR(64) NULL COMMENT \'🔒 SHA-256 of the address the code left (address changes only); never the address itself\','
                . ' `isUndo` TINYINT(1) NOT NULL DEFAULT 0 COMMENT \'↩️ 1 = back to an address used in the last 24 hours, or switched on again soon after being switched off (decision 0059)\','
                . ' `changedAt` DATETIME NOT NULL COMMENT \'📅 When the change was made or accepted to wait for its check (UTC)\','
                . ' PRIMARY KEY (`historyID`),'
                . ' INDEX `idx_code_change_history_code` (`redirectID`, `changedAt`),'
                . ' INDEX `idx_code_change_history_day` (`changedAt`),'
                . ' CONSTRAINT `fk_code_change_history_redirect` FOREIGN KEY (`redirectID`)'
                . ' REFERENCES `tblQRRedirects` (`redirectID`) ON DELETE CASCADE ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🕰️ Changes of each dynamic code, to recognise an undo (decision 0059); old addresses only as fingerprints\'',
        ],

        // ======================================================================
        // 🧊 A code's cooling-off
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblDynamicCodeCoolingOff',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblDynamicCodeCoolingOff` ('
                . ' `redirectID` BIGINT UNSIGNED NOT NULL COMMENT \'🔗 FK tblQRRedirects - the dynamic code\','
                . ' `lockedUntil` DATETIME NULL COMMENT \'🧊 Changes are refused until this time (UTC); NULL = no cooling-off now\','
                . ' `startedAt` DATETIME NULL COMMENT \'📅 When the last cooling-off started (UTC)\','
                . ' `undosCountAfter` DATETIME NULL COMMENT \'🧮 Undos before this time no longer count (set when a Global Admin ends a cooling-off early)\','
                . ' `endedEarlyAt` DATETIME NULL COMMENT \'⏹️ When a Global Admin last ended a cooling-off early (UTC)\','
                . ' `endedByUserID` INT UNSIGNED NULL COMMENT \'👤 FK tblUsers - the Global Admin who ended it early\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'🕒 Last change\','
                . ' PRIMARY KEY (`redirectID`),'
                . ' INDEX `idx_code_cooling_off_until` (`lockedUntil`),'
                . ' CONSTRAINT `fk_code_cooling_off_redirect` FOREIGN KEY (`redirectID`)'
                . ' REFERENCES `tblQRRedirects` (`redirectID`) ON DELETE CASCADE ON UPDATE CASCADE,'
                . ' CONSTRAINT `fk_code_cooling_off_admin` FOREIGN KEY (`endedByUserID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🧊 Dynamic codes in a cooling-off after too many undos (decision 0059)\'',
        ],
    ],
];
