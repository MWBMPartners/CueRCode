<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0063: ended sign-ins and passkeys (#237)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0063_ended_sign_ins.php
 *
 * WHAT IT DOES (plain English):
 *   Makes room to say, on a linked Google or Microsoft sign-in or a passkey,
 *   that it has ended, when, why and by whom (decision 0121: it is flagged
 *   where it is). From this version on the site refuses one that is flagged.
 *   Nothing flags one yet: they are still removed until stage 4 of
 *   .claude/plans/keep-records-plan.md is built.
 *
 * ⚠️ A version of the site older than this one does not know the flag and
 *    would let a flagged sign-in work. Never go back to one once sign-ins are
 *    being flagged.
 *
 * NO EXISTING RECORD IS CHANGED. Every new column starts empty, which means
 * "not known": the moment of this upgrade would be a false date. It only ADDS
 * things (decision 0074), so a test site may apply it. Until it is applied,
 * the site works as before and the dates are simply not written.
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
 * @since       2026-12-24 (#237)
 * @see         ../../../_functions/fn_record_keeping.php
 */

return [
    'key'         => '0063_ended_sign_ins',
    'description' => 'Room to flag linked sign-ins and passkeys as ended instead of removing them (#237)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'lastUsedAt',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `lastUsedAt` DATETIME NULL'
                . ' COMMENT \'📅 Last time somebody signed in with it (NULL = not since upgrade 0063)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0063)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'endedAt',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `endedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When this linked sign-in was ended (NULL = it works). One with a date must NEVER sign anybody in\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'endedReason',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `endedReason` VARCHAR(32) NULL'
                . ' COMMENT \'❓ Why it was ended\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'endedByUserID',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `endedByUserID` INT UNSIGNED NULL'
                . ' COMMENT \'👤 The account that ended it (NULL = not known, or the system)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserOAuth',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblUserOAuth` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0063)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'endedAt',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `endedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When this passkey was ended (NULL = it works). One with a date must NEVER sign anybody in\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'endedReason',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `endedReason` VARCHAR(32) NULL'
                . ' COMMENT \'❓ Why it was ended\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'endedByUserID',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `endedByUserID` INT UNSIGNED NULL'
                . ' COMMENT \'👤 The account that ended it (NULL = not known, or the system)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblWebAuthnCredentials',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblWebAuthnCredentials` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
    ],
];
