<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0021: a trusted member's extra go-live-first links each day (decision 0067, #203)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0021_trusted_extra_live_first_links.php
 *
 * WHAT IT DOES (plain English):
 *   A trusted member's new or changed link that cannot be checked at once
 *   goes live first and is checked later (decisions 0053, 0058, 0061). Each
 *   of those later checks comes out of the whole site's shared daily checks,
 *   so one busy trusted member could use them all up (round sixteen, M1).
 *
 *   Decision 0067 (the owner): past their own daily allowance, a trusted
 *   member may put at most 20 more links live first a day (a Global Admin
 *   setting); after that their links wait like anyone's.
 *
 *   tblLinkCheckMemberUsage (upgrade 0016) already counts each member's
 *   checks each day. This upgrade adds one column to it, extraLiveFirst: how
 *   many of those extra go-live-first links the member used that day. The
 *   code counts one before a link goes live (one statement that adds one
 *   only while there is room) and gives it back when the link did not go
 *   live after all (linkTrustTakeLiveFirstPlace() and
 *   linkTrustGiveBackLiveFirstPlace(), fn_link_checks.php). Old days' rows
 *   are deleted by the daily job, as before.
 *
 *   Until this upgrade has run, a trusted member past their own allowance
 *   waits like anyone (the safe direction).
 *
 * Nothing switches anything on. The step checks the live database first, so
 * the upgrade is safe to run again and to finish after stopping half-way.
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
 * @since       2026-11-30 (decision 0067, #203)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_link_checks.php - linkTrustTakeLiveFirstPlace()
 * @see         0016_link_check_member_allowance.php - the table
 */

return [
    'key'         => '0021_trusted_extra_live_first_links',
    'description' => 'A trusted member\'s extra go-live-first links each day (decision 0067, #203)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblLinkCheckMemberUsage',
            'name'  => 'extraLiveFirst',
            'sql'   => 'ALTER TABLE `tblLinkCheckMemberUsage` ADD COLUMN `extraLiveFirst` INT UNSIGNED NOT NULL DEFAULT 0'
                . ' COMMENT \'🤝 Decision 0067: links this trusted member put live before their check that day past their own allowance\''
                . ' AFTER `checks`',
        ],
    ],
];
