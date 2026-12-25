<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0069: quick searches among kept records
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0069_kept_record_indexes.php
 *
 * WHAT IT DOES (plain English):
 *   Old emails, finished link checks and old records of harmful addresses are
 *   no longer deleted: only their personal details are removed (decision 0120,
 *   #237). So these tables only grow. Three indexes let the clean-ups go
 *   straight to the few records that still hold an address, instead of reading
 *   every record ever kept, some of them every minute.
 *
 *   The email index holds the whole address, not its first letters: with only
 *   those, the database cannot tell "no address" from "some address", and does
 *   not use it (tried with 500,000 kept emails on MariaDB 10.11: 0.6 seconds a
 *   minute without it, a few thousandths with it).
 *
 * NO EXISTING RECORD IS CHANGED BY THIS UPGRADE. It only ADDS things (decision
 * 0074), so a test site may apply it. Until it is applied, everything works
 * the same, only slower as the tables grow.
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
 * @since       2026-12-25 (keep records, stage 3, #237)
 * @see         ../../../_functions/fn_email.php
 * @see         ../../../_functions/fn_link_checks.php
 * @see         ../../../_functions/fn_link_address.php
 */

return [
    'key'         => '0069_kept_record_indexes',
    'description' => 'Find the old records that still hold an address quickly, however many are kept',
    'steps'       => [
        [
            'type'  => 'add_index',
            'table' => 'tblEmailQueue',
            'name'  => 'idx_email_queue_details',
            'sql'   => 'ALTER TABLE `tblEmailQueue` ADD INDEX `idx_email_queue_details` (`status`, `toAddress`, `createdAt`)',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblLinkCheckQueue',
            'name'  => 'idx_link_queue_address',
            'sql'   => 'ALTER TABLE `tblLinkCheckQueue` ADD INDEX `idx_link_queue_address` (`destinationURL`(48))',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblLinkSafetyHits',
            'name'  => 'idx_safety_hit_address',
            'sql'   => 'ALTER TABLE `tblLinkSafetyHits` ADD INDEX `idx_safety_hit_address` (`destinationURL`(48))',
        ],
    ],
];
