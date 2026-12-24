<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0062: the dates kept with records (#237)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0062_record_dates.php
 *
 * WHAT IT DOES (plain English):
 *   Records are kept and flagged, not removed (decision 0120), so each one
 *   should say when it was switched off or ended, when it was last changed,
 *   when it was made, and when its personal details were emptied. This adds
 *   the dates that were missing, and an index for the job that empties codes
 *   whose keeping time has passed.
 *   (API keys get theirs in the upgrade that belongs to the keys plan.)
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
    'key'         => '0062_record_dates',
    'description' => 'Room for the dates records were switched off, ended, changed and emptied (#237)',
    'steps'       => [
        // 🚫 When something was switched off, ended or removed.
        [
            'type'  => 'add_column',
            'table' => 'tblSubscriptionPlans',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblSubscriptionPlans` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPlanPricePoints',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblPlanPricePoints` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblDiscounts',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblDiscounts` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodeTypes',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblQRCodeTypes` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPredefinedLogos',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblPredefinedLogos` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblOrganisations',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblOrganisations` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'deactivatedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `deactivatedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When it was switched off (NULL = in use, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblSubscriptions',
            'name'  => 'endedAt',
            'sql'   => 'ALTER TABLE `tblSubscriptions` ADD COLUMN `endedAt` DATETIME NULL'
                . ' COMMENT \'🏁 When the subscription ended (NULL = running, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'suspendedAt',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `suspendedAt` DATETIME NULL'
                . ' COMMENT \'⛔ When the account was suspended (NULL = not suspended, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'expiredAt',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `expiredAt` DATETIME NULL'
                . ' COMMENT \'⌛ When an account that never confirmed its email address expired (NULL = it did not)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkTrust',
            'name'  => 'removedAt',
            'sql'   => 'ALTER TABLE `tblLinkTrust` ADD COLUMN `removedAt` DATETIME NULL'
                . ' COMMENT \'🚫 When the trust was removed (NULL = not removed, or not known)\'',
        ],
        // 🎫 Why a one-time link ended: used, replaced, cancelled, stopped or
        //    account_erased. Plain text, so a later reason needs no change here.
        [
            'type'  => 'add_column',
            'table' => 'tblPasswordResets',
            'name'  => 'endedReason',
            'sql'   => 'ALTER TABLE `tblPasswordResets` ADD COLUMN `endedReason` VARCHAR(32) NULL'
                . ' COMMENT \'❓ Why the link ended (NULL = still open, ran out, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblEmailVerifications',
            'name'  => 'endedReason',
            'sql'   => 'ALTER TABLE `tblEmailVerifications` ADD COLUMN `endedReason` VARCHAR(32) NULL'
                . ' COMMENT \'❓ Why the link ended (NULL = still open, ran out, or not known)\'',
        ],
        // 🔄 When a record was last changed (filled in by the database itself).
        [
            'type'  => 'add_column',
            'table' => 'tblPayments',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblPayments` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblOneOffPurchases',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblOneOffPurchases` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblOrganisationMembers',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblOrganisationMembers` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblInvitations',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblInvitations` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPredefinedLogos',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblPredefinedLogos` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPasswordResets',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblPasswordResets` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblEmailVerifications',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblEmailVerifications` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblEmailSignInRequests',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblEmailSignInRequests` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkCheckQueue',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblLinkCheckQueue` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkReviewFlags',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblLinkReviewFlags` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'updatedAt',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD COLUMN `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP'
                . ' COMMENT \'🔄 Last change (NULL = not changed since upgrade 0062)\'',
        ],
        // 📅 When a record was first made.
        [
            'type'  => 'add_column',
            'table' => 'tblDynamicCodeCoolingOff',
            'name'  => 'createdAt',
            'sql'   => 'ALTER TABLE `tblDynamicCodeCoolingOff` ADD COLUMN `createdAt` DATETIME NULL'
                . ' COMMENT \'📅 When the record was first made (NULL = before upgrade 0062)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblHumanCheckState',
            'name'  => 'createdAt',
            'sql'   => 'ALTER TABLE `tblHumanCheckState` ADD COLUMN `createdAt` DATETIME NULL'
                . ' COMMENT \'📅 When the record was first made (NULL = before upgrade 0062)\'',
        ],
        // 🧽 When the personal details in a kept record were emptied.
        [
            'type'  => 'add_column',
            'table' => 'tblEmailQueue',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblEmailQueue` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblActivityLog',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblActivityLog` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblErrorLog',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblErrorLog` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkCheckQueue',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblLinkCheckQueue` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblDynamicCodeChangeHistory',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblDynamicCodeChangeHistory` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUserSessions',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblUserSessions` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPasswordResets',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblPasswordResets` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblEmailSignInRequests',
            'name'  => 'detailsRemovedAt',
            'sql'   => 'ALTER TABLE `tblEmailSignInRequests` ADD COLUMN `detailsRemovedAt` DATETIME NULL'
                . ' COMMENT \'🧽 When the personal details were removed (NULL = not removed, or not known)\'',
        ],
        // ⚡ Finding codes whose time is up stays quick with many kept records.
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qr_deleted_keep',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qr_deleted_keep` (`deletedAt`, `keepUntil`)',
        ],
    ],
];
