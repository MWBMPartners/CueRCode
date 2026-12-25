<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0070: removed plans, prices and test-site values
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0070_removed_records.php
 *
 * WHAT IT DOES (plain English):
 *   A Global Admin can remove a plan or a price nobody ever used, and a test
 *   site can drop a value of its own. From now on the record stays (decision
 *   0120, #237), so it needs room to say that it was removed, and when. "Off
 *   sale" is not enough: a plan that is only off sale can go back on sale.
 *
 * NO EXISTING RECORD IS CHANGED. The new columns start empty, which means "not
 * removed". It only ADDS things (decision 0074), so a test site may apply it.
 * Until it is applied, the plan and price screens are closed, as with any
 * waiting upgrade.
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
 * @since       2026-12-25 (keep records, stage 5, #237)
 * @see         ../../../_functions/fn_admin_plans.php
 * @see         ../../../_functions/fn_site_copy_values.php
 */

return [
    'key'         => '0070_removed_records',
    'description' => 'Say when a plan, a price or a test site\'s own value was removed, instead of deleting it',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblSubscriptionPlans',
            'name'  => 'removedAt',
            'sql'   => 'ALTER TABLE `tblSubscriptionPlans` ADD COLUMN `removedAt` DATETIME NULL'
                . ' COMMENT \'🗑️ When an admin removed it (NULL = not removed); the record stays, hidden (#237)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblPlanPricePoints',
            'name'  => 'removedAt',
            'sql'   => 'ALTER TABLE `tblPlanPricePoints` ADD COLUMN `removedAt` DATETIME NULL'
                . ' COMMENT \'🗑️ When an admin removed it (NULL = not removed); the record stays, hidden (#237)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblSiteCopyValues',
            'name'  => 'removedAt',
            'sql'   => 'ALTER TABLE `tblSiteCopyValues` ADD COLUMN `removedAt` DATETIME NULL'
                . ' COMMENT \'↩️ When the test site went back to live\'\'s value; its rowKey then starts with "ended:" (#237)\'',
        ],
    ],
];
