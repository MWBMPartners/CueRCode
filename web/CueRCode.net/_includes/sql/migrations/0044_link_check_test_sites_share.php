<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0044: the test sites' count of the daily link checks
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0044_link_check_test_sites_share.php
 *
 * WHAT IT DOES (plain English):
 *   The live site and the test sites (alpha, beta, release-candidate) draw
 *   their link-safety checks from the same daily number (decision 0052).
 *   Decision 0088: the test sites together may use only a small part of it
 *   (10% to start, a Global Admin setting changed on live only), and the
 *   rest is always kept for the live site. This adds one count to each
 *   day's row: how many of that day's checks the test sites used. It starts
 *   at 0.
 *
 * It only ADDS a column with a default (decision 0074), so a test site may
 * apply it. Until it is applied a test site makes no link-safety check (its
 * new and changed links wait); the live site is unchanged.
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
 * @since       2026-12-01 (#210 P8)
 * @see         ../../../_functions/fn_link_checks.php - linkCheckBudget()
 * @see         docs/decisions/0088-test-sites-get-a-small-share-of-the-daily-link-checks.md
 */

return [
    'key'         => '0044_link_check_test_sites_share',
    'description' => 'Each day\'s link-check count also counts the checks the test sites used, so they keep within their share (#210, decision 0088)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblLinkCheckUsage',
            'name'  => 'testChecks',
            'sql'   => 'ALTER TABLE `tblLinkCheckUsage` ADD COLUMN `testChecks` INT UNSIGNED NOT NULL DEFAULT 0'
                . ' COMMENT \'🧪 Checks the test sites used this day, all together (decision 0088; within their share of the cap)\'',
        ],
    ],
];
