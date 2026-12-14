<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0024: pacing the calls to Go2My.Link, and the comparison a few at a time (#209)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0024_go2mylink_pacing_and_comparison.php
 *
 * WHAT IT DOES (plain English):
 *   Go2My.Link allows each API key about 60 calls a minute. Before #209
 *   nothing paced CueRCode's calls: the daily comparison with Go2My.Link
 *   made them as fast as it could, managed about 57 codes, and left members
 *   with "busy" answers while it ran. This upgrade adds:
 *
 *   1. tblGo2MyLinkCalls - one short row per call to Go2My.Link (when, and
 *      whether a member or a scheduled job made it), kept 10 minutes. Every
 *      PHP process counts the last 60 seconds here before it calls, so the
 *      cron jobs and members together stay under the Global Admin's number
 *      a minute, with part of it kept for members. A row with pausedUntil
 *      set records Go2My.Link's "wait this long" (Retry-After): nobody calls
 *      until then. No personal data: no address, code or account.
 *
 *   2. Two columns on tblQRRedirects, so the comparison can be done a few
 *      codes each minute by the email job (instead of all at once by the
 *      daily job) and the daily email can still report the last 24 hours:
 *        - monitorDifference: what the last comparison found - NULL (the
 *          same on both sides), elsewhere, switched_off or missing;
 *        - monitorRemoteURL:  where Go2My.Link sent scans when it was
 *          elsewhere (NULL otherwise).
 *      (monitorComparedAt, when it was compared, came with upgrade 0009.)
 *
 * Nothing switches anything on. Every step checks the live database first,
 * so the upgrade is safe to run again and to finish after stopping half-way.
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
 * @since       2026-11-30 (#209)
 * @see         ../../../_functions/fn_migrations.php - the runner
 * @see         ../../../_functions/fn_go2mylink.php - go2mylinkPaceTake()
 * @see         ../../../_functions/fn_dynamic_qr_monitor.php - dynamicQrCompareWithGo2MyLink()
 */

return [
    'key'         => '0024_go2mylink_pacing_and_comparison',
    'description' => 'Calls to Go2My.Link are paced across every process, and the comparison with Go2My.Link is kept per code so it can run a few at a time (#209)',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblGo2MyLinkCalls',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblGo2MyLinkCalls` ('
                . ' `callID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT \'🔑 Primary key\','
                . ' `calledAt` DATETIME NOT NULL COMMENT \'⏱️ When the call was made (UTC); kept 10 minutes\','
                . ' `forMember` TINYINT(1) NOT NULL DEFAULT 0 COMMENT \'👤 1 = a web request (a member or an admin); 0 = a scheduled job\','
                . ' `pausedUntil` DATETIME NULL COMMENT \'⏸️ Set only on a row recording the Retry-After from Go2My.Link: no call before this time (UTC)\','
                . ' PRIMARY KEY (`callID`),'
                . ' INDEX `idx_g2ml_calls_at` (`calledAt`),'
                . ' INDEX `idx_g2ml_calls_pause` (`pausedUntil`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'⏳ #209: the calls to Go2My.Link in the last few minutes, so every process paces them together\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'monitorDifference',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `monitorDifference` VARCHAR(20) NULL'
                . ' COMMENT \'🔍 #209: what the last comparison with Go2My.Link found - NULL (the same), elsewhere, switched_off or missing\''
                . ' AFTER `monitorComparedAt`',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRRedirects',
            'name'  => 'monitorRemoteURL',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD COLUMN `monitorRemoteURL` VARCHAR(2048) NULL'
                . ' COMMENT \'🔍 #209: where Go2My.Link sent scans when the last comparison found it elsewhere; NULL otherwise\''
                . ' AFTER `monitorDifference`',
        ],
    ],
];
