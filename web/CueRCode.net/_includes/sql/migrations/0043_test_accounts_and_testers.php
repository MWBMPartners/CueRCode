<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0043: test accounts and testers (#210 P8)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0043_test_accounts_and_testers.php
 *
 * WHAT IT DOES (plain English):
 *   The live site and the test sites (alpha, beta, release-candidate) share
 *   one database, so every account is a real person's account on the live
 *   site. Two marks on an account, set by a Global Admin on the live site:
 *
 *   - isTestAccount: this account is a test account. On a test site, the
 *     actions on members (trust, suspending or lifting a code, abuse
 *     reports, own limits, held codes) work only for test accounts
 *     (decision 0078), and only a test account can be deleted there
 *     (decision 0076). It starts at 0 (not a test account) for everyone.
 *   - testerSites: which test sites this person may open (decision 0077,
 *     a tick per test site). It starts empty (none) for everyone; Global
 *     Admins always get in without a tick.
 *
 * It only ADDS two columns, each with a default (decision 0074), so a test
 * site may apply it. Until it is applied, a test site lets in Global Admins
 * only and treats no account as a test account; the live site is unchanged.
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
 * @see         ../../../_functions/fn_site_copy_accounts.php - the reader and the rules
 * @see         docs/decisions/0076-only-test-accounts-can-be-deleted-from-a-test-site.md
 * @see         docs/decisions/0077-testers-are-ticked-on-their-account.md
 * @see         docs/decisions/0078-real-member-actions-on-test-sites-only-for-test-accounts.md
 */

return [
    'key'         => '0043_test_accounts_and_testers',
    'description' => 'Accounts can be marked as test accounts, and ticked for the test sites their owner may open (#210)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'isTestAccount',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `isTestAccount` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0'
                . ' COMMENT \'🧪 1 = a test account: test sites may act on it and delete it (decisions 0076, 0078; set on live by a Global Admin)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'testerSites',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `testerSites` SET(\'alpha\',\'beta\',\'rc\') NOT NULL DEFAULT \'\''
                . ' COMMENT \'🧪 The test sites this person may open (decision 0077; Global Admins always may)\'',
        ],
    ],
];
