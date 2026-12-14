<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0013: the daily link-check cap, the waiting queue and trusted members (decisions 0052, 0053, #185)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0013_link_check_cap_queue_and_trust.php
 *
 * WHAT IT DOES (plain English):
 *   Decision 0052: Google's link-safety check is free only up to a monthly
 *   number, so there is a daily cap (3,000 by default, a Global Admin
 *   setting). A destination that cannot be checked straight away - the cap
 *   is reached, or the service is not answering - waits in a queue and is
 *   checked as soon as it can be (after the daily reset at the latest).
 *   Decision 0053: a TRUSTED member's link goes live before that check; every
 *   other member's waits. Three tables:
 *
 *     - tblLinkCheckUsage: how many checks were used each day (UTC), kept
 *       separately for new or changed destinations and for the daily
 *       re-check of codes already in use, so neither can use up the other's
 *       share. A check is counted BEFORE it is sent, by one statement that
 *       only adds one while the share is not used up, so requests at the same
 *       moment can never go past the cap.
 *     - tblLinkCheckQueue: every destination waiting for its check, with
 *       whether it already went live (a trusted member's link, or an admin's
 *       lift) or must wait (everyone else's), and what was decided.
 *     - tblLinkTrust: who is trusted, kept per "subject" (a member now; an
 *       organisation later, when organisations are built), with where the
 *       trust came from ("admin" now; "automatic" later, #187), the admin's
 *       reason, and a pause after too many failed links (3 in 30 days by
 *       default, both Global Admin settings) until an admin reviews it.
 *
 * Nothing switches anything on: no member is trusted until a Global Admin
 * says so. Every step checks the live database first, so the upgrade is safe
 * to run again and to finish after stopping half-way.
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
 * @since       2026-11-29 (decisions 0052, 0053, #185)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_link_checks.php - the cap, the queue and trust
 * @see         docs/decisions/0052, 0053
 */

return [
    'key'         => '0013_link_check_cap_queue_and_trust',
    'description' => 'The daily link-check cap (two shares), the queue of destinations waiting for their check, and trusted members (decisions 0052, 0053)',
    'steps'       => [

        // ======================================================================
        // 🔢 Checks used each day (UTC), per share
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblLinkCheckUsage',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkCheckUsage` ('
                . ' `usageDate` DATE NOT NULL COMMENT \'📅 The day (UTC) the checks were sent\','
                . ' `newChecks` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🆕 Checks of new or changed destinations (and waiting ones) sent that day\','
                . ' `recheckChecks` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔁 Checks sent by the daily re-check of codes in use that day\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'🕒 Last change\','
                . ' PRIMARY KEY (`usageDate`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔢 Link-safety checks sent each day, per share (decision 0052): the daily cap is counted here before a check is sent\'',
        ],

        // ======================================================================
        // ⏳ Destinations waiting for their link-safety check
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblLinkCheckQueue',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkCheckQueue` ('
                . ' `queueID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `redirectID` BIGINT UNSIGNED NOT NULL COMMENT \'🔗 FK tblQRRedirects - the dynamic code\','
                . ' `destinationURL` VARCHAR(2048) NOT NULL COMMENT \'🎯 The destination waiting for its check\','
                . ' `occasion` VARCHAR(16) NOT NULL COMMENT \'📌 Why: create, change, switch_on or restore (an admin lift)\','
                . ' `wantActive` TINYINT(1) NULL COMMENT \'🔘 For a waiting change: switch the code on (1) or leave it off (0) when it is applied; NULL = as it is\','
                . ' `wentLive` TINYINT(1) NOT NULL DEFAULT 0 COMMENT \'🚦 1 = people were already sent there before the check (a trusted member, or a lift); 0 = it waits\','
                . ' `requestedByUserID` INT UNSIGNED NULL COMMENT \'👤 FK tblUsers - who asked for it (the owner, or the admin who lifted a suspension)\','
                . ' `status` VARCHAR(16) NOT NULL DEFAULT \'waiting\' COMMENT \'🏷️ waiting, safe, unsafe, not_checkable, not_allowed, superseded or cancelled\','
                . ' `queuedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 When it started waiting (UTC)\','
                . ' `tries` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔁 How many times a check was tried and could not be made\','
                . ' `triedAt` DATETIME NULL COMMENT \'🕒 When a check was last tried (UTC)\','
                . ' `lastReason` VARCHAR(32) NULL COMMENT \'🗒️ A reason word: why the last try could not check, or what was decided\','
                . ' `safeAt` DATETIME NULL COMMENT \'✅ When the check said safe but the change could not be made yet (UTC); used again for a while\','
                . ' `decidedAt` DATETIME NULL COMMENT \'🏁 When it stopped waiting (UTC)\','
                . ' PRIMARY KEY (`queueID`),'
                . ' INDEX `idx_link_queue_waiting` (`status`, `wentLive`, `queuedAt`),'
                . ' INDEX `idx_link_queue_code` (`redirectID`, `status`),'
                . ' INDEX `idx_link_queue_person` (`requestedByUserID`, `status`),'
                . ' CONSTRAINT `fk_link_queue_redirect` FOREIGN KEY (`redirectID`)'
                . ' REFERENCES `tblQRRedirects` (`redirectID`) ON DELETE CASCADE ON UPDATE CASCADE,'
                . ' CONSTRAINT `fk_link_queue_user` FOREIGN KEY (`requestedByUserID`)'
                . ' REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'⏳ Destinations waiting for their link-safety check (decisions 0052, 0053)\'',
        ],

        // ======================================================================
        // 🤝 Who is trusted (members now; organisations later)
        // ======================================================================
        [
            'type'  => 'create_table',
            'table' => 'tblLinkTrust',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkTrust` ('
                . ' `trustID` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `subjectType` VARCHAR(16) NOT NULL COMMENT \'👥 Who: user now; organisation later\','
                . ' `subjectID` INT UNSIGNED NOT NULL COMMENT \'🔢 The member (tblUsers.userID) or, later, the organisation\','
                . ' `status` VARCHAR(16) NOT NULL COMMENT \'🏷️ trusted, paused (too many failed links, until an admin reviews it) or removed\','
                . ' `source` VARCHAR(16) NOT NULL DEFAULT \'admin\' COMMENT \'🧭 Where the trust came from: admin now; automatic later (#187)\','
                . ' `reason` VARCHAR(500) NOT NULL COMMENT \'📝 The admin\'\'s reason for the last change\','
                . ' `changedByUserID` INT UNSIGNED NULL COMMENT \'👤 FK tblUsers - the admin who made the last change (NULL = the system)\','
                . ' `grantedAt` DATETIME NULL COMMENT \'📅 When it was last granted (UTC)\','
                . ' `pausedAt` DATETIME NULL COMMENT \'⏸️ When it was paused after too many failed links (UTC)\','
                . ' `failuresCountAfter` DATETIME NULL COMMENT \'🧮 Failed links before this time no longer count (set when an admin grants it again)\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 When the row was made\','
                . ' `updatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT \'🕒 Last change\','
                . ' PRIMARY KEY (`trustID`),'
                . ' UNIQUE KEY `uq_link_trust_subject` (`subjectType`, `subjectID`),'
                . ' INDEX `idx_link_trust_status` (`status`, `updatedAt`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🤝 Trusted members (and later organisations): their links go live before a waiting check (decision 0053)\'',
        ],
    ],
];
