<?php
/**
 * ==============================================================================
 * 🧱 CueRCode - Migration 0047: encrypted contents and keeping times (#225)
 * ==============================================================================
 *
 * Path: _includes/sql/migrations/0047_code_contents_and_keeping_time.php
 *
 * WHAT IT DOES (plain English):
 *   Makes room for two things that later work needs (decisions 0106 to 0111):
 *     - what a code contains, kept encrypted (contentSealed), with the NAME of
 *       the key that encrypted it (contentKeyID), and a small table holding,
 *       for each key name, an encrypted check phrase (tblContentKeys), so a
 *       copy of the site can tell it holds the same key as the others;
 *     - how long a code is kept (keepUntil; empty means until deleted), why
 *       (keepRule), which copy of the site made it (siteCopy), and each
 *       account's own choice of days (tblUsers.codeKeepDays).
 *
 * NO EXISTING RECORD IS CHANGED OR ENCRYPTED. Every new column starts empty
 * (siteCopy starts as 'live', as in upgrade 0042), so it only ADDS things
 * (decision 0074) and a test site may apply it. Until it is applied, the site
 * works exactly as before.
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
 * @since       2026-12-23 (#225)
 * @see         ../../../_functions/fn_content_store.php
 */

return [
    'key'         => '0047_code_contents_and_keeping_time',
    'description' => 'Room for code contents to be kept encrypted, and for how long each code is kept (#225)',
    'steps'       => [
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'contentSealed',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `contentSealed` LONGTEXT NULL'
                . ' COMMENT \'🔐 What the code contains and its style, encrypted (NULL = still in qrPayload and qrOptions)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'contentKeyID',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `contentKeyID` VARCHAR(32) NULL'
                . ' COMMENT \'🔑 The name of the content key that encrypted contentSealed (never the key itself)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'keepUntil',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `keepUntil` DATETIME NULL'
                . ' COMMENT \'🗓️ When the code may be deleted (NULL = kept until deleted)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'keepRule',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `keepRule` ENUM(\'anonymous\',\'account\',\'chosen\',\'saved\',\'dynamic\') NULL'
                . ' COMMENT \'📏 Which rule gave keepUntil (NULL = not worked out yet)\'',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblQRCodes',
            'name'  => 'siteCopy',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD COLUMN `siteCopy` ENUM(\'live\',\'alpha\',\'beta\',\'rc\',\'unknown\') NOT NULL DEFAULT \'live\''
                . ' COMMENT \'🏷️ Which copy of the site made the code (#210)\'',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qr_keep_until',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qr_keep_until` (`keepUntil`)',
        ],
        [
            'type'  => 'add_index',
            'table' => 'tblQRCodes',
            'name'  => 'idx_qr_content_key',
            'sql'   => 'ALTER TABLE `tblQRCodes` ADD INDEX `idx_qr_content_key` (`contentKeyID`)',
        ],
        [
            'type'  => 'add_column',
            'table' => 'tblUsers',
            'name'  => 'codeKeepDays',
            'sql'   => 'ALTER TABLE `tblUsers` ADD COLUMN `codeKeepDays` INT NULL'
                . ' COMMENT \'🗓️ Days this account keeps codes it does not save (-1 = until deleted, NULL = the site default)\'',
        ],
        [
            'type'  => 'create_table',
            'table' => 'tblContentKeys',
            'sql'   => 'CREATE TABLE IF NOT EXISTS `tblContentKeys` ('
                . ' `keyName` VARCHAR(32) NOT NULL COMMENT \'🔑 The name of a content key, as in auth_creds.php\','
                . ' `checkPhrase` TEXT NOT NULL COMMENT \'🧪 A known phrase encrypted with that key, to tell the key is the same one\','
                . ' `createdAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' PRIMARY KEY (`keyName`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                . ' COMMENT=\'🔐 Content key names and their check phrases (never the keys)\'',
        ],
    ],
];
