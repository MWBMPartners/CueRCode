<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0042: which copy of the site wrote each row (#210 P4)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0042_site_copy_row_tags.php
 *
 * WHAT IT DOES (plain English):
 *   The live site and the test sites (alpha, beta and release-candidate "rc")
 *   are separate copies of the program that share ONE database (decisions
 *   0071, 0072). Until now nothing said which copy made a queued email, a
 *   dynamic code, an abuse report or a log line, so a test site's email
 *   would be sent by live's job, and live's jobs would take down, compare
 *   and switch off a code a test site made, with live's Go2My.Link details.
 *
 *   This upgrade adds one column, siteCopy, to six tables: the email queue,
 *   the dynamic codes, the activity log, the error log, the admin change log
 *   and the abuse reports. It says which copy wrote the row: live, alpha,
 *   beta, rc, or "unknown" (a copy that cannot tell which copy it is; it
 *   writes only log lines). Every row already there is live's, so the
 *   column starts as 'live'.
 *
 *   Each dynamic code also gets shortLinkBase: the short-link address the
 *   code was made with (for example https://alpha.QRmy.Link, decision 0030).
 *   Its picture is always printed from it, so a code made on alpha always
 *   points at alpha's address, whatever the site's setting says later.
 *   Codes made before this upgrade keep it empty and are printed from the
 *   setting, as before.
 *
 *   Two indexes let each copy find its own emails and codes quickly.
 *
 * It only ADDS columns with a default and indexes (decision 0074), so a test
 * copy may apply it. Until it is applied, the live site works exactly as
 * before; a test copy queues no email, makes no dynamic code and files no
 * abuse report (each would look like live's), and runs no timed job.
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
 * @since       2026-12-01 (#210 P4)
 * @see         ../../../_functions/fn_site_copy_rows.php - the reader and writer of the tag
 * @see         docs/decisions/0072-test-copies-share-the-live-database.md
 */

return [
    'key'         => '0042_site_copy_row_tags',
    'description' => 'Each email, dynamic code, abuse report and log line says which copy of the site wrote it (#210)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblEmailQueue',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblEmailQueue` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site queued it; only that copy\'\'s job sends it (#210)\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblEmailQueue',
            'name'  => 'idx_email_site_copy',
            'sql'   => 'ALTER TABLE `tblEmailQueue` ADD INDEX `idx_email_site_copy` (`siteCopy`, `status`, `nextAttemptAt`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site made this code; only that copy changes, draws or looks after it (#210)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'shortLinkBase',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `shortLinkBase` VARCHAR(255) NULL'
                . ' COMMENT \'🔗 The short-link address the code was made with; its picture is printed from it (empty = the setting, #210)\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_site_copy',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_site_copy` (`siteCopy`, `syncState`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblActivityLog',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblActivityLog` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site wrote this line (#210)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblErrorLog',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblErrorLog` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site wrote this line (#210)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAdminAuditLog',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblAdminAuditLog` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site the change was made on (#210)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblAbuseReports',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblAbuseReports` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site the report was made on; a test site\'\'s reports never suspend a code (#210)\'',
        ],
    ],
];
