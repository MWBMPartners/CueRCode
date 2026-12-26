<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0072: the second sign-in step
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0072_second_sign_in_step.php
 *
 * WHAT IT DOES (plain English):
 *   Makes room for a second step when signing in (decision 0139): a code from
 *   an authenticator app, or a passkey, with one-time recovery codes. It adds:
 *     - a table for authenticator apps (their secret is stored encrypted);
 *     - a table for recovery codes (stored only as fingerprints);
 *     - on a passkey, the web address it belongs to;
 *     - on a session, when and how the second step was passed;
 *     - on an account, when the step was turned on (empty = off), how many
 *       wrong codes were typed in a row, and until when codes are refused.
 *   Nobody has the step until they turn it on.
 *
 * ⚠️ Put this version of the site on EVERY copy before applying it. The copies
 *    share the accounts, and an older version does not know the step: it would
 *    sign somebody in with the password alone.
 *
 * NO EXISTING RECORD IS CHANGED. It only ADDS things (decision 0074). Until it
 * is applied, signing in works as before and the step cannot be turned on.
 *
 * 📌 `tblUsers`.`secondStepOnAt` is added LAST on purpose: the site looks for
 *    that column to know that everything here is in place
 *    (secondStepReady(), fn_second_step.php).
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
 * @since       2026-12-26 (#218, decision 0139)
 * @see         ../../../_functions/fn_second_step.php
 */

return [
    'key'         => '0072_second_sign_in_step',
    'description' => 'Room for a second sign-in step: authenticator apps, passkeys and recovery codes (#218)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblSecondStepApps',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblSecondStepApps` ('
                . ' `secondStepAppID` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `userID` INT UNSIGNED NOT NULL COMMENT \'👤 The account (tblUsers)\','
                . ' `secretEncrypted` TEXT NULL COMMENT \'🔐 The secret shared with the app, encrypted (NULL = emptied when it ended)\','
                . ' `nickname` VARCHAR(100) NULL COMMENT \'📝 What its owner calls it\','
                . ' `lastUsedStep` BIGINT UNSIGNED NOT NULL COMMENT \'🔁 The 30-second period of the last accepted code; only a later one is accepted\','
                . ' `createdAt` DATETIME NOT NULL COMMENT \'📅 When it was added. UTC\','
                . ' `lastUsedAt` DATETIME NULL COMMENT \'📅 When a code of it last signed somebody in. UTC\','
                . ' `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP COMMENT \'🔄 Last change\','
                . ' `endedAt` DATETIME NULL COMMENT \'🚫 When it was ended (NULL = it works). UTC\','
                . ' `endedReason` VARCHAR(32) NULL COMMENT \'❓ Why it was ended\','
                . ' `endedByUserID` INT UNSIGNED NULL COMMENT \'👤 The account that ended it (NULL = not known, or the system)\','
                . ' `detailsRemovedAt` DATETIME NULL COMMENT \'🧽 When the personal details were removed\','
                . ' PRIMARY KEY (`secondStepAppID`),'
                . ' KEY `idx_second_step_app_user` (`userID`, `endedAt`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔐 #218 decision 0139: authenticator apps for the second sign-in step\'',
        ],
        [
            'type'  => 'create_table',
            'table' => 'tblSecondStepRecoveryCodes',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblSecondStepRecoveryCodes` ('
                . ' `recoveryCodeID` INT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `userID` INT UNSIGNED NOT NULL COMMENT \'👤 The account (tblUsers)\','
                . ' `codeHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔐 Fingerprint of the code (NULL = used or ended)\','
                . ' `createdAt` DATETIME NOT NULL COMMENT \'📅 When it was made. UTC\','
                . ' `usedAt` DATETIME NULL COMMENT \'✅ When it was used. UTC\','
                . ' `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP COMMENT \'🔄 Last change\','
                . ' `endedAt` DATETIME NULL COMMENT \'🚫 When it stopped working without being used. UTC\','
                . ' `endedReason` VARCHAR(32) NULL COMMENT \'❓ Why\','
                . ' PRIMARY KEY (`recoveryCodeID`),'
                . ' UNIQUE KEY `idx_second_step_code` (`userID`, `codeHash`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🛟 #218 decision 0139: one-time recovery codes, only as fingerprints\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'relyingPartyID',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `relyingPartyID` VARCHAR(253) NULL'
                . ' COMMENT \'🌍 The website name the passkey belongs to; it works nowhere else\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserSessions',
            'name'  => 'secondStepAt',
            'sql'   => 'ALTER TABLE `tblUserSessions` ADD COLUMN `secondStepAt` DATETIME NULL'
                . ' COMMENT \'🔐 When the second sign-in step was passed (NULL = not asked for). UTC\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserSessions',
            'name'  => 'secondStepMethod',
            'sql'   => 'ALTER TABLE `tblUserSessions` ADD COLUMN `secondStepMethod` VARCHAR(16) NULL'
                . ' COMMENT \'🔐 How: app, passkey or recovery\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'secondStepFailedCount',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `secondStepFailedCount` SMALLINT UNSIGNED NOT NULL DEFAULT 0'
                . ' COMMENT \'🔢 Wrong authenticator codes in a row\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'secondStepLockedUntil',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `secondStepLockedUntil` DATETIME NULL'
                . ' COMMENT \'🔒 Authenticator codes are refused until then (recovery codes and passkeys are not). UTC\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'secondStepOnAt',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `secondStepOnAt` DATETIME NULL'
                . ' COMMENT \'🔐 When the second sign-in step was turned on (NULL = off). UTC\'',
        ],
    ],
];
