<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0018: members flagged for a manual review after a replaced link failed its check (decision 0056)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0018_link_review_flags.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0056 (the owner): a trusted member's link can go live before
 *   its safety check. If that earlier address is then found harmful AFTER
 *   the member has already replaced it with another address, the code is
 *   NOT suspended (it keeps sending people to the newer address), but the
 *   member's account is FLAGGED, the member is warned (email and My dynamic
 *   codes), and the administrators are told (the trusted members screen and
 *   email), suggesting a manual review - even before the three-failure count
 *   that pauses trust automatically. One table:
 *     - tblLinkReviewFlags: each such flag - the member, the code, the
 *       harmful address and what it was listed as, when it was raised, and
 *       when and by whom it was reviewed (with the admin's note; also in the
 *       admin change log). The harmful address is kept only until the flag
 *       has been reviewed and the keeping period of the record of harmful
 *       answers has passed (the daily job clears it then).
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
 * @since       2026-11-29 (decision 0056, #185)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_link_checks.php - linkReviewFlagRaise() and the review
 * @see         docs/decisions/0056
 */

return [
    'key'         => '0018_link_review_flags',
    'description' => 'Members flagged for a manual review when an earlier, already replaced link of theirs fails its check (decision 0056)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblLinkReviewFlags',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkReviewFlags` ('
                . ' `flagID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `userID` INT UNSIGNED NULL COMMENT \'👤 FK tblUsers - the member flagged for a review\','
                . ' `redirectID` BIGINT UNSIGNED NULL COMMENT \'🔗 FK tblQRRedirects - the code whose earlier address failed\','
                . ' `destinationURL` VARCHAR(2048) NULL COMMENT \'🎯 The earlier address found harmful (cleared after the review and the keeping period)\','
                . ' `threatTypes` VARCHAR(255) NULL COMMENT \'☣️ What the link-safety service listed it as\','
                . ' `raisedAt` DATETIME NOT NULL COMMENT \'🚩 When the flag was raised (UTC)\','
                . ' `reviewedAt` DATETIME NULL COMMENT \'✅ When an administrator reviewed it (UTC); NULL = still open\','
                . ' `reviewedByUserID` INT UNSIGNED NULL COMMENT \'👤 FK tblUsers - the administrator who reviewed it\','
                . ' `reviewNote` VARCHAR(500) NULL COMMENT \'📝 The administrator\'\'s note\','
                . ' PRIMARY KEY (`flagID`),'
                . ' INDEX `idx_link_review_flags_open` (`reviewedAt`, `raisedAt`),'
                . ' INDEX `idx_link_review_flags_user` (`userID`, `reviewedAt`),'
                . ' CONSTRAINT `fk_link_review_flags_user` FOREIGN KEY (`userID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE,'
                . ' CONSTRAINT `fk_link_review_flags_redirect` FOREIGN KEY (`redirectID`)'
                . ' REFERENCES `tblQRRedirects` (`redirectID`) ON DELETE SET NULL ON UPDATE CASCADE,'
                . ' CONSTRAINT `fk_link_review_flags_admin` FOREIGN KEY (`reviewedByUserID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🚩 Members flagged for a manual review after a replaced link failed its check (decision 0056)\'',
        ],
    ],
];
