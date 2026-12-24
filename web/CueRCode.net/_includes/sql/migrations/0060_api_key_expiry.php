<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0060: when an API key ends (#236)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0060_api_key_expiry.php
 *
 * WHAT IT DOES (plain English):
 *   An API key ends when it has not been used for 12 months (a Global Admin
 *   can change the number), and a replaced key's old secret goes on working
 *   for 7 days (decision 0107). The date a key ends is stored with it, and an
 *   ended key is kept and marked, never deleted (decisions 0119 and 0120).
 *   This adds the room for that to tblAPIKeys.
 *
 * NO EXISTING KEY ENDS SUDDENLY. `unusedCountFrom` fills itself in with the
 * moment of this upgrade for every key already there, and the 12 months never
 * count from earlier than that. Each key's own end date is stored on its next
 * use, or by the every-minute job on the live site. It only ADDS things
 * (decision 0074), so a test site may apply it. Until it is applied, keys work
 * as before: they do not end by themselves, and replacing one stops the old
 * secret at once.
 *
 * ⚠️ `lastRefusedAt` must stay the LAST step: the program takes that column to
 *    mean that the whole upgrade is in place (apiKeyExpiryReady()).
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
 * @since       2026-12-24 (#236)
 * @see         ../../../_functions/fn_api_key_expiry.php
 */

return [
    'key'         => '0060_api_key_expiry',
    'description' => 'API keys: when they end, why, and the old secret of a replaced key (#236)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'unusedCountFrom',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `unusedCountFrom` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'
                . ' COMMENT \'🕰️ The time without use never counts from earlier than this (keys older than upgrade 0060: the moment it was applied)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'unusedExpiresAt',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `unusedExpiresAt` DATETIME NULL'
                . ' COMMENT \'⏳ When it ends if it is not used again; moved forward on each use (NULL = not stored yet). expiresAt is a fixed end\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'replacedByKeyID',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `replacedByKeyID` INT UNSIGNED NULL'
                . ' COMMENT \'🔄 Set only on the old secret of a replaced key: the key that took over\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblAPIKeys',
            'name'  => 'idx_api_replaced_by',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD INDEX `idx_api_replaced_by` (`replacedByKeyID`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'expiredAt',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `expiredAt` DATETIME NULL'
                . ' COMMENT \'⌛ When it ended by itself (NULL = it has not). A key with a date here never works again\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it stopped working, for whatever reason (NULL = it works, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'endedReason',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `endedReason` VARCHAR(30) NULL'
                . ' COMMENT \'❓ Why it stopped: unused, end_date, overlap_ended, replaced, revoked, access_reset, account_erased (NULL = it works, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'expiryReminderAt',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `expiryReminderAt` DATETIME NULL'
                . ' COMMENT \'📧 When the last reminder that it is about to end was queued (used from stage 4 of the keys plan)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAPIKeys',
            'name'  => 'lastRefusedAt',
            'sql'   => 'ALTER TABLE `tblAPIKeys` ADD COLUMN `lastRefusedAt` DATETIME NULL'
                . ' COMMENT \'🚪 Last time somebody tried it after it had stopped working (kept to the minute)\'',
        ],
    ],
];
