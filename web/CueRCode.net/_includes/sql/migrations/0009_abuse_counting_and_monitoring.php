<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0009: fairer report counting, steadier takedowns and checks (#183)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0009_abuse_counting_and_monitoring.php
 *
 * WHAT IT DOES (plain English) - the fixes from the eighth-round review (#183):
 *   1. tblQRRedirects.reportsCountAfterID: when an admin lifts a suspension,
 *      every report about the code up to that moment stops counting towards
 *      an automatic suspension again, whatever its status (review Medium 1:
 *      one repeat report could otherwise undo the admin's decision). Reports
 *      that arrive while the lift is being made are NOT covered, so they stay
 *      open and still count (review Medium 2). NULL = no lift yet.
 *   2. tblQRRedirects.suspensionTriedAt: when a takedown was last sent to
 *      Go2My.Link, so the every-minute job tries the one waiting longest
 *      first and a few that keep failing cannot block every newer one
 *      (review Low 6).
 *   3. tblQRRedirects.monitorComparedAt: when the daily comparison with
 *      Go2My.Link last looked a code up, so it compares the oldest first and
 *      reaches every code over a few days, not always the same first 500
 *      (review Low 5).
 *   4. tblAbuseReports gains an index on createdAt, so counting the reports
 *      of the last hour (the abuse-mailbox limits) and the daily email's
 *      report queries do not read the whole table (review Low 9).
 *   5. A new Global Admin setting, dynamic_refused_link_hosts (decision
 *      0049): the other companies' short-link services and "redirect"
 *      addresses that a destination may not be on, seeded with the common
 *      ones. A row an owner already has is never changed.
 *
 * Nothing switches anything on. Every step checks the live database first,
 * so the upgrade is safe to run again and to finish after stopping half-way.
 *
 * (install.sql is NOT changed: it is a frozen starting point and every later
 * change is a numbered upgrade like this one. Upgrade 0008 is not edited:
 * it has been applied, so new work goes here.)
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
 * @since       2026-11-29 (#183)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_abuse_reports.php - the counting
 * @see         ../../../_functions/fn_dynamic_qr_takedown.php - the lift and the takedown retries
 * @see         ../../../_functions/fn_dynamic_qr_monitor.php - the comparison with Go2My.Link
 * @see         ../../../_functions/fn_redirects.php - the refused short-link services (decision 0049)
 * @see         docs/decisions/0048, 0049
 */

return [
    'key'         => '0009_abuse_counting_and_monitoring',
    'description' => 'Report counting after a lift, takedown retry order, comparison order, an index on report times, and the refused short-link services setting',
    'steps'       => [

        // ======================================================================
        // 🧮 tblQRRedirects: reports up to a lift never count again (Medium 1)
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'reportsCountAfterID',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `reportsCountAfterID` BIGINT UNSIGNED NULL'
                . ' COMMENT \'🧮 Reports about this code with this number or lower never count towards an automatic suspension again (set when an admin lifts a suspension); NULL = no lift yet\''
                . ' AFTER `suspensionAppliedAt`',
        ],

        // ======================================================================
        // 🔁 tblQRRedirects: when a takedown was last sent (Low 6)
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'suspensionTriedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `suspensionTriedAt` DATETIME NULL'
                . ' COMMENT \'🔁 When the takedown was last sent to Go2My.Link (UTC); the every-minute job tries the one waiting longest first\''
                . ' AFTER `reportsCountAfterID`',
        ],

        // ======================================================================
        // 🔍 tblQRRedirects: when the daily comparison last looked (Low 5)
        // ======================================================================
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'monitorComparedAt',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `monitorComparedAt` DATETIME NULL'
                . ' COMMENT \'🔍 When the daily comparison with Go2My.Link last looked this code up (UTC); the oldest are compared first\''
                . ' AFTER `safetyCheckedAt`',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_monitor_compared',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_monitor_compared` (`monitorComparedAt`)',
        ],

        // ======================================================================
        // ⏱️ tblAbuseReports: counting the last hour without reading it all (Low 9)
        // ======================================================================
        [
            'type'  => 'add_index',
            'table' => 'tblAbuseReports',
            'name'  => 'idx_abuse_created',
            'sql'   => 'ALTER TABLE `tblAbuseReports` ADD INDEX `idx_abuse_created` (`createdAt`)',
        ],

        // ======================================================================
        // 🔗 The refused short-link services and redirect addresses (decision 0049)
        // ======================================================================
        [
            'type'  => 'insert_if_missing',
            'table' => 'tblSettings',
            'label' => 'setting dynamic_refused_link_hosts',
            'sql'   => 'INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`)'
                . ' VALUES (\'redirects\', \'dynamic_refused_link_hosts\','
                . ' \'bit.ly, bitly.com, bit.do, t.co, tinyurl.com, tiny.cc, tiny.one, t.ly, is.gd, v.gd, ow.ly, buff.ly, goo.gl, cutt.ly, rb.gy, rebrand.ly, shorturl.at, short.gy, s.id, lnkd.in, trib.al, dlvr.it, ift.tt, bl.ink, qrco.de, surl.li, clck.ru, u.to, adf.ly, shorte.st, ouo.io,'
                . ' google.com/url, youtube.com/redirect, linkedin.com/redir, l.facebook.com, lm.facebook.com, l.instagram.com, out.reddit.com, away.vk.com, t.umblr.com, href.li, slack-redir.net, safelinks.protection.outlook.com, urldefense.com, urldefense.proofpoint.com\','
                . ' \'string\', 0, 1, \'Dynamic codes (decision 0049): other short-link services and redirect addresses a destination may not be on (the name itself and every name under it; name/path refuses only that path), separated by commas.\')'
                . ' ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`',
        ],
    ],
];
