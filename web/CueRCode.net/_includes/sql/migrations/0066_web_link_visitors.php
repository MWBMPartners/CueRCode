<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0066: short links for visitors without an account
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0066_web_link_visitors.php
 *
 * WHAT IT DOES (plain English):
 *   1. tblLinkCheckVisitorUsage: how many short links each visitor without an
 *      account made each day, so that one connection cannot use up everybody's
 *      (10 a day by default, a Global Admin setting). The visitor's internet
 *      address is never stored: only a keyed fingerprint that is different every
 *      day, and that is emptied after two days. The row itself stays.
 *   2. An index on the fingerprint of a link's stop code (upgrade 0065), so
 *      that a typed stop code finds its link at once.
 *
 * NO EXISTING RECORD IS CHANGED. It only ADDS things (decision 0074), so a test
 * site may apply it. Until it is applied, web-link codes hold their address
 * themselves.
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
 * @since       2026-12-25 (web-link short links, stage 4)
 * @see         ../../../_functions/fn_web_links.php
 */

return [
    'key'         => '0066_web_link_visitors',
    'description' => 'Short links for visitors without an account: their daily count, and finding a link by its stop code',
    'steps'       => [
        [
            'type'  => 'create_table',
            'table' => 'tblLinkCheckVisitorUsage',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblLinkCheckVisitorUsage` ('
                . ' `usageID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `usageDate` DATE NOT NULL COMMENT \'📅 The day counted (UTC)\','
                . ' `visitorHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT \'🔐 Keyed fingerprint of the internet address for this day only (NULL = emptied)\','
                . ' `checks` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT \'🔢 Links checked for this visitor that day\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT \'📅 First stored\','
                . ' `updatedAt` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP COMMENT \'🔄 Last change\','
                . ' `emptiedAt` DATETIME NULL COMMENT \'🧹 When the fingerprint was emptied (the record is kept). UTC\','
                . ' PRIMARY KEY (`usageID`),'
                . ' UNIQUE KEY `uq_visitor_usage_day` (`usageDate`, `visitorHash`),'
                . ' KEY `idx_visitor_usage_empty` (`emptiedAt`, `usageDate`)'
                . ' ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔢 #27 decision 0057: short links made per day by each visitor without an account\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRRedirects',
            'name'  => 'idx_redirect_stop_code',
            'sql'   => 'ALTER TABLE `tblQRRedirects` ADD INDEX `idx_redirect_stop_code` (`stopCodeHash`)',
        ],
    ],
];
