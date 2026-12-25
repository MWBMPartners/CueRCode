<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0068: the reported address, and refused switch-offs
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0068_reported_address_and_refused_ends.php
 *
 * WHAT IT DOES (plain English):
 *   1. tblAbuseReports.reportedAddress: a reference to the web address a code
 *      led to WHEN it was reported (the address itself is stored encrypted in
 *      tblLinkAddresses, as for links). The owner of a dynamic code can change
 *      where it leads, so without this our team might look at a harmless page
 *      that was put there after the report. It is emptied as soon as the report
 *      has been dealt with.
 *   2. tblQRRedirects.endRefusedSince: since when Go2My.Link has clearly refused
 *      to switch off a link that has ended. After a day of refusals the
 *      every-minute job asks less often; while Go2My.Link is only out of reach
 *      it goes on asking every ten minutes.
 *
 * NO EXISTING RECORD IS CHANGED BY THIS UPGRADE. It only ADDS things (decision
 * 0074), so a test site may apply it. Until it is applied, reports show where
 * the code leads now, and every link is tried again every ten minutes, as before.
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
 * @since       2026-12-25 (web-link short links, #225 second review)
 * @see         ../../../_functions/fn_abuse_reports.php
 * @see         ../../../_functions/fn_web_links.php
 */

return [
    'key'         => '0068_reported_address_and_refused_ends',
    'description' => 'Keep the web address as it was reported until the report is dealt with, and note refused switch-offs',
    'steps'       => [
        [
            'type'   => 'add_column',
            'table'  => 'tblAbuseReports',
            'name'   => 'reportedAddress',
            'sql'    => 'ALTER TABLE `tblAbuseReports` ADD COLUMN `reportedAddress` VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔐 While the report is open: the reference of the web address the code led to when it was reported (tblLinkAddresses, encrypted)\'',
        ],
        [
            'type'   => 'add_column',
            'table'  => 'tblQRRedirects',
            'name'   => 'endRefusedSince',
            'sql'    => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `endRefusedSince` DATETIME NULL COMMENT \'🙅 Since when Go2My.Link has clearly refused to switch this ended link off (NULL = it has not). UTC\'',
        ],
    ],
];
